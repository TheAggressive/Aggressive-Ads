<?php
/**
 * The advertiser's side of proposals: reading offers, answering them and
 * asking for a quote.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use WP_Error;

/**
 * Every advertiser-facing proposal action, for the portal.
 *
 * Reads are scoped by organization in the query and answered as "not found"
 * for anyone outside it. What leaves this class is an allowlist: list prices,
 * discount approvals and the staff owner never do. An answer is one
 * conditional state change in the repository, so it is recorded at most once and
 * only for the terms the member was shown. See
 * [proposals](../../docs/platform-proposals.md).
 *
 * @phpstan-import-type Proposal from Proposal_Repository
 * @phpstan-import-type Version from Proposal_Repository
 *
 * @phpstan-type Offer_Line array{line_no: int, package_id: int, price_minor: int, start_ts: int, end_ts: int, goal_type: string, goal_amount: int, campaign_id: int}
 * @phpstan-type Offer array{id: int, state: string, created_at_ts: int, request_note: string, version: int, currency: string, total_minor: int, terms_token: string, note: string, expires_at_ts: int, decided_at_ts: int, decision_note: string, lines: list<Offer_Line>, can_answer: bool}
 */
final class Proposal_Responses {

	/** Proposals listed for an organization. */
	public const LIST_LIMIT = 100;

	/** Shown to members while staff prepare a quote they asked for. */
	public const SHOWN_REQUESTED = 'requested';

	/** Shown to members while staff revise an offer already sent. */
	public const SHOWN_REVISING = 'revising';

