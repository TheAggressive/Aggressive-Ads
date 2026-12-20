/**
 * Every proposal in DataViews, with the form that starts a new one.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
import {
	Button,
	Notice,
	SelectControl,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews';
import type {
	Action,
	Field as DataField,
	View as DataView,
} from '@wordpress/dataviews';
import { HeaderActions } from '../shared/header-actions';
import { day } from '../shared/date';
import { errorMessage, t, useAction } from '../shared/save';
import { State } from '../shared/state';
import { Named } from '../shared/initials';
import { Empty } from '../shared/empty';
import { navigateSameOrigin } from '../shared/navigate';
import { STATES, toneOf, type Detail, type Row } from './proposal';
import { stateLabel, type Bootstrap, type ViewPayload } from './bootstrap';

export const DEFAULT_VIEW: DataView = {
	type: 'table',
	search: '',
	page: 1,
	perPage: 25,
	filters: [],
	titleField: 'organization',
	// State first: the sticky Actions column covers the last ones when narrow.
	fields: [ 'state', 'id', 'total', 'expiresAt', 'owner', 'updatedAt' ],
	layout: {},
};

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

/** Starts a proposal for an organization. */
function NewProposal( {
	data,
	onCreated,
}: {
	data: Bootstrap;
	onCreated: ( id: number ) => void;
} ): ReactElement {
	// The organization a link named, if it is one that can be chosen.
	const [ orgId, setOrgId ] = useState( () =>
		data.organizations.some( ( org ) => org.id === data.initialOrg )
			? data.initialOrg
			: 0
	);
	const { error, busy, run, clearError } = useAction< Detail >();

	const create = async (): Promise< void > => {
		clearError();

		const result = await run( () =>
			apiFetch< Detail >( {
				path: data.restPath,
				method: 'POST',
				data: { org_id: orgId },
			} )
		);

		if ( null !== result ) {
			onCreated( result.proposal.id );
		}
	};

	return (
		<>
			<HeaderActions rootId="aggr-proposals-root">
				<SelectControl
					label={ t( 'organization' ) }
					value={ String( orgId ) }
					options={ [
						{
							value: '0',
							label: t( 'chooseOrganization' ),
						},
						...data.organizations.map( ( org ) => ( {
							value: String( org.id ),
							label: org.name,
						} ) ),
					] }
					onChange={ ( value ) => setOrgId( Number( value ) ) }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				<Button
					variant="primary"
					__next40pxDefaultSize
					accessibleWhenDisabled
					disabled={ busy || orgId < 1 }
					onClick={ () => void create() }
				>
					{ t( 'create' ) }
				</Button>
			</HeaderActions>
			{ '' === error ? null : (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
		</>
	);
}

/** The list. */
export function List( {
	data,
	view,
	onView,
	onOpen,
}: {
	data: Bootstrap;
	view: DataView;
	onView: ( view: DataView ) => void;
	onOpen: ( id: number ) => void;
} ): ReactElement {
	const [ payload, setPayload ] = useState< ViewPayload >( data.view );
	const [ loading, setLoading ] = useState( false );
	const [ loadError, setLoadError ] = useState( '' );

	const query = useMemo(
		() => ( {
			page: view.page ?? 1,
			state: stateFilter( view ),
			search: view.search ?? '',
		} ),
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
	}, [ query, data.restPath ] );

	const fields: DataField< Row >[] = useMemo(
		() => [
			{
				id: 'organization',
				label: t( 'organization' ),
				type: 'text',
				enableSorting: false,
				enableHiding: false,
				render: ( { item }: { item: Row } ) => (
					<Named name={ item.organization } variant="organization" />
				),
			},
			{
				id: 'id',
				label: t( 'numberColumn' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Row } ) =>
					t( 'numberValue' )
						.replace( '%1$d', String( item.id ) )
						.replace( '%2$d', String( item.version ) ),
			},
			{
				id: 'total',
				label: t( 'total' ),
				// An amount: set against the right edge, as Billing's are.
				type: 'integer',
				enableSorting: false,
				render: ( { item }: { item: Row } ) =>
					'' === item.total ? '—' : item.total,
			},
			{
				id: 'expiresAt',
				label: t( 'openUntil' ),
				type: 'text',
				enableSorting: false,
				// Only an offer somebody can still answer is open until a day.
				render: ( { item }: { item: Row } ) =>
					'sent' === item.state ? day( item.expiresAt ) : '—',
			},
			{
				id: 'owner',
				label: t( 'owner' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Row } ) =>
					'' === item.owner ? t( 'unowned' ) : item.owner,
			},
			{
				id: 'updatedAt',
				label: t( 'updated' ),
				type: 'text',
				enableSorting: false,
				render: ( { item }: { item: Row } ) => day( item.updatedAt ),
			},
			{
				id: 'state',
				label: t( 'stateColumn' ),
				enableSorting: false,
				elements: STATES.map( ( state ) => ( {
					value: state,
					label: stateLabel( state ),
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item }: { item: Row } ) => item.state,
				render: ( { item }: { item: Row } ) => (
					<State tone={ toneOf( item.state ) }>
						{ stateLabel( item.state ) }
					</State>
				),
			},
		],
		[]
	);

	const actions: Action< Row >[] = useMemo(
		() => [
			{
				id: 'open',
				label: t( 'open' ),
				isPrimary: true,
				callback: ( items: Row[] ) => {
					if ( items[ 0 ] ) {
						onOpen( items[ 0 ].id );
					}
				},
			},
			{
				id: 'order',
				label: t( 'insertionOrder' ),
				isEligible: ( item: Row ) => 'accepted' === item.state,
				callback: ( items: Row[] ) => {
					if ( items[ 0 ] ) {
						navigateSameOrigin(
							addQueryArgs( data.orderUrl, {
								insertion_order: items[ 0 ].id,
							} )
						);
					}
				},
			},
		],
		[ onOpen, data.orderUrl ]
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

	return (
		<VStack spacing={ 4 }>
			<NewProposal data={ data } onCreated={ onOpen } />
			{ loadError ? (
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			) : null }
			<DataViews< Row >
				data={ payload.rows }
				fields={ fields }
				view={ view }
				onChangeView={ onView }
				actions={ actions }
				paginationInfo={ paginationInfo }
				getItemId={ ( item ) => String( item.id ) }
				isLoading={ loading }
				defaultLayouts={ { table: {} } }
				config={ { perPageSizes: [ payload.perPage ] } }
				searchLabel={ t( 'searchLabel' ) }
				onClickItem={ ( item ) => onOpen( item.id ) }
				isItemClickable={ () => true }
				empty={
					<Empty icon="package">
						{ t(
							'' === query.search && '' === query.state
								? 'empty'
								: 'noMatch'
						) }
					</Empty>
				}
			/>
		</VStack>
	);
}
