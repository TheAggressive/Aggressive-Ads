/**
 * The pure parts of the Packages screen: what a package is, and what each way
 * of changing one sends.
 *
 * Kept out of the components so they can be tested without a DOM.
 */

import { exponentFor, toMinor } from '../shared/money';
import { compileTerms, type Terms, type TermsDraft } from './terms';

export type Placement = {
	id: number;
	name: string;
	size: string;
	active: boolean;
};

export type Package = {
	id: number;
	name: string;
	placement_ids: number[];
	duration_days: number;
	custom_duration: boolean;
	price_cents: number;
	currency: string;
	is_active: boolean;
	is_default: boolean;
	line_item_terms: Terms;
};

export const BLANK: Package = {
	id: 0,
	name: '',
	placement_ids: [],
	duration_days: 30,
	custom_duration: false,
	price_cents: 0,
	currency: 'USD',
	is_active: false,
	is_default: false,
	line_item_terms: {},
};

/**
 * Each currency's decimal places, from the server, set once at boot.
 *
 * Module state rather than a prop through every component, the way the
 * screen's strings are: it is configuration for the whole page, and the
 * same for every package on it.
 */
let exponents: Record< string, number > = {};

/** Hydrates the decimal places from the bootstrap payload. */
export function setExponents( next: Record< string, number > ): void {
	exponents = next;
}

/** Decimal places of a currency's minor unit. */
export function decimalsOf( currency: string ): number {
	return exponentFor( exponents, currency );
}

/** The body the REST route allowlists, from the editor's form. */
export function body(
	draft: Package,
	amount: string,
	terms: TermsDraft
): Record< string, unknown > {
	return {
		name: draft.name,
		placement_ids: draft.placement_ids,
		duration_days: draft.duration_days,
		custom_duration: draft.custom_duration,
		price_cents: toMinor( amount, decimalsOf( draft.currency ) ),
		currency: draft.currency,
		is_active: draft.is_active,
		is_default: draft.is_default,
		line_item_terms: compileTerms( terms, draft.line_item_terms ),
	};
}

/**
 * What can be changed from a package's card, without opening it.
 *
 * Only the setting itself is sent. The server keeps everything else as it is
 * stored, so this page being out of date never puts back an old price.
 */
export const CARD_CHANGES = {
	activate: { is_active: true },
	// The default is pre-selected for advertisers, so it cannot be a package
	// they are no longer offered.
	deactivate: { is_active: false, is_default: false },
	makeDefault: { is_default: true },
} as const;

export type CardChange = keyof typeof CARD_CHANGES;

/**
 * A new package filled in from an existing one.
 *
 * Off until somebody switches it on, because a copy starts with the price and
 * placements of something already on offer.
 *
 * @param row      The package to copy.
 * @param template Its name's pattern, with `%s` for the original's.
 */
export function copyOf( row: Package, template: string ): Package {
	return {
		...row,
		id: 0,
		// A function: a name holding "$&" is a name, not a pattern.
		name: template.replace( '%s', () => row.name ),
		is_active: false,
		is_default: false,
	};
}
