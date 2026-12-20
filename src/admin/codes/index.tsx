/**
 * The staff Codes screen: every code, how often it was used, a form for each
 * kind and a button that ends one.
 *
 * A code cannot be edited, because campaigns were sold with what it said, but
 * another can be made like it. The list is searched and paged on the server;
 * the first page arrives with the page.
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
import { HeaderActions } from '../shared/header-actions';
import { errorMessage, setStrings, t, useAction } from '../shared/save';
import { copyText } from '../shared/clipboard';
import { SiteLink } from '../shared/site-link';
import { State } from '../shared/state';
import { Empty } from '../shared/empty';
import {
	STANDING_LABELS,
	toneOf,
	type Code,
	type WireCode,
	type WirePrepaid,
} from './code';
import { DiscountModal } from './discount';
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
	search: '',
	filters: [],
	titleField: 'code',
	// Where it stands comes first: the actions column covers the last ones on a
	// narrow window.
	fields: [ 'standing', 'discount', 'covers', 'uses', 'dates' ],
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

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ view, setView ] = useState< DataView >( DEFAULT_VIEW );
	const [ adding, setAdding ] = useState< '' | 'discount' | 'prepaid' >( '' );
	const [ secret, setSecret ] = useState( '' );
	// The code another is being made like, while that form is open.
	const [ like, setLike ] = useState< Code | null >( null );
	const [ done, setDone ] = useState( '' );
	// A code just made, which is usually wanted on the clipboard next.
	const [ made, setMade ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );
	const { error, busy, run, clearError } = useAction< unknown >();
	const page = view.page ?? 1;
	const search = view.search ?? '';

	useEffect( () => {
		let live = true;

		setLoading( true );

		apiFetch< ViewPayload >( {
			path: addQueryArgs( data.restPath, { page, search } ),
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
	}, [ page, search, data.restPath, reload ] );

	/** One write, and the list as it stands after it. */
	const write = useCallback(
		async (
			path: string,
			body: WireCode | WirePrepaid | undefined,
			message: string
		): Promise< unknown > => {
			setDone( '' );
			setMade( '' );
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

	const copy = useCallback( async ( code: string ): Promise< void > => {
		const copied = await copyText( code );

		setMade( '' );
		setDone(
			t( copied ? 'codeCopied' : 'codeNotCopied' ).replace( '%s', code )
		);
	}, [] );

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
						{ /* A prepaid code is shown once and kept only as a
						     hash, so there is nothing of it here to copy. */ }
						{ item.canEnd && ! item.prepaid ? (
							<Button
								variant="link"
								onClick={ () => void copy( item.code ) }
								aria-label={ `${ t( 'copy' ) }: ${
									item.code
								}` }
							>
								{ t( 'copy' ) }
							</Button>
						) : null }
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
		[ copy ]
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
			{
				id: 'again',
				label: t( 'again' ),
				isEligible: ( item ) => null !== item.terms,
				callback: ( [ item ] ) => {
					if ( item ) {
						clearError();
						setLike( item );
						setAdding( 'discount' );
					}
				},
			},
		],
		[ clearError ]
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
						actions={
							'' === made
								? []
								: [
										{
											label: t( 'copyCode' ),
											onClick: () => void copy( made ),
										},
								  ]
						}
					>
						{ done }
					</Notice>
				) : null }

				<HeaderActions rootId="aggr-codes-root">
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
							setLike( null );
							setAdding( 'discount' );
						} }
					>
						{ t( 'add' ) }
					</Button>
				</HeaderActions>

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
					searchLabel={ t( 'searchLabel' ) }
					empty={
						<Empty icon="code">
							{ t( '' === search ? 'empty' : 'noMatch' ) }
						</Empty>
					}
				/>

				{ 'discount' === adding ? (
					<DiscountModal
						data={ data }
						like={ like }
						busy={ busy }
						error={ error }
						onClose={ () => setAdding( '' ) }
						onSave={ ( wire ) => {
							void write(
								data.restPath,
								wire,
								t( 'saveDone' )
							).then( ( saved ) => {
								if ( null !== saved ) {
									setAdding( '' );
									// As the server stores it.
									setMade(
										wire.code
											.replace( /\s+/g, '' )
											.toUpperCase()
									);
								}
							} );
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
