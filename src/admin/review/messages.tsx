/**
 * The campaign's conversation: staff-only notes and messages to the advertiser.
 *
 * One thread, oldest first, each message marked with who can see it. A new
 * message defaults to staff only, so the safe choice is the one made by doing
 * nothing; telling the advertiser is a deliberate switch. Posting and removing
 * go through the screen's `write()`, which adopts the refreshed campaign the
 * server returns, so the thread drawn is the thread stored.
 *
 * Strings arrive from PHP: `wp i18n make-pot` does not parse .tsx.
 */

import type { ReactElement } from 'react';
import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	Modal,
	SelectControl,
	TextareaControl,
} from '@wordpress/components';
import { errorMessage, t } from '../shared/save';
import type { Message, MessageThread } from './types';

/** The longest message the server stores. */
const MAX_BODY = 2000;

/** The longest removal reason the server stores. */
const MAX_REASON = 500;

/**
 * Who can see a message: staff only, or shared (and whether it is feedback).
 *
 * @param props         Component props.
 * @param props.message The message.
 */
function Badge( { message }: { message: Message } ): ReactElement {
	if ( 'internal' === message.visibility ) {
		return (
			<span className="aggr-message__badge">
				{ t( 'messageStaffOnly' ) }
			</span>
		);
	}

	return (
		<span className="aggr-message__badge aggr-message__badge--shared">
			{ 'feedback' === message.kind
				? t( 'messageFeedback' )
				: t( 'messageShared' ) }
		</span>
	);
}

/**
 * Asks why a message is being removed. The reason is kept with the record.
 *
 * @param props           Component props.
 * @param props.busy      Whether a write is in flight.
 * @param props.onConfirm Called with the reason.
 * @param props.onClose   Called when staff back out.
 */
