/**
 * Who belongs to an organization, in the row's action modal: remove somebody,
 * make a member the owner, invite somebody new.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Notice,
	Spinner,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { errorMessage, t } from '../shared/save';
import {
	ModalError,
	useCleanSlate,
	useScreen,
	type Member,
	type Organization,
	type OrganizationDetail,
} from './screen';

/**
 * Invites one address. What was typed is cleared only once it has gone out, so
 * a refused one can be corrected rather than typed again.
 */
function Invite( {
	busy,
	onInvite,
}: {
	busy: boolean;
	onInvite: ( email: string ) => Promise< boolean >;
} ): ReactElement {
	const [ email, setEmail ] = useState( '' );
	const typed = email.trim();

	return (
		<form
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();

				if ( busy || '' === typed ) {
					return;
				}

				void onInvite( typed ).then( ( sent ) => {
					if ( sent ) {
						setEmail( '' );
					}
				} );
			} }
		>
			<VStack spacing={ 2 }>
				<HStack
					justify="flex-start"
					alignment="flex-end"
					spacing={ 3 }
					wrap
				>
					<div className="aggr-org-invite">
						<TextControl
							label={ t( 'inviteMember' ) }
							type="email"
							value={ email }
							autoComplete="off"
							onChange={ setEmail }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					</div>
					<Button
						type="submit"
						variant="secondary"
						__next40pxDefaultSize
						accessibleWhenDisabled
						disabled={ busy || '' === typed }
					>
						{ t( 'invite' ) }
					</Button>
				</HStack>
				<Text variant="muted">{ t( 'inviteHelp' ) }</Text>
			</VStack>
		</form>
	);
}

/**
 * The two corrections staff actually need.
 *
 * Moving somebody between organizations is remove-here then invite-there. There
 * is no single "move": a portal account belongs to exactly one organization, so
 * the intermediate state is real — the person loses portal access until they
 * accept the new invitation — and a button that hid that would be lying about
 * what it did.
 */
function Roster( {
	members,
	busy,
	onTransfer,
	onRemove,
}: {
	members: Member[];
	busy: boolean;
	onTransfer: ( member: Member ) => void;
	onRemove: ( member: Member ) => void;
} ): ReactElement {
	return (
		<>
			{ members.some( ( member ) => ! member.is_owner ) ? null : (
				<Text variant="muted">
					{ t( 0 === members.length ? 'nobodyYet' : 'onlyOwner' ) }
				</Text>
			) }

			{ members.map( ( member ) => (
				<HStack key={ member.id } justify="space-between" wrap>
					<VStack spacing={ 0 }>
						<span>
							{ member.name }
							{ member.is_owner ? ` — ${ t( 'ownerTag' ) }` : '' }
						</span>
						<span>{ member.email }</span>
					</VStack>
					{ member.is_owner ? null : (
						<HStack
							justify="flex-end"
							spacing={ 2 }
							expanded={ false }
						>
							<Button
								variant="tertiary"
								accessibleWhenDisabled
								disabled={ busy }
								aria-label={ `${ t( 'makeOwner' ) }: ${
									member.name
								}` }
								onClick={ () => onTransfer( member ) }
							>
								{ t( 'makeOwner' ) }
							</Button>
							<Button
								variant="tertiary"
								isDestructive
								accessibleWhenDisabled
								disabled={ busy }
								aria-label={ `${ t( 'removeMember' ) }: ${
									member.name
								}` }
								onClick={ () => onRemove( member ) }
							>
								{ t( 'removeMember' ) }
							</Button>
						</HStack>
					) }
				</HStack>
			) ) }
		</>
	);
}

/**
 * The roster modal, which owns the roster it shows.
 *
 * It fetches on mount rather than reading a map held by the screen, because
 * the screen cannot hand anything to a modal DataViews has already frozen.
 */
export function MembersModal( {
	items,
}: {
	items: Organization[];
	closeModal?: () => void;
} ): ReactElement {
	const { restPath, busy, write } = useScreen();
	const org = items[ 0 ];
	const orgId = org?.id ?? 0;

	const [ roster, setRoster ] = useState< Member[] | undefined >( undefined );
	const [ failed, setFailed ] = useState( '' );
	const [ done, setDone ] = useState( '' );
	const list = useRef< HTMLDivElement >( null );

	useCleanSlate();

	useEffect( () => {
		if ( orgId <= 0 ) {
			return;
		}

		let live = true;

		setFailed( '' );

		apiFetch< { organization: OrganizationDetail } >( {
			path: `${ restPath }/${ orgId }/detail`,
		} )
			.then( ( result ) => {
				if ( live ) {
					setRoster( result.organization.member_list );
				}
			} )
			.catch( ( reason: unknown ) => {
				// A spinner that never resolves says nothing. This is the
				// failure the first version of this screen shipped: the catch
				// was empty, so a failed fetch and a slow one looked identical.
				if ( live ) {
					setFailed( errorMessage( reason ) || t( 'loadFailed' ) );
				}
			} );

		return () => {
			live = false;
		};
	}, [ restPath, orgId ] );

	if ( ! org ) {
		return <></>;
	}

	if ( '' !== failed ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ failed }
			</Notice>
		);
	}

	if ( undefined === roster ) {
		// Undefined is "not fetched yet", which is not the same fact as an
		// empty roster, and must not render as one.
		return <Spinner />;
	}

	/**
	 * Applies a membership change and adopts the roster the server returns.
	 *
	 * The outcome is said here and not on the page: this modal stays open for
	 * the next change, and covers anything the page says behind it.
	 */
	const apply = async (
		options: Record< string, unknown >,
		message: string
	): Promise< boolean > => {
		setDone( '' );

		const result = await write( options, '' );

		if ( ! result ) {
			return false;
		}

		if ( result.organization ) {
			setRoster( result.organization.member_list );
		}

		setDone( message );

		return true;
	};

	// The pressed button goes with its row, and focus would go with it.
	const applyToRow = async (
		options: Record< string, unknown >,
		message: string
	): Promise< void > => {
		if ( await apply( options, message ) ) {
			list.current?.focus();
		}
	};

	return (
		<VStack spacing={ 4 }>
			<ModalError />
			{ '' === done ? null : (
				<Notice status="success" onRemove={ () => setDone( '' ) }>
					{ done }
				</Notice>
			) }
			<VStack
				spacing={ 4 }
				ref={ list }
				tabIndex={ -1 }
				role="group"
				aria-label={ t( 'membersSection' ) }
				className="aggr-org-members"
			>
				<Roster
					members={ roster }
					busy={ busy }
					onTransfer={ ( member ) =>
						void applyToRow(
							{
								path: `${ restPath }/${ org.id }/owner`,
								method: 'POST',
								data: { user_id: member.id },
							},
							t( 'ownerChanged' )
						)
					}
					onRemove={ ( member ) =>
						void applyToRow(
							{
								path: `${ restPath }/${ org.id }/members/${ member.id }`,
								method: 'DELETE',
							},
							t( 'memberRemoved' )
						)
					}
				/>
			</VStack>
			<Invite
				busy={ busy }
				onInvite={ ( email ) =>
					apply(
						{
							path: `${ restPath }/${ org.id }/members`,
							method: 'POST',
							data: { email },
						},
						t( 'invited' )
					)
				}
			/>
		</VStack>
	);
}
