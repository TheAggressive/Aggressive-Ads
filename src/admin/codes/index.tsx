/**
 * The staff Codes screen: every code, how often it was used, a form for each
 * kind and a button that ends one.
 *
 * A code cannot be edited, because campaigns were sold with what it said. The
 * list is paged on the server; the first page arrives with the page.
 *
 * Strings arrive from PHP: `wp i18n make-pot` does not parse .tsx.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import {
	createContext,
	createRoot,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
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
import { DataViews } from '@wordpress/dataviews';
import type {
	Action,
	Field as DataField,
	View as DataView,
} from '@wordpress/dataviews';
import './style.css';
import { errorMessage, setStrings, t, useAction } from '../shared/save';
import { exponentFor } from '../shared/money';
import { SiteLink } from '../shared/site-link';
import { State } from '../shared/state';
import { Empty } from '../shared/empty';
import {
	blankForm,
	STANDING_LABELS,
	toneOf,
	toWire,
	type Code,
	type CodeForm,
	type WireCode,
	type WirePrepaid,
} from './code';
import { PrepaidModal, SecretModal, type Package } from './prepaid';

type ViewPayload = {
	rows: Code[];
	total: number;
	page: number;
	perPage: number;
};

type Bootstrap = {
	view: ViewPayload;
	restPath: string;
	packages: Package[];
	organizations: { id: number; name: string }[];
	today: string;
	currencies: string[];
	currencyExponents: Record< string, number >;
	maxNote: number;
	maxCode: number;
	maxReference: number;
	i18n: Record< string, string >;
};

const EMPTY: Bootstrap = {
	view: { rows: [], total: 0, page: 1, perPage: 25 },
	restPath: '',
	packages: [],
	organizations: [],
	today: '',
	currencies: [],
	currencyExponents: {},
	maxNote: 500,
	maxCode: 40,
	maxReference: 190,
	i18n: {},
};

const DEFAULT_VIEW: DataView = {
	type: 'table',
	page: 1,
	perPage: 25,
	filters: [],
	titleField: 'code',
	fields: [ 'discount', 'covers', 'uses', 'dates', 'standing' ],
	layout: {},
};

/**
 * What the End modal reaches through context.
 *
 * DataViews freezes an action's RenderModal when it opens, so the modal reads
 * the screen's live state from here rather than from props captured then.
 */
type Screen = {
	busy: boolean;
	error: string;
	end: ( item: Code ) => Promise< boolean >;
};

const ScreenContext = createContext< Screen | null >( null );

