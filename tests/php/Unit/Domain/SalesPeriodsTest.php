<?php
/**
 * The dashboard's months are the site's months, and they tile.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Sales_Periods;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * A payment at the end of a local month must not land in the next one, and no
 * instant may fall between two months or into both.
 */
final class SalesPeriodsTest extends TestCase {

	public function test_the_current_month_is_the_sites_and_comes_first(): void {
		// 22:00 on 31 December in New York is already 1 January in UTC.
		$periods = Sales_Periods::months( gmmktime( 3, 0, 0, 1, 1, 2027 ), new DateTimeZone( 'America/New_York' ), 3 );

		$this->assertSame( array( '2026-12', '2026-11', '2026-10' ), array_column( $periods, 'key' ) );
		$this->assertSame( gmmktime( 5, 0, 0, 12, 1, 2026 ), $periods[0]['from'] );
		$this->assertSame( gmmktime( 5, 0, 0, 1, 1, 2027 ), $periods[0]['to'], 'The current month runs to the start of the next.' );
	}

	public function test_months_tile_with_no_gap_or_overlap_across_a_year_of_clock_changes(): void {
		$periods = Sales_Periods::months( gmmktime( 12, 0, 0, 6, 15, 2027 ), new DateTimeZone( 'Europe/London' ) );

		$this->assertCount( Sales_Periods::MONTHS, $periods );

		$last = count( $periods ) - 1;

		for ( $i = 0; $i < $last; $i++ ) {
			$this->assertSame( $periods[ $i + 1 ]['to'], $periods[ $i ]['from'], 'Month ' . $periods[ $i ]['key'] . ' starts where the one before ends.' );
			$this->assertLessThan( $periods[ $i ]['to'], $periods[ $i ]['from'] );
		}

		$keyed = array_column( $periods, null, 'key' );

		// Summer time begins on 28 March 2027, so April starts an hour earlier in UTC.
		$this->assertSame( gmmktime( 0, 0, 0, 3, 1, 2027 ), $keyed['2027-03']['from'] );
		$this->assertSame( gmmktime( 23, 0, 0, 3, 31, 2027 ), $keyed['2027-04']['from'] );
		$this->assertSame( '2026-07', $periods[ Sales_Periods::MONTHS - 1 ]['key'] );
	}

	public function test_a_first_whose_midnight_does_not_exist_starts_at_the_first_hour_that_does(): void {
		// Paraguay moved its clocks from 00:00 to 01:00 on 1 October 2017.
		$periods = Sales_Periods::months( gmmktime( 12, 0, 0, 10, 10, 2017 ), new DateTimeZone( 'America/Asuncion' ), 2 );

		$this->assertSame( array( '2017-10', '2017-09' ), array_column( $periods, 'key' ) );
		$this->assertSame( gmmktime( 4, 0, 0, 10, 1, 2017 ), $periods[0]['from'] );
		$this->assertSame( $periods[0]['from'], $periods[1]['to'] );
	}

	public function test_there_is_always_at_least_one_month_and_a_span_covers_them_all(): void {
		$one = Sales_Periods::months( gmmktime( 0, 0, 0, 2, 10, 2027 ), new DateTimeZone( 'UTC' ), 0 );

		$this->assertCount( 1, $one );
		$this->assertSame(
			array(
				'from' => gmmktime( 0, 0, 0, 2, 1, 2027 ),
				'to'   => gmmktime( 0, 0, 0, 3, 1, 2027 ),
			),
			Sales_Periods::span( $one )
		);

		$year = Sales_Periods::months( gmmktime( 0, 0, 0, 2, 10, 2027 ), new DateTimeZone( 'UTC' ) );

		$this->assertSame(
			array(
				'from' => gmmktime( 0, 0, 0, 3, 1, 2026 ),
				'to'   => gmmktime( 0, 0, 0, 3, 1, 2027 ),
			),
			Sales_Periods::span( $year )
		);
	}
}
