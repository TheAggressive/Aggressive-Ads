/**
 * One Stripe credential: its state, and the way to add, replace or remove it.
 *
 * Write-only. The row shows whether the credential is set, the last four
 * characters of a stored one, and why a missing or unreadable one matters.
 * Adding or replacing opens one password field in place; nothing sits empty
 * on the screen until it is wanted. Removing asks first, because without the
 * key invoices stop, and without the signing secret payments go unseen.
 */

import type { KeyboardEvent, ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Notice,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { t, useAction } from '../shared/save';
import { Icon } from '../shared/icon';
import type { Credential, StripeStatus } from './stripe';

export type Which = 'secret_key' | 'webhook_secret';

/** Which strings belong to which credential. */
const TEXT = {
	secret_key: {
		label: 'stripeSecretKey',
		missing: 'stripeSecretMissing',
		help: 'stripeSecretKeyHelp',
		confirm: 'stripeConfirmRemoveSecret',
	},
	webhook_secret: {
		label: 'stripeSigningSecret',
		missing: 'stripeSigningMissing',
		help: 'stripeSigningSecretHelp',
		confirm: 'stripeConfirmRemoveSigning',
	},
} as const;

/** What the row says about the credential, and whether that is good. */
function summary(
	credential: Credential,
	which: Which
): {
	ok: boolean;
	text: string;
} {
	if ( ! credential.set ) {
		return { ok: false, text: t( TEXT[ which ].missing ) };
	}

	if ( ! credential.readable ) {
		return { ok: false, text: t( 'stripeUnreadable' ) };
	}

	return {
		ok: true,
		text:
			'•••• ' +
			credential.last4 +
			( 'stored' === credential.source
				? ''
				: ' · ' + t( 'stripeFromConfig' ) ),
	};
}

export function CredentialRow( {
	which,
	credential,
	mayChange,
	path,
	onChanged,
}: {
	which: Which;
	credential: Credential;
	mayChange: boolean;
	path: string;
	onChanged: ( status: StripeStatus, message: string ) => void;
} ): ReactElement {
	const [ mode, setMode ] = useState< 'view' | 'edit' | 'remove' >( 'view' );
	const [ value, setValue ] = useState( '' );
	const { error, busy, run, clearError } = useAction< StripeStatus >();
	const field = useRef< HTMLDivElement >( null );
	const confirm = useRef< HTMLButtonElement >( null );
	const opener = useRef< HTMLButtonElement >( null );
	const { ok, text } = summary( credential, which );
	const stored = 'stored' === credential.source;
	const editable = mayChange && 'stored' === credential.source;
	const addable = mayChange && '' === credential.source;
	const label = t( TEXT[ which ].label );

	// Into the field or the question as it opens, and back to the button
	// that opened it as it closes, so a keyboard user is never left behind.
	useEffect( () => {
		if ( 'edit' === mode ) {
			field.current
				?.querySelector< HTMLInputElement >( 'input' )
				?.focus();
		} else if ( 'remove' === mode ) {
			confirm.current?.focus();
		}
	}, [ mode ] );

	const close = (): void => {
		setMode( 'view' );
		setValue( '' );
		clearError();
		window.setTimeout( () => opener.current?.focus() );
	};

	const send = async ( method: 'POST' | 'DELETE' ): Promise< void > => {
		const result = await run( () =>
			apiFetch< StripeStatus >(
				'POST' === method
					? { path, method, data: { [ which ]: value } }
					: { path: `${ path }?credential=${ which }`, method }
			)
		);

		if ( result ) {
			onChanged(
				result,
				t( 'POST' === method ? 'stripeSaved' : 'stripeRemoved' )
			);
			close();
		}
	};

	return (
		<li
			className={
				ok
					? 'aggr-stripe-key'
					: 'aggr-stripe-key aggr-stripe-key--missing'
			}
		>
			<div className="aggr-stripe-key__row">
				<span className="aggr-stripe-key__mark" aria-hidden="true">
					<Icon name={ ok ? 'check' : 'warning' } size={ 16 } />
				</span>
				<span className="aggr-stripe-key__label">{ label }</span>
				<span className="aggr-stripe-key__value">{ text }</span>
				{ 'view' === mode && ( editable || addable ) ? (
					<HStack
						className="aggr-stripe-key__actions"
						justify="flex-end"
						spacing={ 1 }
						expanded={ false }
					>
						<Button
							ref={ opener }
							variant="secondary"
							size="compact"
							onClick={ () => setMode( 'edit' ) }
							aria-label={ `${ t(
								stored ? 'stripeReplace' : 'stripeAdd'
							) } ${ label }` }
						>
							{ t( stored ? 'stripeReplace' : 'stripeAdd' ) }
						</Button>
						{ editable ? (
							<Button
								variant="tertiary"
								size="compact"
								isDestructive
								onClick={ () => setMode( 'remove' ) }
								aria-label={ `${ t(
									'stripeRemove'
								) } ${ label }` }
							>
								{ t( 'stripeRemove' ) }
							</Button>
						) : null }
					</HStack>
				) : null }
			</div>

			{ 'edit' === mode ? (
				<form
					className="aggr-stripe-key__editor"
					onSubmit={ ( event ) => {
						event.preventDefault();
						void send( 'POST' );
					} }
				>
					<VStack spacing={ 2 }>
						<div ref={ field }>
							<TextControl
								label={ label }
								hideLabelFromVision
								help={ t( TEXT[ which ].help ) }
								type="password"
								autoComplete="off"
								spellCheck={ false }
								onKeyDown={ ( event: KeyboardEvent ) => {
									if ( 'Escape' === event.key ) {
										close();
									}
								} }
								value={ value }
								onChange={ ( next: string ) => {
									clearError();
									setValue( next );
								} }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
						</div>
						{ error ? (
							<Notice status="error" isDismissible={ false }>
								{ error }
							</Notice>
						) : null }
						<HStack justify="flex-start" spacing={ 2 }>
							<Button
								type="submit"
								variant="primary"
								__next40pxDefaultSize
								isBusy={ busy }
								disabled={ busy || '' === value.trim() }
							>
								{ t( 'stripeSaveKey' ) }
							</Button>
							<Button
								variant="tertiary"
								__next40pxDefaultSize
								disabled={ busy }
								onClick={ close }
							>
								{ t( 'cancel' ) }
							</Button>
						</HStack>
					</VStack>
				</form>
			) : null }

			{ 'remove' === mode ? (
				<div className="aggr-stripe-key__editor">
					<VStack spacing={ 2 }>
						<p>{ t( TEXT[ which ].confirm ) }</p>
						{ error ? (
							<Notice status="error" isDismissible={ false }>
								{ error }
							</Notice>
						) : null }
						<HStack justify="flex-start" spacing={ 2 }>
							<Button
								ref={ confirm }
								variant="primary"
								isDestructive
								__next40pxDefaultSize
								isBusy={ busy }
								disabled={ busy }
								onClick={ () => void send( 'DELETE' ) }
							>
								{ t( 'stripeRemove' ) }
							</Button>
							<Button
								variant="tertiary"
								__next40pxDefaultSize
								disabled={ busy }
								onClick={ close }
							>
								{ t( 'cancel' ) }
							</Button>
						</HStack>
					</VStack>
				</div>
			) : null }
		</li>
	);
}
