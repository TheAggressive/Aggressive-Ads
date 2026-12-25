/**
 * How the dashboard words its figures. Pure, so it is tested without a DOM.
 */

import { exponentFor, money } from '../shared/money';
import type { Amounts, Month } from './types';

/**
 * A `Y-m` month as its name and year, in the reader's language.
 *
 * Drawn at noon UTC on the 15th and formatted in UTC, so no timezone can move
 * it into the month before or after: the key already is the site's month.
 *
 * @param key `Y-m`, as the server sends it.
 */
export function monthName( key: string ): string {
	const match = /^(\d{4})-(\d{2})$/.exec( key );

	if ( ! match ) {
		return key;
	}

	return new Date(
		Date.UTC( Number( match[ 1 ] ), Number( match[ 2 ] ) - 1, 15, 12 )
	).toLocaleDateString( undefined, {
		month: 'long',
		year: 'numeric',
		timeZone: 'UTC',
	} );
}

/**
 * Amounts in more than one currency, one per entry, never added together.
 *
 * @param amounts   Minor units keyed by currency.
 * @param exponents The server's table of decimals per currency.
 * @return One formatted amount per currency, in the order given.
 */
export function amountLines(
	amounts: Amounts,
	exponents: Record< string, number >
): string[] {
	return Object.entries( amounts ).map( ( [ currency, minor ] ) =>
		money( minor, currency, exponentFor( exponents, currency ) )
	);
}

/**
 * One column of the current month, per currency.
 *
 * @param months  Every month row.
 * @param current The current month's key.
 * @param column  Which figure.
 */
export function thisMonth(
	months: Month[],
	current: string,
	column: 'sold' | 'collected'
): Amounts {
	const amounts: Amounts = {};

	for ( const row of months ) {
		if ( row.key === current ) {
			amounts[ row.currency ] = row[ column ];
		}
	}

	return amounts;
}
