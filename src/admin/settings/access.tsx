/**
 * Who can review campaigns, in Settings.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import {
	Button,
	Notice,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { initialsOf } from '../shared/initials';
import { errorMessage, t } from '../shared/save';

export type Person = {
	id: number;
	name: string;
	email: string;
	roles: string;
	is_admin: boolean;
};

/**
 * The review roster, which saves on the action rather than on change.
 *
 * Access is not a setting and is deliberately not autosaved. Granting somebody
 * the ability to read every organization's unpublished work is a decision, not
 * an adjustment, and a decision should happen when it is asked for — not a
 * second after the last keystroke of a half-typed username that might resolve
 * to somebody else entirely.
 *
 * Every response carries the roster back, so the list is the server's answer
 * rather than a guess about what the server did.
 */
export function Access( {
	initial,
	path,
}: {
	initial: Person[];
	path: string;
} ): ReactElement {
	const [ roster, setRoster ] = useState( initial );
	const [ identifier, setIdentifier ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ done, setDone ] = useState( '' );

	const call = (
		options: Record< string, unknown >,
		message: string,
		after?: () => void
	): void => {
		setBusy( true );
		setError( '' );
		setDone( '' );

		apiFetch< { roster: Person[] } >( options )
			.then( ( result ) => {
				setRoster( result.roster );
				setDone( message );
				after?.();
			} )
			.catch( ( reason: unknown ) => setError( errorMessage( reason ) ) )
			.finally( () => setBusy( false ) );
	};

	const grant = (): void => {
		const user = identifier.trim();

		// Enter submits the form whatever the button's state.
		if ( busy || '' === user ) {
			return;
		}

		// Only giving access empties the field: removing somebody else must
		// not discard a name half typed into it.
		call(
			{ path, method: 'POST', data: { user } },
			t( 'accessGranted' ),
			() => setIdentifier( '' )
		);
	};

	const revoke = ( person: Person ): void => {
		if (
			! window.confirm(
				t( 'accessRemoveConfirm' ).replace( '%s', () => person.name )
			)
		) {
			return;
		}

		call(
			{ path: `${ path }/${ person.id }`, method: 'DELETE' },
			t( 'accessRemoved' )
		);
	};

	return (
		<VStack spacing={ 4 }>
			{ error ? (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) : null }
			{ done ? (
				<Notice status="success" onRemove={ () => setDone( '' ) }>
					{ done }
				</Notice>
			) : null }

			{ roster.length === 0 ? (
				<p>{ t( 'accessEmpty' ) }</p>
			) : (
				<VStack spacing={ 3 }>
					{ roster.map( ( person ) => (
						<HStack key={ person.id } justify="space-between">
							<span className="aggr-named">
								<span
									className="aggr-initials aggr-initials--person"
									aria-hidden="true"
								>
									{ initialsOf( person.name ) }
								</span>
								<VStack spacing={ 0 }>
									<strong>{ person.name }</strong>
									<span>{ person.email }</span>
								</VStack>
							</span>
							{ person.is_admin ? (
								<span>{ t( 'alwaysAdmin' ) }</span>
							) : (
								<HStack
									justify="flex-end"
									spacing={ 3 }
									expanded={ false }
								>
									<span>{ person.roles }</span>
									<Button
										variant="tertiary"
										isDestructive
										disabled={ busy }
										// The row shows a name; the button
										// alone would just say "Remove" to a
										// screen reader moving control to
										// control.
										aria-label={ `${ t( 'remove' ) }: ${
											person.name
										}` }
										onClick={ () => revoke( person ) }
									>
										{ t( 'remove' ) }
									</Button>
								</HStack>
							) }
						</HStack>
					) ) }
				</VStack>
			) }

			<form
				onSubmit={ ( event ) => {
					event.preventDefault();
					grant();
				} }
			>
				<HStack justify="flex-start" alignment="flex-end" spacing={ 3 }>
					<TextControl
						label={ t( 'addReviewer' ) }
						value={ identifier }
						autoComplete="off"
						onChange={ setIdentifier }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<Button
						variant="secondary"
						type="submit"
						__next40pxDefaultSize
						disabled={ busy || '' === identifier.trim() }
					>
						{ t( 'add' ) }
					</Button>
				</HStack>
				<Text variant="muted" className="aggr-settings-access-hint">
					{ t( 'addReviewerHint' ) }
				</Text>
			</form>
		</VStack>
	);
}
