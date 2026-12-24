<?php
/**
 * The advertiser's calendar marks a day only from figures it has.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Calendar_Marks;
use PHPUnit\Framework\TestCase;

/**
 * The negative cases matter most: a day with no forecast, or a placement with
 * room, must never read as sold out.
 */
final class CalendarMarksTest extends TestCase {

	public function test_a_local_day_is_every_utc_day_it_touches(): void {
		$this->assertSame( array( '2027-01-10' ), Calendar_Marks::utc_days( '2027-01-10', new \DateTimeZone( 'UTC' ) ) );
		$this->assertSame( array( '2027-01-10', '2027-01-11' ), Calendar_Marks::utc_days( '2027-01-10', new \DateTimeZone( 'America/Denver' ) ), 'West of Greenwich a day ends on the next UTC day.' );
		$this->assertSame( array( '2027-01-09', '2027-01-10' ), Calendar_Marks::utc_days( '2027-01-10', new \DateTimeZone( 'Asia/Tokyo' ) ), 'East of it a day starts on the one before.' );
		$this->assertSame( array( '2027-01-09', '2027-01-10' ), Calendar_Marks::utc_days( '2027-01-10', new \DateTimeZone( 'Asia/Kolkata' ) ) );
	}

	public function test_a_daylight_saving_day_is_read_from_the_zone(): void {
		$denver = new \DateTimeZone( 'America/Denver' );

		// March 14, 2027 is 23 hours long in Denver: 07:00 UTC to 05:59:59 UTC the next day.
		$this->assertSame( array( '2027-03-14', '2027-03-15' ), Calendar_Marks::utc_days( '2027-03-14', $denver ) );

		// November 7, 2027 is 25 hours long: 06:00 UTC to 06:59:59 UTC the next day.
		$this->assertSame( array( '2027-11-07', '2027-11-08' ), Calendar_Marks::utc_days( '2027-11-07', $denver ) );

		// The Azores change at midnight: March 28, 2027 has no 00:00 and runs 01:00 to 23:59:59, all UTC.
		$this->assertSame( array( '2027-03-28' ), Calendar_Marks::utc_days( '2027-03-28', new \DateTimeZone( 'Atlantic/Azores' ) ), 'A day added to a start that slipped to 01:00 runs an hour into the next UTC day.' );

		// And on October 31 midnight happens twice; the day runs from the first to 00:59:59 UTC the next day.
		$this->assertSame( array( '2027-10-31', '2027-11-01' ), Calendar_Marks::utc_days( '2027-10-31', new \DateTimeZone( 'Atlantic/Azores' ) ) );

		// London on its spring change runs 00:00 GMT to 22:59:59 UTC, one UTC day.
		$this->assertSame( array( '2027-03-28' ), Calendar_Marks::utc_days( '2027-03-28', new \DateTimeZone( 'Europe/London' ) ) );
	}

	public function test_a_day_that_is_not_one_touches_nothing(): void {
		$this->assertSame( array(), Calendar_Marks::utc_days( '2027-02-30', new \DateTimeZone( 'UTC' ) ) );
		$this->assertSame( array(), Calendar_Marks::utc_days( 'tomorrow', new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_a_placement_is_full_when_any_day_has_no_room(): void {
		$days = array( '2027-01-10', '2027-01-11' );

		$this->assertTrue(
			Calendar_Marks::full(
				$days,
				array(
					'2027-01-10' => 100,
					'2027-01-11' => 100,
				),
				array( '2027-01-11' => 100 )
			)
		);
		$this->assertTrue(
			Calendar_Marks::full(
				$days,
				array(
					'2027-01-10' => 100,
					'2027-01-11' => 50,
				),
				array( '2027-01-11' => 80 )
			),
			'Oversold is full.'
		);
		$this->assertTrue( Calendar_Marks::full( $days, array( '2027-01-11' => 0 ), array() ), 'A known full day decides it even beside an unknown one.' );
	}

	public function test_a_placement_with_room_is_not_full_and_one_without_a_forecast_is_unknown(): void {
		$days = array( '2027-01-10', '2027-01-11' );

		$this->assertFalse(
			Calendar_Marks::full(
				$days,
				array(
					'2027-01-10' => 100,
					'2027-01-11' => 100,
				),
				array( '2027-01-11' => 99 )
			),
			'One opportunity left is room.'
		);
		$this->assertNull( Calendar_Marks::full( $days, array( '2027-01-10' => 100 ), array() ), 'Room on one day and no forecast on the other is not known.' );
		$this->assertNull( Calendar_Marks::full( $days, array(), array( '2027-01-10' => 1000 ) ), 'Bookings without a forecast say nothing about room.' );
		$this->assertNull( Calendar_Marks::full( array(), array(), array() ) );
	}

	public function test_a_package_is_sold_out_only_when_every_placement_is_full(): void {
		$this->assertSame( Calendar_Marks::SOLD, Calendar_Marks::mark( array( true, true ) ) );
		$this->assertSame( Calendar_Marks::LIMITED, Calendar_Marks::mark( array( true, false ) ) );
		$this->assertSame( Calendar_Marks::LIMITED, Calendar_Marks::mark( array( true, null ) ), 'An unknown placement is not counted as full.' );
		$this->assertNull( Calendar_Marks::mark( array( false, null ) ) );
		$this->assertNull( Calendar_Marks::mark( array( null, null ) ), 'No forecast, no mark.' );
		$this->assertNull( Calendar_Marks::mark( array() ) );
	}

	public function test_a_package_is_marked_on_the_local_days_its_figures_support(): void {
		$denver    = new \DateTimeZone( 'America/Denver' );
		$capacity  = array(
			1 => array(
				'2027-03-13' => 100,
				'2027-03-14' => 100,
				'2027-03-15' => 100,
			),
			2 => array(
				'2027-03-13' => 100,
				'2027-03-14' => 100,
				'2027-03-15' => 100,
			),
		);
		$committed = array(
			1 => array( '2027-03-15' => 100 ),
			2 => array( '2027-03-15' => 100 ),
		);

		$marks = Calendar_Marks::for_package( array( 1, 2 ), $capacity, $committed, array( '2027-03-12', '2027-03-13', '2027-03-14', '2027-03-15' ), $denver );

		$this->assertSame(
			array(
				'2027-03-14' => Calendar_Marks::SOLD,
				'2027-03-15' => Calendar_Marks::SOLD,
			),
			$marks,
			'The local 14th, the short daylight-saving day, ends on the full UTC 15th. The 12th begins before the forecast and the 13th has room.'
		);

		$this->assertSame(
			array( '2027-03-14' => Calendar_Marks::LIMITED ),
			Calendar_Marks::for_package( array( 1, 3 ), $capacity, $committed, array( '2027-03-14' ), $denver ),
			'Placement 3 has no forecast, so the package is limited, not sold out.'
		);

		$this->assertSame( array(), Calendar_Marks::for_package( array(), $capacity, $committed, array( '2027-03-14' ), $denver ) );
	}
}
