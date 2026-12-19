/**
 * The pure parts of the Opportunities screen: the kinds, their labels and
 * tones.
 *
 * Kept out of the components so they can be tested without a DOM.
 */

import type { Tone } from '../shared/state';

export type Fact = { label: string; value: string };

export type Opportunity = {
	id: string;
	kind: string;
	subjectId: number;
	fact: number;
	organization: string;
	campaign: string;
	campaignUrl: string;
	rule: string;
	facts: Fact[];
	actionLabel: string;
	actionUrl: string;
};

/** Every kind the server lists, most urgent first. */
export const KINDS = [
	'under_delivered',
	'behind_pace',
	'ending_soon',
	'click_rate_fell',
	'larger_package',
	'lapsed',
] as const;

/** The string key of each kind's name. */
export const KIND_LABELS: Record< string, string > = {
	under_delivered: 'kindUnderDelivered',
	behind_pace: 'kindBehindPace',
	ending_soon: 'kindEndingSoon',
	click_rate_fell: 'kindClickRateFell',
	larger_package: 'kindLargerPackage',
	lapsed: 'kindLapsed',
};

/**
 * The tone of a kind: emphasis over the word, never on its own.
 *
 * Delivery already owed, then what has a deadline, then what has none.
 *
 * @param kind The opportunity's kind.
 */
export function toneOf( kind: string ): Tone {
	switch ( kind ) {
		case 'under_delivered':
			return 'danger';
		case 'behind_pace':
		case 'ending_soon':
			return 'attention';
		default:
			return 'neutral';
	}
}

/**
 * A filter value as the REST enum spells it, or '' for every kind.
 *
 * @param value    The filter's value.
 * @param operator Its operator; only `is` is offered.
 */
export function kindFilter( value: unknown, operator?: string ): string {
	if ( operator && 'is' !== operator ) {
		return '';
	}

	const kind = String( value ?? '' );

	return ( KINDS as readonly string[] ).includes( kind ) ? kind : '';
}
