/**
 * A price as it is typed, and the integer the server stores.
 *
 * Money is stored as an integer in the currency's **minor unit** — cents for
 * USD, whole yen for JPY (`Core\Currency`) — and is only ever a decimal for
 * display. Parsing "12.34" as a float and multiplying is how a price becomes
 * 1233 cents, so the split happens on the string.
 *
 * Every currency used to be treated as cents, which stored a ¥50,000 package
 * at a hundred times its value. The exponent comes from the server so the two
 * sides cannot disagree about it.
 */

/** The historical assumption, for a currency the server did not describe. */
const DEFAULT_EXPONENT = 2;

/**
 * Decimal places of a currency's minor unit.
 *
 * @param exponents The server's table, keyed by ISO 4217 code.
 * @param currency  The currency.
 */
export function exponentFor(
	exponents: Record< string, number >,
	currency: string
): number {
	const exponent = exponents[ currency ];

	return 'number' === typeof exponent && exponent >= 0
		? exponent
		: DEFAULT_EXPONENT;
}

/**
 * Minor units as an editable decimal string: 45000 → "450.00", ¥50000 → "50000".
 *
 * @param minor    Stored amount.
 * @param exponent Decimal places of the currency's minor unit.
 */
export function toAmount( minor: number, exponent: number ): string {
	if ( 0 === exponent ) {
		return String( Math.round( minor ) );
	}

	return ( Math.round( minor ) / 10 ** exponent ).toFixed( exponent );
}

/**
 * A typed amount in minor units, or NaN when it is not one.
 *
 * More decimal places than the currency has is not a number of minor units —
 * "500.5" yen does not exist — so it is refused rather than rounded.
 *
 * @param amount   The text in the price field.
 * @param exponent Decimal places of the currency's minor unit.
 */
export function toMinor( amount: string, exponent: number ): number {
	const match = /^(-?)(\d*)(?:\.(\d*))?$/.exec( amount.trim() );

	if ( ! match ) {
		return Number.NaN;
	}

	const fraction = match[ 3 ] ?? '';

	if ( fraction.length > exponent ) {
		return Number.NaN;
	}

	const whole = Number( match[ 2 ] || '0' );
	const part = Number( fraction.padEnd( exponent, '0' ) || '0' );

	return ( '-' === match[ 1 ] ? -1 : 1 ) * ( whole * 10 ** exponent + part );
}

/**
 * An amount with its currency code, at the currency's own precision.
 *
 * Plain digits and the ISO code rather than a locale symbol: staff compare
 * these against Stripe's dashboard, and "$" does not say which dollar.
 *
 * @param minor    Minor units.
 * @param currency ISO 4217 code.
 * @param exponent The currency's decimals.
 */
export function money(
	minor: number,
	currency: string,
	exponent: number
): string {
	return `${ toAmount( minor, exponent ) } ${ currency }`;
}
