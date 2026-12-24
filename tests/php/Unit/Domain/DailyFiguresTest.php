<?php
/**
 * A stored per-day breakdown is used only while it still describes its row.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Daily_Figures;
use PHPUnit\Framework\TestCase;

/**
 * Covers the window, the test and the stored form. A breakdown that is read
 * but no longer adds up would move opportunities between days that nobody
 * booked there.
 */
final class DailyFiguresTest extends TestCase {

	private const DAYS = array( '2027-03-13', '2027-03-14', '2027-03-15' );

	public function test_a_window_lists_every_day(): void {
		$this->assertSame( self::DAYS, Daily_Figures::days( '2027-03-13', '2027-03-15' ) );
		$this->assertSame( array( '2027-03-13' ), Daily_Figures::days( '2027-03-13', '2027-03-13' ) );
	}

	public function test_a_window_that_cannot_be_broken_down_is_null(): void {
		$this->assertNull( Daily_Figures::days( '2027-03-15', '2027-03-13' ), 'reversed' );
		$this->assertNull( Daily_Figures::days( '2027-02-30', '2027-03-13' ), 'no such day' );
		$this->assertNull( Daily_Figures::days( '2027-01-01', '2028-01-02' ), 'longer than the forecast is allowed' );
	}

	public function test_figures_describe_a_window_only_when_they_fit_it_exactly(): void {
		$good = array_combine( self::DAYS, array( 1, 2, 3 ) );

		$this->assertTrue( Daily_Figures::describes( $good, self::DAYS, 6 ) );
		$this->assertTrue( Daily_Figures::describes( array_combine( self::DAYS, array( 0, 0, 0 ) ), self::DAYS, 0 ), 'Zero on every day is a figure.' );

		$this->assertFalse( Daily_Figures::describes( $good, self::DAYS, 7 ), 'a different total' );
		$this->assertFalse( Daily_Figures::describes( array_reverse( $good, true ), self::DAYS, 6 ), 'days out of order' );
		$this->assertFalse( Daily_Figures::describes( array_slice( $good, 0, 2, true ), self::DAYS, 3 ), 'a day missing' );
		$this->assertFalse( Daily_Figures::describes( array_combine( self::DAYS, array( 4, 3, -1 ) ), self::DAYS, 6 ), 'a negative day' );
		$this->assertFalse( Daily_Figures::describes( array_combine( self::DAYS, array( 1, 2, 3.0 ) ), self::DAYS, 6 ), 'not whole numbers' );
		$this->assertFalse( Daily_Figures::describes( array_combine( self::DAYS, array( 1, 2, '3' ) ), self::DAYS, 6 ), 'not numbers at all' );
		$this->assertFalse( Daily_Figures::describes( array(), array(), 0 ), 'nothing' );
		$this->assertFalse( Daily_Figures::describes( '1,2,3', self::DAYS, 6 ), 'not a list' );
	}

	public function test_the_stored_form_reads_back(): void {
		$figures = array_combine( self::DAYS, array( 10, 0, 5 ) );
		$stored  = Daily_Figures::encode( $figures );

		$this->assertSame( '[10,0,5]', $stored );
		$this->assertSame( $figures, Daily_Figures::decode( $stored, self::DAYS, 15 ) );
	}

	public function test_a_stored_form_that_no_longer_describes_its_row_reads_as_null(): void {
		$this->assertNull( Daily_Figures::decode( '[10,0,5]', self::DAYS, 16 ), 'the total changed' );
		$this->assertNull( Daily_Figures::decode( '[10,5]', self::DAYS, 15 ), 'the window changed' );
		$this->assertNull( Daily_Figures::decode( '{"a":10,"b":0,"c":5}', self::DAYS, 15 ), 'keyed rather than listed' );
		$this->assertNull( Daily_Figures::decode( '[10,0,5', self::DAYS, 15 ), 'a truncated write' );
		$this->assertNull( Daily_Figures::decode( '', self::DAYS, 15 ), 'nothing stored' );
	}
}
