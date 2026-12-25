<?php
/**
 * Staff hold inventory for a campaign, and the hold follows the campaign.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Decision_Outcome;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Reservation_Rules;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Booking_Service;
use Aggressive\Ads\Workflow\Campaign_Bookings;
use Aggressive\Ads\Workflow\Campaign_Clock;
use Aggressive\Ads\Workflow\Rollup_Reconciler;
use Aggressive\Ads\Workflow\Supply_History;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The ledger already knew how to refuse an unrecorded oversell; what it lacked
 * was any way for staff to put a row in it. These tests hold the workflow to the
 * decisions recorded for it: bookings are made on a campaign, default to its
 * goal or to the whole slot, and are confirmed or released by the campaign's
 * own lifecycle rather than by somebody remembering to.
 */
final class CampaignBookingsTest extends WP_UnitTestCase {

	/**
	 * Workflow under test.
	 *
	 * @var Campaign_Bookings
	 */
	private Campaign_Bookings $bookings;

	/**
	 * The ledger, read directly to see what was written.
	 *
	 * @var Reservation_Repository
	 */
	private Reservation_Repository $reservations;

	/**
	 * Stored forecasts.
	 *
	 * @var Forecast_Repository
	 */
	private Forecast_Repository $forecasts;

	/**
	 * Daily supply.
	 *
	 * @var Decision_Rollup_Repository
	 */
	private Decision_Rollup_Repository $rollups;

	/**
	 * Audit log.
	 *
	 * @var Audit_Repository
	 */
	private Audit_Repository $audit;

	/**
	 * Organization every campaign belongs to.
	 *
	 * @var int
	 */
	private int $org_id = 0;

	/**
	 * Last sealed supply day.
	 *
	 * @var string
	 */
	private string $last = '';

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install();

		$container          = Plugin::instance()->container();
		$this->bookings     = $container->get( Campaign_Bookings::class );
		$this->reservations = $container->get( Reservation_Repository::class );
		$this->forecasts    = $container->get( Forecast_Repository::class );
		$this->rollups      = $container->get( Decision_Rollup_Repository::class );
		$this->audit        = $container->get( Audit_Repository::class );

