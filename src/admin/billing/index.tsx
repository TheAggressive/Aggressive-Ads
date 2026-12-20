/**
 * The staff Billing screen: invoices across organizations, in DataViews, with
 * the credit, refund and write-off actions.
 *
 * The list is paged and filtered on the server; the first page arrives with
 * the page. Money moves only through `POST /billing/invoices/{id}/credit-notes`
 * and `POST /billing/invoices/{id}/write-off`, which check the capability,
 * ask Stripe first and record nothing until Stripe has it. This screen's own ceiling is the
 * record's estimate, there to stop an obvious mistake before it is sent.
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
	RadioControl,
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
import { State } from '../shared/state';
import { Named } from '../shared/initials';
import { Empty } from '../shared/empty';
import { exponentFor, money, toAmount } from '../shared/money';
import { stripePageUrl } from '../shared/navigate';
import { SiteLink } from '../shared/site-link';
import { amountToGive, FILTERS, toneOf, type Invoice } from './invoice';

type ViewPayload = {
	rows: Invoice[];
	total: number;
	page: number;
	perPage: number;
};

type Bootstrap = {
	view: ViewPayload;
	/** What a link asked the list to be searched for. */
	search: string;
	restPath: string;
	billingOn: boolean;
	reasonMax: number;
	currencyExponents: Record< string, number >;
	i18n: Record< string, string >;
};

const EMPTY: Bootstrap = {
	view: { rows: [], total: 0, page: 1, perPage: 25 },
	search: '',
	restPath: '',
	billingOn: false,
	reasonMax: 500,
	currencyExponents: {},
	i18n: {},
};

const DEFAULT_VIEW: DataView = {
	type: 'table',
	page: 1,
	perPage: 25,
	search: '',
	filters: [],
	titleField: 'number',
	// The state comes first: the actions column covers the last ones on a
	// narrow window.
	fields: [
		'state',
		'org_name',
		'campaign_title',
		'total',
		'paid',
		'due_at',
	],
	layout: {},
};

const STATE_LABELS: Record< string, string > = {
	pending: 'statePending',
	open: 'stateOpen',
	paid: 'statePaid',
	uncollectible: 'stateUncollectible',
	void: 'stateVoid',
	cancelled: 'stateCancelled',
	overdue: 'stateOverdue',
};

/**
 * What the credit modal reaches through context.
 *
 * DataViews freezes an action's RenderModal when it opens, so the modal reads
 * the screen's live state from here rather than from props captured then.
 */
type Screen = {
	restPath: string;
	reasonMax: number;
	exponent: ( currency: string ) => number;
	busy: boolean;
	error: string;
	give: (
		invoice: Invoice,
		kind: 'credit' | 'refund',
		amount: number,
		reason: string,
		operationId: string
	) => Promise< boolean >;
	writeOff: ( invoice: Invoice, reason: string ) => Promise< boolean >;
};

const ScreenContext = createContext< Screen | null >( null );

