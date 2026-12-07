/**
 * A package's delivery defaults, and the presets a new package can start from.
 *
 * Decidable logic only, so Jest can exercise it without rendering the screen.
 * The server validates every term with the same rules as a line-item edit
 * (`Line_Item_Validator`); this file decides what the form sends.
 *
 * **What the form does not show is kept.** A package's terms may carry
 * frequency or schedule rules written through the API. The form edits
 * priority, pacing, the two caps, the delivery goal and the targeting, and a
 * save merges those onto the
 * stored terms rather than replacing them, so it cannot flatten a rule it did
 * not display — the same promise the review screen's delivery editor makes.
 */

import {
	compileTargeting,
	parseObject,
	readTargeting,
	type FieldView,
	type TargetingRow,
} from '../shared/policy';

/** Stored terms, as the REST view returns them. */
export type Terms = Record< string, unknown >;

/** The fields this screen edits, as the text the inputs hold. */
export type TermsDraft = {
	enabled: boolean;
	priority: string;
	pacing: 'even' | 'asap';
	dailyCap: string;
	lifetimeCap: string;

	/*
	 * What the campaign is sold to deliver, which is what its reports measure
	 * progress and pacing against (`Report_Goal`): the package's reporting
	 * expectation. A `Line_Item_Rules::GOAL_TYPES` key.
	 */
	goalType: string;
	goalAmount: string;

	/*
	 * Who a campaign sold from the package is shown to: the same rule tree a
	 * line item's targeting is (`Targeting_Rules`), read by the review screen's
	 * own logic. A tree the rows cannot show stays as JSON text.
	 */
	targeting: FieldView< TargetingRow[] >;
};

/**
 * The goals a report can measure, and so the ones a package offers.
 *
 * Spend and share of voice are valid line-item goals, but every report reads
 * them as "Not measured"; a package presetting one would promise a report it
 * cannot show. A stored one is still offered, so a save does not change it.
 */
export const MEASURABLE_GOALS = [ 'impressions', 'clicks', 'conversions' ];

export type Preset = {
	/** Stable key; also the i18n key of its label and suggested name. */
	key: string;
	durationDays: number;
	draft: Omit< TermsDraft, 'enabled' | 'targeting' >;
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
			goalType: 'none',
			goalAmount: '0',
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
			goalType: 'none',
			goalAmount: '0',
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
			goalType: 'none',
			goalAmount: '0',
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
			// The impressions sold are both what it reports against and where
			// it stops; the amount follows the lifetime limit as it is typed.
			goalType: 'impressions',
			goalAmount: '',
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
			goalType: 'none',
			goalAmount: '0',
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
			goalType: 'none',
			goalAmount: '0',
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
		goalType:
			'string' === typeof terms.goal_type && '' !== terms.goal_type
				? terms.goal_type
				: 'none',
		goalAmount: numberText( terms.goal_amount, 0 ),
		targeting: readStoredTargeting( terms.targeting_rules ),
	};
}

/**
 * Stored targeting, which the line-item rules keep as JSON text.
 *
 * Text that is not an object is shown as it is, for the server to refuse,
 * rather than read as "no targeting" and lost on the next save.
 *
 * @param stored `targeting_rules` as the view returns it.
 */
function readStoredTargeting( stored: unknown ): FieldView< TargetingRow[] > {
	if ( 'string' === typeof stored ) {
		const parsed = parseObject( stored );

		return parsed.ok
			? readTargeting( parsed.value )
			: { mode: 'raw', text: stored };
	}

	if ( 'object' === typeof stored && null !== stored ) {
		return readTargeting( stored as Record< string, unknown > );
	}

	return { mode: 'form', value: [] };
}

/**
 * Why the targeting cannot be sent, as an i18n key, or '' when it can.
 *
 * A condition with no value is refused here, where it is: sent, it would be
 * the server's general policy error about a field the reader cannot see.
 * Raw text that is not JSON is the server's to refuse, by name.
 *
 * @param draft The form's state.
 */
export function targetingProblem( draft: TermsDraft ): string {
	if ( ! draft.enabled || 'raw' === draft.targeting.mode ) {
		return '';
	}

	const compiled = compileTargeting( draft.targeting.value );

	return compiled.ok ? '' : compiled.error;
}

/** The targeting a save sends: an object, or raw text as typed. */
function targetingTerms( view: FieldView< TargetingRow[] > ): unknown {
	if ( 'raw' === view.mode ) {
		const parsed = parseObject( view.text );

		return parsed.ok ? parsed.value : view.text;
	}

	const compiled = compileTargeting( view.value );

	return compiled.ok ? compiled.value : {};
}

/**
 * The goal choices: none, the measurable ones, and whatever is stored.
 *
 * @param labels  Every goal's name, from `Line_Item_Labels::goal_labels()`.
 * @param current The goal the form holds now.
 */
export function goalOptions(
	labels: Record< string, string >,
	current: string
): Array< { label: string; value: string } > {
	const keys = [ 'none', ...MEASURABLE_GOALS ];

	if ( ! keys.includes( current ) ) {
		keys.push( current );
	}

	return keys.map( ( key ) => ( {
		value: key,
		label: labels[ key ] ?? key,
	} ) );
}

/**
 * A new lifetime limit, carrying an impressions goal that was following it.
 *
 * A fixed-impression package sells one number: where delivery stops and what
 * the reports measure. Typed once into the limit, it fills the goal too, for
 * as long as the goal still matched the limit (or was empty). A goal changed
 * on purpose is left alone.
 *
 * @param draft       The form's state.
 * @param lifetimeCap The limit as now typed.
 */
export function withLifetimeCap(
	draft: TermsDraft,
	lifetimeCap: string
): TermsDraft {
	const following =
		'impressions' === draft.goalType &&
		( '' === draft.goalAmount.trim() ||
			draft.goalAmount === draft.lifetimeCap );

	return {
		...draft,
		lifetimeCap,
		goalAmount: following ? lifetimeCap : draft.goalAmount,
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
		goal_type: draft.goalType,
		// No goal has no amount; the validator zeroes it too.
		goal_amount: 'none' === draft.goalType ? 0 : whole( draft.goalAmount ),
		targeting_rules: targetingTerms( draft.targeting ),
	};
}

/** The preset with this key, or undefined for "blank". */
export function presetFor( key: string ): Preset | undefined {
	return PRESETS.find( ( preset ) => preset.key === key );
}
