<?php
/**
 * When a flight counts as under-delivered.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Shortfall_Rules;
use PHPUnit\Framework\TestCase;

/**
 * Shortfall_Rules at its boundaries.
 */
final class ShortfallRulesTest extends TestCase {

	public function test_exactly_the_threshold_is_not_a_shortfall(): void {
		$this->assertFalse( Shortfall_Rules::underdelivered( 1000, 900, 90 ) );
		$this->assertTrue( Shortfall_Rules::underdelivered( 1000, 899, 90 ) );
		$this->assertFalse( Shortfall_Rules::underdelivered( 3, 3, 100 ) );
		$this->assertTrue( Shortfall_Rules::underdelivered( 3, 2, 100 ) );
	}

	public function test_the_boundary_has_no_rounding_error(): void {
		// 0.9 × 7 = 6.3: six is short, seven is not.
		$this->assertTrue( Shortfall_Rules::underdelivered( 7, 6, 90 ) );
		$this->assertFalse( Shortfall_Rules::underdelivered( 7, 7, 90 ) );
	}

	public function test_no_goal_is_never_short(): void {
		$this->assertFalse( Shortfall_Rules::underdelivered( 0, 0, 90 ) );
	}

	public function test_only_impressions_and_clicks_goals_are_measured(): void {
		$this->assertTrue( Shortfall_Rules::measurable( 'impressions', 1 ) );
		$this->assertTrue( Shortfall_Rules::measurable( 'clicks', 1 ) );
		$this->assertFalse( Shortfall_Rules::measurable( 'impressions', 0 ) );

		foreach ( array( 'none', 'conversions', 'spend', 'share_of_voice' ) as $type ) {
			$this->assertFalse( Shortfall_Rules::measurable( $type, 100 ), $type );
		}
	}

	public function test_the_threshold_is_clamped_not_refused(): void {
		$this->assertSame( 90, Shortfall_Rules::threshold_pct( 'not a number' ) );
		$this->assertSame( 90, Shortfall_Rules::threshold_pct( null ) );
		$this->assertSame( 50, Shortfall_Rules::threshold_pct( 10 ) );
		$this->assertSame( 100, Shortfall_Rules::threshold_pct( 150 ) );
		$this->assertSame( 75, Shortfall_Rules::threshold_pct( '75' ) );
	}

	public function test_behind_is_at_risk_only_after_half_the_flight(): void {
		$this->assertTrue( Shortfall_Rules::at_risk( 'behind', 0.5 ) );
		$this->assertFalse( Shortfall_Rules::at_risk( 'behind', 0.49 ) );
		$this->assertFalse( Shortfall_Rules::at_risk( 'behind', null ) );
		$this->assertFalse( Shortfall_Rules::at_risk( 'on_pace', 0.9 ) );
		$this->assertFalse( Shortfall_Rules::at_risk( 'asap', 0.9 ) );
	}
	public function test_a_make_good_owes_what_was_not_delivered(): void {
		$this->assertSame( 600, Shortfall_Rules::owed( 1000, 400 ) );
		$this->assertSame( 0, Shortfall_Rules::owed( 1000, 1200 ), 'Over-delivery owes nothing.' );
		$this->assertSame( 1000, Shortfall_Rules::owed( 1000, -5 ), 'A negative count is no delivery.' );
	}

	public function test_a_credit_is_the_undelivered_share_rounded_down(): void {
		$this->assertSame( 27000, Shortfall_Rules::credit_amount( 45000, 1000, 400 ) );
		$this->assertSame( 33333, Shortfall_Rules::credit_amount( 100000, 3, 2 ), 'Down to a whole minor unit, never up.' );
		$this->assertSame( 99965, Shortfall_Rules::credit_amount( 99999, 3000, 1 ), 'Integer arithmetic: no float rounding.' );
		$this->assertSame( 45000, Shortfall_Rules::credit_amount( 45000, 1000, 0 ), 'Never more than the price.' );
		$this->assertSame( 0, Shortfall_Rules::credit_amount( 45000, 1000, 1000 ) );
		$this->assertSame( 0, Shortfall_Rules::credit_amount( 0, 1000, 10 ), 'A free flight credits nothing.' );
		$this->assertSame( 0, Shortfall_Rules::credit_amount( 45000, 0, 0 ), 'No goal, no share.' );
		$this->assertSame( 2_000_000_000 - 1, Shortfall_Rules::credit_amount( 2_000_000_000, 2_000_000_000, 1 ), 'Large values do not overflow.' );
	}
}
