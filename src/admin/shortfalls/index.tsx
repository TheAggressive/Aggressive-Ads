/**
 * The staff Under-delivery screen: campaigns behind on their delivery goal,
 * in DataViews, with the make-good, credit and waive actions.
 *
 * The list is paged and filtered on the server; the first page arrives with
 * the page. Nothing here decides anything: each action is one request to a
 * route that checks the capability, claims the shortfall and refuses one
 * already resolved. The credit's amount is the server's quote, never typed.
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
	Button,
	Notice,
	Spinner,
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
import { State } from '../shared/state';
import { Named } from '../shared/initials';
import { Empty } from '../shared/empty';
import { exponentFor, money } from '../shared/money';
import { sameOriginUrl } from '../shared/navigate';
import {
	deliveredPercent,
	isOpen,
	STATES,
	toneOf,
	type Shortfall,
} from './shortfall';

type ViewPayload = {
	rows: Shortfall[];
	total: number;
	page: number;
	perPage: number;
};

type Bootstrap = {
	view: ViewPayload;
	restPath: string;
	canResolve: boolean;
	canCredit: boolean;
	reasonMax: number;
	currencyExponents: Record< string, number >;
	i18n: Record< string, string >;
};

type Quote = { amount: number; currency: string };

/** What any of the three resolutions answers. */
type Resolved = Quote & { state: string; make_good_url?: string };

const EMPTY: Bootstrap = {
	view: { rows: [], total: 0, page: 1, perPage: 25 },
	restPath: '',
	canResolve: false,
	canCredit: false,
	reasonMax: 500,
	currencyExponents: {},
	i18n: {},
};

const DEFAULT_VIEW: DataView = {
	type: 'table',
	page: 1,
	perPage: 25,
	filters: [],
	titleField: 'campaign',
	// State first: the sticky Actions column covers the last ones when narrow.
	fields: [ 'state', 'organization', 'delivered', 'detectedAt' ],
	layout: {},
};

const STATE_LABELS: Record< string, string > = {
	at_risk: 'stateAtRisk',
	underdelivered: 'stateUnder',
	met: 'stateMet',
	made_good: 'stateMadeGood',
	credited: 'stateCredited',
	waived: 'stateWaived',
};

/**
 * What the modals reach through context.
 *
 * DataViews freezes an action's RenderModal when it opens, so the modal reads
 * the screen's live state from here rather than from props captured then.
 */
type Screen = {
	restPath: string;
	reasonMax: number;
	busy: boolean;
	error: string;
	resolve: (
		item: Shortfall,
		how: 'make-good' | 'credit' | 'waive',
		reason: string
	) => Promise< boolean >;
	formatMoney: ( quote: Quote ) => string;
};

const ScreenContext = createContext< Screen | null >( null );

function useScreen(): Screen {
	const screen = useContext( ScreenContext );

	if ( null === screen ) {
		throw new Error(
			'Under-delivery modals must render inside ScreenContext.'
		);
	}

	return screen;
}

/** Reads the state filter as the REST enum spells it; `is` only. */
function stateFilter( view: DataView ): string {
	const filter = ( view.filters ?? [] ).find(
		( entry ) => 'state' === entry.field
	);

	if ( ! filter || ( filter.operator && 'is' !== filter.operator ) ) {
		return '';
	}

	const value = String( filter.value ?? '' );

	return ( STATES as readonly string[] ).includes( value ) ? value : '';
}

/** A Unix time as a date in the viewer's locale, or a dash. */
function day( at: number ): string {
	return at > 0 ? new Date( at * 1000 ).toLocaleDateString() : '—';
}

/** The metric's word, as the server translated it. */
function metricWord( metric: string ): string {
	return 'clicks' === metric ? t( 'metricClicks' ) : t( 'metricImpressions' );
}

/** The error notice a modal shows, if any. */
function ModalError( { error }: { error: string } ): ReactElement | null {
	return '' === error ? null : (
		<Notice status="error" isDismissible={ false }>
			{ error }
		</Notice>
	);
}

