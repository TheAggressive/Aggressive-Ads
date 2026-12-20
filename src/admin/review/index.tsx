/**
 * The staff review screens.
 *
 * Two views in one bundle — the queue and one campaign — because they are one
 * admin page with one capability and the reviewer moves between them constantly.
 *
 * The URL stays authoritative. Every navigation pushes state, and `popstate`
 * reads it back, so the browser's Back button, a bookmarked campaign and a link
 * pasted to a colleague all keep working. That was free when the screen was
 * server-rendered and has to be paid for once here.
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
	useRef,
	useState,
} from '@wordpress/element';
import { errorMessage, setStrings, t } from '../shared/save';
import { QueueView } from './queue';
import { createQueueCache } from './queue-cache';
import { CampaignView } from './campaign';
import { navigateSameOrigin } from '../shared/navigate';
import type { Bootstrap, BulkResult, Campaign, Queue, Tab } from './types';

const EMPTY: Bootstrap = {
	filter: 'pending',
	search: '',
	paged: 1,
	campaignId: 0,
	queueUrl: '',
	restPath: '',
	tabs: [],
	queue: { rows: [], total: 0, pages: 1, page: 1 },
	campaign: null,
	advertisers: [],
	owners: [],
	canCreateAdvertiser: false,
	canBook: false,
	organizationsPath: '',
	portalBase: '',
	preview: { widths: {}, sandbox: '' },
	i18n: {},
};

type Flash = { type: 'success' | 'error'; message: string } | null;

/** The screen's own notice, in the design system the screen already uses. */
function FlashNotice( { flash }: { flash: Flash } ): ReactElement | null {
	const box = useRef< HTMLDivElement | null >( null );

	/*
	 * A refusal brought into view. Decisions are taken from the bar at the
	 * bottom of the screen and this notice prints at the top, so an error
	 * would otherwise be announced and never seen. A success needs no scroll:
	 * the bar beside the button shows the new status.
	 */
	useEffect( () => {
		if ( 'error' !== flash?.type || ! box.current ) {
			return;
		}

		const reduced = window.matchMedia(
			'(prefers-reduced-motion: reduce)'
		).matches;

		box.current.scrollIntoView( {
			behavior: reduced ? 'auto' : 'smooth',
			block: 'nearest',
		} );
	}, [ flash ] );

	if ( ! flash ) {
		return null;
	}

	return (
		<div
			ref={ box }
			className={ `aggr-flash aggr-flash--${ flash.type }` }
			role="status"
		>
			<p className="aggr-flash__message">{ flash.message }</p>
		</div>
	);
}

