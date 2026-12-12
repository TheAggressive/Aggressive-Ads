/**
 * The Stripe connection, under the billing switch.
 *
 * One card: which mode the account is in, what is still missing (as numbered
 * steps, only until it is all connected), each credential with its own
 * actions, the webhook address and events to paste into Stripe, and billing
 * health as one quiet line unless something needs doing.
 *
 * Write-only. The server never sends a key back; a row shows only whether a
 * key is set and its last four characters. A key is checked with Stripe
 * before it is stored, so a refusal arrives here, not at the first invoice.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useRef, useState } from '@wordpress/element';
import {
	Button,
	Notice,
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { t, useAction } from '../shared/save';
import { Icon } from '../shared/icon';
import { State } from '../shared/state';
import { stripePageUrl } from '../shared/navigate';
import { CredentialRow } from './stripe-credential';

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
	waiting_credits: number;
	reconciled_at: number;
	reconcile_failed: number;
	reconcile_overdue: boolean;
	unbalanced: number;
};

/** A Unix time in the viewer's locale, or "never". */
function when( at: number ): string {
	return 0 === at
		? t( 'never' )
		: new Date( at * 1000 ).toLocaleString( undefined, {
				dateStyle: 'medium',
				timeStyle: 'short',
		  } );
}

/**
 * A page of Stripe's dashboard, in the account's mode when it is known.
 *
 * @param page Dashboard path, e.g. `apikeys`.
 * @param mode The key's mode.
 */
function dashboard( page: string, mode: Credential[ 'mode' ] ): string {
	return `https://dashboard.stripe.com/${
		'test' === mode ? 'test/' : ''
	}${ page }`;
}

/**
 * A link to Stripe's dashboard, in a new tab, only ever to stripe.com.
 *
 * @param props      Props.
 * @param props.url  The dashboard page.
 * @param props.text What the link says.
 */
function StripeLink( {
	url,
	text,
}: {
	url: string;
	text: string;
} ): ReactElement | null {
	const href = stripePageUrl( url );

	return null === href ? null : (
		<a href={ href } target="_blank" rel="noreferrer noopener">
			{ text }
		</a>
	);
}

/** A value to paste into Stripe, readable, selectable and copyable. */
function CopyField( {
	id,
	label,
	value,
	onCopied,
}: {
	id: string;
	label: string;
	value: string;
	onCopied: ( message: string ) => void;
} ): ReactElement {
	const input = useRef< HTMLInputElement >( null );

	const copy = (): Promise< void > =>
		copyText( value, onCopied, () => {
			input.current?.focus();
			input.current?.select();
		} );

	return (
		<div className="aggr-stripe-copy">
			<label htmlFor={ id } className="aggr-stripe-copy__label">
				{ label }
			</label>
			<div className="aggr-stripe-copy__row">
				<input
					ref={ input }
					id={ id }
					className="aggr-stripe-copy__value"
					type="text"
					readOnly
					value={ value }
					onFocus={ ( event ) => event.currentTarget.select() }
				/>
				<Button
					variant="secondary"
					size="compact"
					icon={ <Icon name="copy" size={ 16 } /> }
					onClick={ () => void copy() }
					aria-label={ `${ t( 'stripeCopy' ) } ${ label }` }
				>
					{ t( 'stripeCopy' ) }
				</Button>
			</div>
		</div>
	);
}

/** Copies text, or says how to when the browser will not. */
async function copyText(
	text: string,
	onCopied: ( message: string ) => void,
	select: () => void
): Promise< void > {
	try {
		await window.navigator.clipboard.writeText( text );
		onCopied( t( 'stripeCopied' ) );
	} catch {
		// No clipboard here (an insecure origin, or refused): select it.
		select();
		onCopied( t( 'stripeCopySelected' ) );
	}
}

