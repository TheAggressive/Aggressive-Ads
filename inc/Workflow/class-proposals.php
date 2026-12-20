<?php
/**
 * Staff proposal workflow: draft, discount approval, send, withdraw, expiry.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * The one place proposals are created, revised, approved, sent and closed.
 *
 * REST and screens call this; it owns the authorization, validation and the
 * concurrency check (the version and terms hash the caller last read). See
 * [proposals](../../docs/platform-proposals.md).
 *
 * @phpstan-import-type Proposal from Proposal_Repository
 * @phpstan-import-type Version from Proposal_Repository
 * @phpstan-import-type Line from Proposal_Repository
 */
final class Proposals implements Service {

	/** Proposals expired per sweep. */
	private const EXPIRE_BATCH = 200;

	/** Largest price a line may carry, in minor units: far above any real sale, well inside 64 bits. */
	private const MAX_PRICE_MINOR = 1000000000000;

	/**
	 * Wires the workflow to its stores.
	 *
	 * @param Proposal_Repository $proposals Proposal rows.
	 * @param Package_Repository  $packages  Package catalogue.
	 * @param Campaign_Editor     $editor    The package check every campaign uses.
	 * @param Org_Repository      $orgs      Organizations.
	 * @param Audit_Repository    $audit     Audit log.
	 */
	public function __construct(
		private readonly Proposal_Repository $proposals,
		private readonly Package_Repository $packages,
		private readonly Campaign_Editor $editor,
		private readonly Org_Repository $orgs,
		private readonly Audit_Repository $audit
	) {
	}

	/** Expires lapsed offers on the hourly campaign clock. */
	public function init(): void {
		add_action( Campaign_Clock::HOOK, array( $this, 'on_clock' ) );
	}

	/** The hourly clock's entry point. */
	public function on_clock(): void {
		$this->expire_due();
	}