/** Ends one code, after saying what that does. */
function EndModal( {
	items,
	closeModal,
}: {
	items: Code[];
	closeModal?: () => void;
} ): ReactElement {
	const screen = useContext( ScreenContext );
	const item = items[ 0 ];

	if ( ! item || null === screen ) {
		return <></>;
	}

	return (
		<VStack spacing={ 4 }>
			{ '' === screen.error ? null : (
				<Notice status="error" isDismissible={ false }>
					{ screen.error }
				</Notice>
			) }
			<Text>{ t( item.prepaid ? 'endPaidIntro' : 'endIntro' ) }</Text>
			<HStack justify="flex-end" wrap>
				<Button variant="tertiary" onClick={ closeModal }>
					{ t( 'cancel' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					__next40pxDefaultSize
					accessibleWhenDisabled
					disabled={ screen.busy }
					onClick={ () => {
						void screen
							.end( item )
							.then( ( done ) => done && closeModal?.() );
					} }
				>
					{ t( 'endConfirm' ) }
				</Button>
			</HStack>
		</VStack>
	);
}

/** The form that makes a code. */
function AddModal( {
	data,
	busy,
	error,
	onSave,
	onClose,
}: {
	data: Bootstrap;
	busy: boolean;
	error: string;
	onSave: ( wire: WireCode ) => void;
	onClose: () => void;
} ): ReactElement {
	const [ form, setForm ] = useState< CodeForm >( () =>
		blankForm( data.currencies[ 0 ] ?? '' )
	);
	const set = ( over: Partial< CodeForm > ): void =>
		setForm( ( current ) => ( { ...current, ...over } ) );
	const wire = toWire(
		form,
		exponentFor( data.currencyExponents, form.currency )
	);

	return (
		<Modal title={ t( 'addTitle' ) } onRequestClose={ onClose }>
			<form
				onSubmit={ ( event ) => {
					event.preventDefault();

					if ( null !== wire && ! busy ) {
						onSave( wire );
					}
				} }
			>
				<VStack spacing={ 4 }>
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
								options={ data.currencies.map( ( value ) => ( {
									value,
									label: value,
								} ) ) }
								onChange={ ( currency ) => set( { currency } ) }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						</div>
					) }
					<div className="aggr-code-pair">
						<TextControl
							type="date"
							label={ t( 'startLabel' ) }
							help={ t( 'startHelp' ) }
							value={ form.startDate }
							onChange={ ( startDate ) => set( { startDate } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<TextControl
							type="date"
							label={ t( 'endLabel' ) }
							value={ form.endDate }
							onChange={ ( endDate ) => set( { endDate } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</div>
					<div className="aggr-code-pair">
						<TextControl
							label={ t( 'maxUsesLabel' ) }
							help={ t( 'limitHelp' ) }
							value={ form.maxUses }
							inputMode="numeric"
							onChange={ ( maxUses ) => set( { maxUses } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
						<TextControl
							label={ t( 'maxPerOrgLabel' ) }
							help={ t( 'limitHelp' ) }
							value={ form.firstOnly ? '1' : form.maxPerOrg }
							// A first campaign happens once.
							disabled={ form.firstOnly }
							inputMode="numeric"
							onChange={ ( maxPerOrg ) => set( { maxPerOrg } ) }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					</div>
					<CheckboxControl
						label={ t( 'firstOnlyLabel' ) }
						checked={ form.firstOnly }
						onChange={ ( firstOnly ) => set( { firstOnly } ) }
						__nextHasNoMarginBottom
					/>
					{ 0 === data.packages.length ? null : (
						<fieldset className="aggr-code-packages">
							<BaseControl.VisualLabel as="legend">
								{ t( 'packagesLabel' ) }
							</BaseControl.VisualLabel>
							<VStack spacing={ 2 }>
								{ data.packages.map( ( pkg ) => (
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
																id !== pkg.id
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

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ view, setView ] = useState< DataView >( DEFAULT_VIEW );
	const [ adding, setAdding ] = useState< '' | 'discount' | 'prepaid' >( '' );
	const [ secret, setSecret ] = useState( '' );
	const [ done, setDone ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const { error, busy, run, clearError } = useAction< unknown >();
	const page = view.page ?? 1;

	useEffect( () => {
		let live = true;

		setLoading( true );

		apiFetch< ViewPayload >( {
			path: addQueryArgs( data.restPath, { page } ),
		} )
			.then( ( result ) => {
				if ( live ) {
					setPayload( result );
					setLoadError( '' );
				}
			} )
			.catch( ( reason: unknown ) => {
				if ( live ) {
					setLoadError( errorMessage( reason ) || t( 'loadFailed' ) );
				}
			} )
			.finally( () => {
				if ( live ) {
					setLoading( false );
				}
			} );

		return () => {
			live = false;
		};
	}, [ page, data.restPath, reload ] );

	/** One write, and the list as it stands after it. */
	const write = useCallback(
		async (
			path: string,
			body: WireCode | WirePrepaid | undefined,
			message: string
		): Promise< unknown > => {
			setDone( '' );
			clearError();

			const result = await run( () =>
				apiFetch( { path, method: 'POST', data: body } )
			);

			if ( null === result ) {
				return null;
			}

			setDone( message );
			setReload( ( count ) => count + 1 );

			return result;
		},
		[ run, clearError ]
	);

	const fields: DataField< Code >[] = useMemo(
		() => [
			{
				id: 'code',
				label: t( 'codeColumn' ),
				type: 'text',
				enableSorting: false,
				filterBy: false,
				enableHiding: false,
				render: ( { item }: { item: Code } ) => (
					<span className="aggr-code-lines">
						<strong>{ item.code }</strong>
						{ '' === item.payment ? null : (
							<span>{ item.payment }</span>
						) }
						{ '' === item.note ? null : <span>{ item.note }</span> }
					</span>
				),
			},
			...( [ 'discount', 'covers', 'dates' ] as const ).map( ( id ) => ( {
				id,
				label: t( `${ id }Column` ),
				type: 'text' as const,
				enableSorting: false,
				filterBy: false as const,
			} ) ),
			{
				id: 'uses',
				label: t( 'usesColumn' ),
				type: 'text',
				enableSorting: false,
				filterBy: false,
				render: ( { item }: { item: Code } ) => (
					<span className="aggr-code-lines">
						{ item.uses }
						{ '' === item.perOrg ? null : (
							<span>{ item.perOrg }</span>
						) }
						{ '' === item.campaign ? null : (
							<SiteLink
								url={ item.campaign }
								text={ t( 'openCampaign' ) }
							/>
						) }
					</span>
				),
			},
			{
				id: 'standing',
				label: t( 'standingColumn' ),
				enableSorting: false,
				filterBy: false,
				getValue: ( { item }: { item: Code } ) => item.standing,
				render: ( { item }: { item: Code } ) => (
					<State tone={ toneOf( item.standing ) }>
						{ t( STANDING_LABELS[ item.standing ] ?? '' ) ||
							item.standing }
					</State>
				),
			},
		],
		[]
	);

	const actions: Action< Code >[] = useMemo(
		() => [
			{
				id: 'end',
				label: t( 'end' ),
				isPrimary: true,
				isEligible: ( item ) => item.canEnd,
				RenderModal: EndModal,
			},
		],
		[]
	);

	const paginationInfo = useMemo(
		() => ( {
			totalItems: payload.total,
			totalPages: Math.max(
				1,
				Math.ceil( payload.total / Math.max( 1, payload.perPage ) )
			),
		} ),
		[ payload.total, payload.perPage ]
	);

	const screen = useMemo(
		() => ( {
			busy,
			error,
			end: async ( item: Code ) =>
				null !==
				( await write(
					`${ data.restPath }/${ item.id }/end`,
					undefined,
					t( 'endDone' )
				) ),
		} ),
		[ busy, error, write, data.restPath ]
	);

	return (
		<ScreenContext.Provider value={ screen }>
			<VStack spacing={ 4 }>
				{ done ? (
					<Notice
						status="success"
						isDismissible
						onRemove={ () => setDone( '' ) }
					>
						{ done }
					</Notice>
				) : null }

				{ loadError ? (
					<Notice status="error" isDismissible={ false }>
						{ loadError }
					</Notice>
				) : null }

				<DataViews< Code >
					data={ payload.rows }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					getItemId={ ( item ) => String( item.id ) }
					isLoading={ loading }
					defaultLayouts={ { table: {} } }
					config={ { perPageSizes: [ payload.perPage ] } }
					search={ false }
					header={
						<HStack wrap justify="flex-end">
							<Button
								variant="secondary"
								__next40pxDefaultSize
								onClick={ () => {
									clearError();
									setAdding( 'prepaid' );
								} }
							>
								{ t( 'addPaid' ) }
							</Button>
							<Button
								variant="primary"
								__next40pxDefaultSize
								onClick={ () => {
									clearError();
									setAdding( 'discount' );
								} }
							>
								{ t( 'add' ) }
							</Button>
						</HStack>
					}
					empty={ <Empty icon="campaigns">{ t( 'empty' ) }</Empty> }
				/>

				{ 'discount' === adding ? (
					<AddModal
						data={ data }
						busy={ busy }
						error={ error }
						onClose={ () => setAdding( '' ) }
						onSave={ ( wire ) => {
							void write(
								data.restPath,
								wire,
								t( 'saveDone' )
							).then(
								( saved ) => null !== saved && setAdding( '' )
							);
						} }
					/>
				) : null }

				{ 'prepaid' === adding ? (
					<PrepaidModal
						packages={ data.packages }
						organizations={ data.organizations }
						exponents={ data.currencyExponents }
						today={ data.today }
						maxNote={ data.maxNote }
						maxReference={ data.maxReference }
						busy={ busy }
						error={ error }
						onClose={ () => setAdding( '' ) }
						onSave={ ( wire ) => {
							void write(
								`${ data.restPath }/prepaid`,
								wire,
								t( 'prepaidDone' )
							).then( ( made ) => {
								if ( null !== made ) {
									setAdding( '' );
									setSecret(
										( made as { code: string } ).code
									);
								}
							} );
						} }
					/>
				) : null }

				{ '' === secret ? null : (
					<SecretModal
						code={ secret }
						onClose={ () => setSecret( '' ) }
					/>
				) }
			</VStack>
		</ScreenContext.Provider>
	);
}

const root = document.getElementById( 'aggr-codes-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-codes' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
