<?php
/**
 * The schedule calendar's marks, from the stored forecast and bookings.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Forecast_Data;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Calendar_Marks;
use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Supply_Forecast;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Calendar_View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Tests\Even_Claim;
use WP_UnitTestCase;

/**
 * The real writers on one side and the marks on the other, so a mark can
 * only come from figures the booking and forecasting code actually stored.
 * The site runs on UTC here, so a local day is one UTC day; the zone
 * arithmetic is `CalendarMarksTest`'s.
 */
final class CalendarViewDataTest extends WP_UnitTestCase {

	/**
	 * Under test.
	 *
	 * @var Calendar_View_Data
	 */
	private Calendar_View_Data $calendar;

	/**
	 * Stored forecasts.
	 *
	 * @var Forecast_Repository
	 */
	private Forecast_Repository $forecasts;

	/**
	 * Stored bookings.
	 *
	 * @var Reservation_Repository
	 */
	private Reservation_Repository $reservations;

	/**
	 * The window the scheduler snapshots.
	 *
	 * @var array{from: string, to: string}
	 */
	private array $window;

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install();

		$container          = Plugin::instance()->container();
		$this->calendar     = $container->get( Calendar_View_Data::class );
		$this->forecasts    = $container->get( Forecast_Repository::class );
		$this->reservations = $container->get( Reservation_Repository::class );
		$this->window       = $container->get( Forecast_Data::class )->default_window();

		$this->forecasts->install_table();
		$this->reservations->install_table();

		update_option( 'timezone_string', 'UTC' );
	}

	public function tear_down(): void {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/**
	 * An active placement.
	 *
	 * @return int
	 */
	private function placement(): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_name'   => 'slot-' . wp_generate_password( 8, false ),
			)
		);

		update_post_meta( $id, Placement_Repository::META_IS_ACTIVE, 1 );

		return $id;
	}

	/**
	 * A snapshot of a window with the same supply every day.
	 *
	 * @param int        $placement Placement.
	 * @param int        $each      Supply a day.
	 * @param array|null $window    The window, or null for the scheduler's.
	 */
	private function forecast( int $placement, int $each, ?array $window = null ): void {
		$window = $window ?? $this->window;
		$days   = Daily_Figures::days( $window['from'], $window['to'] ) ?? array();

		$this->assertGreaterThan(
			0,
			$this->forecasts->record(
				$placement,
				Opportunity::PAGE,
				$window['from'],
				$window['to'],
				array(
					'estimate'      => $each * count( $days ),
					'optimistic'    => $each * count( $days ),
					'confidence'    => Supply_Forecast::CONFIDENCE_HIGH,
					'days_observed' => 90,
					'days_forecast' => count( $days ),
					'daily'         => array_fill_keys( $days, $each ),
				)
			)
		);
	}

	/**
	 * Books one day in full.
	 *
	 * @param int    $placement Placement.
	 * @param string $day       UTC day.
	 * @param int    $quantity  Quantity.
	 * @param int    $campaign  Campaign it is for.
	 */
	private function book( int $placement, string $day, int $quantity, int $campaign = 31 ): void {
		$result = $this->reservations->claim(
			Even_Claim::of(
				array(
					'placement'        => $placement,
					'opportunity'      => Opportunity::PAGE,
					'from'             => $day,
					'to'               => $day,
					'campaign'         => $campaign,
					'org'              => 32,
					'quantity'         => $quantity,
					'capacity'         => $quantity,
					'forecast_version' => 1,
				)
			)
		);

		$this->assertSame( '', $result['refused'] );
	}

	/**
	 * A day of the window.
	 *
	 * @param int $offset Days after its first.
	 */
	private function day( int $offset ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $this->window['from'] . ' 00:00:00 UTC' ) + $offset * DAY_IN_SECONDS );
	}

	public function test_a_full_day_is_sold_out_and_a_partly_full_one_limited(): void {
		$left  = $this->placement();
		$right = $this->placement();

		$this->forecast( $left, 100 );
		$this->forecast( $right, 100 );
		$this->book( $left, $this->day( 2 ), 100 );
		$this->book( $right, $this->day( 2 ), 100 );
		$this->book( $left, $this->day( 5 ), 100 );
		$this->book( $right, $this->day( 6 ), 99 );

		$marks = $this->calendar->marks(
			array(
				7 => array( $left, $right ),
				8 => array( $right ),
			),
			0
		);

		$this->assertSame(
			array(
				$this->day( 2 ) => Calendar_Marks::SOLD,
				$this->day( 5 ) => Calendar_Marks::LIMITED,
			),
			$marks[7],
			'The 6th has one opportunity left on the right, which is room.'
		);
		$this->assertSame( array( $this->day( 2 ) => Calendar_Marks::SOLD ), $marks[8] );
	}

	public function test_nothing_is_marked_without_a_forecast(): void {
		$placement = $this->placement();

		$this->book( $placement, $this->day( 2 ), 100 );

		$this->assertSame( array(), $this->calendar->marks( array( 7 => array( $placement ) ), 0 ), 'Bookings with no forecast beside them are not a sold-out day.' );
	}

	public function test_the_campaign_being_scheduled_does_not_crowd_itself_out(): void {
		$placement = $this->placement();

		$this->forecast( $placement, 100 );
		$this->book( $placement, $this->day( 3 ), 100, 41 );

		$this->assertSame( array( $this->day( 3 ) => Calendar_Marks::SOLD ), $this->calendar->marks( array( 'current' => array( $placement ) ), 0 )['current'] );
		$this->assertSame( array(), $this->calendar->marks( array( 'current' => array( $placement ) ), 41 )['current'], 'Campaign 41 holds that day; it is not taken from campaign 41.' );
	}

	public function test_yesterdays_snapshot_serves_until_todays_has_run_and_older_ones_do_not(): void {
		global $wpdb;

		$placement = $this->placement();
		$before    = array(
			'from' => gmdate( 'Y-m-d', (int) strtotime( $this->window['from'] . ' UTC' ) - DAY_IN_SECONDS ),
			'to'   => gmdate( 'Y-m-d', (int) strtotime( $this->window['to'] . ' UTC' ) - DAY_IN_SECONDS ),
		);

		$this->forecast( $placement, 100, $before );
		$this->book( $placement, $this->day( 1 ), 100 );

		$this->assertSame( array( $this->day( 1 ) => Calendar_Marks::SOLD ), $this->calendar->marks( array( 7 => array( $placement ) ), 0 )[7] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ageing the snapshot past what the calendar will use.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET made_at = %s', $this->forecasts->table_name(), gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ) );

		$this->assertSame( array(), $this->calendar->marks( array( 7 => array( $placement ) ), 0 ), 'A forecast three days old is not a basis for telling an advertiser a day is gone.' );
	}

	public function test_a_failed_read_marks_nothing(): void {
		global $wpdb;

		$placement = $this->placement();

		$this->forecast( $placement, 100 );
		$this->book( $placement, $this->day( 2 ), 100 );

		$table = $this->reservations->table_name();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'SELECT placement_id, window_start, window_end, quantity, daily' ) && str_contains( $query, $table ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		$old   = $wpdb->suppress_errors( true );

		add_filter( 'query', $fail );

		try {
			$this->assertSame( array(), $this->calendar->marks( array( 7 => array( $placement ) ), 0 ), 'A read that failed is not a day with nothing booked, and not a sold-out one either.' );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}
	}
}
