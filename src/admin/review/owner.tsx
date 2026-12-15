/**
 * The campaign's account owner: who answers the advertiser.
 *
 * One choice, drawn twice — on the campaign, and in the queue's bulk
 * assignment. Both post to the bulk route, so there is one path for it.
 *
 * Strings arrive from PHP. `wp i18n make-pot` does not parse .tsx.
 */

import type { ReactElement } from 'react';
import { useState } from '@wordpress/element';
import { Button, SelectControl } from '@wordpress/components';

import { t } from '../shared/save';
import type { Owner } from './types';

/**
 * The owner options, "No owner" first.
 *
 * @param owners Staff who can own a campaign.
 */
function options( owners: Owner[] ): Array< { value: string; label: string } > {
	return [
		{ value: '0', label: t( 'ownerNone' ) },
		...owners.map( ( owner ) => ( {
			value: String( owner.id ),
			label: owner.name,
		} ) ),
	];
}

/**
 * The owner choice on one campaign. Remounted by the parent when the stored
 * owner changes, so it always starts from what the server holds.
 *
 * @param props         Component props.
 * @param props.current The stored owner, or 0.
 * @param props.owners  Who can own it.
 * @param props.busy    Whether a write is in flight.
 * @param props.onSave  Called with the chosen owner, or 0.
 */
export function OwnerPanel( {
	current,
	owners,
	busy,
	onSave,
}: {
	current: number;
	owners: Owner[];
	busy: boolean;
	onSave: ( owner: number ) => void;
} ): ReactElement {
	const [ chosen, setChosen ] = useState( String( current ) );

	return (
		<section className="aggr-panel" aria-labelledby="aggr-account-owner">
			<h2 id="aggr-account-owner" className="aggr-panel__head">
				{ t( 'ownerLabel' ) }
			</h2>
			<div className="aggr-form">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ t( 'colOwner' ) }
					help={ t( 'ownerHelp' ) }
					value={ chosen }
					options={ options( owners ) }
					onChange={ setChosen }
				/>
				<Button
					variant="secondary"
					__next40pxDefaultSize
					accessibleWhenDisabled
					disabled={ busy || chosen === String( current ) }
					onClick={ () => onSave( Number( chosen ) ) }
				>
					{ t( 'ownerSave' ) }
				</Button>
			</div>
		</section>
	);
}

/**
 * The owner choice for several campaigns, inside the queue's action modal.
 *
 * @param props            Component props.
 * @param props.owners     Who can own them.
 * @param props.onAssign   Called with the chosen owner, or 0.
 * @param props.closeModal Closes the modal.
 */
export function OwnerChoice( {
	owners,
	onAssign,
	closeModal,
}: {
	owners: Owner[];
	onAssign: ( owner: number ) => void;
	closeModal?: () => void;
} ): ReactElement {
	const [ chosen, setChosen ] = useState( '0' );

	return (
		<div className="aggr-form">
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ t( 'colOwner' ) }
				help={ t( 'ownerHelp' ) }
				value={ chosen }
				options={ options( owners ) }
				onChange={ setChosen }
			/>
			<div className="aggr-review-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ closeModal }
				>
					{ t( 'goBack' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ () => {
						closeModal?.();
						onAssign( Number( chosen ) );
					} }
				>
					{ t( 'bulkOwnerApply' ) }
				</Button>
			</div>
		</div>
	);
}
