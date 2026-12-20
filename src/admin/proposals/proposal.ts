/**
 * The pure parts of the staff Proposals screen: state tones, what may be done
 * in each state, and how a line moves between the form and the server.
 *
 * Kept out of the components so they can be tested without a DOM. The server
 * decides everything again; these only keep the screen from offering what it
 * would refuse.
 */

import type { Tone } from '../shared/state';
import { toAmount, toMinor } from '../shared/money';

export type Row = {
	id: number;
	organization: string;
	orgId: number;
	state: string;
	version: number;
	total: string;
	lines: number;
	owner: string;
	updatedAt: number;
	expiresAt: number;
	requested: boolean;
};

export type Package = {
	id: number;
	name: string;
	priceMinor: number;
	currency: string;
	/** 0 when the buyer chooses the length. */
	days: number;
};

/** A line as the server returns it. */
export type ServerLine = {
	line_no: number;
	package_id: number;
	list_price_minor: number;
	price_minor: number;
	start_date: string;
	end_date: string;
	goal_type: string;
	goal_amount: number;
	campaign_id: number;
	campaign_url: string;
	converted_at_ts: number;
	conversion_error: string;
};

export type Detail = {
	proposal: {
		id: number;
		org_id: number;
		state: string;
		current_version: number;
		sent_version: number;
		request_note: string;
	};
	version: {
		version: number;
		currency: string;
		total_minor: number;
		terms_hash: string;
		note: string;
		lines: ServerLine[];
		discount_reason: string;
		expires_at_ts: number;
		sent_at_ts: number;
		decision: string;
	};
	needsDiscountApproval: boolean;
	discountApproved: boolean;
};

/** A line as the form edits it: the price as typed. */
export type FormLine = {
	packageId: number;
	startDate: string;
	endDate: string;
	price: string;
	goalType: string;
	goalAmount: string;
};

/** Every state the server stores, in the order the filter lists them. */
export const STATES = [
	'requested',
	'draft',
	'sent',
	'changes_requested',
	'accepted',
	'declined',
	'expired',
	'withdrawn',
] as const;

/** States whose terms staff may still change (Proposal_Rules::REVISABLE). */
const REVISABLE = [
	'requested',
	'draft',
	'sent',
	'changes_requested',
	'expired',
];

/** States that may be withdrawn (Proposal_Rules::WITHDRAWABLE). */
const WITHDRAWABLE = [ 'requested', 'draft', 'sent', 'changes_requested' ];

/** States a version may be sent from. */
const SENDABLE = [ 'requested', 'draft' ];

/**
 * States whose terms can be saved as they stand and sent: an offer that ran
 * out, sent again unchanged, as well as a draft.
 */
const RESENDABLE = [ ...SENDABLE, 'expired' ];

/** Goals a line may carry; '' is the package's own. */
export const GOAL_TYPES = [ '', 'impressions', 'clicks' ] as const;

/**
 * The tone of a state: emphasis over the word, never on its own.
 *
 * @param state The proposal's state.
 */
export function toneOf( state: string ): Tone {
	switch ( state ) {
		case 'accepted':
			return 'live';
		case 'requested':
		case 'changes_requested':
			return 'attention';
		case 'sent':
		case 'draft':
			return 'pending';
		case 'declined':
			return 'danger';
		default:
			return 'neutral';
	}
}

export function isRevisable( state: string ): boolean {
	return REVISABLE.includes( state );
}

export function isWithdrawable( state: string ): boolean {
	return WITHDRAWABLE.includes( state );
}

export function isSendable( state: string ): boolean {
	return SENDABLE.includes( state );
}

export function isResendable( state: string ): boolean {
	return RESENDABLE.includes( state );
}

/**
 * The form's copy of a server line.
 *
 * @param line     As the server has it.
 * @param exponent Decimals of the proposal's currency.
 */
export function toForm( line: ServerLine, exponent: number ): FormLine {
	return {
		packageId: line.package_id,
		startDate: line.start_date,
		endDate: line.end_date,
		price: toAmount( line.price_minor, exponent ),
		goalType: line.goal_type,
		goalAmount: line.goal_amount > 0 ? String( line.goal_amount ) : '',
	};
}

