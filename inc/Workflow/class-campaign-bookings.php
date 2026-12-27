<?php
/**
 * Staff booking of a campaign's inventory.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Availability;
use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Reservation_Plan;
use Aggressive\Ads\Domain\Reservation_Rules;
use Aggressive\Ads\Domain\Utc_Day;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * Holds, confirms and releases inventory for one campaign.
 *
 * `Booking_Service` decides whether a claim may be made; this decides which
 * claims a campaign makes. A booking is always for one of the campaign's own
 * placements, over the campaign's own dates, for its organization, so a hold
 * cannot be pointed at somebody else's deal.
 *
 * **A booking follows its campaign.** Approval confirms the campaign's holds;
 * rejection, cancellation or withdrawal to draft releases everything it still
 * claims. Those changes are the campaign's, not a person's decision about
 * inventory, so they need no inventory permission and are audited with the
 * transition that caused them. A completed campaign keeps its confirmed
 * bookings: they are what it delivered against.
 *
 * **The window is the campaign's dates as UTC days**, the same reduction the
 * advertiser's availability check makes, so a booking and a later availability
 * answer for the same package and dates are about the same window.
 */
final class Campaign_Bookings implements Service {

	/** Statuses whose campaign may still have inventory held for it. */
	private const BOOKABLE = array(
		Post_Statuses::SUBMITTED,
		Post_Statuses::REVIEW,
		Post_Statuses::CHANGES,
		Post_Statuses::APPROVED,
		Post_Statuses::SCHEDULED,
		Post_Statuses::LIVE,
		Post_Statuses::PAUSED,
	);

	/** Statuses in which a campaign's bookings are confirmed. */
	private const CONFIRMING = array( Post_Statuses::APPROVED, Post_Statuses::SCHEDULED, Post_Statuses::LIVE, Post_Statuses::PAUSED, Post_Statuses::COMPLETE );

	/** Transitions that release inventory. */
	private const RELEASING = array( Post_Statuses::REJECTED, Post_Statuses::CANCELLED, Post_Statuses::DRAFT );

	/** Last booking a reconciliation pass checked, so the next one carries on. */
	public const OPTION_CURSOR = 'aggr_reservation_reconcile_cursor';

	/** Longest oversell reason kept. */
	public const REASON_MAX = 500;

	/** Moves a person can make; expiry belongs to the scheduler. */
	private const BY_HAND = array( Reservation_Rules::CONFIRMED, Reservation_Rules::RELEASED );

	/** A stored forecast older than this is recomputed before booking against it. */
	private const FORECAST_TTL = DAY_IN_SECONDS;

	/**
	 * Composes the booking decision with the campaign it is for.
	 *
	 * @param Booking_Service        $booking      Whether a claim may be made.
	 * @param Reservation_Repository $reservations The ledger.
	 * @param Forecast_Repository    $forecasts    Stored forecasts, read for freshness.
	 * @param Forecast_Recorder      $recorder     Records a forecast for the campaign's window.
	 * @param Supply_History         $history      Computes one without storing it, for display.
	 * @param Campaign_Repository    $campaigns    The campaign's dates, placements and organization.
	 * @param Line_Item_Repository   $line_items   Its delivery goal.
	 * @param Placement_Repository   $placements   Placement names.
	 * @param Audit_Repository       $audit        Where each change is recorded.
	 */
	public function __construct(
		private readonly Booking_Service $booking,
		private readonly Reservation_Repository $reservations,
		private readonly Forecast_Repository $forecasts,
		private readonly Forecast_Recorder $recorder,
		private readonly Supply_History $history,
		private readonly Campaign_Repository $campaigns,
		private readonly Line_Item_Repository $line_items,
		private readonly Placement_Repository $placements,
		private readonly Audit_Repository $audit
	) {}

	/** Keeps bookings in step with their campaign. */
	public function init(): void {
		add_action( 'aggr_campaign_transitioned', array( $this, 'on_transition' ), 30, 3 );
		add_action( Campaign_Clock::HOOK, array( $this, 'reconcile' ) );
	}