	/**
	 * Wires the workflow to its stores.
	 *
	 * @param Proposal_Repository $proposals  Proposal rows.
	 * @param Org_Repository      $orgs       Memberships.
	 * @param Storefront_Request  $storefront The Inventory screen's package and date check.
	 * @param Campaign_Editor     $editor     Package price and currency.
	 * @param Rate_Limiter        $limiter    Per-user request budget.
	 * @param Audit_Repository    $audit      Audit log.
	 */
	public function __construct(
		private readonly Proposal_Repository $proposals,
		private readonly Org_Repository $orgs,
		private readonly Storefront_Request $storefront,
		private readonly Campaign_Editor $editor,
		private readonly Rate_Limiter $limiter,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * An organization's proposals, as its members see them.
	 *
	 * @param int $org_id Organization.
	 * @return list<Offer>|WP_Error
	 */
	public function for_org( int $org_id ): array|WP_Error {
		if ( $org_id <= 0 || ! $this->may_view( $org_id ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$proposals = $this->proposals->for_org( $org_id, self::LIST_LIMIT );
		$sent      = $this->proposals->sent_versions( array_column( $proposals, 'id' ) );
		$offers    = array();

		foreach ( $proposals as $proposal ) {
			$offers[] = $this->shape( $proposal, $sent[ $proposal['id'] ] ?? null );
		}

		return $offers;
	}

	/**
	 * One proposal, as its organization's members see it.
	 *
	 * @param int $id Proposal.
	 * @return Offer|WP_Error
	 */
	public function offer( int $id ): array|WP_Error {
		$proposal = $this->visible( $id );

		if ( is_wp_error( $proposal ) ) {
			return $proposal;
		}

		$sent = $proposal['sent_version'] > 0 ? $this->proposals->version( $proposal['id'], $proposal['sent_version'] ) : null;

		return $this->shape( $proposal, $sent );
	}

	/**
	 * The accepted terms as an insertion order: what both sides agreed, who
	 * accepted it and when. Members of the organization and staff only, and
	 * never a list price, discount reason or note meant for staff.
	 *
	 * @param int $id Proposal.
	 * @return array{id: int, org_id: int, version: int, currency: string, total_minor: int, decided_by: int, decided_at_ts: int, lines: list<array{package_id: int, price_minor: int, start_ts: int, end_ts: int, goal_type: string, goal_amount: int}>}|WP_Error
	 */
	public function insertion_order( int $id ): array|WP_Error {
		$proposal = $this->visible( $id );

		if ( is_wp_error( $proposal ) ) {
			return $proposal;
		}

		// Only an accepted offer has an order; anything else is not found,
		// like an id that does not exist. The sent version's decision is what
		// decides: accepting claims the proposal's state first and records the
		// decision second, so an answer cut off between the two has no record
		// of who accepted it yet, and no order to print.
		$accepted = $this->proposals->version( $proposal['id'], $proposal['sent_version'] );

		if ( null === $accepted || Proposal_Rules::ACCEPTED !== $accepted['decision'] ) {
			return self::not_found();
		}

		return array(
			'id'            => $proposal['id'],
			'org_id'        => $proposal['org_id'],
			'version'       => $accepted['version'],
			'currency'      => $accepted['currency'],
			'total_minor'   => $accepted['total_minor'],
			'decided_by'    => $accepted['decided_by'],
			'decided_at_ts' => $accepted['decided_at_ts'],
			'lines'         => array_map(
				static fn ( array $line ): array => array(
					'package_id'  => $line['package_id'],
					'price_minor' => $line['price_minor'],
					'start_ts'    => $line['start_ts'],
					'end_ts'      => $line['end_ts'],
					'goal_type'   => $line['goal_type'],
					'goal_amount' => $line['goal_amount'],
				),
				$accepted['lines']
			),
		);
	}

	/**
	 * Accepts the offer the member was shown.
	 *
	 * @param int    $id      Proposal.
	 * @param int    $version Version shown.
	 * @param string $token   Terms token shown.
	 * @return true|WP_Error
	 */
	public function accept( int $id, int $version, string $token ): bool|WP_Error {
		return $this->answer( $id, $version, $token, Proposal_Rules::ACCEPTED, '' );
	}

	/**
	 * Declines the offer, with an optional reason.
	 *
	 * @param int    $id      Proposal.
	 * @param int    $version Version shown.
	 * @param string $token   Terms token shown.
	 * @param string $note    Why, or ''.
	 * @return true|WP_Error
	 */
	public function decline( int $id, int $version, string $token, string $note ): bool|WP_Error {
		return $this->answer( $id, $version, $token, Proposal_Rules::DECLINED, $note );
	}

	/**
	 * Returns the offer to staff with what should change.
	 *
	 * @param int    $id      Proposal.
	 * @param int    $version Version shown.
	 * @param string $token   Terms token shown.
	 * @param string $note    What to change.
	 * @return true|WP_Error
	 */
	public function request_changes( int $id, int $version, string $token, string $note ): bool|WP_Error {
		if ( '' === self::clean_note( $note ) ) {
			return self::error( 'aggr_proposal_message_required', __( 'Say what you would like changed.', 'aggressive-ads' ), 400 );
		}

		return $this->answer( $id, $version, $token, Proposal_Rules::CHANGES_REQUESTED, $note );
	}

	/**
	 * Asks the publisher for a quote on a package and dates from the
	 * Inventory screen. The quote starts at list price; only staff can price
	 * it, and the organization is the caller's own.
	 *
	 * @param int    $package_id Package.
	 * @param int    $start_ts   Start, at local midnight.
	 * @param int    $end_ts     End; ignored for fixed-length packages.
	 * @param string $note       What they are looking for.
	 * @return int|WP_Error Proposal id.
	 */
	public function request_quote( int $package_id, int $start_ts, int $end_ts, string $note ): int|WP_Error {
		if ( ! current_user_can( Capabilities::SUBMIT_CAMPAIGN ) || ! current_user_can( 'create_aggr_campaigns' ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$user_id = get_current_user_id();
		$orgs    = $this->orgs->org_ids_for_user( $user_id );

		if ( array() === $orgs ) {
			return self::error( 'aggr_forbidden', __( 'Your account is not linked to an advertising organization yet.', 'aggressive-ads' ), 403 );
		}

		$allowed = $this->limiter->attempt( Rate_Limiter::ACTION_CAMPAIGN_CREATE, $user_id );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$plan = $this->storefront->plan( $package_id, $start_ts, $end_ts );

		if ( is_wp_error( $plan ) ) {
			return $plan;
		}

		$snapshot = $this->editor->package_snapshot( $plan['package_id'] );

		if ( is_wp_error( $snapshot ) ) {
			return $snapshot;
		}

		$org_id = $orgs[0];
		$now    = time();
		$id     = $this->proposals->create( $org_id, 0, Proposal_Rules::REQUESTED, $now, $user_id, self::clean_note( $note ) );
		$first  = 0 === $id ? null : $this->proposals->version( $id, 1 );

		if ( null === $first ) {
			return self::error( 'aggr_proposal_not_saved', __( 'Your request could not be sent. Please try again.', 'aggressive-ads' ), 500 );
		}

		$lines = array(
			array(
				'line_no'          => 1,
				'package_id'       => $plan['package_id'],
				'list_price_minor' => $snapshot['budget_cents'],
				'price_minor'      => $snapshot['budget_cents'],
				'start_ts'         => $plan['start_ts'],
				'end_ts'           => $plan['end_ts'],
				'goal_type'        => '',
				'goal_amount'      => 0,
				'campaign_id'      => 0,
				'converted_at_ts'  => 0,
				'conversion_error' => '',
			),
		);

		// The request stands without its line if this write loses; staff add it.
		$this->proposals->save_draft( $first['id'], $first['terms_hash'], $snapshot['currency'], $lines, '', Proposal_Rules::terms_hash( $lines, $snapshot['currency'], '' ) );

		$this->record( 'proposal.requested', $id, $org_id, 'Quote requested.' );

		/**
		 * Fires after an advertiser asks for a quote.
		 *
		 * @param int $id Proposal.
		 */
		do_action( 'aggr_proposal_requested', $id );

		return $id;
	}

	/**
	 * Records an answer to the current offer.
	 *
	 * @param int    $id      Proposal.
	 * @param int    $version Version shown.
	 * @param string $token   Terms token shown.
	 * @param string $state   The answer.
	 * @param string $note    Message with it.
	 * @return true|WP_Error
	 */
	private function answer( int $id, int $version, string $token, string $state, string $note ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::SUBMIT_CAMPAIGN ) || ! current_user_can( 'create_aggr_campaigns' ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$proposal = $this->proposals->find( $id );

		// Only a member answers, never staff looking on: anything else is
		// indistinguishable from a proposal that does not exist.
		if ( null === $proposal || 0 === $proposal['sent_version'] || ! $this->is_member( $proposal['org_id'] ) ) {
			return self::not_found();
		}

		$sent = $this->proposals->version( $id, $proposal['sent_version'] );

		if ( null === $sent || Proposal_Rules::SENT !== $proposal['state'] || $proposal['current_version'] !== $proposal['sent_version'] ) {
			return self::error( 'aggr_proposal_closed', __( 'This offer is no longer open. Reload the page to see where it stands.', 'aggressive-ads' ), 409 );
		}

		if ( $sent['expires_at_ts'] <= time() ) {
			return self::error( 'aggr_proposal_expired', __( 'This offer has expired. Ask the publisher to send it again.', 'aggressive-ads' ), 409 );
		}

		if ( $version !== $sent['version'] || ! hash_equals( self::terms_token( $id, $sent['version'], $sent['terms_hash'] ), $token ) ) {
			return self::stale();
		}

		$note = self::clean_note( $note );

		if ( ! $this->proposals->decide( $id, $version, $sent['terms_hash'], $state, get_current_user_id(), $note, time() ) ) {
			return self::stale();
		}

		$this->record(
			'proposal.' . $state,
			$id,
			$proposal['org_id'],
			match ( $state ) {
				Proposal_Rules::ACCEPTED => 'Proposal accepted.',
				Proposal_Rules::DECLINED => 'Proposal declined.',
				default                  => 'Changes requested to a proposal.',
			},
			array(
				'version'     => $version,
				'total_minor' => $sent['total_minor'],
				'currency'    => $sent['currency'],
			)
		);

		/**
		 * Fires after a member accepts, declines or asks for changes.
		 *
		 * @param int    $id    Proposal.
		 * @param string $state The answer.
		 */
		do_action( 'aggr_proposal_answered', $id, $state );

		return true;
	}

	/**
	 * A proposal the caller may read, or "not found".
	 *
	 * @param int $id Proposal.
	 * @return Proposal|WP_Error
	 */
	private function visible( int $id ): array|WP_Error {
		$proposal = $this->proposals->find( $id );

		if ( null === $proposal || ( 0 === $proposal['sent_version'] && 0 === $proposal['requested_by'] ) || ! $this->may_view( $proposal['org_id'] ) ) {
			return self::not_found();
		}

		return $proposal;
	}

	/**
	 * The member-facing shape: never list prices, discounts or the owner.
	 *
	 * @param array<string, mixed>      $proposal Proposal.
	 * @param array<string, mixed>|null $sent     The version last sent, or null.
	 * @return Offer
	 *
	 * @phpstan-param Proposal $proposal
	 * @phpstan-param Version|null $sent
	 */
	private function shape( array $proposal, ?array $sent ): array {
		$state = $proposal['state'];
		$now   = time();

		if ( in_array( $state, array( Proposal_Rules::REQUESTED, Proposal_Rules::DRAFT ), true ) ) {
			$state = null === $sent ? self::SHOWN_REQUESTED : self::SHOWN_REVISING;
		} elseif ( Proposal_Rules::SENT === $state && null !== $sent && $sent['expires_at_ts'] <= $now ) {
			// Lapsed but not yet swept: shown as it is enforced.
			$state = Proposal_Rules::EXPIRED;
		}

		$lines = array();

		foreach ( null === $sent ? array() : $sent['lines'] as $line ) {
			$lines[] = array(
				'line_no'     => $line['line_no'],
				'package_id'  => $line['package_id'],
				'price_minor' => $line['price_minor'],
				'start_ts'    => $line['start_ts'],
				'end_ts'      => $line['end_ts'],
				'goal_type'   => $line['goal_type'],
				'goal_amount' => $line['goal_amount'],
				'campaign_id' => $line['campaign_id'],
			);
		}

		return array(
			'id'            => $proposal['id'],
			'state'         => $state,
			'created_at_ts' => $proposal['created_at_ts'],
			'request_note'  => $proposal['request_note'],
			'version'       => null === $sent ? 0 : $sent['version'],
			'currency'      => null === $sent ? '' : $sent['currency'],
			'total_minor'   => null === $sent ? 0 : $sent['total_minor'],
			'terms_token'   => null === $sent ? '' : self::terms_token( $proposal['id'], $sent['version'], $sent['terms_hash'] ),
			'note'          => null === $sent ? '' : $sent['note'],
			'expires_at_ts' => null === $sent ? 0 : $sent['expires_at_ts'],
			'decided_at_ts' => null === $sent ? 0 : $sent['decided_at_ts'],
			'decision_note' => null === $sent ? '' : $sent['decision_note'],
			'lines'         => $lines,
			'can_answer'    => Proposal_Rules::SENT === $state && $this->may_answer( $proposal['org_id'] ),
		);
	}

	/**
	 * Whether the caller may read an organization's proposals: its members,
	 * and staff who manage proposals.
	 *
	 * @param int $org_id Organization.
	 * @return bool
	 */
	private function may_view( int $org_id ): bool {
		return $this->is_member( $org_id ) || current_user_can( Capabilities::REVIEW_CAMPAIGNS );
	}

	/**
	 * Whether the caller may answer for an organization.
	 *
	 * @param int $org_id Organization.
	 * @return bool
	 */
	private function may_answer( int $org_id ): bool {
		return current_user_can( Capabilities::SUBMIT_CAMPAIGN ) && current_user_can( 'create_aggr_campaigns' ) && $this->is_member( $org_id );
	}

	/**
	 * Whether the caller currently belongs to the organization.
	 *
	 * @param int $org_id Organization.
	 * @return bool
	 */
	private function is_member( int $org_id ): bool {
		return in_array( $org_id, $this->orgs->org_ids_for_user( get_current_user_id() ), true );
	}

	/**
	 * Plain text, trimmed to the stored length.
	 *
	 * @param string $note Entered text.
	 * @return string
	 */
	private static function clean_note( string $note ): string {
		return mb_substr( trim( sanitize_textarea_field( $note ) ), 0, Proposal_Rules::MAX_NOTE );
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
	 * What a member is shown, and must send back, to prove which terms they
	 * answered.
	 *
	 * The terms hash itself is unsalted and covers each line's list price,
	 * which members are never shown: handed out, it could be matched offline
	 * against guessed prices. A keyed hash of it binds the answer to the same
	 * terms without revealing anything about them.
	 *
	 * @param int    $id      Proposal.
	 * @param int    $version Version.
	 * @param string $hash    That version's terms hash.
	 * @return string 64 hex characters.
	 */
	private static function terms_token( int $id, int $version, string $hash ): string {
		return hash_hmac( 'sha256', implode( '|', array( 'proposal-terms', get_current_blog_id(), $id, $version, $hash ) ), wp_salt( 'aggr_proposal' ) );
	}

	/** The offer changed since it was shown. */
	private static function stale(): WP_Error {
		return self::error( 'aggr_proposal_stale', __( 'This offer changed since you opened it. Reload the page and check it again.', 'aggressive-ads' ), 409 );
	}

	/** No such proposal, or not the caller's. */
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
