/**
 * The review queue as a DataViews table.
 *
 * **Server-paged, and therefore not sorted here.** `Campaign_Repository`
 * states its position plainly — "paged server-side, always … an advertiser
 * with four hundred campaigns is the one that decides whether this page
 * loads" — and the review queue shares that query. Sorting or searching the
 * twenty rows the server sent would order a page rather than a queue, and a
 * control that silently means something narrower than it says is worse than no
 * control.
 *
 * So the pagination is handed to DataViews rather than computed by it, and so
 * is search: the words go to the server, which searches every campaign title
 * and advertiser name in the tab and pages the answer. Sorting stays off until
 * the server can answer it too. Honest sorting is a server change, not a component swap.
 *
 * The status pill is rendered by this plugin's own design system through the
 * field's `render`, which is what keeps the queue looking like the rest of the
 * portal rather than like stock wp-admin.
 *
 * **Bulk actions are the safe set only**: start or release review, pause,
 * resume and assign an owner. Each campaign is still checked and audited by
 * its own workflow on the server, and an action is offered only on the rows
 * whose status it applies to. Approving and rejecting need their own look, so
 * they are not here.
 */

import type { ReactElement } from 'react';
import { DataViews } from '@wordpress/dataviews';
import { useEffect, useMemo, useState } from '@wordpress/element';

import { t } from '../shared/save';
import { OwnerChoice } from './owner';

import type {
	Action as DataAction,
	Field as DataField,
	View as DataView,
} from '@wordpress/dataviews';

import type { Owner, Queue, QueueRow } from './types';

/**
 * An action the queue offers on several campaigns at once, and the
 * statuses it applies to. The server refuses the rest regardless.
 */
const MOVES: Array< { id: string; label: string; from: string[] } > = [
	{ id: 'claim', label: 'bulkClaim', from: [ 'aggr_submitted' ] },
	{ id: 'release', label: 'bulkRelease', from: [ 'aggr_review' ] },
	{
		id: 'pause',
		label: 'bulkPause',
		from: [ 'aggr_scheduled', 'aggr_live' ],
	},
	{ id: 'resume', label: 'bulkResume', from: [ 'aggr_paused' ] },
	{
		id: 'offer_renewal',
		label: 'bulkOfferRenewal',
		from: [ 'aggr_scheduled', 'aggr_live', 'aggr_paused', 'aggr_complete' ],
	},
];

