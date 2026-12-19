/**
 * The pure parts of the Codes screen: how a code stands, and what the form
 * sends.
 *
 * Kept out of the components so they can be tested without a DOM.
 */

import { toMinor } from '../shared/money';
import type { Tone } from '../shared/state';

export type Code = {
	id: number;
	code: string;
	discount: string;
	covers: string;
	uses: string;
	perOrg: string;
	dates: string;
	standing: string;
	canEnd: boolean;
	note: string;
};

/** The string key of each standing's name. */
export const STANDING_LABELS: Record< string, string > = {
	active: 'standingActive',
	scheduled: 'standingScheduled',
	expired: 'standingExpired',
	used_up: 'standingUsedUp',
	ended: 'standingEnded',
};

/**
 * The tone of a standing: emphasis over the word, never on its own.
 *
 * @param standing Where the code stands.
 */
export function toneOf( standing: string ): Tone {
	switch ( standing ) {
		case 'active':
			return 'live';
		case 'scheduled':
			return 'pending';
		default:
			return 'neutral';
	}
}

/** The form as typed. */
export type CodeForm = {
	code: string;
	kind: 'percent' | 'amount';
	percent: string;
	amount: string;
	currency: string;
	startDate: string;
	endDate: string;
	maxUses: string;
	maxPerOrg: string;
	firstOnly: boolean;
	packageIds: number[];
	note: string;
};

/** What the server's create route takes. */
export type WireCode = {
	code: string;
	percent: number;
	amount_minor: number;
	currency: string;
	start_date: string;
	end_date: string;
	max_uses: number;
	max_per_org: number;
	first_only: boolean;
	package_ids: number[];
	note: string;
};

/**
 * An empty form: one use per advertiser, because a code that can be used on
 * every campaign forever should be a choice rather than a default.
 *
 * @param currency The currency to start on.
 */
export function blankForm( currency: string ): CodeForm {
	return {
		code: '',
		kind: 'percent',
		percent: '',
		amount: '',
		currency,
		startDate: '',
		endDate: '',
		maxUses: '0',
		maxPerOrg: '1',
		firstOnly: false,
		packageIds: [],
		note: '',
	};
}

/** A typed whole number, or NaN. An empty limit is a mistake, not "none". */
function whole( typed: string ): number {
	return /^\d+$/.test( typed.trim() ) ? Number( typed.trim() ) : Number.NaN;
}

/**
 * The form as the server takes it, or null when it is not complete. The
 * server judges the values; this only refuses what cannot be sent.
 *
 * @param form     The form.
 * @param exponent Decimals of its currency.
 */
export function toWire( form: CodeForm, exponent: number ): WireCode | null {
	const percent = 'percent' === form.kind ? whole( form.percent ) : 0;
	const amount =
		'amount' === form.kind ? toMinor( form.amount, exponent ) : 0;
	const maxUses = whole( form.maxUses );
	const maxPerOrg = whole( form.maxPerOrg );

	if (
		'' === form.code.trim() ||
		'' === form.endDate ||
		! Number.isInteger( percent ) ||
		! Number.isInteger( amount ) ||
		percent + amount < 1 ||
		( 'amount' === form.kind && '' === form.currency ) ||
		! Number.isInteger( maxUses ) ||
		! Number.isInteger( maxPerOrg )
	) {
		return null;
	}

	return {
		code: form.code.trim(),
		percent,
		amount_minor: amount,
		currency: 'amount' === form.kind ? form.currency : '',
		start_date: form.startDate,
		end_date: form.endDate,
		max_uses: maxUses,
		max_per_org: maxPerOrg,
		first_only: form.firstOnly,
		package_ids: form.packageIds,
		note: form.note.trim(),
	};
}
