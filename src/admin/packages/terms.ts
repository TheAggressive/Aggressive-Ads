/**
 * A package's delivery defaults, and the presets a new package can start from.
 *
 * Decidable logic only, so Jest can exercise it without rendering the screen.
 * The server validates every term with the same rules as a line-item edit
 * (`Line_Item_Validator`); this file decides what the form sends.
 *
 * **What the form does not show is kept.** A package's terms may carry
 * targeting, frequency or schedule rules written through the API. The form
 * edits priority, pacing and the two caps, and a save merges those onto the
 * stored terms rather than replacing them, so it cannot flatten a rule it did
 * not display — the same promise the review screen's delivery editor makes.
 */

/** Stored terms, as the REST view returns them. */
export type Terms = Record< string, unknown >;

/** The fields this screen edits, as the text the inputs hold. */
export type TermsDraft = {
	enabled: boolean;
	priority: string;
	pacing: 'even' | 'asap';
	dailyCap: string;
	lifetimeCap: string;
};

export type Preset = {
	/** Stable key; also the i18n key of its label and suggested name. */
	key: string;
	durationDays: number;
	draft: Omit< TermsDraft, 'enabled' >;
};

/** What a line item starts with: `Line_Item_Rules::STRATEGY_DEFAULTS`. */
const DEFAULT_PRIORITY = 100;

/**
 * Starting points for the products #281 names. Each fills an ordinary form.
 *
 * Only what has a defined meaning here is preset: a run length, a priority on
 * the ladder below, and pacing. Placements and price are the publisher's, so
 * they are never guessed. The fixed-impression package leaves its lifetime
 * limit empty, because the number of impressions sold is the product.
 *
 * Priority ladder (a smaller number is served first): a takeover outranks a
 * sponsorship, which outranks a standard campaign at the line-item default.
 */
export const PRESETS: Preset[] = [
	{
		key: 'presetTakeover',
		durationDays: 7,
		draft: {
			priority: '1',
			pacing: 'asap',
			dailyCap: '0',
			lifetimeCap: '0',
		},
	},
	{
		key: 'presetSidebar',
		durationDays: 30,
		draft: {
			priority: String( DEFAULT_PRIORITY ),
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '0',
		},
	},
	{
		key: 'presetArticleSponsorship',
		durationDays: 30,
		draft: {
			priority: '10',
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '0',
		},
	},
	{
		key: 'presetFixedImpressions',
		durationDays: 30,
		draft: {
			priority: String( DEFAULT_PRIORITY ),
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '',
		},
	},
	{
		key: 'presetLocalMonthly',
		durationDays: 30,
		draft: {
			priority: String( DEFAULT_PRIORITY ),
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '0',
		},
	},
	{
		key: 'presetMultiPlacement',
		durationDays: 30,
		draft: {
			priority: '10',
			pacing: 'even',
			dailyCap: '0',
			lifetimeCap: '0',
		},
	},
];

function numberText( value: unknown, fallback: number ): string {
	return 'number' === typeof value && Number.isInteger( value )
		? String( value )
		: String( fallback );
}

/** The form's view of stored terms. Empty terms are "no defaults". */
export function readTerms( terms: Terms ): TermsDraft {
	return {
		enabled: Object.keys( terms ).length > 0,
		priority: numberText( terms.priority, DEFAULT_PRIORITY ),
		pacing: 'asap' === terms.pacing_mode ? 'asap' : 'even',
		dailyCap: numberText( terms.daily_cap, 0 ),
		lifetimeCap: numberText( terms.lifetime_cap, 0 ),
	};
}

/**
 * The `line_item_terms` a save sends.
 *
 * Off sends `{}`, which clears the terms. On merges the edited fields onto
 * what is stored, keeping anything the form does not show. A blank number is
 * sent as text, unchanged, so the server refuses it with its own message
 * rather than this file quietly turning "nothing typed" into 0.
 *
 * @param draft  The form's state.
 * @param stored The terms the package has now.
 */
export function compileTerms( draft: TermsDraft, stored: Terms ): Terms {
	if ( ! draft.enabled ) {
		return {};
	}

	const whole = ( text: string ): number | string =>
		/^\d+$/.test( text.trim() ) ? Number( text.trim() ) : text;

	return {
		...stored,
		priority: whole( draft.priority ),
		pacing_mode: draft.pacing,
		daily_cap: whole( draft.dailyCap ),
		lifetime_cap: whole( draft.lifetimeCap ),
	};
}

/** The preset with this key, or undefined for "blank". */
export function presetFor( key: string ): Preset | undefined {
	return PRESETS.find( ( preset ) => preset.key === key );
}
