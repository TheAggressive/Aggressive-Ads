/**
 * Making a discount code: what it is, what it takes off and its last day, with
 * the options most codes do not need in a fold.
 */

import type { ReactElement } from 'react';
import { useEffect, useState } from '@wordpress/element';
import {
	BaseControl,
	Button,
	CheckboxControl,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	TextControl,
	TextareaControl,
	__experimentalHStack as HStack,
	__experimentalText as Text,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { exponentFor } from '../shared/money';
import { t } from '../shared/save';
import {
	blankForm,
	formLike,
	suggestCode,
	toWire,
	usualOptions,
	type Code,
	type CodeForm,
	type WireCode,
} from './code';

/** What the form needs from the screen's payload. */
export type DiscountData = {
	packages: { id: number; name: string }[];
	currencies: string[];
	currencyExponents: Record< string, number >;
	maxNote: number;
	maxCode: number;
};

/** The form that makes a code. */
export function DiscountModal( {
	data,
	like,
	busy,
	error,
	onSave,
	onClose,
}: {
	data: DiscountData;
	/** A code to make another of, or null for an empty form. */
	like: Code | null;
	busy: boolean;
	error: string;
	onSave: ( wire: WireCode ) => void;
	onClose: () => void;
} ): ReactElement {
	const [ form, setForm ] = useState< CodeForm >( () => {
		const blank = blankForm( data.currencies[ 0 ] ?? '' );

		return null === like
			? blank
			: formLike(
					like,
					blank,
					exponentFor(
						data.currencyExponents,
						like.terms?.currency ?? ''
					)
			  );
	} );
	const [ open, setOpen ] = useState( () => ! usualOptions( form ) );

	// What was refused may be one of the options, so they are all shown.
	useEffect( () => {
		if ( '' !== error ) {
			setOpen( true );
		}
	}, [ error ] );

	// The repeated code's own packages are listed even when they are no longer
	// sold: one left out would widen the new code without anybody saying so.
	const packages = [
		...data.packages,
		...( like?.terms?.packages ?? [] ).filter(
			( { id } ) => ! data.packages.some( ( pkg ) => pkg.id === id )
		),
	];
	const currencies = [
		...new Set( [ ...data.currencies, form.currency ] ),
	].filter( ( value ) => '' !== value );
	const set = ( over: Partial< CodeForm > ): void =>
		setForm( ( current ) => ( { ...current, ...over } ) );
	const wire = toWire(
		form,
		exponentFor( data.currencyExponents, form.currency )
	);

	return (
		<Modal
			title={ t( 'addTitle' ) }
			focusOnMount="firstContentElement"
			onRequestClose={ onClose }
		>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();

					if ( null !== wire && ! busy ) {
						onSave( wire );
					}
				} }
			>
				<VStack spacing={ 4 }>
					<div className="aggr-code-suggest">
						<TextControl
							label={ t( 'codeLabel' ) }
							help={ t( 'codeHelp' ) }
							value={ form.code }
							maxLength={ data.maxCode }
							autoComplete="off"
							onChange={ ( code ) => set( { code } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<Button
							variant="secondary"
							__next40pxDefaultSize
							onClick={ () =>
								set( {
									code: suggestCode(
										window.crypto.getRandomValues(
											new Uint8Array( 8 )
										)
									),
								} )
							}
						>
							{ t( 'suggest' ) }
						</Button>
					</div>
					<RadioControl
						label={ t( 'kindLabel' ) }
						selected={ form.kind }
						options={ [
							{ value: 'percent', label: t( 'kindPercent' ) },
							{ value: 'amount', label: t( 'kindAmount' ) },
						] }
						onChange={ ( kind ) =>
							set( {
								kind: 'amount' === kind ? 'amount' : 'percent',
							} )
						}
					/>
					{ 'percent' === form.kind ? (
						<TextControl
							label={ t( 'percentLabel' ) }
							help={ t( 'percentHelp' ) }
							value={ form.percent }
							inputMode="numeric"
							onChange={ ( percent ) => set( { percent } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) : (
						<div className="aggr-code-pair">
							<TextControl
								label={ t( 'amountLabel' ) }
								help={ t( 'amountHelp' ) }
								value={ form.amount }
								inputMode="decimal"
								onChange={ ( amount ) => set( { amount } ) }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
							<SelectControl
								label={ t( 'currencyLabel' ) }
								value={ form.currency }
								options={ currencies.map( ( value ) => ( {
									value,
									label: value,
								} ) ) }
								onChange={ ( currency ) => set( { currency } ) }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						</div>
					) }
					<TextControl
						type="date"
						label={ t( 'endLabel' ) }
						value={ form.endDate }
						onChange={ ( endDate ) => set( { endDate } ) }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
					<details
						className="aggr-code-more"
						open={ open }
						onToggle={ ( event ) =>
							setOpen( event.currentTarget.open )
						}
					>
						<summary>{ t( 'more' ) }</summary>
						<VStack spacing={ 4 }>
							<TextControl
								type="date"
								label={ t( 'startLabel' ) }
								help={ t( 'startHelp' ) }
								value={ form.startDate }
								onChange={ ( startDate ) =>
									set( { startDate } )
								}
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
							<div className="aggr-code-pair">
								<TextControl
									label={ t( 'maxUsesLabel' ) }
									help={ t( 'limitHelp' ) }
									value={ form.maxUses }
									inputMode="numeric"
									onChange={ ( maxUses ) =>
										set( { maxUses } )
									}
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
								<TextControl
									label={ t( 'maxPerOrgLabel' ) }
									help={ t( 'limitHelp' ) }
									value={
										form.firstOnly ? '1' : form.maxPerOrg
									}
									// A first campaign happens once.
									disabled={ form.firstOnly }
									inputMode="numeric"
									onChange={ ( maxPerOrg ) =>
										set( { maxPerOrg } )
									}
									__next40pxDefaultSize
									__nextHasNoMarginBottom
								/>
							</div>
							<CheckboxControl
								label={ t( 'firstOnlyLabel' ) }
								checked={ form.firstOnly }
								onChange={ ( firstOnly ) =>
									set( { firstOnly } )
								}
								__nextHasNoMarginBottom
							/>
							{ 0 === packages.length ? null : (
								<fieldset className="aggr-code-packages">
									<BaseControl.VisualLabel as="legend">
										{ t( 'packagesLabel' ) }
									</BaseControl.VisualLabel>
									<VStack spacing={ 2 }>
										{ packages.map( ( pkg ) => (
											<CheckboxControl
												key={ pkg.id }
												label={ pkg.name }
												checked={ form.packageIds.includes(
													pkg.id
												) }
												onChange={ ( checked ) =>
													set( {
														packageIds: checked
															? [
																	...form.packageIds,
																	pkg.id,
															  ]
															: form.packageIds.filter(
																	( id ) =>
																		id !==
																		pkg.id
															  ),
													} )
												}
												__nextHasNoMarginBottom
											/>
										) ) }
										<Text variant="muted">
											{ t( 'packagesHelp' ) }
										</Text>
									</VStack>
								</fieldset>
							) }
							<TextareaControl
								label={ t( 'noteLabel' ) }
								help={ t( 'noteHelp' ) }
								value={ form.note }
								maxLength={ data.maxNote }
								rows={ 2 }
								onChange={ ( note ) => set( { note } ) }
								__nextHasNoMarginBottom
							/>
						</VStack>
					</details>
					{ /* What a closed fold would otherwise leave unsaid. */ }
					{ ! open && usualOptions( form ) ? (
						<Text variant="muted">{ t( 'moreHelp' ) }</Text>
					) : null }
					{ /* Beside the button: the top of a long form is out of sight. */ }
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
							{ t( 'save' ) }
						</Button>
					</HStack>
				</VStack>
			</form>
		</Modal>
	);
}
