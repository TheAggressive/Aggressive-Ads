/**
 * One package on the Packages screen, with what can be done without opening it.
 */

import type { ReactElement } from 'react';
import { Button } from '@wordpress/components';
import { Icon } from '../shared/icon';
import { toAmount } from '../shared/money';
import { SaveError, t } from '../shared/save';
import { State } from '../shared/state';
import {
	decimalsOf,
	type CardChange,
	type Package,
	type Placement,
} from './catalogue';
import { readTerms, type TermsDraft } from './terms';

/** The id of a card's Edit button, which every card has. */
export function editButtonId( id: number ): string {
	return `aggr-package-edit-${ id }`;
}

/**
 * One package as the product it is: name, price, run length, placements.
 *
 * Every package used to be an always-open form with its own Save button, so
 * finding the price of one meant scrolling past every field of every other,
 * and nothing showed which were on sale or which was the default without
 * reading toggles. A catalogue is read far more often than it is edited, so
 * the card is for reading and the form moves into a dialog.
 *
 * Cards rather than a table because a catalogue is a handful of offers, and
 * the portal already shows advertisers these same packages as cards.
 */
export function PackageCard( {
	row,
	placements,
	goalLabels,
	busy,
	error,
	onEdit,
	onCopy,
	onChange,
}: {
	row: Package;
	placements: Placement[];
	goalLabels: Record< string, string >;
	busy: boolean;
	error: string;
	onEdit: () => void;
	onCopy: () => void;
	onChange: ( what: CardChange ) => void;
} ): ReactElement {
	const headingId = `aggr-package-${ row.id }`;
	const included = placements.filter( ( placement ) =>
		row.placement_ids.includes( placement.id )
	);

	const turn: CardChange = row.is_active ? 'deactivate' : 'activate';
	const actions: { key: string; act: () => void }[] = [
		{ key: turn, act: () => onChange( turn ) },
		// Only a package on offer can be the one offered first.
		...( row.is_active && ! row.is_default
			? [
					{
						key: 'makeDefault',
						act: () => onChange( 'makeDefault' ),
					},
			  ]
			: [] ),
		{ key: 'duplicate', act: onCopy },
	];

	return (
		<article
			className={
				row.is_active
					? 'aggr-package-card'
					: 'aggr-package-card aggr-package-card--inactive'
			}
			aria-labelledby={ headingId }
		>
			<div className="aggr-package-card__head">
				<h2 id={ headingId }>{ row.name }</h2>
				<span className="aggr-package-card__badges">
					{ row.is_default ? (
						// Neutral: being the default is a fact, not a warning.
						<State tone="neutral">{ t( 'defaultBadge' ) }</State>
					) : null }
					{ row.is_active ? (
						<State tone="live">{ t( 'active' ) }</State>
					) : (
						<State tone="neutral">{ t( 'inactiveBadge' ) }</State>
					) }
				</span>
			</div>

			<p className="aggr-package-card__price">
				<span className="aggr-package-card__currency">
					{ row.currency }
				</span>{ ' ' }
				{ toAmount( row.price_cents, decimalsOf( row.currency ) ) }
			</p>

			<p className="aggr-package-card__meta">
				<Icon name="clock" size={ 14 } />
				{ row.custom_duration
					? t( 'customDuration' )
					: sprintfDays( row.duration_days ) }
			</p>

			{ Object.keys( row.line_item_terms ).length > 0 ? (
				<p className="aggr-package-card__meta">
					{ termsSummary(
						readTerms( row.line_item_terms ),
						goalLabels
					) }
				</p>
			) : null }

			{ included.length > 0 ? (
				<ul
					className="aggr-package-card__placements"
					aria-label={ t( 'placements' ) }
				>
					{ included.map( ( placement ) => (
						<li key={ placement.id }>
							{ placement.name }
							<span>{ placement.size }</span>
						</li>
					) ) }
				</ul>
			) : (
				<p className="aggr-package-card__none">
					{ t( 'noPlacementsChosen' ) }
				</p>
			) }

			<SaveError message={ error } onRetry={ undefined } />

			<div className="aggr-package-card__foot">
				<Button
					id={ editButtonId( row.id ) }
					variant="secondary"
					onClick={ onEdit }
					// "Edit" alone, moving control to control, does not say
					// which package; the visible word stays first so a voice
					// user can still say what they see.
					aria-label={ `${ t( 'edit' ) }: ${ row.name }` }
				>
					{ t( 'edit' ) }
				</Button>
				{ actions.map( ( { key, act } ) => (
					<Button
						// One button that turns over, so the keyboard stays on it.
						key={ 'deactivate' === key ? 'activate' : key }
						variant="tertiary"
						accessibleWhenDisabled
						disabled={ busy }
						onClick={ act }
						aria-label={ `${ t( key ) }: ${ row.name }` }
					>
						{ t( key ) }
					</Button>
				) ) }
			</div>
		</article>
	);
}

/** One line naming a package's delivery defaults, for its card. */
function termsSummary(
	terms: TermsDraft,
	goalLabels: Record< string, string >
): string {
	const parts = [
		`${ t( 'priority' ) } ${ terms.priority }`,
		'asap' === terms.pacing ? t( 'pacingAsap' ) : t( 'pacingEven' ),
	];

	// The reporting expectation, when the package sells one.
	if ( 'none' !== terms.goalType ) {
		const amount = Number( terms.goalAmount );

		parts.push(
			t( 'goalSummary' )
				.replace(
					'%1$s',
					Number.isFinite( amount )
						? amount.toLocaleString()
						: terms.goalAmount
				)
				.replace(
					'%2$s',
					goalLabels[ terms.goalType ] ?? terms.goalType
				)
		);
	}

	return parts.join( ' · ' );
}

/** "30 days", in the translator's plural form. */
function sprintfDays( days: number ): string {
	return ( 1 === days ? t( 'dayOne' ) : t( 'dayMany' ) ).replace(
		'%d',
		String( days )
	);
}