function RedactDialog( {
	busy,
	onConfirm,
	onClose,
}: {
	busy: boolean;
	onConfirm: ( reason: string ) => void;
	onClose: () => void;
} ): ReactElement {
	const [ reason, setReason ] = useState( '' );

	return (
		<Modal
			title={ t( 'messageRemoveTitle' ) }
			className="aggr-review-modal"
			focusOnMount="firstContentElement"
			onRequestClose={ onClose }
		>
			<p className="aggr-confirm-body">{ t( 'messageRemoveHelp' ) }</p>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ t( 'messageRemoveReason' ) }
				rows={ 3 }
				maxLength={ MAX_REASON }
				value={ reason }
				onChange={ setReason }
			/>
			<div className="aggr-review-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ t( 'goBack' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					// Focusable while disabled, so focus stays in the dialog.
					accessibleWhenDisabled
					disabled={ busy || '' === reason.trim() }
					onClick={ () => onConfirm( reason ) }
				>
					{ t( 'messageRemove' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Writes a new message. Remounted by the parent when the thread grows, which
 * is what empties it after a successful send and keeps the text after a
 * failed one.
 *
 * @param props        Component props.
 * @param props.busy   Whether a write is in flight.
 * @param props.onPost Called with the visibility and the text.
 */
function Composer( {
	busy,
	onPost,
}: {
	busy: boolean;
	onPost: ( visibility: string, body: string ) => void;
} ): ReactElement {
	const [ body, setBody ] = useState( '' );
	const [ visibility, setVisibility ] = useState< 'internal' | 'advertiser' >(
		'internal'
	);

	return (
		<div className="aggr-form aggr-messages__composer">
			<TextareaControl
				__nextHasNoMarginBottom
				label={ t( 'messageWrite' ) }
				rows={ 3 }
				maxLength={ MAX_BODY }
				value={ body }
				onChange={ setBody }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ t( 'messageWho' ) }
				value={ visibility }
				options={ [
					{ value: 'internal', label: t( 'messageStaffOnly' ) },
					{ value: 'advertiser', label: t( 'messageToAdvertiser' ) },
				] }
				onChange={ ( value ) =>
					setVisibility(
						'advertiser' === value ? 'advertiser' : 'internal'
					)
				}
			/>
			<Button
				variant="secondary"
				__next40pxDefaultSize
				accessibleWhenDisabled
				disabled={ busy || '' === body.trim() }
				onClick={ () => onPost( visibility, body ) }
			>
				{ 'advertiser' === visibility
					? t( 'messageSendAdvertiser' )
					: t( 'messageSaveInternal' ) }
			</Button>
		</div>
	);
}

export function Messages( {
	campaignId,
	thread,
	restPath,
	busy,
	onPost,
	onRedact,
}: {
	campaignId: number;
	thread: MessageThread;
	restPath: string;
	busy: boolean;
	onPost: ( visibility: string, body: string ) => void;
	onRedact: ( id: number, reason: string ) => void;
} ): ReactElement {
	const [ older, setOlder ] = useState< Message[] >( [] );
	const [ hasOlder, setHasOlder ] = useState< boolean | null >( null );
	const [ loading, setLoading ] = useState( false );
	const [ failure, setFailure ] = useState( '' );
	const [ redacting, setRedacting ] = useState< number | null >( null );

	/*
	 * Earlier pages are fetched on demand and kept here; the newest page comes
	 * with the campaign and is replaced whenever the campaign is re-read. An
	 * older page cannot change except by a removal, which re-reads it below.
	 */
	const items = [ ...older, ...thread.items ];
	const showOlder = null === hasOlder ? thread.has_older : hasOlder;

	const loadOlder = async (): Promise< void > => {
		const first = items[ 0 ];

		if ( ! first ) {
			return;
		}

		setLoading( true );
		setFailure( '' );

		try {
			const page = await apiFetch< MessageThread >( {
				path: addQueryArgs(
					`${ restPath }/campaigns/${ campaignId }/messages`,
					{ before: first.id }
				),
			} );

			setOlder( [ ...page.items, ...older ] );
			setHasOlder( page.has_older );
		} catch ( reason ) {
			setFailure( errorMessage( reason ) );
		} finally {
			setLoading( false );
		}
	};

	return (
		<section className="aggr-panel" aria-labelledby="aggr-messages">
			<h2 id="aggr-messages" className="aggr-panel__head">
				{ t( 'messages' ) }
			</h2>
			{ showOlder ? (
				<Button
					variant="link"
					disabled={ loading }
					onClick={ () => void loadOlder() }
				>
					{ t( 'messagesOlder' ) }
				</Button>
			) : null }
			{ '' === failure ? null : (
				<p className="aggr-form__error" role="alert">
					{ failure }
				</p>
			) }
			{ 0 === items.length ? (
				<p className="aggr-quiet">{ t( 'messagesNone' ) }</p>
			) : (
				<ol className="aggr-messages__list">
					{ items.map( ( message ) => (
						<li
							key={ message.id }
							className={
								'internal' === message.visibility
									? 'aggr-message aggr-message--internal'
									: 'aggr-message'
							}
						>
							<p className="aggr-message__meta">
								<strong>{ message.author }</strong>
								<span>{ message.at_text }</span>
								<Badge message={ message } />
							</p>
							{ message.redacted ? (
								<p className="aggr-message__body aggr-quiet">
									{ message.redaction }
								</p>
							) : (
								<>
									<p className="aggr-message__body">
										{ message.body }
									</p>
									<Button
										variant="link"
										isDestructive
										disabled={ busy }
										onClick={ () =>
											setRedacting( message.id )
										}
									>
										{ t( 'messageRemove' ) }
									</Button>
								</>
							) }
						</li>
					) ) }
				</ol>
			) }
			<Composer
				// A new newest message means the last send succeeded.
				key={ thread.items[ thread.items.length - 1 ]?.id ?? 0 }
				busy={ busy }
				onPost={ onPost }
			/>
			{ null === redacting ? null : (
				<RedactDialog
					busy={ busy }
					onClose={ () => setRedacting( null ) }
					onConfirm={ ( reason ) => {
						// A removed message may be on an older page; drop the
						// fetched pages so they are read again with it removed.
						onRedact( redacting, reason );
						setRedacting( null );
						setOlder( [] );
						setHasOlder( null );
					} }
				/>
			) }
		</section>
	);
}
