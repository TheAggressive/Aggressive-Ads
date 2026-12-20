/**
 * The package catalogue, in core's component set.
 *
 * Unlike Settings, nothing typed here autosaves. A package is a priced offer
 * that advertisers select from: a half-typed name or an in-progress price is
 * not a state the catalogue should ever briefly hold, so the editor stages its
 * changes and writes them when the person says so. A card's own buttons write
 * at once, because each is one complete decision.
 *
 * Strings arrive from PHP. `wp i18n make-pot` does not parse .tsx, so an __()
 * call here would compile, run, and produce no catalog entry at all.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import {
	createPortal,
	createRoot,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	SelectControl,
	TextControl,
	ToggleControl,
	__experimentalHStack as HStack,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { SaveError, setStrings, t, useAction } from '../shared/save';
import { Empty } from '../shared/empty';
import {
	goalOptions,
	presetFor,
	PRESETS,
	readTerms,
	targetingProblem,
	type TermsDraft,
	withLifetimeCap,
} from './terms';
import { TargetingDefaults } from './targeting';
import { toAmount } from '../shared/money';
import { editButtonId, PackageCard } from './card';
import {
	BLANK,
	body,
	CARD_CHANGES,
	copyOf,
	decimalsOf,
	setExponents,
	type CardChange,
	type Package,
	type Placement,
} from './catalogue';
import './style.css';

type View = {
	default_id: number;
	placements: Placement[];
	rows: Package[];
};

type Bootstrap = {
	view: View;
	restPath: string;
	currencies: Array< { label: string; value: string } >;
	currencyExponents: Record< string, number >;
	defaultCurrency: string;
	goalLabels: Record< string, string >;
	i18n: Record< string, string >;
};

const EMPTY: Bootstrap = {
	view: { default_id: 0, placements: [], rows: [] },
	restPath: '',
	currencies: [],
	currencyExponents: {},
	defaultCurrency: '',
	goalLabels: {},
	i18n: {},
};

/**
 * The strategy campaigns sold from a package start with.
 *
 * The same four fields, words and help as the review screen's delivery editor,
 * because these become exactly that line item's values and staff change them
 * there afterwards. Rules this form does not show are kept (see `terms.ts`).
 */
function DeliveryDefaults( {
	value,
	goalLabels,
	problem,
	onChange,
}: {
	value: TermsDraft;
	goalLabels: Record< string, string >;
	problem: string;
	onChange: ( next: TermsDraft ) => void;
} ): ReactElement {
	const set = ( patch: Partial< TermsDraft > ): void =>
		onChange( { ...value, ...patch } );

	return (
		<fieldset className="aggr-package-terms">
			<legend>{ t( 'deliveryDefaults' ) }</legend>
			<VStack spacing={ 3 }>
				<ToggleControl
					label={ t( 'deliveryDefaultsOn' ) }
					help={ t( 'deliveryDefaultsHelp' ) }
					checked={ value.enabled }
					__nextHasNoMarginBottom
					onChange={ ( enabled: boolean ) => set( { enabled } ) }
				/>

				{ value.enabled ? (
					<>
						<TextControl
							label={ t( 'priority' ) }
							help={ t( 'priorityHelp' ) }
							type="number"
							min={ 1 }
							value={ value.priority }
							onChange={ ( priority: string ) =>
								set( { priority } )
							}
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						<SelectControl
							label={ t( 'pacingMode' ) }
							help={ t( 'pacingHelp' ) }
							value={ value.pacing }
							options={ [
								{ label: t( 'pacingEven' ), value: 'even' },
								{ label: t( 'pacingAsap' ), value: 'asap' },
							] }
							onChange={ ( pacing: string ) =>
								set( {
									pacing: 'asap' === pacing ? 'asap' : 'even',
								} )
							}
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						<HStack
							justify="flex-start"
							alignment="flex-start"
							spacing={ 3 }
							wrap
						>
							<TextControl
								label={ t( 'dailyCap' ) }
								type="number"
								min={ 0 }
								value={ value.dailyCap }
								onChange={ ( dailyCap: string ) =>
									set( { dailyCap } )
								}
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
							<TextControl
								label={ t( 'lifetimeCap' ) }
								type="number"
								min={ 0 }
								value={ value.lifetimeCap }
								onChange={ ( lifetimeCap: string ) =>
									onChange(
										withLifetimeCap( value, lifetimeCap )
									)
								}
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
						</HStack>
						<p className="aggr-package-terms__help">
							{ t( 'capHelp' ) }
						</p>
						<SelectControl
							label={ t( 'goalType' ) }
							help={ t( 'goalHelp' ) }
							value={ value.goalType }
							options={ goalOptions(
								goalLabels,
								value.goalType
							) }
							onChange={ ( goalType: string ) =>
								set( { goalType } )
							}
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						{ 'none' !== value.goalType ? (
							<TextControl
								label={ t( 'goalAmount' ) }
								type="number"
								min={ 1 }
								value={ value.goalAmount }
								onChange={ ( goalAmount: string ) =>
									set( { goalAmount } )
								}
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
						) : null }
						<TargetingDefaults
							view={ value.targeting }
							problem={ problem }
							onChange={ ( targeting ) => set( { targeting } ) }
						/>
					</>
				) : null }
			</VStack>
		</fieldset>
	);
}

