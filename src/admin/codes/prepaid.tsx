/**
 * Making a code for an advertiser who has already paid: the form, and then the
 * one moment the code exists to be copied.
 */

import type { ReactElement } from 'react';
import { useState } from '@wordpress/element';
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	TextControl,
	TextareaControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { t } from '../shared/save';
import { exponentFor, toAmount } from '../shared/money';
import {
	blankPrepaid,
	prepaidToWire,
	type PrepaidForm,
	type WirePrepaid,
} from './code';

export type Package = {
	id: number;
	name: string;
	currency: string;
	price: number;
};

/** The payment form. */
export function PrepaidModal( {
	packages,
	organizations,
	exponents,
	today,
	maxNote,
	maxReference,
	busy,
	error,
	onSave,
	onClose,
}: {
	packages: Package[];
	organizations: { id: number; name: string }[];
	exponents: Record< string, number >;
	today: string;
	maxNote: number;
	maxReference: number;
	busy: boolean;
	error: string;
	onSave: ( wire: WirePrepaid ) => void;
	onClose: () => void;
} ): ReactElement {
	const [ form, setForm ] = useState< PrepaidForm >( () =>
		blankPrepaid( today )
	);
	const set = ( over: Partial< PrepaidForm > ): void =>
		setForm( ( current ) => ( { ...current, ...over } ) );
	const chosen = packages.find( ( pkg ) => pkg.id === form.packageId );
	const currency = chosen?.currency ?? '';
	const wire = prepaidToWire( form, exponentFor( exponents, currency ) );

	// The package's price is the usual answer, so it is filled in to be
	// corrected, and only ever replaces another package's price.
	const choose = ( packageId: number ): void => {
		const next = packages.find( ( pkg ) => pkg.id === packageId );
		const listed = ( pkg?: Package ): string =>
			pkg
				? toAmount( pkg.price, exponentFor( exponents, pkg.currency ) )
				: '';

		set( {
			packageId,
			amount:
				form.amount === listed( chosen ) ? listed( next ) : form.amount,
		} );
	};

	return (
		<Modal title={ t( 'addPaidTitle' ) } onRequestClose={ onClose }>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();

					if ( null !== wire && ! busy ) {
						onSave( wire );
					}
				} }
			>
				<VStack spacing={ 4 }>
					<Text>{ t( 'addPaidIntro' ) }</Text>
					<SelectControl
						label={ t( 'packageLabel' ) }
						value={ String( form.packageId ) }
						options={ [
							{ value: '0', label: t( 'packageChoose' ) },
							...packages.map( ( pkg ) => ( {
								value: String( pkg.id ),
								label: pkg.name,
							} ) ),
						] }
						onChange={ ( value ) => choose( Number( value ) ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<TextControl
						label={
							'' === currency
								? t( 'paidAmountLabel' )
								: `${ t( 'paidAmountLabel' ) } (${ currency })`
						}
						help={ t( 'paidAmountHelp' ) }
						value={ form.amount }
						inputMode="decimal"
						onChange={ ( amount ) => set( { amount } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<TextControl
						label={ t( 'paymentRefLabel' ) }
						help={ t( 'paymentRefHelp' ) }
						value={ form.paymentRef }
						maxLength={ maxReference }
						autoComplete="off"
						onChange={ ( paymentRef ) => set( { paymentRef } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<SelectControl
						label={ t( 'orgLabel' ) }
						help={ t( 'orgHelp' ) }
						value={ String( form.orgId ) }
						options={ [
							{ value: '0', label: t( 'orgAnyone' ) },
							...organizations.map( ( org ) => ( {
								value: String( org.id ),
								label: org.name,
							} ) ),
						] }
						onChange={ ( value ) =>
							set( { orgId: Number( value ) } )
						}
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<div className="aggr-code-pair">
						<TextControl
							type="date"
							label={ t( 'paidOnLabel' ) }
							max={ today }
							value={ form.paidOn }
							onChange={ ( paidOn ) => set( { paidOn } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<TextControl
							type="date"
							label={ t( 'endLabel' ) }
							help={ t( 'lastDayHelp' ) }
							value={ form.endDate }
							onChange={ ( endDate ) => set( { endDate } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</div>
					<TextareaControl
						label={ t( 'noteLabel' ) }
						help={ t( 'noteHelp' ) }
						value={ form.note }
						maxLength={ maxNote }
						rows={ 2 }
						onChange={ ( note ) => set( { note } ) }
						__nextHasNoMarginBottom
					/>
					{ '' === error ? null : (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<HStack justify="flex-end" wrap>
						<Button variant="tertiary" onClick={ onClose }>
							{ t( 'cancel' ) }
						</Button>
						<Button
							type="submit"
							variant="primary"
							__next40pxDefaultSize
							accessibleWhenDisabled
							disabled={ busy || null === wire }
						>
							{ t( 'addPaid' ) }
						</Button>
					</HStack>
				</VStack>
			</form>
		</Modal>
	);
}

/**
 * The new code. Closed only by its own button, because a stray click or Escape
 * would lose something that cannot be shown again.
 */
export function SecretModal( {
	code,
	onClose,
}: {
	code: string;
	onClose: () => void;
} ): ReactElement {
	const [ copied, setCopied ] = useState( false );

	const copy = async (): Promise< void > => {
		try {
			await window.navigator.clipboard.writeText( code );
			setCopied( true );
		} catch {
			// No clipboard on this origin, or it was refused. The code is on
			// screen to be selected either way.
			setCopied( false );
		}
	};

	return (
		<Modal
			title={ t( 'secretTitle' ) }
			size="medium"
			onRequestClose={ onClose }
			isDismissible={ false }
			shouldCloseOnClickOutside={ false }
			shouldCloseOnEsc={ false }
		>
			<VStack spacing={ 4 }>
				<Notice status="warning" isDismissible={ false }>
					{ t( 'secretIntro' ) }
				</Notice>
				<code className="aggr-code-secret">{ code }</code>
				<HStack justify="flex-end" wrap>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						onClick={ () => void copy() }
					>
						{ copied ? t( 'copied' ) : t( 'copy' ) }
					</Button>
					<Button
						variant="primary"
						__next40pxDefaultSize
						onClick={ onClose }
					>
						{ t( 'secretDone' ) }
					</Button>
				</HStack>
			</VStack>
		</Modal>
	);
}
