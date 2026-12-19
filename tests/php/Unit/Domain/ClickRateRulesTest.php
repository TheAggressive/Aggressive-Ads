<?php
/**
 * The bounds and weeks of the click-rate warning.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Click_Rate_Rules;
use Aggressive\Ads\Domain\Settings_Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * See docs/platform-opportunities.md.
 */
final class ClickRateRulesTest extends TestCase {

	/**
	 * A last final day and the two whole weeks it gives.
	 *
	 * @return array<string, array{0: string, 1: array{0: string, 1: string, 2: string}|null}>
	 */
	public static function days(): array {
		$weeks = array( '2026-11-30', '2026-12-07', '2026-12-14' );

		return array(
			'the Sunday that closes a week'  => array( '2026-12-13', $weeks ),
			'the Monday after'               => array( '2026-12-14', $weeks ),
			'the Saturday after'             => array( '2026-12-19', $weeks ),
			'the day before the week closes' => array( '2026-12-12', array( '2026-11-23', '2026-11-30', '2026-12-07' ) ),
			'across a new year'              => array( '2027-01-03', array( '2026-12-21', '2026-12-28', '2027-01-04' ) ),
			'nothing final'                  => array( '', null ),
			'not a day'                      => array( '2026-02-30', null ),
		);
	}

	/**
	 * Only whole weeks, Monday to Sunday, whose every day is final.
	 *
	 * @param string                                      $through  Last final day.
	 * @param array{0: string, 1: string, 2: string}|null $expected Weeks.
	 */
	#[DataProvider( 'days' )]
	public function test_the_weeks_are_whole_and_final( string $through, ?array $expected ): void {
		$this->assertSame( $expected, Click_Rate_Rules::weeks( $through ) );
	}

	public function test_a_fall_is_whole_percent_and_never_negative(): void {
		$this->assertSame( 30, Click_Rate_Rules::fallen_by( 100, 10000, 70, 10000 ) );
		$this->assertSame( 33, Click_Rate_Rules::fallen_by( 3, 1000, 2, 1000 ) );
		$this->assertSame( 75, Click_Rate_Rules::fallen_by( 100, 1000, 50, 2000 ) );
		$this->assertSame( 0, Click_Rate_Rules::fallen_by( 10, 1000, 20, 1000 ) );
		$this->assertSame( 0, Click_Rate_Rules::fallen_by( 0, 1000, 0, 1000 ) );
	}

	public function test_the_settings_stay_within_their_bounds(): void {
		$read = static function ( mixed $min, mixed $fall ): array {
			$delivery = array(
				'click_rate_min_impressions' => $min,
				'click_rate_fall_pct'        => $fall,
			);
			$merged   = Settings_Schema::merge( array( 'delivery' => $delivery ) )['delivery'];
			$input    = Settings_Schema::defaults();

			$input['delivery'] = array_merge( $input['delivery'], $delivery );

			$saved = Settings_Schema::validate( $input )['value']['delivery'] ?? array();

			self::assertSame( $merged['click_rate_min_impressions'], $saved['click_rate_min_impressions'], 'Saving and reading agree.' );
			self::assertSame( $merged['click_rate_fall_pct'], $saved['click_rate_fall_pct'], 'Saving and reading agree.' );

			return array( $merged['click_rate_min_impressions'], $merged['click_rate_fall_pct'] );
		};

		$this->assertSame( array( 1000, 30 ), array( Settings_Schema::defaults()['delivery']['click_rate_min_impressions'], Settings_Schema::defaults()['delivery']['click_rate_fall_pct'] ) );
		$this->assertSame( array( 2500, 45 ), $read( 2500, 45 ) );
		$this->assertSame( array( 100, 10 ), $read( 0, 0 ) );
		$this->assertSame( array( 1000000, 90 ), $read( 9999999, 100 ) );
		$this->assertSame( array( 1000, 30 ), $read( 'lots', 'some' ) );
	}
}