function useScreen(): Screen {
	const screen = useContext( ScreenContext );

	if ( null === screen ) {
		throw new Error( 'Billing modals must render inside ScreenContext.' );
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

	return ( FILTERS as readonly string[] ).includes( value ) ? value : '';
}

/** A Unix time as a date in the viewer's locale, or a dash. */
function day( at: number ): string {
	return at > 0 ? new Date( at * 1000 ).toLocaleDateString() : '—';
}

/**
 * Credit or refund part of a paid invoice.
 *
 * The button names the amount and the kind, so the click that moves money
 * says exactly what it moves. Focus lands on the first choice.
 */
function CreditModal( {
	items,
	closeModal,
}: {
	items: Invoice[];
	closeModal?: () => void;
} ): ReactElement {
	const { reasonMax, exponent, busy, error, give } = useScreen();
	const invoice = items[ 0 ];
	const [ kind, setKind ] = useState< 'credit' | 'refund' >( 'credit' );
	const [ typed, setTyped ] = useState( '' );
	const [ reason, setReason ] = useState( '' );
	const [ operationId ] = useState( () =>
		Array.from(
			window.crypto.getRandomValues( new Uint8Array( 16 ) ),
			( byte ) => byte.toString( 16 ).padStart( 2, '0' )
		).join( '' )
	);

	if ( ! invoice ) {
		return <></>;
	}

	const decimals = exponent( invoice.currency );
	const ceiling = money( invoice.creditable, invoice.currency, decimals );
	const amount = amountToGive( typed, decimals, invoice.creditable );
	const reasonOk = '' !== reason.trim() && reason.length <= reasonMax;
	const label =
		null === amount ? '' : money( amount, invoice.currency, decimals );

	return (
		<VStack spacing={ 4 }>
			{ '' === error ? null : (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<RadioControl
				label={ t( 'kindLabel' ) }
				selected={ kind }
				options={ [
					{ value: 'credit', label: t( 'kindCredit' ) },
					{ value: 'refund', label: t( 'kindRefund' ) },
				] }
				onChange={ ( value ) =>
					setKind( 'refund' === value ? 'refund' : 'credit' )
				}
			/>
			<div className="aggr-billing-amount">
				<TextControl
					label={ t( 'amountLabel' ).replace(
						'%s',
						invoice.currency
					) }
					help={
						'' !== typed && null === amount
							? t( 'amountInvalid' ).replace( '%s', ceiling )
							: t( 'amountHelp' ).replace( '%s', ceiling )
					}
					inputMode="decimal"
					value={ typed }
					onChange={ setTyped }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				{ /* Fills the field in and nothing more: the button below still
			     names the amount, and still needs a reason. */ }
				<Button
					variant="secondary"
					__next40pxDefaultSize
					onClick={ () =>
						setTyped( toAmount( invoice.creditable, decimals ) )
					}
				>
					{ t( 'amountAll' ) }
				</Button>
			</div>
			<TextareaControl
				label={ t( 'reasonLabel' ) }
				help={ t( 'reasonHelp' ) }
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
					isDestructive={ 'refund' === kind }
					__next40pxDefaultSize
					// Focusable while disabled: the request disables it, and a
					// focused button that becomes inert drops keyboard focus out
					// of the dialog, where Escape no longer reaches it.
					accessibleWhenDisabled
					disabled={ busy || null === amount || ! reasonOk }
					onClick={ () => {
						if ( null === amount ) {
							return;
						}

						void give(
							invoice,
							kind,
							amount,
							reason.trim(),
							operationId
						).then( ( done ) => {
							if ( done ) {
								closeModal?.();
							}
						} );
					} }
				>
					{ ( 'refund' === kind
						? t( 'giveRefund' )
						: t( 'giveCredit' )
					).replace( '%s', label || ceiling ) }
				</Button>
			</HStack>
		</VStack>
	);
}

/**
 * Write off an open invoice that will not be paid.
 *
 * Says what Stripe will do and the amount, asks why, and names the amount on
 * the button. Focus lands on the reason.
 */
function WriteOffModal( {
	items,
	closeModal,
}: {
	items: Invoice[];
	closeModal?: () => void;
} ): ReactElement {
	const { reasonMax, exponent, busy, error, writeOff } = useScreen();
	const invoice = items[ 0 ];
	const [ reason, setReason ] = useState( '' );

	if ( ! invoice ) {
		return <></>;
	}

	const owed = money(
		invoice.owed,
		invoice.currency,
		exponent( invoice.currency )
	);
	const reasonOk = '' !== reason.trim() && reason.length <= reasonMax;

	return (
		<VStack spacing={ 4 }>
			{ '' === error ? null : (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<Text>{ t( 'writeOffIntro' ).replace( '%s', owed ) }</Text>
			<TextareaControl
				label={ t( 'reasonLabel' ) }
				help={ t( 'reasonHelp' ) }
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
					isDestructive
					__next40pxDefaultSize
					// Focusable while disabled, for the reason CreditModal gives.
					accessibleWhenDisabled
					disabled={ busy || ! reasonOk }
					onClick={ () => {
						void writeOff( invoice, reason.trim() ).then(
							( done ) => {
								if ( done ) {
									closeModal?.();
								}
							}
						);
					} }
				>
					{ t( 'writeOffConfirm' ).replace( '%s', owed ) }
				</Button>
			</HStack>
		</VStack>
	);
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ view, setView ] = useState< DataView >( {
		...DEFAULT_VIEW,
		search: data.search,
	} );
	const [ done, setDone ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const { error, busy, run, clearError } = useAction< unknown >();

	const exponent = useCallback(
		( currency: string ) => exponentFor( data.currencyExponents, currency ),
		[ data.currencyExponents ]
	);

	const query = useMemo(
		() => ( {
			page: view.page ?? 1,
			per_page: view.perPage ?? DEFAULT_VIEW.perPage,
			search: view.search ?? '',
			filter_state: stateFilter( view ),
		} ),
		[ view ]
	);

	useEffect( () => {
		let live = true;

		setLoading( true );

		apiFetch< { view: ViewPayload } >( {
			path: addQueryArgs( data.restPath, query ),
		} )
			.then( ( result ) => {
				if ( live ) {
					setPayload( result.view );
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

	const give = useCallback(
		async (
			invoice: Invoice,
			kind: 'credit' | 'refund',
			amount: number,
			reason: string,
			operationId: string
		): Promise< boolean > => {
			setDone( '' );
			clearError();

			const result = await run( () =>
				apiFetch( {
					path: `${ data.restPath }/${ invoice.id }/credit-notes`,
					method: 'POST',
					data: { kind, amount, reason, operation_id: operationId },
				} )
			);

			if ( null === result ) {
				return false;
			}

			// The server's figures, not a local subtraction: what Stripe
			// recorded is the only account of what was given back.
			setDone(
				'refund' === kind ? t( 'refundDone' ) : t( 'creditDone' )
			);
			setReload( ( count ) => count + 1 );

			return true;
		},
		[ run, clearError, data.restPath ]
	);

	const writeOff = useCallback(
		async ( invoice: Invoice, reason: string ): Promise< boolean > => {
			setDone( '' );
			clearError();

			const result = await run( () =>
				apiFetch( {
					path: `${ data.restPath }/${ invoice.id }/write-off`,
					method: 'POST',
					data: { reason },
				} )
			);

			if ( null === result ) {
				return false;
			}

			setDone( t( 'writeOffDone' ) );
			setReload( ( count ) => count + 1 );

			return true;
		},
		[ run, clearError, data.restPath ]
	);

	const fields: DataField< Invoice >[] = useMemo(
		() => [
			{
				id: 'number',
				label: t( 'invoiceColumn' ),
				type: 'text',
				enableSorting: false,
				enableHiding: false,
				render: ( { item }: { item: Invoice } ) => {
					// Checked again here, not trusted from the payload: a link
					// leaves the site only for an https Stripe page.
					const href = stripePageUrl( item.url );

					return (
						<VStack spacing={ 1 }>
							{ '' === item.number ? (
								<Text variant="muted">
									{ t( 'notIssued' ) }
								</Text>
							) : (
								<span>
									{ null === href ? (
										item.number
									) : (
										<a
											href={ href }
											target="_blank"
											rel="noopener noreferrer"
										>
											{ item.number }
											<span className="screen-reader-text">
												{ ' ' + t( 'openInStripe' ) }
											</span>
										</a>
									) }
								</span>
							) }
							{ item.package_change ? (
								<Text variant="muted" size="small">
									{ t( 'packageChange' ) }
								</Text>
							) : null }
						</VStack>
					);
				},
			},
			{
				id: 'org_name',
				label: t( 'orgColumn' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Invoice } ) => (
					<Named name={ item.org_name } variant="organization" />
				),
			},
			{
				id: 'campaign_title',
				label: t( 'campaignColumn' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Invoice } ) => (
					<SiteLink
						url={ item.campaign_url }
						text={ item.campaign_title }
					/>
				),
			},
			{
				id: 'total',
				label: t( 'amountColumn' ),
				type: 'integer',
				enableSorting: false,
				render: ( { item }: { item: Invoice } ) => (
					<span>
						{ money(
							item.total,
							item.currency,
							exponent( item.currency )
						) }
					</span>
				),
			},
			{
				id: 'paid',
				label: t( 'paidColumn' ),
				type: 'integer',
				enableSorting: false,
				render: ( { item }: { item: Invoice } ) => {
					const decimals = exponent( item.currency );

					return (
						<VStack spacing={ 1 }>
							<span>
								{ money( item.paid, item.currency, decimals ) }
							</span>
							{ item.credited > 0 ? (
								<Text variant="muted" size="small">
									{ t( 'creditedNote' ).replace(
										'%s',
										money(
											item.credited,
											item.currency,
											decimals
										)
									) }
								</Text>
							) : null }
							{ item.refunded > 0 ? (
								<Text variant="muted" size="small">
									{ t( 'refundedNote' ).replace(
										'%s',
										money(
											item.refunded,
											item.currency,
											decimals
										)
									) }
								</Text>
							) : null }
						</VStack>
					);
				},
			},
			{
				id: 'due_at',
				label: t( 'dueColumn' ),
				type: 'integer',
				enableSorting: false,
				render: ( { item }: { item: Invoice } ) => day( item.due_at ),
			},
			{
				id: 'state',
				label: t( 'stateColumn' ),
				enableSorting: false,
				// `overdue` is a filter the server answers, not a stored state:
				// an open invoice past its due date.
				elements: FILTERS.map( ( state ) => ( {
					value: state,
					label: t( STATE_LABELS[ state ] ?? '' ),
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item }: { item: Invoice } ) => item.state,
				render: ( { item }: { item: Invoice } ) =>
					item.overdue ? (
						<State tone="danger">{ t( 'stateOverdue' ) }</State>
					) : (
						<State tone={ toneOf( item.state ) }>
							{ t( STATE_LABELS[ item.state ] ?? '' ) ||
								item.state }
						</State>
					),
			},
		],
		[ exponent ]
	);

	const actions: Action< Invoice >[] = useMemo(
		() => [
			{
				id: 'credit',
				label: t( 'creditOrRefund' ),
				isPrimary: true,
				isEligible: ( item: Invoice ) =>
					'paid' === item.state && item.creditable > 0,
				RenderModal: CreditModal,
			},
			{
				id: 'write-off',
				label: t( 'writeOff' ),
				// An invoice is open or paid, so each row shows its one action.
				isPrimary: true,
				isEligible: ( item: Invoice ) =>
					'open' === item.state && item.owed > 0,
				RenderModal: WriteOffModal,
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
			restPath: data.restPath,
			reasonMax: data.reasonMax,
			exponent,
			busy,
			error,
			give,
			writeOff,
		} ),
		[ data.restPath, data.reasonMax, exponent, busy, error, give, writeOff ]
	);

	return (
		<ScreenContext.Provider value={ screen }>
			<VStack spacing={ 4 }>
				{ data.billingOn ? null : (
					<Notice status="info" isDismissible={ false }>
						{ t( 'billingOff' ) }
					</Notice>
				) }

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

				{ /*
				   DataViews keeps its own empty state inside the table, so the
				   state filter that emptied it stays on screen to undo it. The
				   table scrolls inside its surface on a narrow screen.
				*/ }
				<DataViews< Invoice >
					data={ payload.rows }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					getItemId={ ( item ) => String( item.id ) }
					isLoading={ loading }
					defaultLayouts={ { table: {} } }
					searchLabel={ t( 'searchLabel' ) }
					empty={ <Empty icon="billing">{ t( 'empty' ) }</Empty> }
				/>
			</VStack>
		</ScreenContext.Provider>
	);
}

const root = document.getElementById( 'aggr-billing-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-billing' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