	/**
	 * The campaign's booking panel: one row per placement, with what it could
	 * hold, what it holds and what everyone else has claimed.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<string, mixed>|WP_Error
	 */
	public function plan( int $campaign_id ): array|WP_Error {
		$campaign = $this->campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		$ids      = $campaign['placements'];
		$defaults = $this->default_quantities( $ids, $campaign['window'], $campaign['goal'] );
		$held     = $this->reservations->for_campaign( $campaign_id );
		$rows     = array();

		foreach ( $ids as $placement ) {
			$forecast  = $this->history->forecast( $placement, Opportunity::PAGE, $campaign['window']['from'], $campaign['window']['to'] );
			$committed = $this->reservations->committed( $placement, Opportunity::PAGE, $campaign['window']['from'], $campaign['window']['to'] );
			$mine      = array_values( array_filter( $held, static fn ( array $row ): bool => $row['placement_id'] === $placement ) );

			$rows[] = array(
				'placement_id' => $placement,
				'name'         => $this->placements->name( $placement ),
				'forecast'     => $forecast['estimate'],
				'confidence'   => $forecast['confidence'],
				'committed'    => $committed,
				'remaining'    => Availability::holdings( $forecast['estimate'], $committed )['remaining'],
				'default'      => $defaults[ $placement ] ?? 0,
				'can_hold'     => null === $this->active_on_window( $mine, $campaign['window'] ),
				'bookings'     => array_map( fn ( array $row ): array => $this->shape( $row, $campaign['window'] ), $mine ),
			);
		}

		return array(
			'campaign_id' => $campaign_id,
			'window'      => $campaign['window'],
			'goal'        => $campaign['goal'],
			'rows'        => $rows,
		);
	}

	/**
	 * Holds inventory on one of the campaign's placements for its dates.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param int    $placement   One of its placements.
	 * @param int    $quantity    Opportunities to hold.
	 * @param string $reason      Why, when it is more than the forecast supports.
	 * @return array<string, mixed>|WP_Error The panel after the hold.
	 */
	public function hold( int $campaign_id, int $placement, int $quantity, string $reason = '' ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
			return self::forbidden();
		}

		$lock = $this->campaigns->claim_transition_lock( $campaign_id );

		if ( '' === $lock ) {
			return self::busy();
		}

