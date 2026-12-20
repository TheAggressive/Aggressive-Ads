/**
 * The organization roster, in DataViews.
 *
 * The previous version rendered one expanded Card per organization: name field,
 * full member list and invite box, all open at once. That reads fine at five
 * organizations and stops reading at fifty, because there is no way to find one
 * except scrolling, and every consequential control is on screen at all times.
 *
 * DataViews inverts it. The list is a table you can search, sort and filter, and
 * the writes move behind explicit actions. Suspension keeps its confirmation —
 * it is still the most consequential button on any staff screen, because it
 * stops every campaign an organization is running, and there is no undo that
 * un-shows the ads that stopped serving in the meantime. It is never a toggle.
 *
 * `@wordpress/dataviews` is bundled, not externalised. WordPress 7.1 uses
 * DataViews in the Site Editor but registers no `wp-dataviews` script handle,
 * so externalising it yields a build that succeeds and a screen that throws.
 * See the BUNDLE_NOT_EXTERNAL note in webpack.admin.config.mjs.
 *
 * Strings arrive from PHP. `wp i18n make-pot` does not parse .tsx, so an __()
 * call here would compile, run, and produce no catalog entry at all.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import {
	createRoot,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	Notice,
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
import { HeaderActions } from '../shared/header-actions';
import {
	errorMessage,
	SaveError,
	setStrings,
	t,
	useAction,
} from '../shared/save';
import { State } from '../shared/state';
import { Named } from '../shared/initials';
import { Empty } from '../shared/empty';
import { navigateSameOrigin } from '../shared/navigate';
import {
	CreateModal,
	RenameModal,
	SuspendModal,
	type Created,
} from './dialogs';
import { MembersModal } from './members';
import {
	ScreenContext,
	type Organization,
	type ViewPayload,
	type WriteResult,
} from './screen';
import { TermsModal } from './terms';

type Bootstrap = {
	view: ViewPayload;
	restPath: string;
	/** Whether the billing-terms action is offered; the route checks again. */
	canManageBilling: boolean;
	maxNetDays: number;
	/** Every campaign in Review, or '' for somebody who may not open it. */
	campaignsUrl: string;
	/** The Proposals screen, or '' for somebody who may not open it. */
	proposalsUrl: string;
	/** The Billing screen, or '' when it is not there to open. */
	billingUrl: string;
	i18n: Record< string, string >;
};

const EMPTY: Bootstrap = {
	view: { rows: [], total: 0, page: 1, perPage: 25 },
	restPath: '',
	canManageBilling: false,
	maxNetDays: 0,
	campaignsUrl: '',
	proposalsUrl: '',
	billingUrl: '',
	i18n: {},
};

/**
 * A count with its own noun, chosen server-side.
 *
 * The plural forms come from PHP because that is where the catalog lives, and
 * because "1 campaign / 2 campaigns" is an English rule that does not survive
 * translation. The payload carries both forms and the count picks one.
 */
function counted( count: number, one: string, many: string ): string {
	return ( 1 === count ? one : many ).replace( '%d', String( count ) );
}

/**
 * Sorting is the server's, and the server sorts by name.
 *
 * Owner, member count and campaign count are derived per row rather than
 * stored, so ordering by them server-side would mean assembling every
 * organization before paging — exactly the full scan paging exists to avoid.
 * Marking those columns unsortable is the honest version: the previous build
 * let you sort them, but only within whatever arbitrary 500 rows had been
 * loaded, which looked like sorting and was not.
 */
const DEFAULT_VIEW: DataView = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 25,
	sort: { field: 'name', direction: 'asc' },
	filters: [],
	titleField: 'name',
	// State first: the sticky Actions column covers the last ones when narrow.
	fields: [ 'state', 'owner_name', 'members', 'campaigns' ],
	layout: {},
};

/**
 * Reads the state filter DataViews holds, as the REST enum spells it.
 *
 * The operator is checked, not assumed. A field with elements and no declared
 * operators gets `is` *and* `isNot` from DataViews, and reading only `value`
 * turned "State is not Active" into `filter_state=active` — a filter that
 * returned precisely the rows the user asked to exclude. The field now declares
 * `is` alone, and this refuses to translate anything else, so the two cannot
 * drift back apart silently.
 */
