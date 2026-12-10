/**
 * The Settings screen's billing section.
 *
 * Its own file because it is its own act: it never joins the autosaved
 * document, and it shares nothing with the screen but the string table.
 */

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
import { errorMessage, t } from '../shared/save';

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
	path,
}: {
	initial: boolean;
	path: string;
} ): ReactElement {
	const [ enabled, setEnabled ] = useState( initial );
	const [ asked, setAsked ] = useState< boolean | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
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

	const send = ( on: boolean ): void => {
		setBusy( true );
		setError( '' );

		apiFetch< { enabled: boolean } >( {
			path,
			method: 'POST',
			data: { enabled: on },
		} )
			.then( ( result ) => {
				setEnabled( result.enabled );
				setOutcome(
					t( result.enabled ? 'billingIsOn' : 'billingIsOff' )
				);
			} )
			.catch( ( reason: unknown ) => setError( errorMessage( reason ) ) )
			.finally( () => {
				setBusy( false );
				close();
			} );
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
						setError( '' );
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
								onClick={ () => send( asked ) }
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

			{ enabled ? (
				<Notice status="info" isDismissible={ false }>
					{ t( 'billingUncollected' ) }
				</Notice>
			) : null }

			<p role="status" className="aggr-settings-outcome">
				{ outcome }
			</p>
		</VStack>
	);
}
