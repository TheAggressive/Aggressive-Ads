/**
 * The pure parts of the Under-delivery screen: the tone of each state, what
 * may be done with a row, and how far a flight got.
 *
 * Kept out of the components so they can be tested without a DOM.
 */

import type { Tone } from '../shared/state';

export type Shortfall = {
	id: number;
	campaignId: number;
	campaign: string;
	campaignUrl: string;
	organization: string;
	metric: string;
	goal: number;
	delivered: number;
	owed: number;
	thresholdPct: number;
	state: string;
	detectedAt: number;
	resolvedAt: number;
	reason: string;
	makeGoodId: number;
	makeGoodUrl: string;
};

/** Every state the server stores, in the order the filter lists them. */
export const STATES = [
	'at_risk',
	'underdelivered',
	'met',
	'made_good',
	'credited',
	'waived',
] as const;

/**
 * The tone of a state: emphasis over the word, never on its own.
 *
 * Under-delivered is owed to someone; behind pace may still recover.
 *
 * @param state The shortfall's state.
 */
export function toneOf( state: string ): Tone {
	switch ( state ) {
		case 'underdelivered':
			return 'danger';
		case 'at_risk':
			return 'attention';
		case 'made_good':
		case 'credited':
		case 'met':
			return 'live';
		default:
			return 'neutral';
	}
}

/**
 * Whether the row can still be resolved. Only a finished flight that fell
 * short is owed anything; one behind pace may still catch up.
 *
 * @param item The row.
 */
export function isOpen( item: Shortfall ): boolean {
	return 'underdelivered' === item.state && item.owed > 0;
}

/**
 * Share of the goal delivered, as a whole percent, rounded down so a flight
 * one impression short never reads as 100%.
 *
 * @param delivered What was delivered.
 * @param goal      The goal.
 */
export function deliveredPercent( delivered: number, goal: number ): number {
	if ( goal <= 0 ) {
		return 0;
	}

	return Math.floor( ( Math.max( 0, delivered ) * 100 ) / goal );
}
