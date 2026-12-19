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
	prepaid: boolean;
	covers: string;
	/** How and when a prepaid code was paid for, or empty. */
	payment: string;
	/** The campaign a prepaid code is counted on, or empty. */
	campaign: string;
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

/** The payment a prepaid code will stand for, as typed. */
export type PrepaidForm = {
	packageId: number;
	amount: string;
	orgId: number;
	paymentRef: string;
	paidOn: string;
	endDate: string;
	note: string;
};

/** What the server's prepaid route takes. The currency is the package's. */
export type WirePrepaid = {
	package_id: number;
	amount_minor: number;
	org_id: number;
	payment_ref: string;
	paid_on: string;
	end_date: string;
	note: string;
};

/**
 * An empty payment, paid today. No last day is suggested: how long somebody's
 * money waits is the publisher's to say.
 *
 * @param today Today on the site, as a date field takes it.
 */
export function blankPrepaid( today: string ): PrepaidForm {
	return {
		packageId: 0,
		amount: '',
		orgId: 0,
		paymentRef: '',
		paidOn: today,
		endDate: '',
		note: '',
	};
}

/**
 * The payment as the server takes it, or null when it is not complete.
 *
 * @param form     The form.
 * @param exponent Decimals of the package's currency.
 */
export function prepaidToWire(
	form: PrepaidForm,
	exponent: number
): WirePrepaid | null {
	const amount = toMinor( form.amount, exponent );

	if (
		form.packageId < 1 ||
		! Number.isInteger( amount ) ||
		amount < 1 ||
		'' === form.paymentRef.trim() ||
		'' === form.paidOn ||
		'' === form.endDate
	) {
		return null;
	}

	return {
		package_id: form.packageId,
		amount_minor: amount,
		org_id: form.orgId,
		payment_ref: form.paymentRef.trim(),
		paid_on: form.paidOn,
		end_date: form.endDate,
		note: form.note.trim(),
	};
}
