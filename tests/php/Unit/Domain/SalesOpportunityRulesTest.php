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

	public function test_only_the_listed_kinds_are_kinds(): void {
		$this->assertSame( array( 'under_delivered', 'behind_pace', 'ending_soon', 'click_rate_fell', 'larger_package', 'lapsed' ), Sales_Opportunity_Rules::KINDS );
		$this->assertTrue( Sales_Opportunity_Rules::is_kind( 'lapsed' ) );
		$this->assertFalse( Sales_Opportunity_Rules::is_kind( '' ) );
	}

	/**
	 * A package against one advertiser who bought placements 1 and 2 as
	 * package 10 in USD, with 100 impressions left on 1 to 3 and none on 4.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: bool}>
	 */
	public static function packages(): array {
		return array(
			'one placement more'          => array( array(), true ),
			'the same placements'         => array( array( 'placements' => array( 1, 2 ) ), false ),
			'one they had is missing'     => array( array( 'placements' => array( 1, 3 ) ), false ),
			'the package they had, grown' => array( array( 'id' => 10 ), false ),
			'another currency'            => array( array( 'currency' => 'CAD' ), false ),
			'no price'                    => array( array( 'price' => 0 ), false ),
			'one placement sold out'      => array( array( 'placements' => array( 1, 2, 3, 4 ) ), false ),
			'one placement not forecast'  => array( array( 'placements' => array( 1, 2, 5 ) ), false ),
			'a goal that just fits'       => array( array( 'impressions' => 300 ), true ),
			'a goal one too many'         => array( array( 'impressions' => 301 ), false ),
		);
	}

	/**
	 * Larger means everything they had and more, in their currency, with room.
	 *
	 * @param array<string, mixed> $change How the package differs.
	 * @param bool                 $fits   Whether it is offered.
	 */
	#[DataProvider( 'packages' )]
	public function test_a_larger_package_holds_everything_they_bought_and_has_room( array $change, bool $fits ): void {
		$found = Sales_Opportunity_Rules::larger_package( 10, array( 1, 2 ), 'USD', array( array_merge( self::package( 20, 900 ), $change ) ), self::LEFT );

		$this->assertSame( $fits, null !== $found );
	}

	public function test_the_smallest_step_up_is_the_one_offered(): void {
		$found = Sales_Opportunity_Rules::larger_package( 10, array( 1, 2 ), 'USD', array( self::package( 20, 900 ), self::package( 21, 700 ), self::package( 22, 700 ) ), self::LEFT );

		$this->assertSame( 21, $found['id'] ?? 0 );
		$this->assertNull( Sales_Opportunity_Rules::larger_package( 10, array(), 'USD', array( self::package( 20, 900 ) ), self::LEFT ), 'A campaign with no placements has nothing larger.' );
	}

	/** Impressions left on each placement. */
	private const LEFT = array(
		1 => 100,
		2 => 100,
		3 => 100,
		4 => 0,
	);

	/**
	 * A package of placements 1 to 3.
	 *
	 * @param int $id    Package.
	 * @param int $price Price.
	 * @return array{id: int, placements: list<int>, price: int, currency: string, impressions: int}
	 */
	private static function package( int $id, int $price ): array {
		return array(
			'id'          => $id,
			'placements'  => array( 1, 2, 3 ),
			'price'       => $price,
			'currency'    => 'USD',
			'impressions' => 0,
		);
	}
}