/**
 * A new line on a package, at its list price.
 *
 * @param pkg      The package.
 * @param exponent Decimals of its currency.
 */
export function blankLine(
	pkg: Package | undefined,
	exponent: number
): FormLine {
	return {
		packageId: pkg?.id ?? 0,
		startDate: '',
		endDate: '',
		price: pkg ? toAmount( pkg.priceMinor, exponent ) : '',
		goalType: '',
		goalAmount: '',
	};
}

/**
 * The next line: the package at its list price, over the same dates as the
 * line before it, because the lines of one offer usually run together.
 *
 * @param previous The last line, if there is one.
 * @param pkg      The package to start on.
 * @param exponent Decimals of its currency.
 */
export function nextLine(
	previous: FormLine | undefined,
	pkg: Package | undefined,
	exponent: number
): FormLine {
	return {
		...blankLine( pkg, exponent ),
		startDate: previous?.startDate ?? '',
		endDate: previous?.endDate ?? '',
	};
}

/** What the server's draft route takes for one line. */
export type WireLine = {
	package_id: number;
	start_date: string;
	end_date: string;
	price_minor: number;
	goal_type: string;
	goal_amount: number;
};

/**
 * A form line as the server takes it, or null when it is not complete: a
 * package, a start, an end where the package does not fix one, a price in
 * the currency's precision, and a positive amount for a goal.
 *
 * @param line     The form line.
 * @param pkg      Its package.
 * @param exponent Decimals of the package's currency.
 */
export function toWire(
	line: FormLine,
	pkg: Package | undefined,
	exponent: number
): WireLine | null {
	const price = toMinor( line.price, exponent );
	const goal = '' === line.goalType ? 0 : Number( line.goalAmount );

	if (
		! pkg ||
		'' === line.startDate ||
		( 0 === pkg.days && '' === line.endDate ) ||
		! Number.isInteger( price ) ||
		price < 0 ||
		( '' !== line.goalType && ( ! Number.isInteger( goal ) || goal < 1 ) )
	) {
		return null;
	}

	return {
		package_id: pkg.id,
		start_date: line.startDate,
		end_date: 0 === pkg.days ? line.endDate : '',
		price_minor: price,
		goal_type: line.goalType,
		goal_amount: goal,
	};
}

/**
 * What the offer comes to so far, or null when there is nothing to add up: no
 * complete line, or lines in two currencies, which the server refuses.
 *
 * @param wire     The lines as the server takes them; null where incomplete.
 * @param packages The catalogue.
 */
export function offerTotal(
	wire: ( WireLine | null )[],
	packages: Package[]
): { minor: number; currency: string } | null {
	const complete = wire.filter( ( line ): line is WireLine => null !== line );
	const currencies = new Set(
		complete.map(
			( line ) =>
				packages.find( ( entry ) => entry.id === line.package_id )
					?.currency ?? ''
		)
	);

	if ( 1 !== currencies.size ) {
		return null;
	}

	return {
		minor: complete.reduce( ( sum, line ) => sum + line.price_minor, 0 ),
		currency: [ ...currencies ][ 0 ] ?? '',
	};
}

/**
 * Whether any complete line is priced below its package, which somebody who
 * manages billing has to approve once it is saved.
 *
 * @param wire     The lines as the server takes them; null where incomplete.
 * @param packages The catalogue.
 */
export function isDiscounted(
	wire: ( WireLine | null )[],
	packages: Package[]
): boolean {
	return wire.some( ( line ) => {
		const pkg = packages.find( ( entry ) => entry.id === line?.package_id );

		return null !== line && !! pkg && line.price_minor < pkg.priceMinor;
	} );
}

/**
 * Whether the form differs from what the server holds.
 *
 * @param form   The form's lines and note.
 * @param saved  The server's.
 */
export function isDirty(
	form: { lines: FormLine[]; note: string },
	saved: { lines: FormLine[]; note: string }
): boolean {
	return JSON.stringify( form ) !== JSON.stringify( saved );
}