/**
 * The reason box and the two buttons every resolution ends with.
 *
 * The confirm button stays focusable while disabled: the request disables
 * it, and a focused button that becomes inert drops keyboard focus out of
 * the dialog, where Escape no longer reaches it.
 */
function Confirm( {
	reason,
	setReason,
	required,
	label,
	destructive = false,
	disabled = false,
	onConfirm,
	closeModal,
}: {
	reason: string;
	setReason: ( value: string ) => void;
	required: boolean;
	label: string;
	destructive?: boolean;
	disabled?: boolean;
	onConfirm: () => void;
	closeModal?: () => void;
} ): ReactElement {
	const { reasonMax, busy } = useScreen();
	const reasonOk =
		reason.length <= reasonMax && ( ! required || '' !== reason.trim() );

	return (
		<>
			<TextareaControl
				label={ t( 'reasonLabel' ) }
				help={
					required ? t( 'reasonRequired' ) : t( 'reasonOptional' )
				}
				value={ reason }
				maxLength={ reasonMax }
				onChange={ setReason }
				__nextHasNoMarginBottom
			/>
			<HStack justify="flex-end" wrap>
				<Button variant="tertiary" onClick={ closeModal }>
					{ t( 'cancel' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive={ destructive }
					__next40pxDefaultSize
					accessibleWhenDisabled
					disabled={ busy || disabled || ! reasonOk }
					onClick={ onConfirm }
				>
					{ label }
				</Button>
			</HStack>
		</>
	);
}

/** A free flight for what was missed. */
function MakeGoodModal( {
	items,
	closeModal,
}: {
	items: Shortfall[];
	closeModal?: () => void;
} ): ReactElement {
	const { error, resolve } = useScreen();
	const item = items[ 0 ];
	const [ reason, setReason ] = useState( '' );

	if ( ! item ) {
		return <></>;
	}

	return (
		<VStack spacing={ 4 }>
			<ModalError error={ error } />
			<Text>
				{ t( 'makeGoodIntro' )
					.replace( '%1$s', item.owed.toLocaleString() )
					.replace( '%2$s', metricWord( item.metric ) ) }
			</Text>
			<Confirm
				reason={ reason }
				setReason={ setReason }
				required={ false }
				label={ t( 'makeGoodConfirm' ) }
				closeModal={ closeModal }
				onConfirm={ () => {
					void resolve( item, 'make-good', reason.trim() ).then(
						( done ) => done && closeModal?.()
					);
				} }
			/>
		</VStack>
	);
}

/**
 * Money for what was missed.
 *
 * The amount is asked of the server when the dialog opens and named on the
 * button, so the click that moves money says exactly what it moves.
 */
function CreditModal( {
	items,
	closeModal,
}: {
	items: Shortfall[];
	closeModal?: () => void;
} ): ReactElement {
	const { restPath, error, resolve, formatMoney } = useScreen();
	const item = items[ 0 ];
	const [ reason, setReason ] = useState( '' );
	const [ quote, setQuote ] = useState< Quote | null >( null );
	const [ quoteError, setQuoteError ] = useState( '' );

	useEffect( () => {
		if ( ! item ) {
			return;
		}

		let live = true;

		apiFetch< Quote >( { path: `${ restPath }/${ item.id }/credit` } )
			.then( ( result ) => {
				if ( live ) {
					setQuote( result );
				}
			} )
			.catch( ( failure: unknown ) => {
				if ( live ) {
					setQuoteError( errorMessage( failure ) );
				}
			} );

		return () => {
			live = false;
		};
	}, [ item, restPath ] );

	if ( ! item ) {
		return <></>;
	}

	if ( '' !== quoteError ) {
		return (
			<VStack spacing={ 4 }>
				<ModalError error={ quoteError } />
				<HStack justify="flex-end">
					<Button variant="tertiary" onClick={ closeModal }>
						{ t( 'cancel' ) }
					</Button>
				</HStack>
			</VStack>
		);
	}

	if ( null === quote ) {
		return (
			<HStack justify="flex-start">
				<Spinner />
				<Text>{ t( 'creditLoading' ) }</Text>
			</HStack>
		);
	}

	const amount = formatMoney( quote );

	return (
		<VStack spacing={ 4 }>
			<ModalError error={ error } />
			<Text>{ t( 'creditIntro' ).replace( '%s', amount ) }</Text>
			<Confirm
				reason={ reason }
				setReason={ setReason }
				required={ false }
				label={ t( 'creditConfirm' ).replace( '%s', amount ) }
				closeModal={ closeModal }
				onConfirm={ () => {
					void resolve( item, 'credit', reason.trim() ).then(
						( done ) => done && closeModal?.()
					);
				} }
			/>
		</VStack>
	);
}

/** Close with nothing given; the reason is required. */
function WaiveModal( {
	items,
	closeModal,
}: {
	items: Shortfall[];
	closeModal?: () => void;
} ): ReactElement {
	const { error, resolve } = useScreen();
	const item = items[ 0 ];
	const [ reason, setReason ] = useState( '' );

	if ( ! item ) {
		return <></>;
	}

	return (
		<VStack spacing={ 4 }>
			<ModalError error={ error } />
			<Text>{ t( 'waiveIntro' ) }</Text>
			<Confirm
				reason={ reason }
				setReason={ setReason }
				required
				destructive
				label={ t( 'waiveConfirm' ) }
				closeModal={ closeModal }
				onConfirm={ () => {
					void resolve( item, 'waive', reason.trim() ).then(
						( done ) => done && closeModal?.()
					);
				} }
			/>
		</VStack>
	);
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ view, setView ] = useState< DataView >( DEFAULT_VIEW );
	const [ done, setDone ] = useState( '' );
	// The flight just made: its row has left the list, and it is next to be reviewed.
	const [ made, setMade ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const { error, busy, run, clearError } = useAction< Resolved >();

	const formatMoney = useCallback(
		( quote: Quote ) =>
			money(
				quote.amount,
				quote.currency,
				exponentFor( data.currencyExponents, quote.currency )
			),
		[ data.currencyExponents ]
	);

	const query = useMemo(
		() => ( { page: view.page ?? 1, state: stateFilter( view ) } ),
		[ view ]
	);

	useEffect( () => {
		let live = true;

		setLoading( true );

		apiFetch< ViewPayload >( {
			path: addQueryArgs( data.restPath, query ),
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
	}, [ query, data.restPath, reload ] );

	const resolve = useCallback(
		async (
			item: Shortfall,
			how: 'make-good' | 'credit' | 'waive',
			reason: string
		): Promise< boolean > => {
			setDone( '' );
			setMade( '' );
			clearError();

			const result = await run( () =>
				apiFetch< Resolved >( {
					path: `${ data.restPath }/${ item.id }/${ how }`,
					method: 'POST',
					data: { reason },
				} )
			);

			if ( null === result ) {
				return false;
			}

			// What the server says was given, not the quote: Stripe may have
			// had less left to credit.
			if ( 'credit' === how ) {
				setDone(
					t( 'creditDone' ).replace( '%s', formatMoney( result ) )
				);
			} else {
				setDone(
					'make-good' === how ? t( 'makeGoodDone' ) : t( 'waiveDone' )
				);
			}

			setMade( result.make_good_url ?? '' );
			setReload( ( count ) => count + 1 );

			return true;
		},
		[ run, clearError, data.restPath, formatMoney ]
	);

	const fields: DataField< Shortfall >[] = useMemo(
		() => [
			{
				id: 'campaign',
				label: t( 'campaignColumn' ),
				type: 'text',
				enableSorting: false,
				enableHiding: false,
				render: ( { item }: { item: Shortfall } ) => {
					// Checked again here, not trusted from the payload: a link
					// on this screen only ever opens this site.
					const campaign = sameOriginUrl( item.campaignUrl );
					const makeGood = sameOriginUrl( item.makeGoodUrl );

					return (
						<VStack spacing={ 1 }>
							<span>
								{ '' === item.campaignUrl ||
								null === campaign ? (
									item.campaign
								) : (
									<a href={ campaign }>{ item.campaign }</a>
								) }
							</span>
							{ '' === item.makeGoodUrl ||
							null === makeGood ? null : (
								<a href={ makeGood }>{ t( 'openMakeGood' ) }</a>
							) }
						</VStack>
					);
				},
			},
			{
				id: 'organization',
				label: t( 'orgColumn' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Shortfall } ) => (
					<Named name={ item.organization } variant="organization" />
				),
			},
			{
				id: 'delivered',
				label: t( 'deliveryColumn' ),
				type: 'integer',
				enableSorting: false,
				render: ( { item }: { item: Shortfall } ) => (
					<VStack spacing={ 1 }>
						<span>
							{ t( 'deliveredOf' )
								.replace(
									'%1$s',
									item.delivered.toLocaleString()
								)
								.replace( '%2$s', item.goal.toLocaleString() )
								.replace(
									'%3$s',
									metricWord( item.metric )
								) }{ ' ' }
							<Text variant="muted">
								{ `(${ (
									deliveredPercent(
										item.delivered,
										item.goal
									) / 100
								).toLocaleString( undefined, {
									style: 'percent',
								} ) })` }
							</Text>
						</span>
						{ item.owed > 0 && 'met' !== item.state ? (
							<Text variant="muted" size="small">
								{ t( 'shortBy' )
									.replace(
										'%1$s',
										item.owed.toLocaleString()
									)
									.replace(
										'%2$s',
										metricWord( item.metric )
									) }
							</Text>
						) : null }
					</VStack>
				),
			},
			{
				id: 'detectedAt',
				label: t( 'detectedColumn' ),
				type: 'integer',
				enableSorting: false,
				render: ( { item }: { item: Shortfall } ) =>
					day( item.detectedAt ),
			},
			{
				id: 'state',
				label: t( 'stateColumn' ),
				enableSorting: false,
				elements: STATES.map( ( state ) => ( {
					value: state,
					label: t( STATE_LABELS[ state ] ?? '' ),
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item }: { item: Shortfall } ) => item.state,
				render: ( { item }: { item: Shortfall } ) => (
					<State tone={ toneOf( item.state ) }>
						{ t( STATE_LABELS[ item.state ] ?? '' ) || item.state }
					</State>
				),
			},
		],
		[]
	);

	const actions: Action< Shortfall >[] = useMemo( () => {
		const list: Action< Shortfall >[] = [];

		if ( data.canResolve ) {
			list.push( {
				id: 'make-good',
				label: t( 'makeGood' ),
				isPrimary: true,
				isEligible: isOpen,
				RenderModal: MakeGoodModal,
			} );
		}

		if ( data.canCredit ) {
			list.push( {
				id: 'credit',
				label: t( 'credit' ),
				isPrimary: ! data.canResolve,
				isEligible: isOpen,
				RenderModal: CreditModal,
			} );
		}

		if ( data.canResolve ) {
			list.push( {
				id: 'waive',
				label: t( 'waive' ),
				isEligible: isOpen,
				RenderModal: WaiveModal,
			} );
		}

		return list;
	}, [ data.canResolve, data.canCredit ] );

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
			restPath: data.restPath,
			reasonMax: data.reasonMax,
			busy,
			error,
			resolve,
			formatMoney,
		} ),
		[ data.restPath, data.reasonMax, busy, error, resolve, formatMoney ]
	);

	const madeUrl = '' === made ? null : sameOriginUrl( made );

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
						{ null === madeUrl ? null : (
							<>
								{ ' ' }
								<a href={ madeUrl }>{ t( 'openMakeGood' ) }</a>
							</>
						) }
					</Notice>
				) : null }

				{ loadError ? (
					<Notice status="error" isDismissible={ false }>
						{ loadError }
					</Notice>
				) : null }

				{ /*
				   With no state filter the server lists what needs attention:
				   behind pace or finished short. The page size is the server's.
				*/ }
				<DataViews< Shortfall >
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
					empty={ <Empty icon="warning">{ t( 'empty' ) }</Empty> }
				/>
			</VStack>
		</ScreenContext.Provider>
	);
}

const root = document.getElementById( 'aggr-shortfalls-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-shortfalls' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
