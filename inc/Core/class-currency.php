<?php
/**
 * How many decimal places each currency's minor unit has.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Core;

/**
 * ISO 4217 exponents for the currencies this plugin prices in.
 *
 * Every stored amount is an integer in its currency's **minor unit**: cents for
 * USD, but whole yen for JPY, because the yen has no subdivision in use. The
 * columns are still called `*_cents` for history; the unit is this table's.
 *
 * The plugin used to divide every amount by 100, which stored a ¥50,000
 * package as 5,000,000 and showed it as "JPY 50,000.00". A payment provider
 * reads JPY in yen and would have charged a hundred times the price, which is
 * why billing (P19) cannot start until this is right.
 *
 * A closed table rather than an intl lookup: the answer decides how much money
 * moves, so it is reviewed here and covered by a test, not inferred from
 * whatever ICU data the host happens to ship.
 */
final class Currency {

	/**
	 * The ISO 4217 exponent of a currency with a two-decimal minor unit, and
	 * the historical assumption for any code this table does not name.
	 */
	public const DEFAULT_EXPONENT = 2;

	/**
	 * Currencies whose minor unit is the whole unit (ISO 4217 exponent 0),
	 * among those `Currency_Options` offers.
	 */
	public const ZERO_DECIMAL = array( 'JPY', 'KRW' );

	/**
	 * Decimal places of a currency's minor unit.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public static function exponent( string $code ): int {
		return in_array( strtoupper( $code ), self::ZERO_DECIMAL, true ) ? 0 : self::DEFAULT_EXPONENT;
	}

	/**
	 * The exponent of every code in a list, for a screen that converts input.
	 *
	 * @param array<int, string> $codes ISO 4217 codes.
	 * @return array<string, int>
	 */
	public static function exponents( array $codes ): array {
		$exponents = array();

		foreach ( $codes as $code ) {
			$exponents[ $code ] = self::exponent( $code );
		}

		return $exponents;
	}
}