		$this->reservations->install_table();
		$this->forecasts->install_table();
		$this->rollups->install_table();
		$this->audit->install_table();

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);
		$this->last   = Rollup_Reconciler::latest_closed_day();

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * A placement with a full history of steady supply behind it.
	 *
	 * @param int    $daily Opportunities a day; zero records no history.
	 * @param string $name  Its title.
	 * @return int
	 */
	private function placement( int $daily = 1000, string $name = 'Leaderboard' ): int {
		// A placement with no history is a new one; an old one with no rows would forecast zero, not nothing.
		$created = gmdate( 'Y-m-d H:i:s', $daily > 0 ? time() - 400 * DAY_IN_SECONDS : time() );
		$id      = (int) self::factory()->post->create(
			array(
				'post_type'     => Post_Types::PLACEMENT,
				'post_status'   => 'publish',
				'post_title'    => $name,
				'post_name'     => 'slot-' . wp_generate_password( 8, false ),
				'post_date_gmt' => $created,
				'post_date'     => $created,
			)
		);

		update_post_meta( $id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $id, Placement_Repository::META_SIZE, '728x90' );

		for ( $ago = Supply_History::DEFAULT_HISTORY_DAYS - 1; $daily > 0 && $ago >= 0; $ago-- ) {
			$day = gmdate( 'Y-m-d', strtotime( $this->last . ' 00:00:00 UTC' ) - $ago * DAY_IN_SECONDS );
			$this->rollups->add( $day, $id, array( Decision_Outcome::REQUEST => $daily ), Opportunity::PAGE );
		}

		return $id;
	}

	/**
	 * A campaign over the given placements, ten days starting next week.
	 *
	 * @param array<int, int> $placements Placement ids.
	 * @param string          $status     Its status.
	 * @param int             $goal       Impressions goal; zero for none.
	 * @param string          $pacing     Pacing for the goal, or empty for the default.
	 * @return int
	 */
	private function campaign( array $placements, string $status = Post_Statuses::SUBMITTED, int $goal = 0, string $pacing = '' ): int {
		$id    = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => 'Spring launch',
			)
		);
		$start = strtotime( gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ) . ' 00:00:00 UTC' );

		update_post_meta( $id, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $id, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $id, Campaign_Repository::META_END_TS, $start + 10 * DAY_IN_SECONDS - 1 );

		foreach ( $placements as $placement ) {
			add_post_meta( $id, Campaign_Repository::META_PLACEMENT_ID, $placement );
		}

		if ( $goal > 0 ) {
			$items = Plugin::instance()->container()->get( Line_Item_Repository::class );
			$items->sync_default_from_campaign( $id );
			$row = $items->ensure_default( $id );
			$this->assertIsArray( $row );
			$this->assertIsInt(
				$items->update(
					$row['id'],
					$id,
					array_filter(
						array(
							'goal_type'   => 'impressions',
							'goal_amount' => $goal,
							'pacing_mode' => $pacing,
						)
					),
					$row['revision']
				)
			);
		}

		return $id;
	}

	/**
	 * A booking's stored plan, day to share.
	 *
	 * @param int $id Reservation id.
	 * @return array<string, int>|null
	 */
	private function stored_plan( int $id ): ?array {
		global $wpdb;

		$row = $this->reservations->find( $id );
		$this->assertIsArray( $row );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the stored plan itself.
		$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT daily FROM %i WHERE id = %d', $this->reservations->table_name(), $id ) );
		$days   = Daily_Figures::days( $row['window_start'], $row['window_end'] );

		return is_string( $stored ) && null !== $days ? Daily_Figures::decode( $stored, $days, $row['quantity'] ) : null;
	}

	/**
	 * The panel, asserted to be one.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<string, mixed>
	 */
	private function plan( int $campaign_id ): array {
		$plan = $this->bookings->plan( $campaign_id );
		$this->assertIsArray( $plan );

		return $plan;
	}

	/**
	 * The campaign's only booking.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<string, mixed>
	 */
	private function only_booking( int $campaign_id ): array {
		$rows = $this->reservations->for_campaign( $campaign_id );
		$this->assertCount( 1, $rows );

		return $rows[0];
	}

	/**
	 * Audit actions recorded against one reservation.
	 *
	 * @param int $id Reservation id.
	 * @return list<string>
	 */
	private function audited( int $id ): array {
		global $wpdb;

		$table = $this->audit->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read of a prefix-derived table.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT event FROM {$table} WHERE object_type = %s AND object_id = %d ORDER BY id", 'reservation', $id ) );

		return array_values( array_map( 'strval', (array) $rows ) );
	}

	public function test_only_placement_managers_can_see_or_hold_inventory(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		foreach ( array(
			$this->bookings->plan( $campaign ),
			$this->bookings->hold( $campaign, $placement, 100 ),
			$this->bookings->for_placement( $placement, '2026-01-01', '2026-12-31' ),
		) as $answer ) {
			$this->assertInstanceOf( WP_Error::class, $answer );
			$this->assertSame( 'aggr_forbidden', $answer->get_error_code() );
		}

		$this->assertSame( array(), $this->reservations->for_campaign( $campaign ) );
	}

	public function test_a_goal_is_split_evenly_across_the_placements(): void {
		$first    = $this->placement( 1000, 'First' );
		$second   = $this->placement( 1000, 'Second' );
		$third    = $this->placement( 1000, 'Third' );
		$campaign = $this->campaign( array( $first, $second, $third ), Post_Statuses::SUBMITTED, 10000 );

		$defaults = array_column( $this->plan( $campaign )['rows'], 'default', 'placement_id' );

		$this->assertSame( 10000, array_sum( $defaults ) );
		$this->assertSame( array( 3334, 3333, 3333 ), array_values( $defaults ) );
	}

	public function test_without_a_goal_the_default_is_the_whole_remaining_slot(): void {
		$placement = $this->placement( 1000 );
		$rival     = $this->campaign( array( $placement ) );
		$campaign  = $this->campaign( array( $placement ) );

		$this->assertNotInstanceOf( WP_Error::class, $this->bookings->hold( $rival, $placement, 2500 ) );

		$row = $this->plan( $campaign )['rows'][0];

		$this->assertIsInt( $row['forecast'] );
		$this->assertGreaterThan( 2500, $row['forecast'] );
		$this->assertSame( 2500, $row['committed'] );
		$this->assertSame( $row['forecast'] - 2500, $row['default'] );
		$this->assertSame( 'Leaderboard', $row['name'] );
	}

	public function test_a_placement_with_no_history_defaults_to_nothing(): void {
		$placement = $this->placement( 0 );
		$campaign  = $this->campaign( array( $placement ) );

		$row = $this->plan( $campaign )['rows'][0];

		$this->assertNull( $row['forecast'] );
		$this->assertSame( 0, $row['default'] );
	}

	public function test_a_hold_is_recorded_for_the_campaigns_window_and_audited(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$window    = $this->plan( $campaign )['window'];

		$plan = $this->bookings->hold( $campaign, $placement, 1200 );
		$this->assertIsArray( $plan );

		$row = $this->only_booking( $campaign );
		$this->assertSame( Reservation_Rules::HELD, $row['status'] );
		$this->assertSame( 1200, $row['quantity'] );
		$this->assertSame( $this->org_id, $row['org_id'] );
		$this->assertSame( $window['from'], $row['window_start'] );
		$this->assertSame( $window['to'], $row['window_end'] );
		$this->assertSame( array( 'reservation.held' ), $this->audited( $row['id'] ) );

		$this->assertFalse( $plan['rows'][0]['can_hold'] );
		$this->assertSame( Reservation_Rules::HELD, $plan['rows'][0]['bookings'][0]['status'] );
		$this->assertFalse( $plan['rows'][0]['bookings'][0]['stale'] );
	}

	public function test_booking_refuses_a_campaign_locked_by_an_independent_connection(): void {
		global $wpdb;

		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$lock      = 'aggr_transition_' . get_current_blog_id() . '_' . $campaign;
		$other     = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( 1, (int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			$result = $this->bookings->hold( $campaign, $placement, 100 );
			$this->assertWPError( $result );
			$this->assertSame( 'aggr_transition_busy', $result->get_error_code() );
			$this->assertSame( array(), $this->reservations->for_campaign( $campaign ) );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );
	}

	public function test_cancelled_campaign_reservations_are_repaired_after_a_failed_move(): void {
		global $wpdb;

		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), Post_Statuses::SCHEDULED );
		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );
		$table = $this->reservations->table_name();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'UPDATE' ) && str_contains( $query, $table ) && str_contains( $query, 'released' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old   = $wpdb->suppress_errors( true );

		try {
			$machine = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Campaign_State_Machine::class );
			$this->assertTrue( $machine->apply( $campaign, Post_Statuses::CANCELLED ) );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( Reservation_Rules::CONFIRMED, $this->only_booking( $campaign )['status'] );
		$this->bookings->reconcile();
		$this->assertSame( Reservation_Rules::RELEASED, $this->only_booking( $campaign )['status'] );
	}

	/**
	 * The last day has passed and the clock has not completed the campaign yet,
	 * which is every campaign's first hourly run after it ends. What it booked
	 * was delivered, so the run that completes it must leave the booking alone.
	 */
	public function test_the_hourly_run_that_completes_a_campaign_keeps_its_confirmed_booking(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), Post_Statuses::LIVE );
		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );
		$this->move_window_into_the_past( $campaign );

		do_action( Campaign_Clock::HOOK );

		$this->assertSame( Post_Statuses::COMPLETE, get_post_status( $campaign ) );
		$this->assertSame( Reservation_Rules::CONFIRMED, $this->only_booking( $campaign )['status'] );
	}

	/** A booking whose campaign moved to other dates covers nothing any more. */
	public function test_the_hourly_run_releases_a_booking_its_campaign_no_longer_matches(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), Post_Statuses::SCHEDULED );
		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, (int) get_post_meta( $campaign, Campaign_Repository::META_END_TS, true ) + 5 * DAY_IN_SECONDS );

		$this->bookings->reconcile();

		$this->assertSame( Reservation_Rules::RELEASED, $this->only_booking( $campaign )['status'] );
	}

	/** An unconfirmed hold whose dates have passed is not promoted after the fact. */
	public function test_the_hourly_run_does_not_confirm_a_hold_after_its_last_day(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );
		$this->move_window_into_the_past( $campaign );
		wp_update_post(
			array(
				'ID'          => $campaign,
				'post_status' => Post_Statuses::LIVE,
			)
		);

		$this->bookings->reconcile();

		$this->assertSame( Reservation_Rules::RELEASED, $this->only_booking( $campaign )['status'] );
	}

	/**
	 * Ends the campaign yesterday, booking and all, as if the days had passed.
	 *
	 * @param int $campaign Campaign post id.
	 */
	private function move_window_into_the_past( int $campaign ): void {
		global $wpdb;

		$end   = strtotime( gmdate( 'Y-m-d' ) . ' 00:00:00 UTC' ) - 1;
		$start = $end + 1 - 10 * DAY_IN_SECONDS;

		update_post_meta( $campaign, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Time travel in a fixture.
		$moved = $wpdb->update(
			$this->reservations->table_name(),
			array(
				'window_start' => gmdate( 'Y-m-d', $start ),
				'window_end'   => gmdate( 'Y-m-d', $end ),
			),
			array( 'campaign_id' => $campaign )
		);
		$this->assertSame( 1, $moved );
	}

	public function test_a_forecast_is_stored_for_the_exact_window_before_booking(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$window    = $this->plan( $campaign )['window'];

		$this->assertNull( $this->forecasts->latest( $placement, Opportunity::PAGE, $window['from'], $window['to'] ) );

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $window['from'], $window['to'] );
		$this->assertIsArray( $stored );
		$this->assertGreaterThan( 0, (int) $stored['estimate'] );
	}

	public function test_holding_past_the_forecast_needs_a_reason(): void {
		$placement = $this->placement( 100 );
		$campaign  = $this->campaign( array( $placement ) );

		$refused = $this->bookings->hold( $campaign, $placement, 1000000 );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( array(), $this->reservations->for_campaign( $campaign ) );

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 1000000, 'Sponsor takeover, agreed by phone.' ) );
		$this->assertSame( 1000000, $this->only_booking( $campaign )['quantity'] );
	}

	public function test_a_placement_outside_the_campaign_is_refused(): void {
		$placement = $this->placement();
		$other     = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );

		$refused = $this->bookings->hold( $campaign, $other, 100 );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'aggr_booking_placement', $refused->get_error_code() );
		$this->assertSame( array(), $this->reservations->for_campaign( $campaign ) );
	}

	public function test_a_second_hold_on_the_same_placement_is_refused(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 100 ) );
		$again = $this->bookings->hold( $campaign, $placement, 100 );

		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'aggr_booking_exists', $again->get_error_code() );
		$this->assertCount( 1, $this->reservations->for_campaign( $campaign ) );
	}

	/**
	 * The ledger refuses the second claim itself, under its lock, so two clicks
	 * that both passed the workflow's early check still leave one hold. Booked
	 * here through the service directly, which has no early check to mask it.
	 */
	public function test_the_ledger_refuses_a_second_claim_for_the_same_campaign_window(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$window    = $this->plan( $campaign )['window'];
		$service   = Plugin::instance()->container()->get( Booking_Service::class );
		$claim     = array(
			'placement'   => $placement,
			'opportunity' => Opportunity::PAGE,
			'from'        => $window['from'],
			'to'          => $window['to'],
			'campaign'    => $campaign,
			'org'         => $this->org_id,
			'quantity'    => 100,
			'exclusive'   => true,
		);

		$this->assertIsArray( $service->book( $claim ) );
		$again = $service->book( $claim );

		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'aggr_booking_exists', $again->get_error_code() );
		$this->assertCount( 1, $this->reservations->for_campaign( $campaign ) );

		// Another campaign may still claim the same placement and window.
		$other             = $this->campaign( array( $placement ) );
		$claim['campaign'] = $other;
		$this->assertIsArray( $service->book( $claim ) );
	}

	public function test_after_a_release_the_placement_can_be_held_again(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );

		$this->bookings->hold( $campaign, $placement, 100 );
		$this->assertIsArray( $this->bookings->release( $this->only_booking( $campaign )['id'] ) );

		$this->assertTrue( $this->plan( $campaign )['rows'][0]['can_hold'] );
		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 200 ) );
		$this->assertCount( 2, $this->reservations->for_campaign( $campaign ) );
	}

	public function test_a_zero_quantity_is_refused(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );

		$refused = $this->bookings->hold( $campaign, $placement, 0 );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'aggr_booking_quantity', $refused->get_error_code() );
	}

	/**
	 * Statuses a campaign can be booked in, and those it cannot.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function statuses(): array {
		return array(
			'draft'     => array( Post_Statuses::DRAFT, false ),
			'submitted' => array( Post_Statuses::SUBMITTED, true ),
			'in review' => array( Post_Statuses::REVIEW, true ),
			'changes'   => array( Post_Statuses::CHANGES, true ),
			'approved'  => array( Post_Statuses::APPROVED, true ),
			'scheduled' => array( Post_Statuses::SCHEDULED, true ),
			'live'      => array( Post_Statuses::LIVE, true ),
			'paused'    => array( Post_Statuses::PAUSED, true ),
			'complete'  => array( Post_Statuses::COMPLETE, false ),
			'cancelled' => array( Post_Statuses::CANCELLED, false ),
			'rejected'  => array( Post_Statuses::REJECTED, false ),
		);
	}

	/**
	 * Only a campaign that has been submitted and has not ended can be booked.
	 *
	 * @dataProvider statuses
	 *
	 * @param string $status   Campaign status.
	 * @param bool   $bookable Whether a hold is allowed.
	 */
	public function test_only_a_submitted_unfinished_campaign_can_be_booked( string $status, bool $bookable ): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), $status );

		$answer = $this->bookings->hold( $campaign, $placement, 100 );

		if ( $bookable ) {
			$this->assertIsArray( $answer );

			return;
		}

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'aggr_booking_campaign_state', $answer->get_error_code() );
	}

	public function test_a_campaign_without_dates_cannot_be_booked(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		delete_post_meta( $campaign, Campaign_Repository::META_START_TS );

		$answer = $this->bookings->hold( $campaign, $placement, 100 );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'aggr_booking_window', $answer->get_error_code() );
	}

	public function test_approval_confirms_the_campaigns_holds(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), Post_Statuses::REVIEW );
		$this->bookings->hold( $campaign, $placement, 100 );

		do_action( 'aggr_campaign_transitioned', $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED, array() );

		$row = $this->only_booking( $campaign );
		$this->assertSame( Reservation_Rules::CONFIRMED, $row['status'] );
		$this->assertSame( array( 'reservation.held', 'reservation.confirmed' ), $this->audited( $row['id'] ) );
	}

	/**
	 * Statuses that end a campaign without it running.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function releasing(): array {
		return array(
			'rejected'  => array( Post_Statuses::REVIEW, Post_Statuses::REJECTED ),
			'withdrawn' => array( Post_Statuses::SUBMITTED, Post_Statuses::DRAFT ),
			'cancelled' => array( Post_Statuses::SCHEDULED, Post_Statuses::CANCELLED ),
		);
	}

	/**
	 * A campaign that will not run gives its inventory back, held or confirmed.
	 *
	 * @dataProvider releasing
	 *
	 * @param string $from Status before.
	 * @param string $to   Status after.
	 */
	public function test_a_campaign_that_will_not_run_releases_its_bookings( string $from, string $to ): void {
		$held      = $this->placement( 1000, 'Held' );
		$confirmed = $this->placement( 1000, 'Confirmed' );
		$campaign  = $this->campaign( array( $held, $confirmed ), $from );

		$this->bookings->hold( $campaign, $held, 100 );
		$this->bookings->hold( $campaign, $confirmed, 100 );
		$rows = $this->reservations->for_campaign( $campaign );
		$pick = array_values( array_filter( $rows, static fn ( array $row ): bool => $row['placement_id'] === $confirmed ) )[0];
		$this->assertIsArray( $this->bookings->confirm( $pick['id'] ) );

		do_action( 'aggr_campaign_transitioned', $campaign, $from, $to, array() );

		foreach ( $this->reservations->for_campaign( $campaign ) as $row ) {
			$this->assertSame( Reservation_Rules::RELEASED, $row['status'] );
			$this->assertSame( 'reservation.released', $this->audited( $row['id'] )[ count( $this->audited( $row['id'] ) ) - 1 ] );
		}
	}

	public function test_a_completed_campaign_keeps_its_confirmed_booking(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), Post_Statuses::REVIEW );
		$this->bookings->hold( $campaign, $placement, 100 );
		do_action( 'aggr_campaign_transitioned', $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED, array() );

		do_action( 'aggr_campaign_transitioned', $campaign, Post_Statuses::LIVE, Post_Statuses::COMPLETE, array() );

		$this->assertSame( Reservation_Rules::CONFIRMED, $this->only_booking( $campaign )['status'] );
	}

	public function test_another_campaigns_transition_leaves_these_bookings_alone(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$other     = $this->campaign( array( $placement ) );
		$this->bookings->hold( $campaign, $placement, 100 );

		do_action( 'aggr_campaign_transitioned', $other, Post_Statuses::REVIEW, Post_Statuses::REJECTED, array() );

		$this->assertSame( Reservation_Rules::HELD, $this->only_booking( $campaign )['status'] );
	}

	public function test_an_illegal_hand_move_is_refused_and_not_audited(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$this->bookings->hold( $campaign, $placement, 100 );
		$id = $this->only_booking( $campaign )['id'];

		$this->assertIsArray( $this->bookings->release( $id ) );
		$again = $this->bookings->confirm( $id );

		$this->assertInstanceOf( WP_Error::class, $again );
		$this->assertSame( 'aggr_booking_state', $again->get_error_code() );
		$this->assertSame( Reservation_Rules::RELEASED, $this->only_booking( $campaign )['status'] );
		$this->assertSame( array( 'reservation.held', 'reservation.released' ), $this->audited( $id ) );
	}

	public function test_hand_moves_need_permission(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$this->bookings->hold( $campaign, $placement, 100 );
		$id = $this->only_booking( $campaign )['id'];

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		$this->assertInstanceOf( WP_Error::class, $this->bookings->confirm( $id ) );
		$this->assertInstanceOf( WP_Error::class, $this->bookings->release( $id ) );
		$this->assertSame( Reservation_Rules::HELD, $this->only_booking( $campaign )['status'] );
	}

	public function test_a_moved_campaign_marks_its_booking_stale(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$this->bookings->hold( $campaign, $placement, 100 );

		update_post_meta( $campaign, Campaign_Repository::META_END_TS, (int) get_post_meta( $campaign, Campaign_Repository::META_END_TS, true ) + 5 * DAY_IN_SECONDS );

		$row = $this->plan( $campaign )['rows'][0];
		$this->assertTrue( $row['bookings'][0]['stale'] );
		$this->assertTrue( $row['can_hold'] );
	}

	public function test_the_outlook_lists_bookings_overlapping_a_window(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$window    = $this->plan( $campaign )['window'];
		$this->bookings->hold( $campaign, $placement, 100 );

		$inside = $this->bookings->for_placement( $placement, $window['to'], gmdate( 'Y-m-d', strtotime( $window['to'] ) + 30 * DAY_IN_SECONDS ) );
		$this->assertIsArray( $inside );
		$this->assertCount( 1, $inside );
		$this->assertSame( $campaign, $inside[0]['campaign_id'] );
		$this->assertSame( 'Spring launch', $inside[0]['campaign'] );
		$this->assertSame( array( Reservation_Rules::CONFIRMED, Reservation_Rules::RELEASED ), $inside[0]['next'] );

		$before = $this->bookings->for_placement( $placement, '2020-01-01', '2020-01-31' );
		$this->assertSame( array(), $before );

		$this->bookings->release( $inside[0]['id'] );
		$this->assertSame( array(), $this->bookings->for_placement( $placement, $window['from'], $window['to'] ) );
	}

	public function test_the_outlook_list_refuses_an_impossible_range(): void {
		$placement = $this->placement();

		foreach ( array( array( '2026-13-45', '2026-12-31' ), array( '2026-02-01', '2026-01-01' ) ) as $range ) {
			$answer = $this->bookings->for_placement( $placement, $range[0], $range[1] );
			$this->assertInstanceOf( WP_Error::class, $answer );
			$this->assertSame( 'aggr_booking_dates', $answer->get_error_code() );
		}
	}

	public function test_an_oversell_reason_is_kept_to_its_limit(): void {
		$placement = $this->placement( 100 );
		$campaign  = $this->campaign( array( $placement ) );

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 1000000, str_repeat( 'x', Campaign_Bookings::REASON_MAX + 50 ) ) );

		global $wpdb;
		$table = $this->audit->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test read of a prefix-derived table.
		$context = (string) $wpdb->get_var( $wpdb->prepare( "SELECT context FROM {$table} WHERE event = %s ORDER BY id DESC LIMIT 1", 'reservation.oversold' ) );

		$this->assertStringContainsString( str_repeat( 'x', Campaign_Bookings::REASON_MAX ), $context );
		$this->assertStringNotContainsString( str_repeat( 'x', Campaign_Bookings::REASON_MAX + 1 ), $context );
	}

	public function test_the_outlook_list_refuses_an_unknown_placement(): void {
		$answer = $this->bookings->for_placement( 999999, '2026-01-01', '2026-01-31' );

		$this->assertInstanceOf( WP_Error::class, $answer );
		$this->assertSame( 'aggr_not_found', $answer->get_error_code() );
	}

	public function test_the_rest_routes_hold_and_release(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		do_action( 'rest_api_init' );

		$hold = new WP_REST_Request( 'POST', '/aggr/v1/campaigns/' . $campaign . '/bookings' );
		$hold->set_body_params(
			array(
				'placement_id' => $placement,
				'quantity'     => 150,
			)
		);
		$response = rest_do_request( $hold );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 150, $response->get_data()['rows'][0]['bookings'][0]['quantity'] );

		$id      = $this->only_booking( $campaign )['id'];
		$release = rest_do_request( new WP_REST_Request( 'POST', '/aggr/v1/bookings/' . $id . '/release' ) );
		$this->assertSame( 200, $release->get_status() );
		$this->assertSame( Reservation_Rules::RELEASED, $release->get_data()['status'] );

		$again = rest_do_request( new WP_REST_Request( 'POST', '/aggr/v1/bookings/' . $id . '/release' ) );
		$this->assertSame( 409, $again->get_status() );

		$bad = new WP_REST_Request( 'GET', '/aggr/v1/placements/' . $placement . '/bookings' );
		$bad->set_query_params(
			array(
				'from' => 'yesterday',
				'to'   => '2026-01-31',
			)
		);
		$this->assertSame( 400, rest_do_request( $bad )->get_status() );
	}

	public function test_the_rest_routes_refuse_a_reviewer(): void {
		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		do_action( 'rest_api_init' );
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/aggr/v1/campaigns/' . $campaign . '/bookings' ) )->get_status() );
	}

	public function test_a_hold_is_planned_the_way_its_line_item_will_deliver(): void {
		$placement = $this->placement();

		$even = $this->campaign( array( $placement ), Post_Statuses::SUBMITTED, 2500 );
		$this->assertIsArray( $this->bookings->hold( $even, $placement, 2500 ) );
		$this->assertSame( array_fill( 0, 10, 250 ), array_values( (array) $this->stored_plan( $this->only_booking( $even )['id'] ) ), 'Even pacing against a goal delivers a tenth a day.' );

		$other = $this->placement();
		$asap  = $this->campaign( array( $other ), Post_Statuses::SUBMITTED, 2500, 'asap' );
		$this->assertIsArray( $this->bookings->hold( $asap, $other, 2500 ) );
		$this->assertSame(
			array( 1000, 1000, 500, 0, 0, 0, 0, 0, 0, 0 ),
			array_values( (array) $this->stored_plan( $this->only_booking( $asap )['id'] ) ),
			'As soon as possible takes each day\'s thousand in turn.'
		);
	}

	public function test_overlapping_campaigns_compete_for_the_days_they_share(): void {
		$placement = $this->placement();
		$first     = $this->campaign( array( $placement ) );

		$this->assertIsArray( $this->bookings->hold( $first, $placement, 10000 ), 'Ten days of a thousand.' );

		$second = $this->campaign( array( $placement ) );
		$start  = $this->campaigns()->start_ts( $first ) + 5 * DAY_IN_SECONDS;

		update_post_meta( $second, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $second, Campaign_Repository::META_END_TS, $start + 10 * DAY_IN_SECONDS - 1 );

		$refused = $this->bookings->hold( $second, $placement, 1000 );

		$this->assertInstanceOf( WP_Error::class, $refused, 'Its first five days are already sold to the first campaign; a check of the exact window alone saw an empty one.' );
		$this->assertSame( array(), $this->reservations->for_campaign( $second ) );
	}

	public function test_a_booking_across_a_daylight_saving_change_covers_every_utc_day(): void {
		update_option( 'timezone_string', 'America/Denver' );

		$zone   = new \DateTimeZone( 'America/Denver' );
		$change = null;

		foreach ( $zone->getTransitions( time() + 10 * DAY_IN_SECONDS, time() + 400 * DAY_IN_SECONDS ) as $transition ) {
			if ( $transition['ts'] > time() + 10 * DAY_IN_SECONDS ) {
				$change = ( new \DateTimeImmutable( '@' . $transition['ts'] ) )->setTimezone( $zone );
				break;
			}
		}

		$this->assertNotNull( $change, 'Denver changes its clocks twice a year.' );

		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ) );
		$start     = $change->setTime( 0, 0 )->modify( '-3 days' );
		$end       = $change->setTime( 0, 0 )->modify( '+4 days' )->modify( '-1 second' );

		update_post_meta( $campaign, Campaign_Repository::META_START_TS, $start->getTimestamp() );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end->getTimestamp() );

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 7000 ) );

		$row  = $this->only_booking( $campaign );
		$plan = (array) $this->stored_plan( $row['id'] );

		$this->assertSame( gmdate( 'Y-m-d', $start->getTimestamp() ), $row['window_start'] );
		$this->assertSame( gmdate( 'Y-m-d', $end->getTimestamp() ), $row['window_end'] );
		$this->assertSame( Daily_Figures::days( $row['window_start'], $row['window_end'] ), array_keys( $plan ), 'Seven local days west of Greenwich touch eight UTC days, whichever way the clocks went.' );
		$this->assertSame( 7000, array_sum( $plan ) );
		$this->assertSame( 7000, $this->reservations->committed( $placement, Opportunity::PAGE, $row['window_start'], $row['window_end'] ) );

		update_option( 'timezone_string', '' );
	}

	public function test_bookings_made_before_plans_are_planned_once(): void {
		global $wpdb;

		$placement = $this->placement();
		$campaign  = $this->campaign( array( $placement ), Post_Statuses::SUBMITTED, 2000 );

		$this->assertIsArray( $this->bookings->hold( $campaign, $placement, 2000 ) );

		$id = $this->only_booking( $campaign )['id'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A booking as stored before plans existed.
		$wpdb->update( $this->reservations->table_name(), array( 'daily' => null ), array( 'id' => $id ) );

		$this->assertNull( $this->stored_plan( $id ) );

		// The upgrade that added plans.
		\Aggressive\Ads\Install\Migration_Map::steps( Plugin::instance()->container() )[55]();

		$this->assertSame( array_fill( 0, 10, 200 ), array_values( (array) $this->stored_plan( $id ) ), 'Planned by its line item\'s pacing, as a new booking is.' );
		$this->assertSame( 0, $this->bookings->plan_unplanned(), 'A plan is written once.' );
	}

	/**
	 * Campaign storage.
	 *
	 * @return Campaign_Repository
	 */
	private function campaigns(): Campaign_Repository {
		return Plugin::instance()->container()->get( Campaign_Repository::class );
	}
}