/** Values shown whole, one per line, with one button that copies them all. */
function CopyList( {
	label,
	values,
	onCopied,
}: {
	label: string;
	values: string[];
	onCopied: ( message: string ) => void;
} ): ReactElement {
	const list = useRef< HTMLUListElement >( null );

	return (
		<div className="aggr-stripe-copy">
			<span id="aggr-stripe-events" className="aggr-stripe-copy__label">
				{ label }
			</span>
			<div className="aggr-stripe-copy__row">
				<ul
					ref={ list }
					className="aggr-stripe-copy__list"
					aria-labelledby="aggr-stripe-events"
				>
					{ values.map( ( value ) => (
						<li key={ value }>
							<code>{ value }</code>
						</li>
					) ) }
				</ul>
				<Button
					variant="secondary"
					size="compact"
					icon={ <Icon name="copy" size={ 16 } /> }
					onClick={ () =>
						void copyText( values.join( '\n' ), onCopied, () => {
							const range = document.createRange();
							if ( list.current ) {
								range.selectNodeContents( list.current );
								window.getSelection()?.removeAllRanges();
								window.getSelection()?.addRange( range );
							}
						} )
					}
					aria-label={ `${ t( 'stripeCopy' ) } ${ label }` }
				>
					{ t( 'stripeCopy' ) }
				</Button>
			</div>
		</div>
	);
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
	const [ status, setStatus ] = useState( initial );
	const [ failed, setFailed ] = useState( health.failed_events );
	const [ outcome, setOutcome ] = useState( '' );
	const retry = useAction< { retried: number } >();

	const mode = status.secret_key.readable ? status.secret_key.mode : '';
	const keyReady = status.secret_key.readable;
	const signingReady = status.webhook_secret.readable;
	const connected = keyReady && signingReady;
	const keysPage = dashboard( 'apikeys', mode );
	const webhooksPage = dashboard( 'webhooks', mode );

	const changed = ( next: StripeStatus, message: string ): void => {
		setStatus( next );
		setOutcome( message );
	};

	const steps = [
		{
			done: keyReady,
			text: t( 'stripeStepKey' ),
			link: keysPage,
			linkText: t( 'stripeWhereKey' ),
		},
		{
			done: signingReady || health.last_event_at > 0,
			text: t( 'stripeStepEndpoint' ),
			link: webhooksPage,
			linkText: t( 'stripeWhereWebhook' ),
		},
		{
			done: signingReady,
			text: t( 'stripeStepSigning' ),
			link: null,
			linkText: '',
		},
	];

	return (
		<section
			className="aggr-settings-stripe"
			aria-labelledby="aggr-stripe-heading"
		>
			<VStack spacing={ 4 }>
				<HStack justify="flex-start" alignment="center" spacing={ 3 }>
					<h3 id="aggr-stripe-heading">{ t( 'stripe' ) }</h3>
					{ '' === mode ? null : (
						<State tone={ 'live' === mode ? 'live' : 'pending' }>
							{ t(
								'live' === mode
									? 'stripeLiveMode'
									: 'stripeTestMode'
							) }
						</State>
					) }
				</HStack>
				<p className="aggr-hint">{ t( 'stripeHelp' ) }</p>

				{ 'invalid' === status.encryption ? (
					<Notice status="error" isDismissible={ false }>
						{ t( 'stripeKeyInvalid' ) }
					</Notice>
				) : null }

				{ connected || ! status.may_change ? null : (
					<div className="aggr-stripe-steps">
						<h4 id="aggr-stripe-steps">{ t( 'stripeSetup' ) }</h4>
						<ol aria-labelledby="aggr-stripe-steps">
							{ steps.map( ( step ) => (
								<li
									key={ step.text }
									className={
										step.done
											? 'aggr-stripe-steps__step aggr-stripe-steps__step--done'
											: 'aggr-stripe-steps__step'
									}
								>
									<span>
										{ step.text }
										<span className="screen-reader-text">
											{ step.done
												? t( 'stripeStepDone' )
												: t( 'stripeStepToDo' ) }
										</span>
									</span>
									{ step.link && ! step.done ? (
										<StripeLink
											url={ step.link }
											text={ step.linkText }
										/>
									) : null }
								</li>
							) ) }
						</ol>
					</div>
				) }

				<ul className="aggr-stripe-keys">
					<CredentialRow
						which="secret_key"
						credential={ status.secret_key }
						mayChange={ status.may_change }
						path={ path }
						onChanged={ changed }
					/>
					<CredentialRow
						which="webhook_secret"
						credential={ status.webhook_secret }
						mayChange={ status.may_change }
						path={ path }
						onChanged={ changed }
					/>
				</ul>

				{ status.may_change ? null : (
					<p className="aggr-hint">{ t( 'stripeNetworkOnly' ) }</p>
				) }

				<div className="aggr-stripe-webhook">
					<CopyField
						id="aggr-stripe-endpoint"
						label={ t( 'stripeEndpoint' ) }
						value={ status.webhook_url }
						onCopied={ setOutcome }
					/>
					<CopyList
						label={ t( 'stripeEvents' ) }
						values={ status.webhook_events }
						onCopied={ setOutcome }
					/>
				</div>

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
									isBusy={ retry.busy }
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

				{ health.waiting_credits > 0 ? (
					<Notice status="warning" isDismissible={ false }>
						{ t( 'healthCreditsWaiting' ).replace(
							'%d',
							String( health.waiting_credits )
						) }
					</Notice>
				) : null }

				<p className="aggr-stripe-health">
					{ t( 'healthLastEvent' ).replace(
						'%s',
						when( health.last_event_at )
					) }
					<span aria-hidden="true"> · </span>
					{ t( 'healthReconciled' ).replace(
						'%s',
						when( health.reconciled_at )
					) }
				</p>

				<p role="status" className="aggr-settings-outcome">
					{ outcome }
				</p>
			</VStack>
		</section>
	);
}