export function QueueTable( {
	queue,
	busy,
	search,
	onPage,
	onSearch,
	onOpen,
	owners,
	onBulk,
}: {
	queue: Queue;
	busy: boolean;
	search: string;
	onPage: ( page: number ) => void;
	onSearch: ( words: string ) => void;
	onOpen: ( id: number ) => void;
	owners: Owner[];
	onBulk: ( action: string, ids: number[], owner?: number ) => void;
} ): ReactElement {
	const [ view, setView ] = useState< DataView >( {
		type: 'table',
		search,
		page: queue.page,
		perPage: queue.rows.length > 0 ? queue.rows.length : 20,
		filters: [],
		titleField: 'title',
		// Status first: the sticky Actions column covers the last ones when narrow.
		fields: [
			'pill',
			'org_name',
			'placements',
			'submitted_text',
			'reviewer',
			'owner',
			'pending_updates',
		],
		layout: {},
	} );

	/*
	 * Back and forward change the search without the box. Trimmed, so a space
	 * typed between two words is not taken out while the second is coming.
	 */
	useEffect( () => {
		setView( ( current ) =>
			( current.search ?? '' ).trim() === search
				? current
				: { ...current, search }
		);
	}, [ search ] );

	const fields: DataField< QueueRow >[] = useMemo(
		() => [
			{
				id: 'title',
				enableGlobalSearch: true,
				label: t( 'colCampaign' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<button
						type="button"
						className="aggr-linkbutton"
						onClick={ () => onOpen( item.id ) }
					>
						{ item.title }
					</button>
				),
			},
			/*
			 * An empty cell read as a rendering fault. A draft with no
			 * advertiser or placement yet says so with the dash every other
			 * staff table uses for "nothing here".
			 */
			{
				id: 'org_name',
				label: t( 'colAdvertiser' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<>{ item.org_name || '—' }</>
				),
			},
			{
				id: 'placements',
				label: t( 'colPlacement' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<>
						{ item.placements.length > 0
							? item.placements.join( ', ' )
							: '—' }
					</>
				),
			},
			{
				/*
				 * The pill, not the word. Status is the column a reviewer scans
				 * down, and this plugin already has a component that makes it
				 * scannable — reusing it through `render` is what keeps the
				 * queue in the portal's design language while the table around
				 * it is core's.
				 */
				id: 'pill',
				label: t( 'colStatus' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<span className={ `aggr-pill aggr-pill--${ item.pill }` }>
						{ item.status_text }
					</span>
				),
			},
			{
				id: 'submitted_text',
				label: t( 'colSubmitted' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<>
						{ '' === item.submitted_text
							? '—'
							: item.submitted_text }
					</>
				),
			},
			{
				id: 'reviewer',
				label: t( 'colReviewer' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<>
						{ '' === item.reviewer
							? t( 'unassigned' )
							: item.reviewer }
					</>
				),
			},
			{
				id: 'owner',
				label: t( 'colOwner' ),
				enableSorting: false,
				render: ( { item }: { item: QueueRow } ) => (
					<>{ '' === item.owner ? t( 'ownerNone' ) : item.owner }</>
				),
			},
			{
				id: 'pending_updates',
				label: t( 'colUpdates' ),
				enableSorting: false,
			},
		],
		[ onOpen ]
	);

	/*
	 * Held here so an action can clear it. Left to DataViews, the rows stayed
	 * ticked after the queue was re-read, and the next action quietly included
	 * campaigns from the last one.
	 */
	const [ selection, setSelection ] = useState< string[] >( [] );

	const actions: DataAction< QueueRow >[] = useMemo(
		() => [
			...MOVES.map(
				( move ): DataAction< QueueRow > => ( {
					id: move.id,
					label: t( move.label ),
					supportsBulk: true,
					isEligible: ( item: QueueRow ) =>
						move.from.includes( item.status ),
					callback: ( items: QueueRow[] ) => {
						setSelection( [] );
						onBulk(
							move.id,
							items.map( ( item ) => item.id )
						);
					},
				} )
			),
			{
				id: 'assign_owner',
				label: t( 'bulkAssignOwner' ),
				modalHeader: t( 'bulkOwnerTitle' ),
				supportsBulk: true,
				RenderModal: ( { items, closeModal } ) => (
					<OwnerChoice
						owners={ owners }
						closeModal={ closeModal }
						onAssign={ ( owner ) => {
							setSelection( [] );
							onBulk(
								'assign_owner',
								items.map( ( item ) => item.id ),
								owner
							);
						} }
					/>
				),
			},
		],
		[ owners, onBulk ]
	);

	return (
		<DataViews< QueueRow >
			data={ queue.rows }
			fields={ fields }
			// The page is the server's: a new tab or search starts at its first.
			view={ { ...view, page: queue.page } }
			searchLabel={ t( 'searchLabel' ) }
			onChangeView={ ( next: DataView ) => {
				setView( next );

				// Searching is the server's answer too: the whole queue, not the
				// twenty rows on this page.
				if ( ( next.search ?? '' ) !== view.search ) {
					onSearch( next.search ?? '' );

					return;
				}

				// Paging is the server's answer, so a page change is a request
				// rather than a slice of what is already here.
				if ( next.page && next.page !== queue.page ) {
					onPage( next.page );
				}
			} }
			paginationInfo={ {
				totalItems: queue.total,
				totalPages: queue.pages,
			} }
			defaultLayouts={ { table: {} } }
			actions={ actions }
			selection={ selection }
			onChangeSelection={ setSelection }
			getItemId={ ( item ) => String( item.id ) }
			/*
			 * **Every tab and page change is a REST round trip**, because the
			 * queue is paged and filtered by the server. Hardcoding this false
			 * told DataViews a fetch was never in flight, so the table sat
			 * showing the previous tab's rows with no indication anything was
			 * happening — which reads as lag rather than as loading.
			 */
			isLoading={ busy }
		/>
	);
}