	/**
	 * Starts a proposal for an organization.
	 *
	 * @param int $org_id   Buying organization.
	 * @param int $owner_id Responsible staff user; 0 means the caller.
	 * @return int|WP_Error Proposal id.
	 */
	public function create( int $org_id, int $owner_id = 0 ): int|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), 403 );
		}

		if ( $org_id <= 0 || ! $this->orgs->exists( $org_id ) ) {
			return self::error( 'aggr_proposal_org_invalid', __( 'Choose an organization.', 'aggressive-ads' ), 422 );
		}

		$owner_id = $owner_id > 0 ? $owner_id : get_current_user_id();

		if ( ! user_can( $owner_id, Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_proposal_owner_invalid', __( 'The owner must be someone who reviews campaigns.', 'aggressive-ads' ), 422 );
		}

		$id = $this->proposals->create( $org_id, $owner_id, Proposal_Rules::DRAFT, time() );

		if ( 0 === $id ) {
			return self::error( 'aggr_proposal_not_saved', __( 'The proposal could not be saved. Please try again.', 'aggressive-ads' ), 500 );
		}

		$this->record( 'proposal.created', $id, $org_id, 'Proposal created.' );

		return $id;
	}

	/**
	 * A page of proposals for the staff list, newest activity first.
	 *
	 * @param string $state    One of Proposal_Rules::STATES, or '' for all.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Rows per page.
	 * @param string $search   Text in the organization's name, or a proposal's number; '' for all.
	 * @return array{rows: list<Proposal>, total: int}|WP_Error
	 */
	public function page( string $state, int $page, int $per_page, string $search = '' ): array|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), 403 );
		}

		if ( '' !== $state && ! in_array( $state, Proposal_Rules::STATES, true ) ) {
			return self::error( 'aggr_proposal_state_invalid', __( 'Unknown proposal state.', 'aggressive-ads' ), 400 );
		}

		return $this->proposals->page( $state, $page, $per_page, $search );
	}

	/**
	 * A proposal and its current version, for staff.
	 *
	 * @param int $id Proposal.
	 * @return array{proposal: Proposal, version: Version, needs_discount_approval: bool, discount_approved: bool}|WP_Error
	 */
	public function view( int $id ): array|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), 403 );
		}

		$found = $this->current( $id );

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		[ $proposal, $version ] = $found;

		return array(
			'proposal'                => $proposal,
			'version'                 => $version,
			'needs_discount_approval' => Proposal_Rules::has_discount( $version['lines'] ),
			'discount_approved'       => self::discount_approved( $version ),
		);
	}

	/**
	 * Saves the terms of the proposal's draft, starting a new version first
	 * when the current one has been sent.
	 *
	 * @param int                        $id            Proposal.
	 * @param int                        $version       Version the editor read.
	 * @param string                     $expected_hash Terms hash the editor read.
	 * @param list<array<string, mixed>> $lines         Lines as entered.
	 * @param string                     $note          Note for the advertiser.
	 * @return array{version: int, terms_hash: string}|WP_Error
	 */
	public function save( int $id, int $version, string $expected_hash, array $lines, string $note ): array|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), 403 );
		}

		$found = $this->current( $id );

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		[ $proposal, $current ] = $found;

		if ( ! in_array( $proposal['state'], Proposal_Rules::REVISABLE, true ) ) {
			return self::error( 'aggr_proposal_closed', __( 'This proposal can no longer be changed. Start a new one instead.', 'aggressive-ads' ), 409 );
		}

		if ( $version !== $current['version'] || ! hash_equals( $current['terms_hash'], $expected_hash ) ) {
			return self::stale();
		}

		$clean = $this->clean_lines( $lines );

		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$note = mb_substr( trim( sanitize_textarea_field( $note ) ), 0, Proposal_Rules::MAX_NOTE );
		$now  = time();

		// A sent offer is revised, never edited: its next version is the draft.
		if ( $current['sent_at_ts'] > 0 ) {
			if ( ! $this->proposals->start_version( $id, $current['version'], Proposal_Rules::REVISABLE, $now ) ) {
				return self::stale();
			}

			$current = $this->proposals->version( $id, $current['version'] + 1 );

			if ( null === $current ) {
				return self::stale();
			}
		}

		$hash = Proposal_Rules::terms_hash( $clean['lines'], $clean['currency'], $note );

		if ( ! $this->proposals->save_draft( $current['id'], $current['terms_hash'], $clean['currency'], $clean['lines'], $note, $hash ) ) {
			return self::stale();
		}

		// Staff picking up an advertiser's request make it a working draft
		// and theirs.
		if ( Proposal_Rules::REQUESTED === $proposal['state'] ) {
			$this->proposals->claim_request( $id, get_current_user_id(), $now );
		}

		return array(
			'version'    => $current['version'],
			'terms_hash' => $hash,
		);
	}

	/**
	 * Approves a below-list price for exactly the terms read.
	 *
	 * @param int    $id            Proposal.
	 * @param int    $version       Version read.
	 * @param string $expected_hash Terms hash read.
	 * @param string $reason        Why the discount is right.
	 * @return true|WP_Error
	 */
	public function approve_discount( int $id, int $version, string $expected_hash, string $reason ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return self::error( 'aggr_forbidden', __( 'Only someone who manages billing can approve a discount.', 'aggressive-ads' ), 403 );
		}

		$reason = mb_substr( trim( sanitize_textarea_field( $reason ) ), 0, Proposal_Rules::MAX_REASON );

		if ( '' === $reason ) {
			return self::error( 'aggr_proposal_reason_required', __( 'Say why this discount is approved.', 'aggressive-ads' ), 400 );
		}

		$found = $this->current( $id );

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		[ $proposal, $current ] = $found;

		if ( $version !== $current['version'] || ! hash_equals( $current['terms_hash'], $expected_hash ) || $current['sent_at_ts'] > 0 ) {
			return self::stale();
		}

		if ( ! Proposal_Rules::has_discount( $current['lines'] ) ) {
			return self::error( 'aggr_proposal_no_discount', __( 'Nothing in this proposal is priced below list, so there is nothing to approve.', 'aggressive-ads' ), 409 );
		}

		if ( ! $this->proposals->approve_discount( $current['id'], $expected_hash, get_current_user_id(), $reason, time() ) ) {
			return self::stale();
		}

		$this->record(
			'proposal.discount_approved',
			$id,
			$proposal['org_id'],
			'Discount approved.',
			array(
				'version' => $version,
				'reason'  => $reason,
			)
		);

		return true;
	}

	/**
	 * Sends the draft to the organization, freezing its terms.
	 *
	 * @param int    $id            Proposal.
	 * @param int    $version       Version read.
	 * @param string $expected_hash Terms hash read.
	 * @param int    $expires_days  Days until the offer lapses.
	 * @return true|WP_Error
	 */
	public function send( int $id, int $version, string $expected_hash, int $expires_days ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), 403 );
		}

		if ( $expires_days < Proposal_Rules::MIN_EXPIRY_DAYS || $expires_days > Proposal_Rules::MAX_EXPIRY_DAYS ) {
			return self::error( 'aggr_proposal_expiry_invalid', __( 'Choose an expiry between 1 and 90 days.', 'aggressive-ads' ), 422 );
		}

		$found = $this->current( $id );

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		[ $proposal, $current ] = $found;

		if ( ! in_array( $proposal['state'], array( Proposal_Rules::DRAFT, Proposal_Rules::REQUESTED ), true ) ) {
			return self::error( 'aggr_proposal_not_draft', __( 'Only a draft can be sent. Revise the proposal to send new terms.', 'aggressive-ads' ), 409 );
		}

		if ( $version !== $current['version'] || ! hash_equals( $current['terms_hash'], $expected_hash ) ) {
			return self::stale();
		}

		$now = time();

		// A frozen version on a proposal still in draft is an earlier send
		// that stopped part-way: finish it rather than freezing again, unless
		// the offer it froze has already lapsed.
		if ( $current['sent_at_ts'] > 0 ) {
			if ( $current['expires_at_ts'] <= $now ) {
				return self::error( 'aggr_proposal_not_draft', __( 'Only a draft can be sent. Revise the proposal to send new terms.', 'aggressive-ads' ), 409 );
			}
		} else {
			$frozen = $this->freeze( $current, $expected_hash, $expires_days, $now );

			if ( is_wp_error( $frozen ) ) {
				return $frozen;
			}
		}

		if ( ! $this->proposals->write_lines( $current['id'] ) ) {
			return self::error( 'aggr_proposal_not_sent', __( 'The proposal could not be sent. Please try again.', 'aggressive-ads' ), 500 );
		}

		// The version is frozen either way; only a proposal still open becomes
		// the advertiser's offer.
		if ( ! $this->proposals->mark_proposal_sent( $id, $version, $now ) ) {
			return self::error( 'aggr_proposal_closed', __( 'This proposal was closed while it was being sent.', 'aggressive-ads' ), 409 );
		}

		$this->record(
			'proposal.sent',
			$id,
			$proposal['org_id'],
			'Proposal sent.',
			array(
				'version'     => $version,
				'total_minor' => $current['total_minor'],
				'currency'    => $current['currency'],
			)
		);

		/**
		 * Fires after a proposal version is sent to its organization.
		 *
		 * @param int $id Proposal.
		 */
		do_action( 'aggr_proposal_sent', $id );

		return true;
	}

	/**
	 * Withdraws an open proposal.
	 *
	 * @param int $id Proposal.
	 * @return true|WP_Error
	 */
	public function withdraw( int $id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to manage proposals.', 'aggressive-ads' ), 403 );
		}

		$proposal = $this->proposals->find( $id );

		if ( null === $proposal ) {
			return self::not_found();
		}

		if ( ! $this->proposals->transition( $id, Proposal_Rules::WITHDRAWABLE, Proposal_Rules::WITHDRAWN, time() ) ) {
			return self::error( 'aggr_proposal_closed', __( 'This proposal is already closed.', 'aggressive-ads' ), 409 );
		}

		$this->record( 'proposal.withdrawn', $id, $proposal['org_id'], 'Proposal withdrawn.' );

		return true;
	}

	/**
	 * Marks lapsed offers expired.
	 *
	 * @return int How many were expired.
	 */
	public function expire_due(): int {
		$now     = time();
		$expired = 0;

		foreach ( $this->proposals->lapsed( $now, self::EXPIRE_BATCH ) as $id => $org_id ) {
			if ( $this->proposals->transition( $id, array( Proposal_Rules::SENT ), Proposal_Rules::EXPIRED, $now ) ) {
				$this->record( 'proposal.expired', $id, $org_id, 'Proposal expired unanswered.' );
				++$expired;
			}
		}

		return $expired;
	}

	/**
	 * Checks an unsent version can go out and freezes it.
	 *
	 * @param array<string, mixed> $current       Version being sent.
	 * @param string               $expected_hash Terms hash read.
	 * @param int                  $expires_days  Days until the offer lapses.
	 * @param int                  $now           Unix time.
	 * @return true|WP_Error
	 *
	 * @phpstan-param Version $current
	 */
	private function freeze( array $current, string $expected_hash, int $expires_days, int $now ): bool|WP_Error {
		if ( array() === $current['lines'] ) {
			return self::error( 'aggr_proposal_empty', __( 'Add at least one line before sending.', 'aggressive-ads' ), 422 );
		}

		// Packages and dates may have changed since the draft was saved.
		$recheck = $this->clean_lines( $current['lines'], true );

		if ( is_wp_error( $recheck ) ) {
			return $recheck;
		}

		if ( Proposal_Rules::has_discount( $current['lines'] ) && ! self::discount_approved( $current ) ) {
			return self::error( 'aggr_proposal_discount_unapproved', __( 'A price below list needs approval from someone who manages billing before it can be sent.', 'aggressive-ads' ), 409 );
		}

		if ( ! $this->proposals->mark_sent( $current['id'], $expected_hash, get_current_user_id(), $now, $now + $expires_days * DAY_IN_SECONDS ) ) {
			return self::stale();
		}

		return true;
	}

	/**
	 * Validates entered lines into stored lines with one currency.
	 *
	 * @param list<array<string, mixed>> $input      Lines as entered or stored.
	 * @param bool                       $for_sending Whether this is the check before sending.
	 * @return array{currency: string, lines: list<Line>}|WP_Error
	 */
	private function clean_lines( array $input, bool $for_sending = false ): array|WP_Error {
		if ( count( $input ) > Proposal_Rules::MAX_LINES ) {
			return self::error( 'aggr_proposal_too_many_lines', __( 'A proposal can have at most 20 lines.', 'aggressive-ads' ), 422 );
		}

		$timezone = wp_timezone()->getName();
		$earliest = Campaign_Rules::day_start_ts( time(), $timezone );
		$currency = '';
		$lines    = array();

		foreach ( array_values( $input ) as $i => $raw ) {
			$number = $i + 1;
			$line   = self::line_ints( is_array( $raw ) ? $raw : array() );

			$snapshot = $this->editor->package_snapshot( $line['package_id'] );

			if ( $line['package_id'] <= 0 || is_wp_error( $snapshot ) ) {
				return self::line_error( $number, __( 'That package is not available.', 'aggressive-ads' ) );
			}

			if ( '' !== $currency && $snapshot['currency'] !== $currency ) {
				return self::line_error( $number, __( 'Every line must be priced in the same currency.', 'aggressive-ads' ) );
			}

			$currency = $snapshot['currency'];

			if ( ! $this->packages->has_custom_duration( $line['package_id'] ) && $line['start_ts'] > 0 ) {
				$line['end_ts'] = Campaign_Rules::fixed_end_ts( $line['start_ts'], $this->packages->duration_days( $line['package_id'] ), $timezone );
			}

			$window = Campaign_Rules::validate_window( $line['start_ts'], $line['end_ts'], $earliest );
			$window->absorb( Campaign_Rules::validate_day_boundaries( $line['start_ts'], $line['end_ts'], $timezone ) );

			if ( ! $window->is_valid() ) {
				$problem = $window->problems()[0];
				return self::line_error( $number, Campaign_Validator::message_for( $problem['code'], $problem['context'] ) );
			}

			if ( $line['price_minor'] < 0 || $line['price_minor'] > self::MAX_PRICE_MINOR ) {
				return self::line_error( $number, __( 'Enter a price of zero or more.', 'aggressive-ads' ) );
			}

			if ( ! Proposal_Rules::valid_goal( $line['goal_type'], $line['goal_amount'] ) ) {
				return self::line_error( $number, __( 'A goal is a number of impressions or clicks above zero, or none.', 'aggressive-ads' ) );
			}

			// The list price a discount is judged against is the package's
			// price now; the send check compares it again.
			$list = $snapshot['budget_cents'];

			if ( $for_sending && $list !== $line['list_price_minor'] ) {
				return self::line_error( $number, __( "The package's price has changed since this line was saved. Save the proposal again to use the current price.", 'aggressive-ads' ) );
			}

			$line['line_no']          = $number;
			$line['list_price_minor'] = $list;
			$line['campaign_id']      = 0;
			$lines[]                  = $line;
		}

		return array(
			'currency' => $currency,
			'lines'    => $lines,
		);
	}

	/**
	 * A proposal and its current version, or why not.
	 *
	 * @param int $id Proposal.
	 * @return array{0: Proposal, 1: Version}|WP_Error
	 */
	private function current( int $id ): array|WP_Error {
		$proposal = $this->proposals->find( $id );

		if ( null === $proposal ) {
			return self::not_found();
		}

		$version = $this->proposals->version( $id, $proposal['current_version'] );

		return null === $version ? self::not_found() : array( $proposal, $version );
	}

	/**
	 * Whether a version's discount approval covers its current terms.
	 *
	 * @param array<string, mixed> $version Version.
	 * @return bool
	 *
	 * @phpstan-param Version $version
	 */
	private static function discount_approved( array $version ): bool {
		return $version['discount_approved_by'] > 0 && '' !== $version['discount_hash'] && hash_equals( $version['discount_hash'], $version['terms_hash'] );
	}

	/**
	 * Reads one entered line's fields as integers and strings.
	 *
	 * @param array<string, mixed> $raw Entered line.
	 * @return Line
	 */
	private static function line_ints( array $raw ): array {
		$int = static fn ( string $key ): int => is_numeric( $raw[ $key ] ?? null ) ? (int) $raw[ $key ] : 0;

		return array(
			'line_no'          => 0,
			'package_id'       => $int( 'package_id' ),
			'list_price_minor' => $int( 'list_price_minor' ),
			'price_minor'      => $int( 'price_minor' ),
			'start_ts'         => $int( 'start_ts' ),
			'end_ts'           => $int( 'end_ts' ),
			'goal_type'        => is_string( $raw['goal_type'] ?? null ) ? sanitize_key( $raw['goal_type'] ) : '',
			'goal_amount'      => $int( 'goal_amount' ),
			'campaign_id'      => 0,
			'converted_at_ts'  => 0,
			'conversion_error' => '',
		);
	}

	/**
	 * Writes one audit entry.
	 *
	 * @param string               $event   Event name.
	 * @param int                  $id      Proposal.
	 * @param int                  $org_id  Organization.
	 * @param string               $message Summary.
	 * @param array<string, mixed> $context Extra facts.
	 * @return void
	 */
	private function record( string $event, int $id, int $org_id, string $message, array $context = array() ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				object_type: 'proposal',
				object_id: $id,
				org_id: $org_id,
				message: $message,
				context: $context,
				actor_user_id: get_current_user_id()
			)
		);
	}

	/**
	 * A refusal naming the line it is about.
	 *
	 * @param int    $number  Line number, from 1.
	 * @param string $message What is wrong.
	 * @return WP_Error
	 */
	private static function line_error( int $number, string $message ): WP_Error {
		return new WP_Error(
			'aggr_proposal_line_invalid',
			/* translators: 1: line number, 2: what is wrong with it. */
			sprintf( __( 'Line %1$d: %2$s', 'aggressive-ads' ), $number, $message ),
			array(
				'status' => 422,
				'line'   => $number,
			)
		);
	}

	/** The proposal changed since it was read. */
	private static function stale(): WP_Error {
		return self::error( 'aggr_proposal_stale', __( 'This proposal changed since you opened it. Reload it and try again.', 'aggressive-ads' ), 409 );
	}

	/** No such proposal. */
	private static function not_found(): WP_Error {
		return self::error( 'aggr_proposal_not_found', __( 'Proposal not found.', 'aggressive-ads' ), 404 );
	}

	/**
	 * A refusal with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message What the person reads.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
