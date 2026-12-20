/**
 * An organization's billing terms, in the row's action modal.
 *
 * The modal reads the current terms and their revision when it opens and sends
 * that revision back, so a change somebody else saved in the meantime is
 * refused (409) rather than overwritten.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import {
	Button,
	RadioControl,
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
	type Organization,
} from './screen';

type Terms = { terms: string; net_days: number; revision: number };

export function TermsModal( {
	items,
	closeModal,
}: {
	items: Organization[];
	closeModal?: () => void;
} ): ReactElement {
	const { restPath, busy, write, maxNetDays } = useScreen();
	const org = items[ 0 ];
	const [ loaded, setLoaded ] = useState< Terms | null >( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ terms, setTerms ] = useState( 'prepay' );
	const [ days, setDays ] = useState( '30' );

	useCleanSlate();

	useEffect( () => {
		if ( ! org ) {
			return;
		}

		apiFetch< Terms >( { path: `${ restPath }/${ org.id }/terms` } )
			.then( ( result ) => {
				setLoaded( result );
				setTerms( result.terms );
				setDays(
					result.net_days > 0 ? String( result.net_days ) : '30'
				);
			} )
			.catch( ( reason: unknown ) =>
				setLoadError( errorMessage( reason ) )
			);
	}, [ org, restPath ] );

	if ( ! org ) {
		return <></>;
	}

	if ( '' !== loadError ) {
		return <Text>{ loadError }</Text>;
	}

	if ( null === loaded ) {
		return <Spinner />;
	}

	const invoice = 'invoice' === terms;
	const netDays = Number( days );
	const daysValid =
		! invoice ||
		( Number.isInteger( netDays ) &&
			netDays >= 1 &&
			netDays <= maxNetDays );

	return (
		<form
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();

				if ( busy || ! daysValid ) {
					return;
				}

				void write(
					{
						path: `${ restPath }/${ org.id }/terms`,
						method: 'POST',
						data: {
							terms,
							net_days: invoice ? netDays : 0,
							revision: loaded.revision,
						},
					},
					t( 'termsSaved' )
				).then( ( result ) => {
					if ( result ) {
						closeModal?.();
					}
				} );
			} }
		>
			<VStack spacing={ 4 }>
				<ModalError />
				<RadioControl
					label={ t( 'billingTerms' ) }
					selected={ terms }
					options={ [
						{ value: 'prepay', label: t( 'termsPrepay' ) },
						{ value: 'invoice', label: t( 'termsInvoice' ) },
					] }
					onChange={ setTerms }
				/>
				{ invoice ? (
					<TextControl
						label={ t( 'netDays' ) }
						type="number"
						min={ 1 }
						max={ maxNetDays }
						step={ 1 }
						value={ days }
						onChange={ setDays }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) : null }
				<Text variant="muted">{ t( 'termsHelp' ) }</Text>
				<HStack justify="flex-end">
					<Button variant="tertiary" onClick={ closeModal }>
						{ t( 'cancel' ) }
					</Button>
					<Button
						type="submit"
						variant="primary"
						__next40pxDefaultSize
						accessibleWhenDisabled
						disabled={ busy || ! daysValid }
					>
						{ t( 'termsSave' ) }
					</Button>
				</HStack>
			</VStack>
		</form>
	);
}
