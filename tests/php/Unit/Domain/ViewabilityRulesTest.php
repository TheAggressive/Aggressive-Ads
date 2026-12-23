<?php
/**
 * The viewability threshold sent to the browser, asserted at its edges.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Viewability_Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A configured threshold is only ever wrong on its boundary, so the clamping is
 * asserted at the minimum, the maximum and one step past each. Whether an
 * observation then counts as a view is the browser's decision, asserted in
 * `viewability.test.js`.
 */
final class ViewabilityRulesTest extends TestCase {

	/**
	 * Configured percentages, and what they clamp to.
	 *
	 * @return array<string, array{mixed, int}>
	 */
	public static function percentages(): array {
		return array(
			'the default'      => array( 50, 50 ),
			'the minimum'      => array( 1, 1 ),
			'the maximum'      => array( 100, 100 ),
			'zero'             => array( 0, 1 ),
			'negative'         => array( -20, 1 ),
			'over a hundred'   => array( 150, 100 ),
			'a numeric string' => array( '75', 75 ),
			'not a number'     => array( 'half', 50 ),
			'null'             => array( null, 50 ),
			'an array'         => array( array( 50 ), 50 ),
		);
	}

	#[DataProvider( 'percentages' )]
	public function test_percentages_are_clamped( mixed $value, int $expected ): void {
		$this->assertSame( $expected, Viewability_Rules::ratio_percent( $value ) );
	}

	/**
	 * Configured dwell times, and what they clamp to.
	 *
	 * @return array<string, array{mixed, int}>
	 */
	public static function dwells(): array {
		return array(
			'the default'   => array( 1000, 1000 ),
			'the minimum'   => array( 100, 100 ),
			'the maximum'   => array( 30000, 30000 ),
			'zero'          => array( 0, 100 ),
			'negative'      => array( -500, 100 ),
			'absurdly long' => array( 600000, 30000 ),
			'not a number'  => array( 'a second', 1000 ),
		);
	}

	#[DataProvider( 'dwells' )]
	public function test_dwell_times_are_clamped( mixed $value, int $expected ): void {
		$this->assertSame( $expected, Viewability_Rules::dwell_ms( $value ) );
	}

	/**
	 * A stored value outside the range still measures something.
	 *
	 * Clamped rather than refused, because these arrive from settings that were
	 * already saved. Treating an out-of-range number as "no threshold" would
	 * turn a typo into viewability silently reading zero forever, which looks
	 * exactly like nobody seeing any ads.
	 */
	public function test_an_impossible_setting_still_yields_a_working_threshold(): void {
		$client = Viewability_Rules::for_client( 9999, -1 );

		$this->assertSame( 1.0, $client['ratio'] );
		$this->assertSame( Viewability_Rules::MIN_DWELL_MS, $client['dwell_ms'] );
	}

	/**
	 * The client is handed the fraction `IntersectionObserver` takes.
	 *
	 * Converted server-side so the browser never rounds a percentage its own
	 * way — a threshold that is 0.5 here and 0.49999 there is a bug nobody
	 * would find from the reported numbers.
	 */
	public function test_the_client_receives_a_ratio_not_a_percentage(): void {
		$this->assertSame(
			array(
				'ratio'    => 0.5,
				'dwell_ms' => 1000,
			),
			Viewability_Rules::for_client( 50, 1000 )
		);

		$this->assertSame( 0.3, Viewability_Rules::for_client( 30, 1000 )['ratio'] );
	}
}
