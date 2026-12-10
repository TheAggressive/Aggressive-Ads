/**
 * The Stripe keys, under the billing switch.
 *
 * Write-only. The server never sends a key back; this shows whether each one
 * is set, where from, its mode and its last four characters, and offers empty
 * fields to replace them. A key is checked with Stripe before it is stored, so
 * a refusal arrives here as an error, not at the first invoice.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import {
	Button,
	Notice,
	TextControl,
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { t, useAction } from '../shared/save';

export type Credential = {
	set: boolean;
	source: '' | 'stored' | 'constant';
	readable: boolean;
	mode: '' | 'test' | 'live';
	last4: string;
};

export type StripeStatus = {
	secret_key: Credential;
	webhook_secret: Credential;
	encryption: 'constant' | 'salts' | 'invalid';
	may_change: boolean;
	webhook_url: string;
	webhook_events: string[];
};

export type BillingHealth = {
	billing_on: boolean;
	keys_ready: boolean;
	keys_lost: boolean;
	last_event_at: number;
	failed_events: number;
	failing_invoices: number;
	reconciled_at: number;
	reconcile_failed: number;
	unbalanced: number;
};

type Which = 'secret_key' | 'webhook_secret';

/** A Unix time in the viewer's locale, or "never". */
function when( at: number ): string {
	return 0 === at ? t( 'never' ) : new Date( at * 1000 ).toLocaleString();
}

/** One credential's state, in words. */
function describe( credential: Credential ): string {
	if ( ! credential.set ) {
		return t( 'stripeNotSet' );
	}

	if ( ! credential.readable ) {
		return t( 'stripeUnreadable' );
	}

	const where = t(
		'constant' === credential.source ? 'stripeFromConfig' : 'stripeStored'
	);
	const mode =
		'' === credential.mode
			? ''
			: t( 'live' === credential.mode ? 'stripeLive' : 'stripeTest' ) +
			  ' · ';

	return mode + t( 'stripeEnding' ).replace( '%s', credential.last4 ) + where;
}

