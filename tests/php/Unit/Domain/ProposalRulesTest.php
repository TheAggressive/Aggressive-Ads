<?php
/**
 * Proposal rules, without WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Proposal_Rules;
use PHPUnit\Framework\TestCase;

/**
 * The terms fingerprint, discount detection, totals and goals.
 */
final class ProposalRulesTest extends TestCase {

	/**
	 * One line.
	 *
	 * @param array<string, int|string> $overrides Fields to change.
	 * @return array{package_id: int, list_price_minor: int, price_minor: int, start_ts: int, end_ts: int, goal_type: string, goal_amount: int}
	 */
	private static function line( array $overrides = array() ): array {
		return array_merge(
			array(
				'package_id'       => 7,
				'list_price_minor' => 50000,
				'price_minor'      => 45000,
				'start_ts'         => 1800000000,
				'end_ts'           => 1802591999,
				'goal_type'        => 'impressions',
				'goal_amount'      => 100000,
			),
			$overrides
		);
	}

	public function test_the_same_terms_always_hash_the_same(): void {
		$a = Proposal_Rules::terms_hash( array( self::line(), self::line( array( 'package_id' => 8 ) ) ), 'usd', 'Thanks' );
		$b = Proposal_Rules::terms_hash( array( self::line(), self::line( array( 'package_id' => 8 ) ) ), 'USD', 'Thanks' );

		$this->assertSame( $a, $b );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $a );
	}

	public function test_every_term_changes_the_hash(): void {
		$base = Proposal_Rules::terms_hash( array( self::line() ), 'USD', 'Thanks' );

		$changes = array(
			'package_id'       => 9,
			'list_price_minor' => 60000,
			'price_minor'      => 44999,
			'start_ts'         => 1800086400,
			'end_ts'           => 1802678399,
			'goal_type'        => 'clicks',
			'goal_amount'      => 100001,
		);

		foreach ( $changes as $field => $value ) {
			$this->assertNotSame( $base, Proposal_Rules::terms_hash( array( self::line( array( $field => $value ) ) ), 'USD', 'Thanks' ), $field );
		}

		$this->assertNotSame( $base, Proposal_Rules::terms_hash( array( self::line() ), 'EUR', 'Thanks' ), 'currency' );
		$this->assertNotSame( $base, Proposal_Rules::terms_hash( array( self::line() ), 'USD', 'Thank you' ), 'note' );
		$this->assertNotSame( $base, Proposal_Rules::terms_hash( array( self::line(), self::line() ), 'USD', 'Thanks' ), 'line count' );
	}

	public function test_line_order_is_part_of_the_terms(): void {
		$first  = self::line();
		$second = self::line( array( 'package_id' => 8 ) );

		$this->assertNotSame(
			Proposal_Rules::terms_hash( array( $first, $second ), 'USD', '' ),
			Proposal_Rules::terms_hash( array( $second, $first ), 'USD', '' )
		);
	}

	public function test_a_discount_is_any_line_below_its_list_price(): void {
		$this->assertTrue( Proposal_Rules::has_discount( array( self::line() ) ) );
		$this->assertFalse( Proposal_Rules::has_discount( array( self::line( array( 'price_minor' => 50000 ) ) ) ) );
		$this->assertFalse( Proposal_Rules::has_discount( array( self::line( array( 'price_minor' => 60000 ) ) ) ) );
		$this->assertTrue( Proposal_Rules::has_discount( array( self::line( array( 'price_minor' => 50000 ) ), self::line( array( 'price_minor' => 49999 ) ) ) ) );
		$this->assertFalse( Proposal_Rules::has_discount( array() ) );
	}

	public function test_the_total_is_the_sum_of_agreed_prices(): void {
		$this->assertSame( 95000, Proposal_Rules::total( array( self::line(), self::line( array( 'price_minor' => 50000 ) ) ) ) );
		$this->assertSame( 0, Proposal_Rules::total( array() ) );
	}

	public function test_a_goal_is_none_or_a_positive_impressions_or_clicks_count(): void {
		$this->assertTrue( Proposal_Rules::valid_goal( '', 0 ) );
		$this->assertTrue( Proposal_Rules::valid_goal( 'impressions', 1 ) );
		$this->assertTrue( Proposal_Rules::valid_goal( 'clicks', 500 ) );
		$this->assertFalse( Proposal_Rules::valid_goal( '', 10 ) );
		$this->assertFalse( Proposal_Rules::valid_goal( 'clicks', 0 ) );
		$this->assertFalse( Proposal_Rules::valid_goal( 'conversions', 10 ) );
		$this->assertFalse( Proposal_Rules::valid_goal( 'impressions', -5 ) );
	}
}