function PlacementPicker( {
	placements,
	selected,
	onChange,
}: {
	placements: Placement[];
	selected: number[];
	onChange: ( ids: number[] ) => void;
} ): ReactElement {
	if ( 0 === placements.length ) {
		return <p>{ t( 'noPlacements' ) }</p>;
	}

	return (
		<fieldset>
			<legend>{ t( 'placements' ) }</legend>
			{ /*
			 * 12px apart, not 4. The checkbox is 16px, so at 4px the 24px target
			 * areas of neighbours overlapped (WCAG 2.5.8); 28px between centres
			 * clears it without enlarging the control.
			 */ }
			<VStack spacing={ 3 }>
				{ placements.map( ( placement ) => (
					<CheckboxControl
						key={ placement.id }
						__nextHasNoMarginBottom
						label={
							placement.active
								? `${ placement.name } (${ placement.size })`
								: `${ placement.name } (${
										placement.size
								  }) — ${ t( 'inactive' ) }`
						}
						checked={ selected.includes( placement.id ) }
						onChange={ ( on: boolean ) =>
							onChange(
								on
									? [ ...selected, placement.id ]
									: selected.filter(
											( id ) => id !== placement.id
									  )
							)
						}
					/>
				) ) }
			</VStack>
		</fieldset>
	);
}

/**
 * One package's editable form, inside the editor dialog.
 *
 * Held as a draft rather than written through, so an abandoned edit — a dialog
 * closed without saving — changes nothing. The Save button is the only thing
 * that writes.
 */