function stateFilter( view: DataView ): string {
	const filter = ( view.filters ?? [] ).find(
		( entry ) => 'state' === entry.field
	);

	if ( ! filter || ( filter.operator && 'is' !== filter.operator ) ) {
		return '';
	}

	const value = filter.value;

	return 'active' === value || 'suspended' === value ? value : '';
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ view, setView ] = useState< DataView >( DEFAULT_VIEW );
	const [ done, setDone ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const [ creating, setCreating ] = useState( false );
	const [ notInvited, setNotInvited ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );

	const { error, busy, run, clearError } = useAction< WriteResult >();

	const rows = payload.rows;

	/** The query the current view describes, as the REST route spells it. */
	const query = useMemo(
		() => ( {
			page: view.page ?? 1,
			per_page: view.perPage ?? DEFAULT_VIEW.perPage,
			search: view.search ?? '',
			filter_state: stateFilter( view ),
			// Only the name is sortable, so this is a direction rather than a
			// column. Omitting it left the server answering ascending while the
			// header drew a descending arrow.
			order: 'desc' === view.sort?.direction ? 'desc' : 'asc',
		} ),
		[ view ]
	);

	/*
	 * Paging, search and filtering are the server's now.
	 *
	 * The screen used to receive every organization and sift them in the
	 * browser, which capped silently at 500: past that, searching for an
	 * organization returned nothing, and nothing distinguished that from the
	 * organization not existing.
	 */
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
				// A failed page must not leave the previous page on screen
				// looking like the answer to the query just typed.
				if ( live ) {
					setLoadError( errorMessage( reason ) || t( 'loadFailed' ) );
				}
			} )
			.finally( () => {
				if ( live ) {
					setLoading( false );
				}
			} );

		// The guard against a slow first request overwriting a faster second.
		return () => {
			live = false;
		};
	}, [ query, data.restPath, reload ] );

	const write = useCallback(
		async (
			options: Record< string, unknown >,
			message: string
		): Promise< WriteResult | null > => {
			setDone( '' );
			setNotInvited( '' );
			clearError();

			const result = await run( () =>
				apiFetch< WriteResult >( {
					...options,
					path: addQueryArgs( String( options.path ), query ),
				} )
			);

			if ( result ) {
				// The server's roster, not a local edit. One change moves more than
				// it names — a transfer demotes the previous owner, a removal can
				// strip a portal role — and only the server knows what else moved.
				setPayload( result.view );
				setDone( message );
			}

			return result;
		},
		[ run, clearError, query ]
	);

	/** Says what happened, and puts the new organization on screen. */
	const created = ( made: Created ): void => {
		setCreating( false );
		clearError();
		setNotInvited( made.invite_error );
		setDone(
			'' === made.invite_error
				? t( made.invited ? 'createdInvited' : 'created' )
				: ''
		);

		// What was searched for before would hide it, and on a list longer than
		// one page it could be on any of them, so there it is searched for: the
		// next thing done is usually to it.
		setView( {
			...view,
			page: 1,
			filters: [],
			search: data.view.total >= data.view.perPage ? made.name : '',
		} );

		setReload( ( count ) => count + 1 );
	};

	const change = useCallback(
		( org: Organization, state: string ): Promise< unknown > =>
			write(
				{
					path: `${ data.restPath }/${ org.id }/state`,
					method: 'POST',
					data: { state },
				},
				'suspended' === state ? t( 'suspended' ) : t( 'reactivated' )
			),
		[ write, data.restPath ]
	);

	const fields: DataField< Organization >[] = useMemo(
		() => [
			{
				id: 'name',
				label: t( 'name' ),
				type: 'text',
				enableGlobalSearch: true,
				render: ( { item }: { item: Organization } ) => (
					<Named name={ item.name } variant="organization" />
				),
			},
			{
				id: 'owner_name',
				enableSorting: false,
				label: t( 'ownerColumn' ),
				type: 'text',
				render: ( { item }: { item: Organization } ) =>
					'' === item.owner_name ? (
						// Created by staff, and nobody has joined yet.
						<Text variant="muted">{ t( 'noOwnerYet' ) }</Text>
					) : (
						<Named name={ item.owner_name } />
					),
			},
			{
				id: 'members',
				enableSorting: false,
				label: t( 'membersSection' ),
				type: 'integer',
				render: ( { item }: { item: Organization } ) =>
					counted(
						item.members,
						t( 'memberOne' ),
						t( 'memberMany' )
					),
			},
			{
				id: 'campaigns',
				enableSorting: false,
				label: t( 'campaignsColumn' ),
				type: 'integer',
				render: ( { item }: { item: Organization } ) =>
					counted(
						item.campaigns,
						t( 'campaignOne' ),
						t( 'campaignMany' )
					),
			},
			{
				id: 'state',
				label: t( 'stateColumn' ),
				// Elements give the filter its options and the cell its label
				// in one declaration, so a new state cannot appear in the table
				// without also appearing in the filter.
				elements: [
					{ value: 'active', label: t( 'stateActive' ) },
					{ value: 'suspended', label: t( 'stateSuspended' ) },
				],
				// `is` only. With two mutually exclusive states, "is not
				// Active" says nothing "is Suspended" does not, and offering it
				// means the server has to answer a negation it cannot express.
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item }: { item: Organization } ) =>
					item.active ? 'active' : 'suspended',
				render: ( { item }: { item: Organization } ) =>
					item.active ? (
						<State tone="live">{ t( 'stateActive' ) }</State>
					) : (
						<State tone="danger">{ t( 'stateSuspended' ) }</State>
					),
			},
		],
		[]
	);

	/*
	 * Every RenderModal here is a module-level component, and that is load
	 * bearing rather than tidy. DataViews freezes the action object when the
	 * modal opens, so a component defined inline would be frozen with it and
	 * could never see another render's state. See ScreenContext above.
	 */
	const actions: Action< Organization >[] = useMemo(
		() => [
			{
				id: 'members',
				label: t( 'manageMembers' ),
				isPrimary: true,
				modalHeader: ( [ org ]: Organization[] ) =>
					t( 'membersOf' ).replace( '%s', org?.name ?? '' ),
				RenderModal: MembersModal,
			},
			{
				id: 'rename',
				label: t( 'rename' ),
				RenderModal: RenameModal,
				modalFocusOnMount: 'firstContentElement' as const,
			},
			...( '' === data.campaignsUrl
				? []
				: [
						{
							id: 'campaigns',
							label: t( 'seeCampaigns' ),
							callback: ( [ org ]: Organization[] ) => {
								if ( org ) {
									navigateSameOrigin(
										addQueryArgs( data.campaignsUrl, {
											search: org.name,
										} )
									);
								}
							},
						},
				  ] ),
			...( '' === data.proposalsUrl
				? []
				: [
						{
							id: 'proposal',
							label: t( 'newProposal' ),
							// One may only be written for an active organization.
							isEligible: ( org: Organization ) => org.active,
							callback: ( [ org ]: Organization[] ) => {
								if ( org ) {
									navigateSameOrigin(
										addQueryArgs( data.proposalsUrl, {
											organization: org.id,
										} )
									);
								}
							},
						},
				  ] ),
			...( '' === data.billingUrl
				? []
				: [
						{
							id: 'invoices',
							label: t( 'seeInvoices' ),
							callback: ( [ org ]: Organization[] ) => {
								if ( org ) {
									navigateSameOrigin(
										addQueryArgs( data.billingUrl, {
											search: org.name,
										} )
									);
								}
							},
						},
				  ] ),
			...( data.canManageBilling
				? [
						{
							id: 'terms',
							label: t( 'billingTerms' ),
							modalHeader: ( [ org ]: Organization[] ) =>
								t( 'termsFor' ).replace(
									'%s',
									org?.name ?? ''
								),
							RenderModal: TermsModal,
						},
				  ]
				: [] ),
			{
				id: 'suspend',
				label: t( 'suspend' ),
				isDestructive: true,
				isEligible: ( org: Organization ) => org.active,
				RenderModal: SuspendModal,
			},
			{
				id: 'reactivate',
				label: t( 'reactivate' ),
				isEligible: ( org: Organization ) => ! org.active,
				callback: ( items: Organization[] ) => {
					const org = items[ 0 ];

					if ( org ) {
						void change( org, 'active' );
					}
				},
			},
		],
		// A `callback` runs from the current render's array, so it is safe to
		// depend on `change`; the modals reach their state through context.
		[
			change,
			data.canManageBilling,
			data.campaignsUrl,
			data.proposalsUrl,
			data.billingUrl,
		]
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
			busy,
			error,
			write,
			clearError,
			maxNetDays: data.maxNetDays,
		} ),
		[ data.restPath, busy, error, write, clearError, data.maxNetDays ]
	);

	return (
		<ScreenContext.Provider value={ screen }>
			<VStack spacing={ 4 }>
				<SaveError message={ error } onRetry={ undefined } />

				{ done ? (
					<Notice
						status="success"
						isDismissible
						onRemove={ () => setDone( '' ) }
					>
						{ done }
					</Notice>
				) : null }

				{ notInvited ? (
					<Notice
						status="warning"
						onRemove={ () => setNotInvited( '' ) }
					>
						{ t( 'notInvited' ).replace( '%s', notInvited ) }
					</Notice>
				) : null }

				<HeaderActions rootId="aggr-organizations-root">
					<Button
						variant="primary"
						__next40pxDefaultSize
						onClick={ () => {
							setDone( '' );
							setNotInvited( '' );
							clearError();
							setCreating( true );
						} }
					>
						{ t( 'newOrganization' ) }
					</Button>
				</HeaderActions>

				{ loadError ? (
					<Notice status="error" isDismissible={ false }>
						{ loadError }
					</Notice>
				) : null }

				{ /*
			   DataViews owns the empty state from here. It renders its own "no
			   results" inside the table, which keeps the search box and the
			   filters on screen — replacing the whole table with a sentence,
			   as this screen used to, takes away the controls needed to undo
			   the query that emptied it.
			*/ }
				<DataViews< Organization >
					data={ rows }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					getItemId={ ( item ) => String( item.id ) }
					isLoading={ busy || loading }
					defaultLayouts={ { table: {} } }
					searchLabel={ t( 'searchLabel' ) }
					empty={
						<Empty icon="organization">{ t( 'empty' ) }</Empty>
					}
				/>

				{ creating ? (
					<CreateModal
						restPath={ data.restPath }
						onClose={ () => setCreating( false ) }
						onCreated={ created }
					/>
				) : null }
			</VStack>
		</ScreenContext.Provider>
	);
}

const root = document.getElementById( 'aggr-organizations-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-organizations' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		// A malformed payload renders an empty screen rather than throwing
		// inside a page the administrator still needs to use.
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
