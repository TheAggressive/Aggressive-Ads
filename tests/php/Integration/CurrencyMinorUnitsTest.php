<?php
/**
 * Amounts in each currency's own minor unit.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Currency_Options;
use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Money;
use WP_UnitTestCase;

/**
 * Yen and won have no subdivision, so their minor unit is the whole unit.
 *
 * A payment provider reads a stored integer in the currency's minor unit, so
 * storing ¥50,000 as 5,000,000 would charge a hundred times the price.
 */
final class CurrencyMinorUnitsTest extends WP_UnitTestCase {

	public function test_yen_and_won_have_no_decimals_and_every_offered_currency_is_covered(): void {
		$this->assertSame( 0, Currency::exponent( 'JPY' ) );
		$this->assertSame( 0, Currency::exponent( 'krw' ) );
		$this->assertSame( 2, Currency::exponent( 'USD' ) );

		foreach ( array_keys( Currency_Options::names() ) as $code ) {
			$this->assertContains( Currency::exponent( $code ), array( 0, 2 ), "{$code} has no reviewed exponent." );
		}
	}

	public function test_money_is_written_at_each_currency_s_own_precision(): void {
		$this->assertSame( 'JPY ' . number_format_i18n( 50000 ), Money::format( 50000, 'JPY' ) );
		$this->assertSame( 'USD ' . number_format_i18n( 450, 2 ), Money::format( 45000, 'USD' ) );
	}
}
