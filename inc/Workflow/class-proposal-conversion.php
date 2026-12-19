<?php
/**
 * Turns an accepted proposal's lines into locked campaign drafts.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use WP_Error;

/**
 * Conversion (#282). Each line of the accepted version becomes one campaign
 * draft in the buying organization, authored by the member who accepted,
 * owned by the proposal's staff owner, at the agreed price, dates, currency
 * and goal, and from then on locked by Proposal_Terms.
 *
 * A line converts at most once: linking it to its new campaign is one
 * conditional write, and a converter that loses the race deletes its own
 * empty draft. Writing the terms comes after the link and is safe to repeat,
 * so a line is finished only when `converted_at_ts` is set; until then the
 * hourly sweep writes them again. A line that cannot convert, say because
 * its package was withdrawn, is audited and left for staff; the other lines
 * are not rolled back.
 *
 * A workflow action, not an advertiser's draft request, so it runs without a
 * logged-in user and spends nobody's draft budget; Proposal_Rules::MAX_LINES
 * bounds it instead. See [proposals](../../docs/platform-proposals.md).
 *
 * @phpstan-import-type Proposal from Proposal_Repository
 * @phpstan-import-type Version from Proposal_Repository
 * @phpstan-import-type Line from Proposal_Repository
 */
final class Proposal_Conversion implements Service {

	/** Proposals finished per sweep. */
	public const SWEEP_BATCH = 10;

	/**
	 * Where the last sweep stopped, so a line that keeps failing cannot hold
	 * back the proposals after it: each run moves on and wraps around.
	 */
	public const OPTION_CURSOR = 'aggr_proposal_conversion_cursor';

	/** The wizard step a converted draft opens on: its terms are set, its ads are not. */
	private const OPENS_ON = 'creative';

	/**
	 * Constructor.
	 *
	 * @param Proposal_Repository  $proposals  Accepted versions and their lines.
	 * @param Campaign_Repository  $campaigns  The drafts.
	 * @param Org_Repository       $orgs       Whether the organization may still buy.
	 * @param Package_Repository   $packages   Package names.
	 * @param Campaign_Editor      $editor     Whether a package can still be sold.
	 * @param Package_Terms        $terms      Delivery terms the package presets.
	 * @param Line_Item_Repository $line_items The draft's delivery strategy and goal.
	 * @param Campaign_Owners      $owners     Account ownership.
	 * @param Audit_Repository     $audit      Audit log.
	 */
	public function __construct(
		private readonly Proposal_Repository $proposals,
		private readonly Campaign_Repository $campaigns,
		private readonly Org_Repository $orgs,
		private readonly Package_Repository $packages,
		private readonly Campaign_Editor $editor,
		private readonly Package_Terms $terms,
		private readonly Line_Item_Repository $line_items,
		private readonly Campaign_Owners $owners,
		private readonly Audit_Repository $audit
	) {
	}

	/** Converts on acceptance, and finishes what is left on the hourly clock. */
	public function init(): void {
		add_action( 'aggr_proposal_answered', array( $this, 'on_answer' ), 10, 2 );
		add_action( Campaign_Clock::HOOK, array( $this, 'on_clock' ) );
	}

	/**
	 * Converts a proposal the moment it is accepted.
	 *
	 * @param int    $id    Proposal.
	 * @param string $state The answer.
	 * @return void
	 */
	public function on_answer( int $id, string $state ): void {
		if ( Proposal_Rules::ACCEPTED === $state ) {
			$this->convert( $id );
		}
	}

	/**
	 * The hourly pass.
	 *
	 * @return void
	 */
	public function on_clock(): void {
		$this->sweep();
	}

	/**
	 * Finishes accepted proposals with lines still to convert.
	 *
	 * @return int Lines finished.
	 */
	public function sweep(): int {
		$finished = 0;
		$ids      = $this->proposals->unconverted( (int) get_option( self::OPTION_CURSOR, 0 ), self::SWEEP_BATCH );

		if ( null === $ids ) {
			return 0;
		}

		foreach ( $ids as $id ) {
			$finished += count( $this->convert( $id )['converted'] );
		}

		update_option( self::OPTION_CURSOR, count( $ids ) < self::SWEEP_BATCH ? 0 : (int) end( $ids ), false );

		return $finished;
	}

	/**
	 * A staff retry of an accepted proposal's unconverted lines, for when the
	 * reason a line failed has been fixed and the hourly sweep is too slow.
	 *
	 * @param int $id Proposal.
	 * @return array{converted: list<int>, failed: list<int>}|WP_Error
	 */
	public function retry( int $id ): array|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return new WP_Error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$proposal = $this->proposals->find( $id );

