/**
 * The screen's short dialogs: a new organization, renaming one, suspending one.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import {
	Button,
	Modal,
	Notice,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { t, useAction } from '../shared/save';
import {
	ModalError,
	useCleanSlate,
	useScreen,
	type Organization,
} from './screen';

/** What `POST /organizations` answers. */
export type Created = {
	id: number;
	name: string;
	invited: boolean;
	invite_error: string;
};

/**
 * A new organization, and optionally the first person invited to it.
 *
 * The same route as "New advertiser…" in campaign review, for staff who want
 * the organization without a campaign for it yet.
 */
export function CreateModal( {
	restPath,
	onClose,
	onCreated,
}: {
	restPath: string;
	onClose: () => void;
	onCreated: ( created: Created ) => void;
} ): ReactElement {
	const [ name, setName ] = useState( '' );
	const [ email, setEmail ] = useState( '' );
	const { error, busy, run } = useAction< Created >();
	const ready = ! busy && '' !== name.trim();

	return (
		<Modal
			title={ t( 'newOrganization' ) }
			focusOnMount="firstContentElement"
			onRequestClose={ onClose }
		>
			<form
				noValidate
				onSubmit={ ( event ) => {
					event.preventDefault();

					if ( ! ready ) {
						return;
					}

					void run( () =>
						apiFetch< Created >( {
							path: restPath,
							method: 'POST',
							data: { name: name.trim(), email: email.trim() },
						} )
					).then( ( created ) => {
						if ( created ) {
							onCreated( created );
						}
					} );
				} }
			>
				<VStack spacing={ 4 }>
					{ '' === error ? null : (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<TextControl
						label={ t( 'name' ) }
						value={ name }
						autoComplete="off"
						onChange={ setName }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ t( 'contactEmail' ) }
						help={ t( 'contactHelp' ) }
						type="email"
						value={ email }
						autoComplete="off"
						onChange={ setEmail }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<HStack justify="flex-end">
						<Button variant="tertiary" onClick={ onClose }>
							{ t( 'cancel' ) }
						</Button>
						<Button
							type="submit"
							variant="primary"
							__next40pxDefaultSize
							accessibleWhenDisabled
							disabled={ ! ready }
						>
							{ t( 'create' ) }
						</Button>
					</HStack>
				</VStack>
			</form>
		</Modal>
	);
}

/** Renaming, which closes only on success — a refusal must stay readable. */
export function RenameModal( {
	items,
	closeModal,
}: {
	items: Organization[];
	closeModal?: () => void;
} ): ReactElement {
	const { restPath, busy, write } = useScreen();
	const org = items[ 0 ];
	const [ name, setName ] = useState( org?.name ?? '' );

	useCleanSlate();

	if ( ! org ) {
		return <></>;
	}

	const ready = ! busy && '' !== name.trim() && name.trim() !== org.name;

	return (
		<form
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();

				if ( ! ready ) {
					return;
				}

				void write(
					{
						path: `${ restPath }/${ org.id }`,
						method: 'PATCH',
						data: { name: name.trim() },
					},
					t( 'renamed' )
				).then( ( result ) => {
					// Only on success. Closing regardless dismissed the
					// dialog over its own error message.
					if ( result ) {
						closeModal?.();
					}
				} );
			} }
		>
			<VStack spacing={ 4 }>
				<ModalError />
				<TextControl
					label={ t( 'name' ) }
					value={ name }
					onChange={ setName }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<HStack justify="flex-end">
					<Button variant="tertiary" onClick={ closeModal }>
						{ t( 'cancel' ) }
					</Button>
					<Button
						type="submit"
						variant="primary"
						__next40pxDefaultSize
						accessibleWhenDisabled
						disabled={ ! ready }
					>
						{ t( 'rename' ) }
					</Button>
				</HStack>
			</VStack>
		</form>
	);
}

/*
 * Suspension confirms; reactivation does not. The asymmetry is the point: one
 * stops live advertising for a paying customer, the other restores it, and only
 * one of those is worth a second thought.
 */
export function SuspendModal( {
	items,
	closeModal,
}: {
	items: Organization[];
	closeModal?: () => void;
} ): ReactElement {
	const { restPath, busy, write } = useScreen();
	const org = items[ 0 ];

	useCleanSlate();

	if ( ! org ) {
		return <></>;
	}

	return (
		<VStack spacing={ 4 }>
			<ModalError />
			<Text>{ t( 'confirmSuspend' ).replace( '%s', org.name ) }</Text>
			<HStack justify="flex-end">
				<Button variant="tertiary" onClick={ closeModal }>
					{ t( 'cancel' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					__next40pxDefaultSize
					accessibleWhenDisabled
					disabled={ busy }
					onClick={ () => {
						void write(
							{
								path: `${ restPath }/${ org.id }/state`,
								method: 'POST',
								data: { state: 'suspended' },
							},
							t( 'suspended' )
						).then( ( result ) => {
							if ( result ) {
								closeModal?.();
							}
						} );
					} }
				>
					{ t( 'suspend' ) }
				</Button>
			</HStack>
		</VStack>
	);
}
