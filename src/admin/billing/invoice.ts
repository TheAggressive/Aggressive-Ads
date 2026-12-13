/**
 * The pure parts of the Billing screen: how an amount reads, what a typed
 * amount is in minor units, and the tone each invoice state is drawn in.
 *
 * Kept out of the components so they can be tested without a DOM.
 */

import type { Tone } from '../shared/state';
import { toAmount, toMinor } from '../shared/money';

export type Invoice = {
	id: number;
	number: string;
	url: string;
	org_id: number;
	org_name: string;
	campaign_id: number;
	campaign_title: string;
	package_change: boolean;
	currency: string;
	total: number;
	paid: number;
	credited: number;
	refunded: number;
	creditable: number;
	owed: number;
	due_at: number;
	overdue: boolean;
	state: string;
};

export const STATES = [
	'pending',
	'open',
	'paid',
	'uncollectible',
	'void',
	'cancelled',
] as const;

/**
 * What the list filters by: a state, or `overdue` (open and past its due
 * date), which the server works out against its own clock.
 */
export const FILTERS = [ ...STATES, 'overdue' ] as const;

/**
 * The tone of an invoice state: emphasis over the word, never on its own.
 *
 * Open is waiting on the advertiser; uncollectible is money written off.
 *
 * @param state The invoice's state.
 */
export function toneOf( state: string ): Tone {
	switch ( state ) {
		case 'paid':
			return 'live';
		case 'open':
			return 'pending';
		case 'uncollectible':
			return 'danger';
		default:
			return 'neutral';
	}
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

/**
 * A typed amount as minor units, or null when it is not one that can be
 * given back: not a number, more decimals than the currency has, zero or
 * less, or above what is left.
 *
 * @param typed    What was typed.
 * @param exponent The currency's decimals.
 * @param ceiling  The most that may be given, minor units.
 */
export function amountToGive(
	typed: string,
	exponent: number,
	ceiling: number
): number | null {
	const minor = toMinor( typed.replace( ',', '.' ), exponent );

	if ( ! Number.isInteger( minor ) || minor < 1 || minor > ceiling ) {
		return null;
	}

	return minor;
}