function App( { data }: { data: Bootstrap } ): ReactElement {
	const [ filter, setFilter ] = useState( data.filter );
	const [ search, setSearch ] = useState( data.search );
	const [ tabs, setTabs ] = useState< Tab[] >( data.tabs );
	const [ queue, setQueue ] = useState< Queue >( data.queue );
	const [ campaign, setCampaign ] = useState< Campaign | null >(
		data.campaign
	);
	const [ busy, setBusy ] = useState( false );

	/*
	 * A ref, not state: remembering a page must never itself cause a render,
	 * and the request ordering inside it has to survive one.
	 */
	const cache = useRef( createQueueCache() );
	const [ flash, setFlash ] = useState< Flash >( null );

	/**
	 * Writes one navigation into the address bar.
	 *
	 * @param next Query parameters for the view being shown; an empty one is left out.
	 */
	const push = useCallback( ( next: Record< string, string > ): void => {
		const url = new URL( window.location.href );

		url.searchParams.set( 'page', 'aggr-review' );

		[ 'campaign', 'filter', 'search', 'paged' ].forEach( ( key ) =>
			url.searchParams.delete( key )
		);
		Object.entries( next )
			.filter( ( [ , value ] ) => '' !== value )
			.forEach( ( [ key, value ] ) =>
				url.searchParams.set( key, value )
			);

		window.history.pushState( next, '', url.toString() );
	}, [] );

	/*
	 * **Show what was last known, then correct it.**
	 *
	 * A tab click costs a full WordPress bootstrap — 300ms warm and 1.3s cold
	 * on a local site, measured, against a handler that takes five. Nothing
	 * here makes that faster; it stops the wait happening in front of the
	 * reader. Cached rows render immediately and the request runs behind them.
	 *
	 * It caches *while* fetching rather than instead of it, because this is a
	 * shared queue: one reviewer claims a campaign and the other must stop
	 * seeing it unassigned. Every switch still asks the server.
	 */
	const loadQueue = useCallback(
		async (
			nextFilter: string,
			page: number,
			navigate = true,
			nextSearch = ''
		): Promise< void > => {
			/*
			 * A search is answered by the server and never cached: the cache
			 * shows a tab instantly while it refreshes, and a remembered
			 * search result shown as a tab would be the wrong list.
			 */
			const searching = '' !== nextSearch;
			const known = searching
				? undefined
				: cache.current.get( nextFilter, page );

			if ( known ) {
				setFilter( nextFilter );
				setTabs( known.tabs );
				setQueue( known.queue );
				setCampaign( null );
			}

			const ticket = cache.current.issue();

			setBusy( true );

			try {
				const result = await apiFetch< {
					filter: string;
					tabs: Tab[];
					queue: Queue;
				} >( {
					path: `${
						data.restPath
					}/queue?filter=${ encodeURIComponent(
						nextFilter
					) }&paged=${ page }${
						searching
							? `&search=${ encodeURIComponent( nextSearch ) }`
							: ''
					}`,
				} );

				if ( ! searching ) {
					cache.current.put( nextFilter, page, {
						queue: result.queue,
						tabs: result.tabs,
					} );
				}

				/*
				 * A superseded answer is remembered but never shown. Clicking
				 * two tabs quickly puts both requests in flight, and the first
				 * one landing second would drop the reader back onto a tab they
				 * had already left — with the other one still highlighted.
				 */
				if ( ! cache.current.isCurrent( ticket ) ) {
					return;
				}

				setFilter( result.filter );
				setSearch( nextSearch );
				setTabs( result.tabs );
				setQueue( result.queue );
				setCampaign( null );

				if ( navigate ) {
					push( {
						filter: result.filter,
						search: nextSearch,
						paged: String( result.queue.page ),
					} );
				}
			} catch ( reason ) {
				setFlash( { type: 'error', message: errorMessage( reason ) } );
			} finally {
				if ( cache.current.isCurrent( ticket ) ) {
					setBusy( false );
				}
			}
		},
		[ data.restPath, push ]
	);

	/*
	 * `filter` and `queue.page` are read here, and they change.
	 *
	 * That matters more than it looks. The popstate listener below was bound
	 * with an empty dependency list under a comment asserting this function
	 * closed over nothing that changes — which was true of loadQueue and false
	 * of this one. It happened not to bite, because popstate calls it with
	 * navigate=false and the stale values are only read inside that branch.
	 * Naming the dependencies is what makes that a fact rather than an
	 * argument the next edit can quietly invalidate.
	 */
	const loadCampaign = useCallback(
		async ( id: number, navigate = true ): Promise< void > => {
			setBusy( true );

			try {
				const result = await apiFetch< { campaign: Campaign } >( {
					path: `${ data.restPath }/campaigns/${ id }`,
				} );

				setCampaign( result.campaign );

				if ( navigate ) {
					push( {
						campaign: String( id ),
						filter,
						search,
						paged: String( queue.page ),
					} );
				}
			} catch ( reason ) {
				setFlash( { type: 'error', message: errorMessage( reason ) } );
			} finally {
				setBusy( false );
			}
		},
		[ data.restPath, push, filter, search, queue.page ]
	);

	/**
	 * Opens an acting-as session before leaving for the portal.
	 *
	 * The portal is scoped by this session, so entering it is what makes the
	 * dashboard, campaign list and organization screens show the advertiser
	 * rather than the staff member's own empty context.
	 */
	const actFor = async ( orgId: number ): Promise< void > => {
		await apiFetch( {
			path: '/aggr/v1/acting-as',
			method: 'POST',
			data: { org_id: orgId },
		} );
	};

	/**
	 * Creates a campaign for an advertiser, then opens it in their wizard.
	 *
	 * Not routed through `write`, which re-reads the campaign under review;
	 * there is no campaign on screen here, and the point of the call is to
	 * leave for the portal with the new id.
	 */
	const createCampaign = async (
		orgId: number,
		title: string
	): Promise< void > => {
		setBusy( true );
		setFlash( null );

		try {
			const created = await apiFetch< { id?: number } >( {
				path: '/aggr/v1/campaigns/for-advertiser',
				method: 'POST',
				data: { org_id: orgId, title },
			} );

			if ( created.id ) {
				/*
				 * The queue is stale from here whether or not the navigation
				 * below succeeds — and when it fails this screen stays on
				 * exactly the list that is now missing a campaign.
				 */
				cache.current.clear();

				await actFor( orgId );

				if (
					navigateSameOrigin( `${ data.portalBase }${ created.id }/` )
				) {
					return;
				}
			}

			setFlash( { type: 'error', message: errorMessage( null ) } );
		} catch ( reason ) {
			setFlash( { type: 'error', message: errorMessage( reason ) } );
		} finally {
			setBusy( false );
		}
	};

	/**
	 * Saves delivery policy on one line item.
	 *
	 * Its own handler rather than `write`, which posts: the line-item route is
	 * a PATCH carrying the revision it expects, so a second window that changed
	 * the same policy is answered with a conflict instead of being overwritten.
	 *
	 * The campaign is re-read afterwards so the panel redraws from the stored
	 * policy — a refused save must not leave the boxes showing what was typed.
	 *
	 * @param lineItemId Line item to write.
	 * @param revision   Revision the panel was drawn from.
	 * @param fields     Policy fields to store.
	 */
	const saveDeliveryPolicy = async (
		lineItemId: number,
		revision: number,
		fields: Record< string, unknown >
	): Promise< void > => {
		if ( ! campaign ) {
			return;
		}

		setBusy( true );
		setFlash( null );

		let saved = false;

		try {
			await apiFetch( {
				path: `/aggr/v1/campaigns/${ campaign.id }/line-items/${ lineItemId }`,
				method: 'PATCH',
				data: { ...fields, revision },
			} );
			saved = true;
		} catch ( reason ) {
			setFlash( { type: 'error', message: errorMessage( reason ) } );
		} finally {
			setBusy( false );
			await loadCampaign( campaign.id, false );
		}

		/*
		 * Said once the page shows what was stored. Announced before the
		 * re-read, the summary under "saved" still described the old policy
		 * for a moment — which reads as the save having done nothing.
		 */
		if ( saved ) {
			setFlash( {
				type: 'success',
				message: t( 'deliveryPolicySaved' ),
			} );
		}
	};

	/**
	 * Posts one decision and adopts whatever the server sends back.
	 *
	 * @param path    Route below the review namespace.
	 * @param body    Request body.
	 * @param message Success notice.
	 */
	const write = async (
		path: string,
		body: Record< string, unknown >,
		message: string
	): Promise< void > => {
		setBusy( true );
		setFlash( null );

		try {
			const result = await apiFetch< { campaign?: Campaign } >( {
				path,
				method: 'POST',
				data: body,
			} );

			/*
			 * **A decision invalidates every tab, not the one being looked at.**
			 *
			 * Approving moves a campaign out of Pending and into Running and
			 * changes both counts, so a remembered Pending page would still
			 * list it and a remembered Running page would still be missing it.
			 * Whichever tab is opened next has to ask.
			 */
			cache.current.clear();

			if ( result.campaign ) {
				setCampaign( result.campaign );
			} else if ( campaign ) {
				// A route that answers with nothing still moved something, so
				// the campaign is re-read rather than left as it was drawn.
				await loadCampaign( campaign.id, false );
			}

			setFlash( { type: 'success', message } );
		} catch ( reason ) {
			setFlash( { type: 'error', message: errorMessage( reason ) } );
		} finally {
			setBusy( false );
		}
	};

	/**
	 * Applies one safe action to campaigns, then re-reads what is on screen.
	 *
	 * The server answers per campaign; anything it did not change is named
	 * with its reason, so a partly applied action is never reported as done.
	 *
	 * @param action Bulk action.
	 * @param ids    Campaigns.
	 * @param owner  For assign_owner: the owner, or 0 to clear.
	 */
	const bulk = async (
		action: string,
		ids: number[],
		owner = 0
	): Promise< void > => {
		setBusy( true );
		setFlash( null );

		let result: BulkResult | null = null;

		try {
			result = await apiFetch< BulkResult >( {
				path: `${ data.restPath }/campaigns/bulk`,
				method: 'POST',
				data: { action, campaigns: ids, owner },
			} );
		} catch ( reason ) {
			setFlash( { type: 'error', message: errorMessage( reason ) } );
		} finally {
			setBusy( false );
		}

		if ( ! result ) {
			return;
		}

		// Statuses, counts and owners moved, on whichever tab they are.
		cache.current.clear();

		if ( campaign ) {
			await loadCampaign( campaign.id, false );
		} else {
			await loadQueue( filter, queue.page, false, search );
		}

		const titles = new Map(
			queue.rows.map( ( row ) => [ row.id, row.title ] )
		);
		const missed = result.results
			.filter( ( item ) => 'done' !== item.outcome )
			.map(
				( item ) =>
					`${ titles.get( item.id ) ?? `#${ item.id }` }: ${
						item.message
					}`
			);

		// Said once the page shows the result, as a save is.
		setFlash( {
			type: 0 === missed.length ? 'success' : 'error',
			message: [
				campaign && 0 === missed.length && 'assign_owner' === action
					? t( 'ownerSaved' )
					: t( 'bulkDone' ).replace( '%s', String( result.done ) ),
				0 === missed.length
					? ''
					: t( 'bulkRefused' ).replace( '%s', missed.join( ' ' ) ),
			]
				.filter( ( part ) => '' !== part )
				.join( ' ' ),
		} );
	};

	/*
	 * Going straight to the next campaign replaces the page under the button
	 * that was pressed, so the reader is taken to its top and its name — once
	 * it is drawn, which is after the request that fetched it has settled.
	 */
	const landing = useRef( 0 );
	const shown = campaign?.id ?? 0;

	useEffect( () => {
		if ( 0 === shown || landing.current !== shown ) {
			return;
		}

		landing.current = 0;
		window.scrollTo( 0, 0 );
		document.getElementById( 'aggr-review-title' )?.focus();
	}, [ shown ] );

	// Back and forward move between the two views without a page load.
	useEffect( () => {
		const onPop = (): void => {
			const params = new URLSearchParams( window.location.search );
			const id = Number( params.get( 'campaign' ) ?? 0 );

			if ( id > 0 ) {
				void loadCampaign( id, false );

				return;
			}

			void loadQueue(
				params.get( 'filter' ) ?? data.filter,
				Number( params.get( 'paged' ) ?? 1 ),
				false,
				params.get( 'search' ) ?? ''
			);
		};

		window.addEventListener( 'popstate', onPop );

		return () => window.removeEventListener( 'popstate', onPop );

		/*
		 * The handler reads the URL and passes what it needs as arguments with
		 * navigate=false, so it never reads the stale halves of these
		 * closures. This list used to be empty with a comment saying so, which
		 * was an argument rather than a guarantee — nothing would have noticed
		 * a later edit making it false. Both loaders are useCallback'd now, so
		 * naming them re-binds the listener only when the filter or the page
		 * actually changes, not on every keystroke in the notes box.
		 */
	}, [ loadCampaign, loadQueue, data.filter ] );

	return (
		<>
			<FlashNotice flash={ flash } />

			{ campaign ? (
				<CampaignView
					// A new campaign is a new screen: a reason or message half
					// typed for the last one must not be sitting in this one.
					key={ campaign.id }
					campaign={ campaign }
					canBook={ data.canBook }
					preview={ data.preview }
					busy={ busy }
					onBack={ () =>
						void loadQueue( filter, queue.page, true, search )
					}
					onEdit={ () =>
						void actFor( campaign.org_id ).then( () => {
							if ( ! navigateSameOrigin( campaign.edit_url ) ) {
								setFlash( {
									type: 'error',
									message: errorMessage( null ),
								} );
							}
						} )
					}
					onTransition={ ( action, notes ) =>
						void write(
							action.direct
								? `${ data.restPath }/campaigns/${ campaign.id }/decision`
								: `/aggr/v1/campaigns/${ campaign.id }/transitions`,
							{
								to: action.to,
								// What was on screen, so a version sent in since
								// is shown before it is decided.
								...( action.direct
									? { revision: campaign.revision }
									: {} ),
								...( '' === notes.trim()
									? {}
									: { review_notes: notes } ),
							},
							t( 'transitioned' )
						).then( () => loadCampaign( campaign.id, false ) )
					}
					onNext={ ( id ) => {
						setFlash( null );
						landing.current = id;
						void loadCampaign( id );
					} }
					onDeliveryPolicy={ ( id, revision, fields ) =>
						void saveDeliveryPolicy( id, revision, fields )
					}
					onRelease={ ( days, reason ) =>
						void write(
							`/aggr/v1/campaigns/${ campaign.id }/commercial-override`,
							{ days, reason },
							t( 'releaseSaved' )
						)
					}
					restPath={ data.restPath }
					owners={ data.owners }
					onOwner={ ( owner ) =>
						void bulk( 'assign_owner', [ campaign.id ], owner )
					}
					onPostMessage={ ( visibility, body ) =>
						void write(
							`${ data.restPath }/campaigns/${ campaign.id }/messages`,
							{ visibility, body },
							'advertiser' === visibility
								? t( 'messageSent' )
								: t( 'messageSaved' )
						)
					}
					onRedactMessage={ ( id, reason ) =>
						void write(
							`${ data.restPath }/campaigns/${ campaign.id }/messages/${ id }/redact`,
							{ reason },
							t( 'messageRemoved' )
						)
					}
					onChanges={ ( decision, notes ) =>
						void write(
							`${ data.restPath }/campaigns/${ campaign.id }/changes`,
							{ decision, notes },
							'approve' === decision
								? t( 'changesApproved' )
								: t( 'changesRejected' )
						)
					}
					onDeclineRequest={ ( notes ) =>
						void write(
							`${ data.restPath }/campaigns/${ campaign.id }/request`,
							{ notes },
							t( 'requestDeclined' )
						)
					}
					onReplacement={ ( id, decision, notes ) =>
						void write(
							`/aggr/v1/creative-replacements/${ id }/decision`,
							{ decision, review_notes: notes },
							'approve' === decision
								? t( 'updateApproved' )
								: t( 'updateRejected' )
						)
					}
					onPublishCreative={ ( id ) =>
						void write(
							`/aggr/v1/review/creatives/${ id }/publish`,
							{},
							t( 'creativePublished' )
						)
					}
					onRejectCreative={ ( id, notes ) =>
						void write(
							`/aggr/v1/review/creatives/${ id }/reject`,
							{ review_notes: notes },
							t( 'creativeRejected' )
						)
					}
				/>
			) : (
				<QueueView
					tabs={ tabs }
					queue={ queue }
					filter={ filter }
					search={ search }
					onFilter={ ( key ) =>
						void loadQueue( key, 1, true, search )
					}
					onPage={ ( page ) =>
						void loadQueue( filter, page, true, search )
					}
					onSearch={ ( words ) =>
						void loadQueue( filter, 1, true, words.trim() )
					}
					onOpen={ ( id ) => void loadCampaign( id ) }
					advertisers={ data.advertisers }
					canCreateAdvertiser={ data.canCreateAdvertiser }
					organizationsPath={ data.organizationsPath }
					busy={ busy }
					onCreate={ ( orgId, title ) =>
						void createCampaign( orgId, title )
					}
					owners={ data.owners }
					onBulk={ ( action, ids, owner ) =>
						void bulk( action, ids, owner )
					}
				/>
			) }
		</>
	);
}

const root = document.getElementById( 'aggr-review-root' );

if ( root ) {
	const raw = root.getAttribute( 'data-aggr-review' );
	let data: Bootstrap = EMPTY;

	try {
		data = raw ? ( JSON.parse( raw ) as Bootstrap ) : EMPTY;
	} catch {
		// A malformed payload renders an empty screen rather than throwing
		// inside a page the reviewer still needs to use.
		data = EMPTY;
	}

	setStrings( data.i18n ?? {} );
	createRoot( root ).render( <App data={ data } /> );
}
