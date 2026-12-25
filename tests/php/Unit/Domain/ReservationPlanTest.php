<?php
/**
 * A reservation's quantity is spread over its days the way it will deliver.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Pacing_Rules;
use Aggressive\Ads\Domain\Reservation_Plan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every plan must add up to the quantity it plans, exactly: a plan that loses
 * one opportunity to rounding books less than was sold, and one that gains
 * one is refused by the claim it belongs to.
 */
final class ReservationPlanTest extends TestCase {

	private const DAYS = array( '2027-01-04', '2027-01-05', '2027-01-06' );

	public function test_the_shape_follows_the_line_items_pacing(): void {
		$this->assertSame( Reservation_Plan::FOLLOW, Reservation_Plan::shape_for( null ), 'A reservation with no campaign has no goal to pace against.' );
		$this->assertSame( Reservation_Plan::FOLLOW, Reservation_Plan::shape_for( array( 'pacing_mode' => Pacing_Rules::MODE_EVEN ) ), 'Without a goal the server does not throttle, so even pacing does not spread.' );
		$this->assertSame( Reservation_Plan::SPREAD, Reservation_Plan::shape_for( array( 'goal_amount' => 9000 ) ), 'Even is the server default.' );
		$this->assertSame(
			Reservation_Plan::FRONT,
			Reservation_Plan::shape_for(
				array(
					'goal_amount' => 9000,
					'pacing_mode' => Pacing_Rules::MODE_ASAP,
				)
			)
		);
	}

	public function test_even_pacing_gives_each_day_an_equal_share_and_the_remainder_to_the_earliest(): void {
		$this->assertSame(
			array(
				'2027-01-04' => 34,
				'2027-01-05' => 33,
				'2027-01-06' => 33,
			),
			Reservation_Plan::split( 100, self::DAYS, Reservation_Plan::SPREAD, array_fill_keys( self::DAYS, 1000 ) ),
			'Supply does not change an even plan: the server throttles to the clock, not to traffic.'
		);
	}

	public function test_no_goal_follows_each_days_supply(): void {
		$this->assertSame(
			array(
				'2027-01-04' => 25,
				'2027-01-05' => 75,
				'2027-01-06' => 0,
			),
			Reservation_Plan::split(
				100,
				self::DAYS,
				Reservation_Plan::FOLLOW,
				array(
					'2027-01-04' => 100,
					'2027-01-05' => 300,
					'2027-01-06' => 0,
				)
			)
		);
	}

	public function test_following_unknown_or_empty_supply_spreads_evenly(): void {
		$even = array(
			'2027-01-04' => 4,
			'2027-01-05' => 3,
			'2027-01-06' => 3,
		);

		$this->assertSame( $even, Reservation_Plan::split( 10, self::DAYS, Reservation_Plan::FOLLOW, null ) );
		$this->assertSame( $even, Reservation_Plan::split( 10, self::DAYS, Reservation_Plan::FOLLOW, array_fill_keys( self::DAYS, 0 ) ), 'No supply on any day is no shape to follow, not a reason to plan nothing.' );
	}

	public function test_as_soon_as_possible_takes_each_days_supply_in_order(): void {
		$this->assertSame(
			array(
				'2027-01-04' => 200,
				'2027-01-05' => 200,
				'2027-01-06' => 100,
			),
			Reservation_Plan::split( 500, self::DAYS, Reservation_Plan::FRONT, array_fill_keys( self::DAYS, 200 ) )
		);
	}

	public function test_as_soon_as_possible_beyond_supply_still_plans_all_of_it(): void {
		$plan = Reservation_Plan::split( 700, self::DAYS, Reservation_Plan::FRONT, array_fill_keys( self::DAYS, 200 ) );

		$this->assertSame(
			array(
				'2027-01-04' => 234,
				'2027-01-05' => 233,
				'2027-01-06' => 233,
			),
			$plan,
			'What no day can supply is still sold; leaving it off the plan would book less than the reservation holds.'
		);
	}

	public function test_as_soon_as_possible_without_a_forecast_puts_it_all_on_the_first_day(): void {
		$this->assertSame(
			array(
				'2027-01-04' => 50,
				'2027-01-05' => 0,
				'2027-01-06' => 0,
			),
			Reservation_Plan::split( 50, self::DAYS, Reservation_Plan::FRONT, null )
		);
	}

	public function test_nothing_to_plan_is_an_empty_plan(): void {
		$this->assertSame( array(), Reservation_Plan::split( 0, self::DAYS, Reservation_Plan::SPREAD, null ) );
		$this->assertSame( array(), Reservation_Plan::split( 10, array(), Reservation_Plan::SPREAD, null ) );
	}

	/**
	 * Large and awkward figures, where floating point rounds.
	 *
	 * @return array<string, array{int, array<int, int>}>
	 */
	public static function awkward(): array {
		return array(
			'thirds'               => array( 1000000000, array( 1, 1, 1 ) ),
			'a trillion by primes' => array( 1000000000000, array( 7, 11, 13 ) ),
			'one opportunity'      => array( 1, array( 5, 5, 5 ) ),
			'huge weights'         => array( 999999937, array( PHP_INT_MAX >> 2, 3, PHP_INT_MAX >> 3 ) ),
			'one weight'           => array( 77, array( 0, 0, 9 ) ),
		);
	}

	/**
	 * Every shape sums to the quantity and gives no day less than nothing.
	 *
	 * @param int             $quantity Quantity.
	 * @param array<int, int> $weights  Each day's supply.
	 */
	#[DataProvider( 'awkward' )]
	public function test_every_plan_adds_up_exactly( int $quantity, array $weights ): void {
		$supply = array_combine( self::DAYS, $weights );

		foreach ( Reservation_Plan::SHAPES as $shape ) {
			$plan = Reservation_Plan::split( $quantity, self::DAYS, $shape, $supply );

			$this->assertSame( self::DAYS, array_keys( $plan ), $shape );
			$this->assertSame( $quantity, array_sum( $plan ), $shape );
			$this->assertGreaterThanOrEqual( 0, min( $plan ), $shape );
		}
	}

	public function test_a_reservation_without_a_plan_counts_in_full_on_every_day(): void {
		$this->assertSame( array_fill_keys( self::DAYS, 90 ), Reservation_Plan::unplanned( 90, self::DAYS ) );
	}
}
