<?php
/**
 * Package change settlement, without WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Package_Change_Settlement;
use PHPUnit\Framework\TestCase;

/**
 * An upgrade charges and a downgrade credits the new package's value still to
 * run less the old one's still unused, each on its own flight.
 */
final class PackageChangeSettlementTest extends TestCase {

	private const DAY = 86400;

	public function test_before_the_flight_starts_the_whole_difference_is_settled(): void {
		$this->assertSame(
			array(
				'kind'       => Package_Change_Settlement::CHARGE,
				'amount'     => 45000,
				'difference' => 45000,
			),
			Package_Change_Settlement::of( 45000, 90000, 10 * self::DAY, 40 * self::DAY, 40 * self::DAY, 5 * self::DAY )
		);
		$this->assertSame(
			array(
				'kind'       => Package_Change_Settlement::CREDIT,
				'amount'     => 45000,
				'difference' => 45000,
			),
			Package_Change_Settlement::of( 90000, 45000, 10 * self::DAY, 40 * self::DAY, 40 * self::DAY, 10 * self::DAY )
		);
	}

	public function test_a_running_flight_settles_the_share_still_to_run(): void {
		// Day 10 of 30: two thirds left.
		$this->assertSame( 30000, Package_Change_Settlement::of( 45000, 90000, self::DAY, 31 * self::DAY, 31 * self::DAY, 11 * self::DAY )['amount'] );
		$this->assertSame( 30000, Package_Change_Settlement::of( 90000, 45000, self::DAY, 31 * self::DAY, 31 * self::DAY, 11 * self::DAY )['amount'] );
	}

	public function test_each_price_is_prorated_on_its_own_flight(): void {
		// A 7-day package at 450 moved on day 3 to a 14-day one at 900:
		// 900 × 11/14 still to run, less 450 × 4/7 unused = 707 − 257 = 450.
		$this->assertSame(
			array(
				'kind'       => Package_Change_Settlement::CHARGE,
				'amount'     => 450,
				'difference' => 450,
			),
			Package_Change_Settlement::of( 450, 900, 0 + self::DAY, 8 * self::DAY, 15 * self::DAY, 4 * self::DAY )
		);
		// The same price settles nothing, whatever the flights.
		$this->assertNull( Package_Change_Settlement::of( 450, 450, self::DAY, 8 * self::DAY, 15 * self::DAY, 4 * self::DAY ) );
		// A dearer package on a much shorter flight can come out as a credit.
		$this->assertSame( Package_Change_Settlement::CREDIT, Package_Change_Settlement::of( 900, 1000, self::DAY, 31 * self::DAY, 6 * self::DAY, 3 * self::DAY )['kind'] );
	}

	public function test_it_rounds_half_up_to_the_minor_unit(): void {
		// 1/3 of 100 is 33.33…; 2/3 is 66.67.
		$this->assertSame( 33, Package_Change_Settlement::of( 0, 100, 3, 6, 6, 5 )['amount'] );
		$this->assertSame( 67, Package_Change_Settlement::of( 0, 100, 3, 6, 6, 4 )['amount'] );
		// Exactly half rounds up.
		$this->assertSame( 1, Package_Change_Settlement::of( 0, 1, 2, 4, 4, 3 )['amount'] );
	}

	public function test_nothing_is_settled_after_the_flight_or_for_the_same_price(): void {
		$this->assertNull( Package_Change_Settlement::of( 45000, 90000, self::DAY, 31 * self::DAY, 31 * self::DAY, 31 * self::DAY ) );
		$this->assertNull( Package_Change_Settlement::of( 45000, 90000, self::DAY, 31 * self::DAY, 31 * self::DAY, 40 * self::DAY ) );
		$this->assertNull( Package_Change_Settlement::of( 45000, 45000, self::DAY, 31 * self::DAY, 31 * self::DAY, 0 ) );
		// A share that rounds to nothing settles nothing.
		$this->assertNull( Package_Change_Settlement::of( 0, 1, 1, 1000, 1000, 999 ) );
	}

	public function test_an_open_ended_flight_settles_the_whole_difference(): void {
		$this->assertSame( 45000, Package_Change_Settlement::of( 45000, 90000, self::DAY, 0, 0, 5 * self::DAY )['amount'] );
		$this->assertSame( 45000, Package_Change_Settlement::of( 45000, 90000, 0, 0, 0, 5 * self::DAY )['amount'] );
	}

	public function test_a_negative_price_settles_nothing(): void {
		$this->assertNull( Package_Change_Settlement::of( -1, 100, 0, 0, 0, 0 ) );
		$this->assertNull( Package_Change_Settlement::of( 100, -1, 0, 0, 0, 0 ) );
	}
}