export function Stripe( {
	initial,
	health,
	path,
}: {
	initial: StripeStatus;
	health: BillingHealth;
	path: string;
} ): ReactElement {
	const [ failed, setFailed ] = useState( health.failed_events );
	const retry = useAction< { retried: number } >();
	const [ status, setStatus ] = useState( initial );
	const [ secretKey, setSecretKey ] = useState( '' );
	const [ signing, setSigning ] = useState( '' );
	const [ outcome, setOutcome ] = useState( '' );
	const { error, busy, run, clearError } = useAction< StripeStatus >();

	const finish = ( result: StripeStatus | null, message: string ): void => {
		if ( result ) {
			setStatus( result );
			setSecretKey( '' );
			setSigning( '' );
			setOutcome( message );
		}
	};

	const save = async (): Promise< void > => {
		setOutcome( '' );
		finish(
			await run( () =>
				apiFetch< StripeStatus >( {
					path,
					method: 'POST',
					data: { secret_key: secretKey, webhook_secret: signing },
				} )
			),
			t( 'stripeSaved' )
		);
	};

	const remove = async ( which: Which ): Promise< void > => {
		setOutcome( '' );
		finish(
			await run( () =>
				apiFetch< StripeStatus >( {
					path: `${ path }?credential=${ which }`,
					method: 'DELETE',
				} )
			),
			t( 'stripeRemoved' )
		);
	};

	const row = ( which: Which, label: string ): ReactElement => {
		const credential = status[ which ];

		return (
			<HStack justify="space-between" alignment="center" wrap>
				<p>
					<strong>{ label }</strong>
					{ ': ' }
					{ describe( credential ) }
				</p>
				{ status.may_change && 'stored' === credential.source ? (
					<Button
						variant="tertiary"
						isDestructive
						__next40pxDefaultSize
						disabled={ busy }
						onClick={ () => void remove( which ) }
					>
						{ t( 'stripeRemove' ) }
					</Button>
				) : null }
			</HStack>
		);
	};

	return (
		<VStack spacing={ 3 } className="aggr-settings-stripe">
			<h3>{ t( 'stripe' ) }</h3>
			<p className="aggr-hint">{ t( 'stripeHelp' ) }</p>

			{ 'invalid' === status.encryption ? (
				<Notice status="error" isDismissible={ false }>
					{ t( 'stripeKeyInvalid' ) }
				</Notice>
			) : null }

			{ row( 'secret_key', t( 'stripeSecretKey' ) ) }
			{ row( 'webhook_secret', t( 'stripeSigningSecret' ) ) }

			<p className="aggr-hint">
				{ t( 'stripeEndpoint' ) } <code>{ status.webhook_url }</code>
				<br />
				{ t( 'stripeEvents' ) }{ ' ' }
				<code>{ status.webhook_events.join( ', ' ) }</code>
			</p>

			{ error ? (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) : null }

			{ status.may_change ? (
				<VStack spacing={ 3 }>
					<TextControl
						label={ t( 'stripeNewSecretKey' ) }
						help={ t( 'stripeSecretKeyHelp' ) }
						type="password"
						autoComplete="off"
						spellCheck={ false }
						value={ secretKey }
						onChange={ ( value: string ) => {
							clearError();
							setSecretKey( value );
						} }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ t( 'stripeNewSigningSecret' ) }
						help={ t( 'stripeSigningSecretHelp' ) }
						type="password"
						autoComplete="off"
						spellCheck={ false }
						value={ signing }
						onChange={ ( value: string ) => {
							clearError();
							setSigning( value );
						} }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<HStack justify="flex-start">
						<Button
							variant="secondary"
							__next40pxDefaultSize
							disabled={
								busy ||
								( '' === secretKey.trim() &&
									'' === signing.trim() )
							}
							onClick={ () => void save() }
						>
							{ t( 'stripeSave' ) }
						</Button>
					</HStack>
				</VStack>
			) : (
				<p className="aggr-hint">{ t( 'stripeNetworkOnly' ) }</p>
			) }

			<h3>{ t( 'billingHealth' ) }</h3>
			{ health.unbalanced > 0 ? (
				<Notice status="error" isDismissible={ false }>
					{ t( 'healthUnbalanced' ) }
				</Notice>
			) : null }
			{ failed > 0 ? (
				<Notice status="error" isDismissible={ false }>
					<VStack spacing={ 2 }>
						<p>
							{ t( 'healthFailed' ).replace(
								'%d',
								String( failed )
							) }
						</p>
						{ retry.error ? <p>{ retry.error }</p> : null }
						<HStack justify="flex-start">
							<Button
								variant="secondary"
								__next40pxDefaultSize
								disabled={ retry.busy }
								onClick={ async () => {
									const result = await retry.run( () =>
										apiFetch< { retried: number } >( {
											path: `${ path }/events/retry`,
											method: 'POST',
										} )
									);

									if ( result ) {
										setFailed( 0 );
										setOutcome(
											t( 'healthRetried' ).replace(
												'%d',
												String( result.retried )
											)
										);
									}
								} }
							>
								{ t( 'healthRetry' ) }
							</Button>
						</HStack>
					</VStack>
				</Notice>
			) : null }
			{ health.failing_invoices > 0 ? (
				<Notice status="warning" isDismissible={ false }>
					{ t( 'healthFailing' ).replace(
						'%d',
						String( health.failing_invoices )
					) }
				</Notice>
			) : null }
			<ul className="aggr-settings-stripe__facts">
				<li>
					{ t( 'healthLastEvent' ).replace(
						'%s',
						when( health.last_event_at )
					) }
				</li>
				<li>
					{ t( 'healthReconciled' ).replace(
						'%s',
						when( health.reconciled_at )
					) }
				</li>
			</ul>

			<p role="status" className="aggr-settings-outcome">
				{ outcome }
			</p>
		</VStack>
	);
}
