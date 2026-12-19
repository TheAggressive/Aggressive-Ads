<?php
/**
 * How a page is cut from the kinds of opportunity.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * See docs/platform-opportunities.md.
 */
final class SalesOpportunityRulesTest extends TestCase {

	/**
	 * Totals, page and the slices expected at four rows a page.
	 *
	 * @return array<string, array{0: array<string, int>, 1: int, 2: array<string, array{offset: int, limit: int}>}>
	 */
	public static function pages(): array {
		return array(
			'nothing'                    => array( array( 'a' => 0 ), 1, array() ),
			'one kind fills the page'    => array(
				array(
					'a' => 9,
					'b' => 2,
				),
				1,
				array(
					'a' => array(
						'offset' => 0,
						'limit'  => 4,
					),
				),
			),
			'a page spans two kinds'     => array(
				array(
					'a' => 5,
					'b' => 9,
				),
				2,
				array(
					'a' => array(
						'offset' => 4,
						'limit'  => 1,
					),
					'b' => array(
						'offset' => 0,
						'limit'  => 3,
					),
				),
			),
			'a page starts inside later' => array(
				array(
					'a' => 5,
					'b' => 9,
				),
				3,
				array(
					'b' => array(
						'offset' => 3,
						'limit'  => 4,
					),
				),
			),
			'empty kinds are skipped'    => array(
				array(
					'a' => 0,
					'b' => 0,
					'c' => 1,
				),
				1,
				array(
					'c' => array(
						'offset' => 0,
						'limit'  => 1,
					),
				),
			),
			'past the end'               => array( array( 'a' => 5 ), 3, array() ),
			'a page below one is one'    => array(
				array( 'a' => 5 ),
				0,
				array(
					'a' => array(
						'offset' => 0,
						'limit'  => 4,
					),
				),
			),
		);
	}

	/**
	 * A page is a slice of the kinds laid end to end.
	 *
	 * @param array<string, int>                             $totals   Totals.
	 * @param int                                            $page     Page.
	 * @param array<string, array{offset: int, limit: int}> $expected Slices.
	 */
	#[DataProvider( 'pages' )]
	public function test_a_page_is_a_slice_of_the_kinds_end_to_end( array $totals, int $page, array $expected ): void {
		$this->assertSame( $expected, Sales_Opportunity_Rules::slices( $totals, $page, 4 ) );
	}

	public function test_every_row_is_on_exactly_one_page(): void {
		$totals = array(
			'a' => 3,
			'b' => 0,
			'c' => 11,
			'd' => 2,
		);
		$seen   = array();

		for ( $page = 1; $page <= 5; $page++ ) {
			foreach ( Sales_Opportunity_Rules::slices( $totals, $page, 4 ) as $kind => $slice ) {
				for ( $i = 0; $i < $slice['limit']; $i++ ) {
					$seen[] = $kind . ( $slice['offset'] + $i );
				}
			}
		}

		$this->assertCount( 16, $seen );
		$this->assertCount( 16, array_unique( $seen ) );
	}

	public function test_only_the_four_kinds_are_kinds(): void {
		$this->assertSame( array( 'under_delivered', 'behind_pace', 'ending_soon', 'lapsed' ), Sales_Opportunity_Rules::KINDS );
		$this->assertTrue( Sales_Opportunity_Rules::is_kind( 'lapsed' ) );
		$this->assertFalse( Sales_Opportunity_Rules::is_kind( '' ) );
	}
}