		try {
			return $this->hold_locked( $campaign_id, $placement, $quantity, $reason );
		} finally {
			$this->campaigns->release_transition_lock( $campaign_id, $lock );
		}
	}

	/**
	 * Validates the current campaign while owning its lifecycle lock, then
	 * acquires the placement's capacity lock through Booking_Service.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $placement Placement.
	 * @param int    $quantity Quantity.
	 * @param string $reason Oversell reason.
	 * @return array<string, mixed>|WP_Error
	 */
	private function hold_locked( int $campaign_id, int $placement, int $quantity, string $reason ): array|WP_Error {
		$campaign = $this->campaign( $campaign_id );

		if ( is_wp_error( $campaign ) ) {
			return $campaign;
		}

		if ( ! in_array( $placement, $campaign['placements'], true ) ) {
			return self::error( 'aggr_booking_placement', __( 'That placement is not part of this campaign.', 'aggressive-ads' ), 400 );
		}

		if ( ! Reservation_Rules::is_quantity( $quantity ) ) {
			return self::error( 'aggr_booking_quantity', __( 'Enter how many impressions to hold.', 'aggressive-ads' ), 400 );
		}

		if ( $this->campaigns->end_ts( $campaign_id ) <= time() ) {
			return self::error( 'aggr_booking_campaign_state', __( 'Inventory can only be held for a campaign that has been submitted and has not ended.', 'aggressive-ads' ), 409 );
		}

		$confirmed = in_array( $this->campaigns->status( $campaign_id ), self::CONFIRMING, true );

		// One hold per placement and window is the ledger's rule, checked under its lock: see `exclusive`.
		$this->ensure_forecast( $placement, $campaign['window'] );

		$booked = $this->booking->book(
			array(
				'placement'   => $placement,
				'opportunity' => Opportunity::PAGE,
				'from'        => $campaign['window']['from'],
				'to'          => $campaign['window']['to'],
				'campaign'    => $campaign_id,
				'org'         => $campaign['org'],
				'quantity'    => $quantity,
				'shape'       => $campaign['shape'],
				'exclusive'   => true,
				'confirmed'   => $confirmed,
			),
			mb_substr( sanitize_textarea_field( $reason ), 0, self::REASON_MAX )
		);

		if ( is_wp_error( $booked ) ) {
			return $booked;
		}

		$this->record(
			$confirmed ? 'reservation.confirmed' : 'reservation.held',
			$booked['id'],
			$campaign['org'],
			'Inventory held for a campaign.',
			array(
				'campaign_id'  => $campaign_id,
				'placement_id' => $placement,
				'quantity'     => $quantity,
			)
		);

		return $this->plan( $campaign_id );
	}

	/**
	 * Confirms a held booking.
	 *
	 * @param int $id Reservation id.
	 * @return array<string, mixed>|WP_Error The booking after the change.
	 */
	public function confirm( int $id ): array|WP_Error {
		return $this->move_by_hand( $id, Reservation_Rules::CONFIRMED );
	}

	/**
	 * Releases a held or confirmed booking.
	 *
	 * @param int $id Reservation id.
	 * @return array<string, mixed>|WP_Error The booking after the change.
	 */
	public function release( int $id ): array|WP_Error {
		return $this->move_by_hand( $id, Reservation_Rules::RELEASED );
	}

	/**
	 * Who holds a placement during a window: the Outlook's list.
	 *
	 * @param int    $placement Placement post id.
	 * @param string $from_utc  First day.
	 * @param string $to_utc    Last day.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	public function for_placement( int $placement, string $from_utc, string $to_utc ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
			return self::forbidden();
		}

		if ( ! $this->placements->exists( $placement ) ) {
			return self::error( 'aggr_not_found', __( 'Placement not found.', 'aggressive-ads' ), 404 );
		}

		if ( ! Utc_Day::is_window( $from_utc, $to_utc ) ) {
			return self::error( 'aggr_booking_dates', __( 'Choose a valid date range.', 'aggressive-ads' ), 400 );
		}

		$rows = $this->reservations->overlapping( $placement, Opportunity::PAGE, $from_utc, $to_utc );

		return array_map( fn ( array $row ): array => $this->shape( $row, null ), $rows );
	}

	/**
	 * Confirms or releases the campaign's bookings as its status changes.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $from        Previous status.
	 * @param string $to          New status.
	 */
	public function on_transition( int $campaign_id, string $from = '', string $to = '' ): void {
		if ( Post_Statuses::APPROVED === $to ) {
			$this->move_all( $campaign_id, Reservation_Rules::HELD, Reservation_Rules::CONFIRMED, 'campaign.approved' );

			return;
		}

		if ( in_array( $to, self::RELEASING, true ) ) {
			$this->move_all( $campaign_id, Reservation_Rules::HELD, Reservation_Rules::RELEASED, 'campaign.' . substr( $to, 5 ) );
			$this->move_all( $campaign_id, Reservation_Rules::CONFIRMED, Reservation_Rules::RELEASED, 'campaign.' . substr( $to, 5 ) );
		}
	}

	/**
	 * Moves every booking of a campaign in one status to another, each audited.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $from        Status to move from.
	 * @param string $to          Status to move to.
	 * @param string $cause       What did it, for the audit trail.
	 */
	private function move_all( int $campaign_id, string $from, string $to, string $cause ): void {
		$after = 0;

		do {
			$rows = $this->reservations->active_page( $after, $campaign_id );

			if ( null === $rows ) {
				$this->record_failure( $campaign_id );

				return;
			}

			foreach ( $rows as $row ) {
				$after = $row['id'];

				if ( $from === $row['status'] ) {
					$this->move_for_campaign( $row, $to, $cause );
				}
			}
		} while ( array() !== $rows );
	}

	/**
	 * Retries interrupted lifecycle effects over a bounded, rotating page.
	 */
	public function reconcile(): void {
		$cursor = (int) get_option( self::OPTION_CURSOR, 0 );
		$rows   = $this->reservations->active_page( $cursor );

		if ( null === $rows ) {
			return;
		}

		foreach ( $rows as $row ) {
			$id   = $row['campaign_id'];
			$lock = $this->campaigns->claim_transition_lock( $id );

			if ( '' === $lock ) {
				continue;
			}

			try {
				$current = $this->reservations->find( $row['id'] );
				$status  = $this->campaigns->status( $id );

				if ( null === $current || ! Reservation_Rules::consumes( $current['status'] ) ) {
					continue;
				}

				if ( '' === $status || in_array( $status, self::RELEASING, true ) || ( in_array( $status, self::BOOKABLE, true ) && ! $this->matches_campaign( $current ) ) ) {
					$this->move_for_campaign( $current, Reservation_Rules::RELEASED, 'campaign.reconciled' );
				} elseif ( Reservation_Rules::HELD === $current['status'] && in_array( $status, self::CONFIRMING, true ) ) {
					$this->move_for_campaign( $current, Reservation_Rules::CONFIRMED, 'campaign.reconciled' );
				}
			} finally {
				$this->campaigns->release_transition_lock( $id, $lock );
			}
		}

		update_option( self::OPTION_CURSOR, array() === $rows ? 0 : (int) end( $rows )['id'], false );

		$this->plan_unplanned();
	}

	/**
	 * Plans every active reservation that has no usable plan.
	 *
	 * Reservations made before plans existed, and any whose plan could not be
	 * written, are planned by the rule new bookings use: their campaign's line
	 * item decides the shape, and the forecast for their window decides the
	 * days. Until then each counts its whole quantity on every day, so nothing
	 * is under-counted while this has yet to run. A window too long to plan
	 * keeps counting that way.
	 *
	 * A system task with no user, run by the upgrade that added plans and by
	 * the hourly reconciliation; it only describes holds that already exist.
	 *
	 * @return int Reservations planned.
	 */
	public function plan_unplanned(): int {
		$planned = 0;
		$after   = 0;
		$today   = gmdate( 'Y-m-d' );

		do {
			$rows = $this->reservations->planning_page( $after, $today );

			foreach ( $rows ?? array() as $row ) {
				$after = $row['id'];
				$days  = Daily_Figures::days( $row['window_start'], $row['window_end'] );

				if ( $row['planned'] || null === $days ) {
					continue;
				}

				$shape  = Reservation_Plan::shape_for( $this->line_items->default_for_campaign( $row['campaign_id'] ) );
				$supply = $this->history->forecast( $row['placement_id'], $row['opportunity'], $row['window_start'], $row['window_end'] )['daily'];

				if ( $this->reservations->store_plan( $row['id'], Reservation_Plan::split( $row['quantity'], $days, $shape, $supply ) ) ) {
					++$planned;
				}
			}

			$full = null !== $rows && Reservation_Repository::MAX_ROWS === count( $rows );
		} while ( $full );

		return $planned;
	}

	/**
	 * Applies a campaign lifecycle effect and audits its actual outcome.
	 *
	 * @param array<string, mixed> $row Reservation.
	 * @param string               $to Target status.
	 * @param string               $cause Transition.
	 */
	private function move_for_campaign( array $row, string $to, string $cause ): void {
		if ( Reservation_Rules::CONFIRMED === $to && ! $this->may_confirm( $row ) ) {
			$to = Reservation_Rules::RELEASED;
		}

		if ( ! $this->reservations->move( $row['id'], $row['status'], $to ) ) {
			$this->record_failure( $row['campaign_id'] );

			return;
		}

		$this->record(
			'reservation.' . $to,
			$row['id'],
			$row['org_id'],
			'A campaign booking followed its campaign.',
			array(
				'campaign_id' => $row['campaign_id'],
				'cause'       => $cause,
			)
		);
	}

	/**
	 * Checks that a reservation still covers its campaign's current terms.
	 *
	 * Says nothing about whether the window has passed. A campaign stays live
	 * until the hourly clock completes it, and what it booked was delivered:
	 * treating an ended window as a mismatch released that record.
	 *
	 * @param array<string, mixed> $row Reservation.
	 */
	private function matches_campaign( array $row ): bool {
		$id = (int) $row['campaign_id'];

		return $this->campaigns->org_id( $id ) === $row['org_id']
			&& in_array( $row['placement_id'], $this->campaigns->placement_ids( $id ), true )
			&& gmdate( 'Y-m-d', $this->campaigns->start_ts( $id ) ) === $row['window_start']
			&& gmdate( 'Y-m-d', $this->campaigns->end_ts( $id ) ) === $row['window_end'];
	}

	/**
	 * Whether a hold can still become a promise: it covers the campaign's terms
	 * and its last day has not passed.
	 *
	 * @param array<string, mixed> $row Reservation.
	 */
	private function may_confirm( array $row ): bool {
		return $this->matches_campaign( $row ) && $row['window_end'] >= gmdate( 'Y-m-d' );
	}

	/**
	 * Records an incomplete reservation lifecycle effect for investigation.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function record_failure( int $campaign_id ): void {
		$this->audit->insert( new Audit_Event( event: 'reservation.lifecycle_failed', outcome: Audit_Event::OUTCOME_FAILED, object_type: 'campaign', object_id: $campaign_id, org_id: $this->campaigns->org_id( $campaign_id ), message: 'A reservation lifecycle update failed and will be retried.' ) );
	}

	/**
	 * A person's confirm or release.
	 *
	 * @param int    $id Reservation id.
	 * @param string $to Target status.
	 * @return array<string, mixed>|WP_Error
	 */
	private function move_by_hand( int $id, string $to ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
			return self::forbidden();
		}

		$row = $this->reservations->find( $id );

		if ( null === $row ) {
			return self::error( 'aggr_not_found', __( 'Booking not found.', 'aggressive-ads' ), 404 );
		}

		$campaign_id = $row['campaign_id'];
		$lock        = $this->campaigns->claim_transition_lock( $campaign_id );

		if ( '' === $lock ) {
			return self::busy();
		}

		try {
			return $this->move_by_hand_locked( $id, $to );
		} finally {
			$this->campaigns->release_transition_lock( $campaign_id, $lock );
		}
	}

	/**
	 * Applies a manual move under the campaign lock.
	 *
	 * @param int    $id Reservation.
	 * @param string $to Target state.
	 * @return array<string, mixed>|WP_Error
	 */
	private function move_by_hand_locked( int $id, string $to ): array|WP_Error {
		$row = $this->reservations->find( $id );

		if ( null === $row || ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
			return self::forbidden();
		}

		if ( Reservation_Rules::CONFIRMED === $to ) {
			if ( ! in_array( $this->campaigns->status( $row['campaign_id'] ), self::BOOKABLE, true ) || ! $this->may_confirm( $row ) ) {
				return self::error( 'aggr_booking_state', __( 'This booking cannot change that way. Reload to see where it stands.', 'aggressive-ads' ), 409 );
			}

			if ( $to === $row['status'] ) {
				return $this->shape( $row, null );
			}
		}

		if ( ! $this->reservations->move( $id, $row['status'], $to ) ) {
			return self::error( 'aggr_booking_state', __( 'This booking cannot change that way. Reload to see where it stands.', 'aggressive-ads' ), 409 );
		}

		$this->record(
			'reservation.' . $to,
			$id,
			$row['org_id'],
			'A booking was changed by hand.',
			array(
				'campaign_id' => $row['campaign_id'],
				'from'        => $row['status'],
			)
		);

		$after = $this->reservations->find( $id );

		return null === $after ? self::error( 'aggr_not_found', __( 'Booking not found.', 'aggressive-ads' ), 404 ) : $this->shape( $after, null );
	}

	/**
	 * The campaign as booking needs it, after the permission and status checks.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array{org: int, placements: list<int>, window: array{from: string, to: string}, goal: array{type: string, amount: int}, shape: string}|WP_Error
	 */
	private function campaign( int $campaign_id ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
			return self::forbidden();
		}

		$status = $this->campaigns->status( $campaign_id );

		if ( '' === $status ) {
			return self::error( 'aggr_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		if ( ! in_array( $status, self::BOOKABLE, true ) ) {
			return self::error( 'aggr_booking_campaign_state', __( 'Inventory can only be held for a campaign that has been submitted and has not ended.', 'aggressive-ads' ), 409 );
		}

		$start = $this->campaigns->start_ts( $campaign_id );
		$end   = $this->campaigns->end_ts( $campaign_id );

		if ( $start <= 0 || $end < $start ) {
			return self::error( 'aggr_booking_window', __( 'This campaign has no dates to hold inventory for.', 'aggressive-ads' ), 409 );
		}

		$line = $this->line_items->default_for_campaign( $campaign_id );

		return array(
			'org'        => $this->campaigns->org_id( $campaign_id ),
			'placements' => array_values( $this->campaigns->placement_ids( $campaign_id ) ),
			'window'     => array(
				'from' => gmdate( 'Y-m-d', $start ),
				'to'   => gmdate( 'Y-m-d', $end ),
			),
			'goal'       => array(
				'type'   => (string) ( $line['goal_type'] ?? 'none' ),
				'amount' => (int) ( $line['goal_amount'] ?? 0 ),
			),
			'shape'      => Reservation_Plan::shape_for( $line ),
		);
	}

	/**
	 * What each placement holds by default: an impressions goal split evenly,
	 * or, with no such goal, what is left of the placement's forecast — the
	 * whole slot, as a sponsorship buys it. Zero when neither is known.
	 *
	 * @param array<int, int>                  $ids    Its placements.
	 * @param array{from: string, to: string}  $window Its window.
	 * @param array{type: string, amount: int} $goal   Its delivery goal.
	 * @return array<int, int>
	 */
	private function default_quantities( array $ids, array $window, array $goal ): array {
		$goal = 'impressions' === $goal['type'] ? $goal['amount'] : 0;
		$out  = array();

		if ( $goal > 0 && array() !== $ids ) {
			$share = intdiv( $goal, count( $ids ) );
			$extra = $goal % count( $ids );

			foreach ( array_values( $ids ) as $i => $id ) {
				$out[ $id ] = $share + ( $i < $extra ? 1 : 0 );
			}

			return $out;
		}

		foreach ( $ids as $id ) {
			$estimate   = $this->history->forecast( $id, Opportunity::PAGE, $window['from'], $window['to'] )['estimate'];
			$committed  = $this->reservations->committed( $id, Opportunity::PAGE, $window['from'], $window['to'] );
			$out[ $id ] = null === $estimate ? 0 : max( 0, $estimate - $committed );
		}

		return $out;
	}

	/**
	 * Records a forecast for the window when none is stored, the stored one
	 * is stale, or it has no per-day breakdown, so the booking is checked day
	 * by day against a figure that exists.
	 *
	 * @param int                             $placement Placement post id.
	 * @param array{from: string, to: string} $window    Window.
	 */
	private function ensure_forecast( int $placement, array $window ): void {
		$latest = $this->forecasts->latest( $placement, Opportunity::PAGE, $window['from'], $window['to'] );
		$made   = null === $latest || null === $latest['daily'] ? false : strtotime( $latest['made_at'] . ' UTC' );

		if ( false === $made || $made < time() - self::FORECAST_TTL ) {
			$this->recorder->snapshot( $placement, Opportunity::PAGE, $window['from'], $window['to'] );
		}
	}

	/**
	 * The booking among these that still claims the campaign's current window.
	 *
	 * @param list<array<string, mixed>>      $rows   One placement's bookings.
	 * @param array{from: string, to: string} $window The campaign's window.
	 * @return array<string, mixed>|null
	 */
	private function active_on_window( array $rows, array $window ): ?array {
		foreach ( $rows as $row ) {
			if ( Reservation_Rules::consumes( $row['status'] ) && $window['from'] === $row['window_start'] && $window['to'] === $row['window_end'] ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * A booking as the screens show it.
	 *
	 * @param array<string, mixed>                 $row    Reservation row.
	 * @param array{from: string, to: string}|null $window The campaign's current window, to flag a booking its dates have moved away from.
	 * @return array<string, mixed>
	 */
	private function shape( array $row, ?array $window ): array {
		$campaign = (int) $row['campaign_id'];

		return array(
			'id'          => (int) $row['id'],
			'placement'   => (int) $row['placement_id'],
			'campaign_id' => $campaign,
			'campaign'    => $campaign > 0 ? $this->campaigns->title( $campaign ) : '',
			'from'        => (string) $row['window_start'],
			'to'          => (string) $row['window_end'],
			'quantity'    => (int) $row['quantity'],
			'status'      => (string) $row['status'],
			'next'        => array_values( array_intersect( Reservation_Rules::next_from( (string) $row['status'] ), self::BY_HAND ) ),
			'stale'       => null !== $window && Reservation_Rules::consumes( (string) $row['status'] ) && ( $window['from'] !== $row['window_start'] || $window['to'] !== $row['window_end'] ),
		);
	}

	/**
	 * Writes one audit row.
	 *
	 * @param string               $event   Event name.
	 * @param int                  $id      Reservation id.
	 * @param int                  $org     Organization id.
	 * @param string               $message What happened.
	 * @param array<string, mixed> $context Detail.
	 */
	private function record( string $event, int $id, int $org, string $message, array $context ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: Audit_Event::OUTCOME_OK,
				object_type: 'reservation',
				object_id: $id,
				org_id: $org,
				message: $message,
				context: $context,
				actor_user_id: get_current_user_id()
			)
		);
	}

	/** The campaign is being changed by another request. */
	private static function busy(): WP_Error {
		return self::error( 'aggr_transition_busy', __( 'Another request is already updating this campaign. Please try again.', 'aggressive-ads' ), 409 );
	}

	/** The caller may not manage inventory. */
	private static function forbidden(): WP_Error {
		return self::error( 'aggr_forbidden', __( 'You do not have permission to book inventory.', 'aggressive-ads' ), 403 );
	}

	/**
	 * An error with an HTTP status.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