		if ( null === $proposal ) {
			return new WP_Error( 'aggr_not_found', __( 'Not found.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		if ( Proposal_Rules::ACCEPTED !== $proposal['state'] ) {
			return new WP_Error( 'aggr_proposal_not_accepted', __( 'Only an accepted proposal becomes campaigns.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		if ( null === $this->proposals->accepted_version( $proposal ) ) {
			return new WP_Error( 'aggr_proposal_agreement_incomplete', __( 'The accepted proposal is missing agreement evidence.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		if ( ! $this->proposals->claim_conversion_lock( $id ) ) {
			return new WP_Error( 'aggr_proposal_busy', __( 'Another request is already converting this proposal.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		try {
			return $this->convert_locked( $id );
		} finally {
			$this->proposals->release_conversion_lock( $id );
		}
	}

	/**
	 * Converts every line of an accepted proposal not yet finished.
	 *
	 * @param int $id Proposal.
	 * @return array{converted: list<int>, failed: list<int>} Line numbers.
	 */
	public function convert( int $id ): array {
		if ( ! $this->proposals->claim_conversion_lock( $id ) ) {
			return array(
				'converted' => array(),
				'failed'    => array(),
			);
		}

		try {
			return $this->convert_locked( $id );
		} finally {
			$this->proposals->release_conversion_lock( $id );
		}
	}

	/**
	 * Converts under the proposal lock, acquiring a campaign lock only after
	 * its durable line link exists.
	 *
	 * @param int $id Proposal.
	 * @return array{converted: list<int>, failed: list<int>}
	 */
	private function convert_locked( int $id ): array {
		$done     = array(
			'converted' => array(),
			'failed'    => array(),
		);
		$proposal = $this->proposals->find( $id );

		if ( null === $proposal || Proposal_Rules::ACCEPTED !== $proposal['state'] ) {
			return $done;
		}

		$version = $this->proposals->accepted_version( $proposal );

		if ( null === $version ) {
			return $done;
		}

		if ( ! $this->proposals->write_lines( $version['id'] ) ) {
			$done['failed'] = array_column( $version['lines'], 'line_no' );

			return $done;
		}

		foreach ( $version['lines'] as $line ) {
			if ( $line['converted_at_ts'] > 0 ) {
				continue;
			}

			$result = $this->line( $proposal, $version, $line );

			if ( is_wp_error( $result ) ) {
				$done['failed'][] = $line['line_no'];

				if ( $this->proposals->note_conversion_error( $version['id'], $line['line_no'], (string) $result->get_error_code() ) ) {
					$this->record( 'proposal.line_not_converted', $proposal, $line, $line['campaign_id'], (string) $result->get_error_code() );
				}

				continue;
			}

			if ( $result > 0 ) {
				$done['converted'][] = $line['line_no'];
			}
		}

		return $done;
	}

	/**
	 * Converts one line, or finishes one whose campaign is linked.
	 *
	 * @param array<string, mixed> $proposal Proposal.
	 * @param array<string, mixed> $version  Its accepted version.
	 * @param array<string, mixed> $line     The line.
	 * @return int|WP_Error The campaign, or 0 when another converter has it.
	 *
	 * @phpstan-param Proposal $proposal
	 * @phpstan-param Version $version
	 * @phpstan-param Line $line
	 */
	private function line( array $proposal, array $version, array $line ): int|WP_Error {
		$package = $this->editor->validated_package( $line['package_id'] );

		if ( is_wp_error( $package ) ) {
			return $package;
		}

		if ( $package['currency'] !== $version['currency'] ) {
			return new WP_Error( 'aggr_proposal_currency_changed', 'The package is now sold in another currency.' );
		}

		$campaign_id = $line['campaign_id'];

		if ( 0 === $campaign_id ) {
			$campaign_id = $this->link( $proposal, $version, $line );

			if ( ! is_int( $campaign_id ) || 0 === $campaign_id ) {
				return $campaign_id;
			}
		}

		$lock = $this->campaigns->claim_transition_lock( $campaign_id );

		if ( '' === $lock ) {
			return new WP_Error( 'aggr_proposal_campaign_busy' );
		}

		try {
			// Deleted drafts are never recreated or repriced after submission.
			if ( ! $this->campaigns->exists( $campaign_id ) || Post_Statuses::DRAFT !== $this->campaigns->status( $campaign_id ) ) {
				return $this->proposals->mark_converted( $version['id'], $line['line_no'], time() ) ? 0 : new WP_Error( 'aggr_proposal_conversion_not_saved' );
			}

			if ( ! $this->campaigns->assign_conversion_org( $campaign_id, $proposal['org_id'] ) ) {
				return new WP_Error( 'aggr_proposal_draft_ownership' );
			}

			$written = $this->write( $campaign_id, $proposal, $version, $line, $package['placement_ids'] );

			if ( is_wp_error( $written ) ) {
				return $written;
			}

			if ( ! $this->proposals->mark_converted( $version['id'], $line['line_no'], time() ) ) {
				return new WP_Error( 'aggr_proposal_conversion_not_saved', 'The completed conversion could not be recorded.' );
			}

			$this->record( 'proposal.line_converted', $proposal, $line, $campaign_id, '' );

			return $campaign_id;
		} finally {
			$this->campaigns->release_transition_lock( $campaign_id, $lock );
		}
	}

	/**
	 * Creates the draft and links the line to it: the commit point.
	 *
	 * @param array<string, mixed> $proposal Proposal.
	 * @param array<string, mixed> $version  Its accepted version.
	 * @param array<string, mixed> $line     The line.
	 * @return int|WP_Error The campaign, or 0 when another converter linked first.
	 *
	 * @phpstan-param Proposal $proposal
	 * @phpstan-param Version $version
	 * @phpstan-param Line $line
	 */
	private function link( array $proposal, array $version, array $line ): int|WP_Error {
		if ( ! $this->orgs->is_active( $proposal['org_id'] ) ) {
			return new WP_Error( 'aggr_organization_inactive', 'The organization cannot create campaigns.' );
		}

		$slug        = 'aggr-proposal-' . $version['id'] . '-' . $line['line_no'];
		$campaign_id = $this->proposals->conversion_draft( $slug, $version['decided_by'] );

		if ( is_wp_error( $campaign_id ) ) {
			return $campaign_id;
		}

		if ( 0 === $campaign_id ) {
			// The reference is part of the post insert itself. The draft
			// has no organization until the durable line link is present.
			$campaign_id = $this->campaigns->create_draft( 0, $version['decided_by'], $this->packages->name( $line['package_id'] ), $slug );
		}

		if ( is_wp_error( $campaign_id ) ) {
			return $campaign_id;
		}

		$campaign_id = (int) $campaign_id;

		if ( 0 === $campaign_id || 0 !== $this->campaigns->org_id( $campaign_id ) ) {
			return new WP_Error( 'aggr_proposal_draft_ownership' );
		}

		if ( ! $this->proposals->link_line( $version['id'], $line['line_no'], $campaign_id ) ) {
			$latest = $this->proposals->version( $proposal['id'], $version['version'] );

			foreach ( $latest['lines'] ?? array() as $current ) {
				if ( $current['line_no'] === $line['line_no'] && $current['campaign_id'] > 0 && $current['campaign_id'] !== $campaign_id ) {
					$this->campaigns->delete( $campaign_id );

					return 0;
				}
			}

			return new WP_Error( 'aggr_proposal_link_not_saved' );
		}

		return $campaign_id;
	}

	/**
	 * Writes the accepted terms onto the draft. Safe to repeat.
	 *
	 * @param int                  $campaign_id   The draft.
	 * @param array<string, mixed> $proposal      Proposal.
	 * @param array<string, mixed> $version       Its accepted version.
	 * @param array<string, mixed> $line          The line.
	 * @param array<int, int>      $placement_ids The package's placements.
	 * @return true|WP_Error
	 *
	 * @phpstan-param Proposal $proposal
	 * @phpstan-param Version $version
	 * @phpstan-param Line $line
	 */
	private function write( int $campaign_id, array $proposal, array $version, array $line, array $placement_ids ): true|WP_Error {
		$saved = $this->campaigns->update_draft(
			$campaign_id,
			array(
				'package_id'    => $line['package_id'],
				'placement_ids' => $placement_ids,
				'budget_cents'  => $line['price_minor'],
				'currency'      => $version['currency'],
				'start_ts'      => $line['start_ts'],
				'end_ts'        => $line['end_ts'],
				'wizard_step'   => self::OPENS_ON,
			)
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		if ( null === $this->line_items->ensure_default( $campaign_id ) || ! $this->terms->apply( $campaign_id, $line['package_id'] ) || ! $this->line_items->sync_default_from_campaign( $campaign_id ) ) {
			return new WP_Error( 'aggr_proposal_delivery_not_written', 'The delivery strategy could not be written.' );
		}

		if ( '' !== $line['goal_type'] ) {
			$line_item = $this->line_items->default_for_campaign( $campaign_id );
			$aimed     = null === $line_item ? false : $this->line_items->update(
				(int) $line_item['id'],
				$campaign_id,
				array(
					'goal_type'   => $line['goal_type'],
					'goal_amount' => $line['goal_amount'],
				),
				(int) $line_item['revision']
			);

			if ( false === $aimed ) {
				return new WP_Error( 'aggr_proposal_goal_not_written', 'The goal could not be written.' );
			}
		}

		$this->owners->adopt( $campaign_id, $proposal['owner_id'], array( 'proposal_id' => $proposal['id'] ) );

		return true;
	}

	/**
	 * Writes one audit entry.
	 *
	 * @param string               $event       Event name.
	 * @param array<string, mixed> $proposal    Proposal.
	 * @param array<string, mixed> $line        The line.
	 * @param int                  $campaign_id Its campaign, or 0.
	 * @param string               $reason      Why it failed, or ''.
	 * @return void
	 *
	 * @phpstan-param Proposal $proposal
	 * @phpstan-param Line $line
	 */
	private function record( string $event, array $proposal, array $line, int $campaign_id, string $reason ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				object_type: 'proposal',
				object_id: $proposal['id'],
				org_id: $proposal['org_id'],
				message: '' === $reason ? 'Proposal line converted to a campaign draft.' : 'Proposal line could not be converted.',
				context: array_filter(
					array(
						'line_no'     => $line['line_no'],
						'campaign_id' => $campaign_id,
						'reason'      => $reason,
					)
				),
				actor_user_id: get_current_user_id()
			)
		);
	}
}