function PackageForm( {
	value,
	placements,
	currencies,
	goalLabels,
	submitLabel,
	copied,
	error,
	onSubmit,
	onCancel,
	busy,
}: {
	value: Package;
	placements: Placement[];
	currencies: Array< { label: string; value: string } >;
	goalLabels: Record< string, string >;
	submitLabel: string;
	copied: boolean;
	error: string;
	onCancel: () => void;
	onSubmit: ( draft: Package, amount: string, terms: TermsDraft ) => void;
	busy: boolean;
} ): ReactElement {
	const [ draft, setDraft ] = useState( value );
	const [ amount, setAmount ] = useState(
		toAmount( value.price_cents, decimalsOf( value.currency ) )
	);
	const [ problem, setProblem ] = useState( '' );
	const [ terms, setTerms ] = useState( () =>
		readTerms( value.line_item_terms )
	);
	const [ preset, setPreset ] = useState( '' );
	const [ refusals, setRefusals ] = useState( 0 );
	const form = useRef< HTMLFormElement >( null );

	// Save is always in view, so the condition it refused may not be.
	useEffect( () => {
		if ( refusals > 0 ) {
			form.current
				?.querySelector( '.aggr-package-targeting__problem' )
				?.scrollIntoView( { block: 'center' } );
		}
	}, [ refusals ] );

	const submit = (): void => {
		// Refused here, beside the condition, not by the server as a policy
		// error about a field nobody can see.
		const found = targetingProblem( terms );

		setProblem( found );

		if ( '' === found ) {
			onSubmit( draft, amount, terms );
		} else {
			setRefusals( ( count ) => count + 1 );
		}
	};

	const set = ( patch: Partial< Package > ): void =>
		setDraft( { ...draft, ...patch } );

	/*
	 * A preset fills an ordinary form and nothing else: the run length and
	 * the delivery defaults, plus a name if none is typed yet. Placements and
	 * price are the publisher's to choose, so it never touches them.
	 */
	const choose = ( key: string ): void => {
		setPreset( key );

		const chosen = presetFor( key );

		if ( ! chosen ) {
			return;
		}

		setDraft( {
			...draft,
			name: '' === draft.name.trim() ? t( chosen.key ) : draft.name,
			duration_days: chosen.durationDays,
			custom_duration: false,
		} );
		// A preset says nothing about who sees the ads, so the targeting stays.
		setTerms( { ...terms, enabled: true, ...chosen.draft } );
	};

	return (
		<form
			className="aggr-form-dialog"
			ref={ form }
			// The server says what is wrong, in words that fit the field.
			noValidate
			onSubmit={ ( event ) => {
				event.preventDefault();

				if ( ! busy ) {
					submit();
				}
			} }
		>
			<div className="aggr-form-dialog__fields">
				<VStack spacing={ 4 }>
					{ /* A copy already has what a preset would fill in. */ }
					{ 0 === value.id && ! copied ? (
						<SelectControl
							label={ t( 'startFrom' ) }
							help={ t( 'startFromHelp' ) }
							value={ preset }
							options={ [
								{ label: t( 'startBlank' ), value: '' },
								...PRESETS.map( ( option ) => ( {
									label: t( option.key ),
									value: option.key,
								} ) ),
							] }
							onChange={ choose }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					) : null }

					<TextControl
						label={ t( 'name' ) }
						value={ draft.name }
						onChange={ ( name: string ) => set( { name } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>

					<PlacementPicker
						placements={ placements }
						selected={ draft.placement_ids }
						onChange={ ( placement_ids ) =>
							set( { placement_ids } )
						}
					/>

					<ToggleControl
						label={ t( 'customDuration' ) }
						help={ t( 'customDurationHelp' ) }
						checked={ draft.custom_duration }
						__nextHasNoMarginBottom
						onChange={ ( custom_duration: boolean ) =>
							set( { custom_duration } )
						}
					/>

					{ draft.custom_duration ? (
						<></>
					) : (
						<TextControl
							label={ t( 'durationDays' ) }
							type="number"
							value={ String( draft.duration_days ) }
							onChange={ ( days: string ) =>
								set( { duration_days: Number( days ) || 0 } )
							}
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					) }

					<HStack
						justify="flex-start"
						alignment="flex-start"
						spacing={ 3 }
					>
						<TextControl
							label={ t( 'price' ) }
							help={ t( 'priceHelp' ) }
							value={ amount }
							onChange={ setAmount }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						{ /*
				   A select, not three characters to type. A price is billed
				   from, so "usd", "US$" and a typo all mattering more here than
				   anywhere else — and only the last of the three was ever
				   caught by anything. The stored code is added to the options
				   when it is not one this screen would offer, because a select
				   whose value is absent renders as something else and saves
				   that instead.
				*/ }
						<SelectControl
							label={ t( 'currency' ) }
							value={ draft.currency }
							options={
								'' === draft.currency ||
								currencies.some(
									( option ) =>
										option.value === draft.currency
								)
									? currencies
									: [
											...currencies,
											{
												label: draft.currency,
												value: draft.currency,
											},
									  ]
							}
							onChange={ ( currency: string ) =>
								set( { currency } )
							}
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					</HStack>

					<ToggleControl
						label={ t( 'active' ) }
						help={ t( 'activeHelp' ) }
						checked={ draft.is_active }
						__nextHasNoMarginBottom
						onChange={ ( is_active: boolean ) =>
							set( { is_active } )
						}
					/>

					<ToggleControl
						label={ t( 'isDefault' ) }
						help={ t( 'isDefaultHelp' ) }
						checked={ draft.is_default }
						__nextHasNoMarginBottom
						onChange={ ( is_default: boolean ) =>
							set( { is_default } )
						}
					/>

					<DeliveryDefaults
						value={ terms }
						goalLabels={ goalLabels }
						problem={ problem }
						onChange={ ( next ) => {
							setTerms( next );
							setProblem( '' );
						} }
					/>
				</VStack>
			</div>

			{ /*
			 * Always in view, with what went wrong beside it: the form is longer
			 * than most windows, and a changed price should not need a scroll to
			 * be saved or to learn that it was not.
			 */ }
			<div className="aggr-form-dialog__foot">
				<SaveError message={ error } onRetry={ undefined } />
				<HStack justify="flex-end" wrap>
					<Button
						variant="tertiary"
						__next40pxDefaultSize
						onClick={ onCancel }
					>
						{ t( 'cancel' ) }
					</Button>
					<Button
						type="submit"
						variant="primary"
						__next40pxDefaultSize
						accessibleWhenDisabled
						disabled={ busy }
					>
						{ submitLabel }
					</Button>
				</HStack>
			</div>
		</form>
	);
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ view, setView ] = useState( data.view );
	const [ saved, setSaved ] = useState( '' );

	// What the dialog is filled from, or null while it is closed. A package
	// with no id is a new one: blank, or a copy.
	const [ editing, setEditing ] = useState< Package | null >( null );

	// The card whose own button was pressed, which is where its outcome shows.
	const [ changed, setChanged ] = useState( 0 );
	const { error, busy, run, clearError } = useAction< { view: View } >();

	const write = async (
		options: Record< string, unknown >,
		message: string
	): Promise< boolean > => {
		setSaved( '' );

		const result = await run( () => apiFetch< { view: View } >( options ) );

		if ( ! result ) {
			return false;
		}

		// The server's view, not a local guess. A package can change more
		// than was sent — making one the default demotes another — and only
		// the server knows what else moved.
		setView( result.view );
		setSaved( message );

		return true;
	};

	const open = ( from: Package ): void => {
		clearError();
		setSaved( '' );
		setChanged( 0 );
		setEditing( from );
	};

	const close = (): void => {
		clearError();
		setEditing( null );
	};

	/** One setting, from the card, without opening the package. */
	const change = async (
		row: Package,
		what: CardChange
	): Promise< void > => {
		setChanged( row.id );

		const done = await write(
			{
				path: `${ data.restPath }/${ row.id }`,
				method: 'PATCH',
				data: CARD_CHANGES[ what ],
			},
			t(
				'deactivate' === what && row.is_default
					? 'deactivateDefaultDone'
					: `${ what }Done`
			).replace( '%s', () => row.name )
		);

		// "Make default" is gone once it has worked, and would take the
		// keyboard's place on the page with it.
		if ( done && 'makeDefault' === what ) {
			document.getElementById( editButtonId( row.id ) )?.focus();
		}
	};

	// The header's actions slot (`Screen_Shell::mount( …, actions: true )`).
	const actions = document.getElementById( 'aggr-packages-root-actions' );

	return (
		<>
			{ /*
			 * The creating action beside the page title, where the contract
			 * puts it on a screen that is not a list. It was a dashed card at
			 * the end of the grid, so the one thing to do here moved further
			 * down the page with every package added.
			 *
			 * Outside the VStack: Flex keeps only valid elements from its
			 * children, and a portal is not one, so inside it this rendered
			 * nothing at all — no error, an empty slot.
			 */ }
			{ actions
				? createPortal(
						<Button
							variant="primary"
							__next40pxDefaultSize
							onClick={ () =>
								open( {
									...BLANK,
									currency: data.defaultCurrency,
								} )
							}
						>
							{ t( 'newPackage' ) }
						</Button>,
						actions
				  )
				: null }

			<VStack spacing={ 5 }>
				{ saved ? (
					<Notice
						status="success"
						isDismissible
						onRemove={ () => setSaved( '' ) }
					>
						{ saved }
					</Notice>
				) : null }

				{ 0 === view.rows.length ? (
					<Empty icon="package">{ t( 'emptyCatalogue' ) }</Empty>
				) : (
					<div className="aggr-package-grid">
						{ view.rows.map( ( row ) => (
							<PackageCard
								key={ row.id }
								row={ row }
								placements={ view.placements }
								goalLabels={ data.goalLabels }
								busy={ busy }
								error={ changed === row.id ? error : '' }
								onEdit={ () => open( row ) }
								onCopy={ () =>
									open( copyOf( row, t( 'copyName' ) ) )
								}
								onChange={ ( what ) =>
									void change( row, what )
								}
							/>
						) ) }
					</div>
				) }

				{ null !== editing ? (
					<Modal
						title={
							0 === editing.id
								? t( 'newPackage' )
								: `${ t( 'editPackage' ) }: ${ editing.name }`
						}
						className="aggr-form-modal aggr-package-modal"
						focusOnMount="firstContentElement"
						onRequestClose={ close }
					>
						<PackageForm
							value={ editing }
							placements={ view.placements }
							currencies={ data.currencies }
							goalLabels={ data.goalLabels }
							submitLabel={
								0 === editing.id ? t( 'create' ) : t( 'save' )
							}
							copied={ 0 === editing.id && '' !== editing.name }
							error={ error }
							busy={ busy }
							onCancel={ close }
							onSubmit={ ( draft, amount, terms ) => {
								const made = 0 === editing.id;

								void write(
									{
										path: made
											? `${ data.restPath }/catalogue`
											: `${ data.restPath }/${ editing.id }`,
										method: made ? 'POST' : 'PATCH',
										data: body( draft, amount, terms ),
									},
									made ? t( 'created' ) : t( 'saved' )
								).then(
									( done ) => done && setEditing( null )
								);
							} }
						/>
					</Modal>
				) : null }
			</VStack>
		</>
	);
}

const root = document.getElementById( 'aggr-packages-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-packages' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		// A malformed payload renders an empty screen rather than throwing
		// inside a page the administrator still needs to use.
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	setExponents( data.currencyExponents ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
