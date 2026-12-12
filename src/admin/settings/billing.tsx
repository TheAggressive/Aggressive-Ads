/** The Settings screen's billing section. */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useRef, useState } from '@wordpress/element';
import {
	Button,
	Notice,
	ToggleControl,
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { t, useAction } from '../shared/save';
import { Stripe, type BillingHealth, type StripeStatus } from './stripe';

/**
 * The billing switch, which asks before it acts.
 *
 * Not autosaved and not one of the module toggles: turning billing on makes
 * approved campaigns wait for payment, and turning it off lets the ones waiting
 * go live. Either is a decision, so the toggle opens a confirmation that says
 * what will happen, and only its button sends the request. The switch shows
 * the server's answer, which can be a refusal when switching on.
 */
export function Billing( {
	initial,
	stripe,
	health,
	path,
}: {
	initial: boolean;
	stripe: StripeStatus;
	health: BillingHealth;
	path: string;
} ): ReactElement {
	const [ enabled, setEnabled ] = useState( initial );
	const [ asked, setAsked ] = useState< boolean | null >( null );
	const { error, busy, run, clearError } = useAction< {
		enabled: boolean;
	} >();
	const [ outcome, setOutcome ] = useState( '' );
	const toggle = useRef< HTMLDivElement >( null );
	const confirmButton = useRef< HTMLButtonElement >( null );

	// The question appears below the toggle; move to it so a keyboard or
	// screen-reader user hears it rather than tabbing on past it.
	useEffect( () => {
		if ( null !== asked ) {
			confirmButton.current?.focus();
		}
	}, [ asked ] );

	const close = (): void => {
		setAsked( null );
		toggle.current?.querySelector< HTMLInputElement >( 'input' )?.focus();
	};

	const send = async ( on: boolean ): Promise< void > => {
		const result = await run( () =>
			apiFetch< { enabled: boolean } >( {
				path,
				method: 'POST',
				data: { enabled: on },
			} )
		);

		if ( result ) {
			setEnabled( result.enabled );
			setOutcome( t( result.enabled ? 'billingIsOn' : 'billingIsOff' ) );
		}

		close();
	};

	return (
		<VStack spacing={ 4 }>
			{ error ? (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) : null }

			<div ref={ toggle }>
				<ToggleControl
					label={ t( 'billing' ) }
					help={ t( enabled ? 'billingOnHelp' : 'billingOffHelp' ) }
					checked={ enabled }
					disabled={ busy }
					__nextHasNoMarginBottom
					onChange={ ( on: boolean ) => {
						setOutcome( '' );
						clearError();
						setAsked( on );
					} }
				/>
			</div>

			{ null !== asked ? (
				<Notice status="warning" isDismissible={ false }>
					<VStack spacing={ 3 }>
						<p>
							{ t(
								asked ? 'billingConfirmOn' : 'billingConfirmOff'
							) }
						</p>
						<HStack justify="flex-start" spacing={ 3 }>
							<Button
								ref={ confirmButton }
								variant="primary"
								__next40pxDefaultSize
								disabled={ busy }
								onClick={ () => void send( asked ) }
							>
								{ t(
									asked ? 'billingTurnOn' : 'billingTurnOff'
								) }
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
				</Notice>
			) : null }

			{ enabled &&
			! (
				stripe.secret_key.readable && stripe.webhook_secret.readable
			) ? (
				<Notice status="info" isDismissible={ false }>
					{ t( 'billingUncollected' ) }
				</Notice>
			) : null }

			<p role="status" className="aggr-settings-outcome">
				{ outcome }
			</p>

			<Stripe
				initial={ stripe }
				health={ health }
				path={ `${ path }/stripe` }
			/>
		</VStack>
	);
}
