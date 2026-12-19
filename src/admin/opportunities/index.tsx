/**
 * The staff Opportunities screen: what could be followed up, the facts behind
 * each suggestion, and a link to the screen that does the work.
 *
 * The list is paged, filtered and ordered on the server; the first page
 * arrives with the page. Every fact and rule is the server's words, so this
 * file cannot explain a suggestion differently from the query that found it.
 * The only request it makes besides reading is a dismissal.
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
import { sameOriginUrl } from '../shared/navigate';
import {
	KIND_LABELS,
	kindFilter,
	KINDS,
	toneOf,
	type Opportunity,
} from './opportunity';

type ViewPayload = {
	rows: Opportunity[];
	total: number;
	page: number;
	perPage: number;
};

type Bootstrap = {
	view: ViewPayload;
	restPath: string;
	reasonMax: number;
	i18n: Record< string, string >;
};

const EMPTY: Bootstrap = {
	view: { rows: [], total: 0, page: 1, perPage: 25 },
	restPath: '',
	reasonMax: 500,
	i18n: {},
};

const DEFAULT_VIEW: DataView = {
	type: 'table',
	page: 1,
	perPage: 25,
	filters: [],
	titleField: 'organization',
	// Under the name rather than in a column of its own: the reasons are what
	// the screen is for, and a fourth column is the one a phone cannot see.
	descriptionField: 'why',
	fields: [ 'kind', 'campaign' ],
	layout: {},
};

/**
 * What the modal reaches through context.
 *
 * DataViews freezes an action's RenderModal when it opens, so the modal reads
 * the screen's live state from here rather than from props captured then.
 */
type Screen = {
	reasonMax: number;
	busy: boolean;
	error: string;
	dismiss: ( item: Opportunity, reason: string ) => Promise< boolean >;
};

const ScreenContext = createContext< Screen | null >( null );

function useScreen(): Screen {
	const screen = useContext( ScreenContext );

	if ( null === screen ) {
		throw new Error(
			'The dismiss modal must render inside ScreenContext.'
		);
	}

	return screen;
}

/** A link to this site, or the plain text when there is nowhere to go. */
function SiteLink( {
	url,
	text,
}: {
	url: string;
	text: string;
} ): ReactElement {
	// Checked again here, not trusted from the payload: a link on this screen
	// only ever opens this site.
	const href = '' === url ? null : sameOriginUrl( url );

	return null === href ? (
		<span>{ text }</span>
	) : (
		<a href={ href }>{ text }</a>
	);
}

/** Why this is here: the rule, the facts it read, and the next step. */
function Why( { item }: { item: Opportunity } ): ReactElement {
	return (
		<VStack spacing={ 2 } className="aggr-opportunity-why">
			<p>{ item.rule }</p>
			<dl className="aggr-opportunity-facts">
				{ item.facts.map( ( fact ) => (
					<div key={ fact.label }>
						<dt>{ `${ fact.label }:` }</dt>
						<dd>{ fact.value }</dd>
					</div>
				) ) }
			</dl>
			{ '' === item.actionUrl ? null : (
				<SiteLink url={ item.actionUrl } text={ item.actionLabel } />
			) }
		</VStack>
	);
}

/** Set one suggestion aside; the reason is required. */
function DismissModal( {
	items,
	closeModal,
}: {
	items: Opportunity[];
	closeModal?: () => void;
} ): ReactElement {
	const { reasonMax, busy, error, dismiss } = useScreen();
	const item = items[ 0 ];
	const [ reason, setReason ] = useState( '' );

	if ( ! item ) {
		return <></>;
	}

	return (
		<VStack spacing={ 4 }>
			{ '' === error ? null : (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<Text>{ t( 'dismissIntro' ) }</Text>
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
				{ /*
				   Focusable while disabled: a focused button that becomes
				   inert drops keyboard focus out of the dialog.
				*/ }
				<Button
					variant="primary"
					__next40pxDefaultSize
					accessibleWhenDisabled
					disabled={ busy || '' === reason.trim() }
					onClick={ () => {
						void dismiss( item, reason.trim() ).then(
							( done ) => done && closeModal?.()
						);
					} }
				>
					{ t( 'dismissConfirm' ) }
				</Button>
			</HStack>
		</VStack>
	);
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ view, setView ] = useState< DataView >( DEFAULT_VIEW );
	const [ done, setDone ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const { error, busy, run, clearError } = useAction< {
		dismissed: boolean;
	} >();

	const query = useMemo( () => {
		const filter = ( view.filters ?? [] ).find(
			( entry ) => 'kind' === entry.field
		);

		return {
			page: view.page ?? 1,
			kind: kindFilter( filter?.value, filter?.operator ),
		};
	}, [ view ] );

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

	const dismiss = useCallback(
		async ( item: Opportunity, reason: string ): Promise< boolean > => {
			setDone( '' );
			clearError();

			const result = await run( () =>
				apiFetch< { dismissed: boolean } >( {
					path: `${ data.restPath }/dismiss`,
					method: 'POST',
					data: {
						kind: item.kind,
						subject_id: item.subjectId,
						fact: item.fact,
						reason,
					},
				} )
			);

			if ( null === result ) {
				return false;
			}

			setDone( t( 'dismissDone' ) );
			setReload( ( count ) => count + 1 );

			return true;
		},
		[ run, clearError, data.restPath ]
	);

	const fields: DataField< Opportunity >[] = useMemo(
		() => [
			{
				id: 'organization',
				label: t( 'orgColumn' ),
				type: 'text',
				enableSorting: false,
				enableHiding: false,
				render: ( { item }: { item: Opportunity } ) => (
					<Named name={ item.organization } variant="organization" />
				),
			},
			{
				id: 'kind',
				label: t( 'kindColumn' ),
				enableSorting: false,
				elements: KINDS.map( ( kind ) => ( {
					value: kind,
					label: t( KIND_LABELS[ kind ] ?? '' ),
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item }: { item: Opportunity } ) => item.kind,
				render: ( { item }: { item: Opportunity } ) => (
					<State tone={ toneOf( item.kind ) }>
						{ t( KIND_LABELS[ item.kind ] ?? '' ) || item.kind }
					</State>
				),
			},
			{
				id: 'campaign',
				label: t( 'campaignColumn' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Opportunity } ) => (
					<SiteLink url={ item.campaignUrl } text={ item.campaign } />
				),
			},
			{
				id: 'why',
				label: t( 'whyColumn' ),
				enableSorting: false,
				enableHiding: false,
				getValue: ( { item }: { item: Opportunity } ) => item.rule,
				render: ( { item }: { item: Opportunity } ) => (
					<Why item={ item } />
				),
			},
		],
		[]
	);

	const actions: Action< Opportunity >[] = useMemo(
		() => [
			{
				id: 'dismiss',
				label: t( 'dismiss' ),
				isPrimary: true,
				RenderModal: DismissModal,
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
		() => ( { reasonMax: data.reasonMax, busy, error, dismiss } ),
		[ data.reasonMax, busy, error, dismiss ]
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

				<DataViews< Opportunity >
					data={ payload.rows }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					getItemId={ ( item ) => item.id }
					isLoading={ loading }
					defaultLayouts={ { table: {} } }
					config={ { perPageSizes: [ payload.perPage ] } }
					search={ false }
					empty={ <Empty icon="campaigns">{ t( 'empty' ) }</Empty> }
				/>
			</VStack>
		</ScreenContext.Provider>
	);
}

const root = document.getElementById( 'aggr-opportunities-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-opportunities' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
