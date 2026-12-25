<?php
/**
 * Booking inventory, giving it back, and refusing to promise it twice.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Reservation_Plan;
use Aggressive\Ads\Domain\Reservation_Rules;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Tests\Even_Claim;
use Aggressive\Ads\Workflow\Forecast_Scheduler;
use WP_UnitTestCase;

/**
 * The rules `ReservationRulesTest` proves in the abstract, proved against the
 * table that has to implement them — because "held consumes capacity" is a
 * claim about a `SUM` over a `WHERE`, and a repository that asked the domain
 * and then summed a different set would pass every unit test.
 *
 * The negatives carry most of the weight: what a second booking must not be
 * allowed to claim, what a release must not leave consumed, and what expiry
 * must not touch.
 */
final class ReservationTest extends WP_UnitTestCase {

	/**
	 * Ledger under test.
	 *
	 * @var Reservation_Repository
	 */
	private Reservation_Repository $reservations;

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install();

		$this->reservations = Plugin::instance()->container()->get( Reservation_Repository::class );

		$this->reservations->install_table();
	}

	/**
	 * An active placement.
	 *
	 * @return int
	 */
	private function placement(): int {
		$placement_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_name'   => 'slot-' . wp_generate_password( 8, false ),
			)
		);

		update_post_meta( $placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $placement_id, Placement_Repository::META_SIZE, '728x90' );

		return $placement_id;
	}

	/**
	 * A claim against one placement, spread evenly over its window.
	 *
	 * @param int                  $placement Placement post id.
	 * @param int                  $quantity  Opportunities wanted.
	 * @param int                  $capacity  What the forecast says the window supplies.
	 * @param array<string, mixed> $overrides Anything else to change.
	 * @return array<string, mixed>
	 */
	private function claim( int $placement, int $quantity, int $capacity, array $overrides = array() ): array {
		return Even_Claim::of(
			array_merge(
				array(
					'placement'        => $placement,
					'opportunity'      => Opportunity::PAGE,
					'from'             => '2026-04-01',
					'to'               => '2026-04-30',
					'campaign'         => 11,
					'org'              => 22,
					'quantity'         => $quantity,
					'capacity'         => $capacity,
					'forecast_version' => 3,
				),
				$overrides
			)
		);
	}

	/**
	 * The booking lock's name for a placement's page inventory.
	 *
	 * @param int $placement Placement post id.
	 */
	private function lock( int $placement ): string {
		return 'aggr_reserve_' . get_current_blog_id() . '_' . $placement . '_' . Opportunity::PAGE;
	}

	/**
	 * **A claim another request is already holding the lock for is refused.**
	 *
	 * The advisory lock is the whole concurrency guarantee: two staff booking
	 * the last of an inventory at the same moment both read the same committed
	 * total, and without serialisation both writes land and the placement is
	 * sold twice. Everything else in this file runs one claim at a time and
	 * therefore proves the arithmetic while proving nothing about the lock —
	 * delete `acquire()` and every other test here still passes.
	 *
	 * A second connection is what makes this real. MySQL's `GET_LOCK` is
	 * re-entrant within one session, so taking the lock on `$wpdb` and then
	 * claiming would succeed and assert the opposite of the truth.
	 *
	 * @return void
	 */
	public function test_a_window_another_request_is_booking_is_refused_rather_than_double_sold(): void {
		global $wpdb;

		$placement = $this->placement();
		$claim     = $this->claim( $placement, 10, 1000 );
		$lock      = $this->lock( $placement );

		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$other->set_prefix( $wpdb->prefix );

		$this->assertSame(
			1,
			(int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 5 ) ),
			'The fixture could not take the lock, so nothing below is about contention.'
		);

		try {
			$refused = $this->reservations->claim( $claim );

			$this->assertSame( 0, (int) $refused['id'], 'A claim landed while another request held the lock.' );
			$this->assertSame( 'busy', $refused['refused'] );

			$overlapping = $this->reservations->claim(
				$this->claim(
					$placement,
					10,
					1000,
					array(
						'from' => '2026-04-20',
						'to'   => '2026-05-10',
					)
				)
			);

			$this->assertSame(
				'busy',
				$overlapping['refused'],
				'A different window that shares days with the one being booked reads the same days, so it waits on the same lock.'
			);

			$this->assertSame(
				0,
				$this->reservations->committed( $placement, Opportunity::PAGE, $claim['from'], $claim['to'] ),
				'The refused claim still consumed inventory, which is the double sale this prevents.'
			);
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		/*
		 * And the same claim succeeds once the lock is free, so the refusal
		 * above was contention rather than the claim being invalid.
		 */
		$this->assertGreaterThan( 0, (int) $this->reservations->claim( $claim )['id'] );
	}

	/**
	 * The lock is given back, so the next request is not made to wait it out.
	 *
	 * A leaked lock does not fail anything immediately — the session that holds
	 * it keeps working, because `GET_LOCK` is re-entrant — so the symptom lands
	 * on whichever *other* request wants that window next, three seconds later,
	 * as a refusal nobody can reproduce.
	 *
	 * @return void
	 */
	public function test_the_lock_is_released_when_the_claim_is_done(): void {
		global $wpdb;

		$placement = $this->placement();
		$claim     = $this->claim( $placement, 10, 1000 );
		$lock      = $this->lock( $placement );

		$this->assertGreaterThan( 0, (int) $this->reservations->claim( $claim )['id'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Asserting the advisory lock is not still held.
		$holder = $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) );

		$this->assertNull( $holder, 'The claim finished still holding its lock.' );
	}

	public function test_failed_capacity_read_refuses_the_claim(): void {
		global $wpdb;

		$placement = $this->placement();
		$claim     = $this->claim( $placement, 10, 1000 );
		$table     = $this->reservations->table_name();
		$fail      = static fn ( string $query ): string => str_contains( $query, 'SELECT placement_id, window_start, window_end, quantity, daily' ) && str_contains( $query, $table ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old       = $wpdb->suppress_errors( true );

		try {
			$this->assertSame( 'read', $this->reservations->claim( $claim )['refused'] );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( 0, $this->reservations->committed( $placement, Opportunity::PAGE, $claim['from'], $claim['to'] ) );
		$this->assertGreaterThan( 0, $this->reservations->claim( $claim )['id'] );
	}

	public function test_a_booking_within_capacity_is_held(): void {
		$placement = $this->placement();

		$result = $this->reservations->claim( $this->claim( $placement, 4000, 10000 ) );

		$this->assertGreaterThan( 0, $result['id'] );
		$this->assertSame( '', $result['refused'] );

		$row = $this->reservations->find( $result['id'] );

		$this->assertIsArray( $row );
		$this->assertSame( Reservation_Rules::HELD, $row['status'] );
		$this->assertSame( 4000, $row['quantity'] );
		$this->assertSame(
			3,
			$row['forecast_version'],
			'An override has to be able to name the figure it overrode, and a reservation that cannot say which forecast it was checked against makes that impossible to reconstruct.'
		);
	}

	public function test_a_hold_consumes_capacity_against_the_next_booking(): void {
		$placement = $this->placement();

		$this->reservations->claim( $this->claim( $placement, 7000, 10000 ) );

		$second = $this->reservations->claim( $this->claim( $placement, 4000, 10000 ) );

		$this->assertSame( 0, $second['id'] );
		$this->assertSame(
			'capacity',
			$second['refused'],
			'A hold that consumed nothing would let the same inventory be promised to everybody who asked, and the shortfall would appear only when the window ran.'
		);
		$this->assertSame( 7000, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-01', '2026-04-30' ) );
	}

	public function test_a_booking_that_exactly_fills_the_window_is_allowed(): void {
		$placement = $this->placement();

		$this->reservations->claim( $this->claim( $placement, 6000, 10000 ) );

		$second = $this->reservations->claim( $this->claim( $placement, 4000, 10000 ) );

		$this->assertGreaterThan(
			0,
			$second['id'],
			'Selling the last of the inventory is a sale, not an oversell. An off-by-one here leaves a placement permanently one opportunity short of bookable.'
		);
	}

	public function test_releasing_returns_the_inventory_to_the_pool(): void {
		$placement = $this->placement();

		$first = $this->reservations->claim( $this->claim( $placement, 9000, 10000 ) );

		$this->assertTrue( $this->reservations->move( $first['id'], Reservation_Rules::HELD, Reservation_Rules::RELEASED ) );
		$this->assertSame(
			0,
			$this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-01', '2026-04-30' ),
			'Capacity that never comes back ratchets downward with every cancelled booking until the placement refuses everything.'
		);

		$second = $this->reservations->claim( $this->claim( $placement, 9000, 10000 ) );

		$this->assertGreaterThan( 0, $second['id'] );
	}

	public function test_a_confirmation_still_consumes_capacity(): void {
		$placement = $this->placement();

		$first = $this->reservations->claim( $this->claim( $placement, 9000, 10000 ) );

		$this->assertTrue( $this->reservations->move( $first['id'], Reservation_Rules::HELD, Reservation_Rules::CONFIRMED ) );
		$this->assertSame( 9000, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-01', '2026-04-30' ) );
	}

	public function test_a_status_change_the_rules_refuse_does_not_reach_the_table(): void {
		$placement = $this->placement();

		$first = $this->reservations->claim( $this->claim( $placement, 100, 10000 ) );

		$this->reservations->move( $first['id'], Reservation_Rules::HELD, Reservation_Rules::CONFIRMED );

		$this->assertFalse(
			$this->reservations->move( $first['id'], Reservation_Rules::CONFIRMED, Reservation_Rules::HELD ),
			'Letting a commitment decay into a hold would have a publisher believe inventory was spoken for when nobody had committed to it.'
		);

		$row = $this->reservations->find( $first['id'] );

		$this->assertIsArray( $row );
		$this->assertSame( Reservation_Rules::CONFIRMED, $row['status'] );
	}

	public function test_a_move_from_the_wrong_status_changes_nothing(): void {
		$placement = $this->placement();

		$first = $this->reservations->claim( $this->claim( $placement, 100, 10000 ) );

		$this->reservations->move( $first['id'], Reservation_Rules::HELD, Reservation_Rules::CONFIRMED );

		$this->assertFalse(
			$this->reservations->move( $first['id'], Reservation_Rules::HELD, Reservation_Rules::RELEASED ),
			'Reading the status, deciding, and then writing would let two requests both see held and both act — releasing a reservation somebody else had just confirmed.'
		);

		$row = $this->reservations->find( $first['id'] );

		$this->assertIsArray( $row );
		$this->assertSame( Reservation_Rules::CONFIRMED, $row['status'] );
	}

	public function test_a_different_window_is_different_inventory(): void {
		$placement = $this->placement();

		$this->reservations->claim( $this->claim( $placement, 10000, 10000 ) );

		$may = $this->reservations->claim(
			$this->claim(
				$placement,
				10000,
				10000,
				array(
					'from' => '2026-05-01',
					'to'   => '2026-05-31',
				)
			)
		);

		$this->assertGreaterThan(
			0,
			$may['id'],
			'April being sold out says nothing about May, and a check that ignored the window would make a placement sellable exactly once.'
		);
	}

	public function test_a_refresh_booking_does_not_consume_page_inventory(): void {
		$placement = $this->placement();

		$this->reservations->claim( $this->claim( $placement, 10000, 10000, array( 'opportunity' => Opportunity::REFRESH ) ) );

		$page = $this->reservations->claim( $this->claim( $placement, 10000, 10000 ) );

		$this->assertGreaterThan(
			0,
			$page['id'],
			'Page and refresh are separate inventory, and summing them would make selling one kind exhaust the other.'
		);

		// Ten thousand of each, not twenty thousand of one pool.
		$this->assertSame( 10000, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-01', '2026-04-30' ) );
		$this->assertSame( 10000, $this->reservations->committed( $placement, Opportunity::REFRESH, '2026-04-01', '2026-04-30' ) );
	}

	public function test_another_placement_is_not_this_ones_inventory(): void {
		$busy = $this->placement();
		$free = $this->placement();

		$this->reservations->claim( $this->claim( $busy, 10000, 10000 ) );

		$this->assertSame( 0, $this->reservations->committed( $free, Opportunity::PAGE, '2026-04-01', '2026-04-30' ) );
	}

	public function test_a_claim_for_nothing_is_refused(): void {
		$result = $this->reservations->claim( $this->claim( $this->placement(), 0, 10000 ) );

		$this->assertSame( 0, $result['id'] );
		$this->assertSame( 'quantity', $result['refused'] );
	}

	public function test_a_reversed_window_is_refused(): void {
		$result = $this->reservations->claim(
			$this->claim(
				$this->placement(),
				100,
				10000,
				array(
					'from' => '2026-04-30',
					'to'   => '2026-04-01',
				)
			)
		);

		$this->assertSame( 0, $result['id'] );
		$this->assertSame( 'window', $result['refused'] );
	}

	public function test_a_day_that_never_happened_is_refused(): void {
		/*
		 * The repositories used to check the *shape* of a date with a regex,
		 * which accepts the thirtieth of February. A claim carrying one ran a
		 * query that matched nothing and reported no problem, so the booking
		 * silently did not exist — indistinguishable from a placement with no
		 * inventory. `Domain\Utc_Day` is now the single reading and it parses.
		 */
		$result = $this->reservations->claim(
			$this->claim(
				$this->placement(),
				100,
				10000,
				array(
					'from' => '2026-02-30',
					'to'   => '2026-03-15',
				)
			)
		);

		$this->assertSame( 0, $result['id'] );
		$this->assertSame( 'window', $result['refused'] );
	}

	public function test_an_unknown_opportunity_is_refused(): void {
		$result = $this->reservations->claim( $this->claim( $this->placement(), 100, 10000, array( 'opportunity' => 'invented' ) ) );

		$this->assertSame( 0, $result['id'] );
		$this->assertSame( 'unknown_placement', $result['refused'] );
	}

	public function test_a_placement_with_no_forecast_can_book_nothing(): void {
		$result = $this->reservations->claim( $this->claim( $this->placement(), 1, 0 ) );

		$this->assertSame(
			0,
			$result['id'],
			'A placement nobody has measured has no capacity to sell, and treating unknown as unlimited is how an oversell starts.'
		);
		$this->assertSame( 'capacity', $result['refused'] );
	}

	public function test_expiry_takes_abandoned_holds_and_leaves_commitments(): void {
		$placement = $this->placement();

		$held      = $this->reservations->claim( $this->claim( $placement, 100, 10000 ) );
		$confirmed = $this->reservations->claim( $this->claim( $placement, 100, 10000 ) );

		$this->reservations->move( $confirmed['id'], Reservation_Rules::HELD, Reservation_Rules::CONFIRMED );

		$expired = $this->reservations->expire_through( '2026-06-01', 50 );

		$this->assertSame( 1, $expired );

		$after_held = $this->reservations->find( $held['id'] );
		$after_conf = $this->reservations->find( $confirmed['id'] );

		$this->assertIsArray( $after_held );
		$this->assertIsArray( $after_conf );
		$this->assertSame( Reservation_Rules::EXPIRED, $after_held['status'] );
		$this->assertSame(
			Reservation_Rules::CONFIRMED,
			$after_conf['status'],
			'A confirmed reservation whose window ended is a delivered booking. Expiring it rewrites history into a claim nobody honoured.'
		);
	}

	/**
	 * The daily forecast job expires lapsed holds.
	 *
	 * `expire_through()` had no production caller, so a hold nobody confirmed
	 * stayed `held` for good after its window ended.
	 */
	public function test_the_daily_job_expires_holds_whose_window_has_passed(): void {
		$placement = $this->placement();
		$day       = static fn ( int $offset ): string => gmdate( 'Y-m-d', time() + ( $offset * DAY_IN_SECONDS ) );

		$past    = array(
			'from' => $day( -40 ),
			'to'   => $day( -10 ),
		);
		$current = array(
			'from' => $day( -1 ),
			'to'   => $day( 20 ),
		);

		$lapsed = $this->reservations->claim( $this->claim( $placement, 100, 10000, $past ) );
		$live   = $this->reservations->claim( $this->claim( $placement, 100, 10000, $current ) );

		Plugin::instance()->container()->get( Forecast_Scheduler::class )->run();

		$this->assertSame( Reservation_Rules::EXPIRED, $this->reservations->find( $lapsed['id'] )['status'] ?? null );
		$this->assertSame( Reservation_Rules::HELD, $this->reservations->find( $live['id'] )['status'] ?? null, 'A hold still inside its window was expired.' );
	}

	public function test_expiry_leaves_a_window_that_has_not_passed(): void {
		$placement = $this->placement();
		$held      = $this->reservations->claim( $this->claim( $placement, 100, 10000 ) );

		$this->assertSame( 0, $this->reservations->expire_through( '2026-04-15', 50 ) );

		$row = $this->reservations->find( $held['id'] );

		$this->assertIsArray( $row );
		$this->assertSame( Reservation_Rules::HELD, $row['status'] );
	}

	public function test_reservations_are_listed_by_organization(): void {
		$placement = $this->placement();

		$this->reservations->claim( $this->claim( $placement, 100, 10000 ) );
		$this->reservations->claim( $this->claim( $placement, 100, 10000, array( 'org' => 99 ) ) );

		$mine = $this->reservations->for_org( 22 );

		$this->assertCount( 1, $mine );
		$this->assertSame( 22, $mine[0]['org_id'] );
		$this->assertSame( array(), $this->reservations->for_org( 12345 ) );
	}

	/**
	 * **Overlapping windows share the days they overlap on.**
	 *
	 * The defect day-level plans fixed: commitments were summed over the
	 * exact window only, so a booking for April 15 to May 15 never saw one for
	 * April and the second half of April was sold twice.
	 */
	public function test_an_overlapping_window_is_refused_on_the_days_it_shares(): void {
		$placement = $this->placement();
		$april     = $this->claim( $placement, 3000, 3000 );

		$this->assertGreaterThan( 0, $this->reservations->claim( $april )['id'] );

		$overlap = $this->reservations->claim(
			$this->claim(
				$placement,
				310,
				3100,
				array(
					'from' => '2026-04-15',
					'to'   => '2026-05-15',
				)
			)
		);

		$this->assertSame( 0, $overlap['id'], 'April 15 to 30 are already full.' );
		$this->assertSame( 'capacity', $overlap['refused'] );

		$this->assertSame(
			array(
				'2026-04-29' => 100,
				'2026-04-30' => 100,
				'2026-05-01' => 0,
			),
			$this->reservations->committed_days( $placement, Opportunity::PAGE, '2026-04-29', '2026-05-01' )
		);
		$this->assertSame( 300, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-10', '2026-04-12' ), 'A window counts the share of a booking that falls inside it, not the whole booking.' );
	}

	public function test_a_day_the_claim_puts_nothing_on_does_not_refuse_it(): void {
		$placement = $this->placement();

		// April 30 is taken, and the forecast below has no room left on it.
		$this->reservations->claim(
			$this->claim(
				$placement,
				100,
				100,
				array(
					'from' => '2026-04-30',
					'to'   => '2026-04-30',
				)
			)
		);

		$early = $this->claim( $placement, 10, 3000 );
		$days  = array_keys( $early['daily'] );

		$early['daily']                  = array_fill_keys( $days, 0 );
		$early['daily']['2026-04-01']    = 10;
		$early['capacity']['2026-04-30'] = 0;

		$this->assertGreaterThan( 0, $this->reservations->claim( $early )['id'], 'Nothing of this booking lands on the 30th, so that day being over is not its concern.' );

		$early['daily']['2026-04-01'] = 9;
		$early['daily']['2026-04-30'] = 1;

		$this->assertSame( 'capacity', $this->reservations->claim( $early )['refused'], 'One more on the 30th is.' );
	}

	public function test_a_reservation_without_a_plan_counts_in_full_on_each_of_its_days(): void {
		global $wpdb;

		$placement = $this->placement();
		$id        = (int) $this->reservations->claim( $this->claim( $placement, 300, 3000 ) )['id'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A reservation as stored before plans existed.
		$wpdb->update( $this->reservations->table_name(), array( 'daily' => null ), array( 'id' => $id ) );

		$this->assertSame(
			array(
				'2026-04-01' => 300,
				'2026-04-02' => 300,
			),
			$this->reservations->committed_days( $placement, Opportunity::PAGE, '2026-04-01', '2026-04-02' ),
			'Where an unplanned booking falls is unknown, and any one day could carry all of it.'
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A plan that no longer adds up to its row.
		$wpdb->update( $this->reservations->table_name(), array( 'daily' => '[1,2,3]' ), array( 'id' => $id ) );

		$this->assertSame( 300, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-07', '2026-04-07' ), 'A plan that does not describe its row is no plan.' );
	}

	public function test_a_plan_is_stored_once_for_a_reservation_that_has_none(): void {
		global $wpdb;

		$placement = $this->placement();
		$id        = (int) $this->reservations->claim( $this->claim( $placement, 30, 3000 ) )['id'];
		$days      = Daily_Figures::days( '2026-04-01', '2026-04-30' ) ?? array();
		$front     = Reservation_Plan::split( 30, $days, Reservation_Plan::FRONT, null );

		$this->assertFalse( $this->reservations->store_plan( $id, $front ), 'A reservation with a usable plan keeps it; a plan is written with its claim.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A reservation as stored before plans existed.
		$wpdb->update( $this->reservations->table_name(), array( 'daily' => null ), array( 'id' => $id ) );

		$page = $this->reservations->planning_page( 0, '2026-04-01' );

		$this->assertNotNull( $page );
		$this->assertSame( array( $id ), array_column( $page, 'id' ) );
		$this->assertFalse( $page[0]['planned'] );
		$this->assertSame( array(), $this->reservations->planning_page( 0, '2026-05-01' ), 'A window already over is left out.' );

		$this->assertFalse( $this->reservations->store_plan( $id, array( '2026-04-01' => 30 ) ), 'A plan must cover every day of the window.' );
		$this->assertFalse( $this->reservations->store_plan( $id, array_fill_keys( $days, 2 ) ), 'A plan must add up to the quantity.' );
		$this->assertTrue( $this->reservations->store_plan( $id, $front ) );

		$this->assertSame( 30, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-01', '2026-04-01' ) );
		$this->assertSame( 0, $this->reservations->committed( $placement, Opportunity::PAGE, '2026-04-02', '2026-04-30' ) );
		$this->assertTrue( ( $this->reservations->planning_page( 0, '2026-04-01' ) ?? array() )[0]['planned'] );
	}

	public function test_a_campaign_can_be_left_out_of_what_is_taken(): void {
		$placement = $this->placement();

		$this->reservations->claim( $this->claim( $placement, 300, 3000 ) );
		$this->reservations->claim( $this->claim( $placement, 600, 3000, array( 'campaign' => 12 ) ) );

		$this->assertSame( 30, ( $this->reservations->committed_days_by_placement( array( $placement ), Opportunity::PAGE, '2026-04-01', '2026-04-01' ) ?? array() )[ $placement ]['2026-04-01'] );
		$this->assertSame(
			20,
			( $this->reservations->committed_days_by_placement( array( $placement ), Opportunity::PAGE, '2026-04-01', '2026-04-01', true, 11 ) ?? array() )[ $placement ]['2026-04-01'],
			'A campaign moving its own dates is not competing with itself.'
		);
	}

	public function test_the_container_supplies_the_ledger(): void {
		$this->assertInstanceOf(
			Reservation_Repository::class,
			Plugin::instance()->container()->get( Reservation_Repository::class )
		);
	}
}
