/**
 * The bookings behind one placement's outlook: who holds it during the window,
 * and the control to confirm or release each hold.
 *
 * Listed by overlap, not by exact window. A campaign's booking covers its own
 * dates, which rarely match the outlook's thirty days, and a list that showed
 * only exact matches would hide nearly every booking staff make.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button, Modal } from '@wordpress/components';
import { sameOriginUrl } from '../shared/navigate';

type Booking = {
	id: number;
	campaign_id: number;
	campaign: string;
	from: string;
	to: string;
	quantity: number;
	status: string;
	next: string[];
};

/** A thrown REST error's message, or the fallback. */
const messageOf = ( reason: unknown, fallback: string ): string =>
	reason &&
	typeof reason === 'object' &&
	'message' in reason &&
	typeof reason.message === 'string' &&
	'' !== reason.message
		? reason.message
		: fallback;

export function BookingsModal( {
	placement,
	name,
	window: range,
	reviewUrl,
	t,
	onClose,
}: {
	placement: number;
	name: string;
	window: { from: string; to: string };
	/** Where a campaign is opened, or '' for somebody who may not. */
	reviewUrl: string;
	t: ( key: string ) => string;
	onClose: () => void;
} ): ReactElement {
	const [ rows, setRows ] = useState< Booking[] | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setRows(
				await apiFetch< Booking[] >( {
					path: addQueryArgs(
						`/aggr/v1/placements/${ placement }/bookings`,
						range
					),
				} )
			);
			setFailure( '' );
		} catch ( reason ) {
			setFailure( messageOf( reason, t( 'bookingsFailed' ) ) );
		}
	}, [ placement, range, t ] );

	useEffect( () => {
		void load();
	}, [ load ] );

	const move = async ( id: number, action: string ) => {
		setBusy( true );

		try {
			await apiFetch( {
				path: `/aggr/v1/bookings/${ id }/${ action }`,
				method: 'POST',
			} );
			await load();
		} catch ( reason ) {
			setFailure( messageOf( reason, t( 'bookingsFailed' ) ) );
		} finally {
			setBusy( false );
		}
	};

	/** Who holds it, opening the campaign where the reader may. */
	const campaignOf = ( row: Booking ): ReactElement => {
		if ( '' === row.campaign ) {
			return <>{ t( 'bookingNoCampaign' ) }</>;
		}

		const href =
			'' === reviewUrl
				? null
				: sameOriginUrl(
						addQueryArgs( reviewUrl, { campaign: row.campaign_id } )
				  );

		return null === href ? (
			<>{ row.campaign }</>
		) : (
			<a href={ href }>{ row.campaign }</a>
		);
	};

	return (
		<Modal
			title={ t( 'bookingsTitle' ).replace( '%s', name ) }
			onRequestClose={ onClose }
		>
			{ '' === failure ? null : (
				<p className="aggr-form__error" role="alert">
					{ failure }
				</p>
			) }
			{ null === rows ? null : (
				<>
					{ 0 === rows.length ? (
						<p>{ t( 'bookingsNone' ) }</p>
					) : (
						<table className="aggr-table">
							<thead>
								<tr>
									<th scope="col">
										{ t( 'bookingCampaign' ) }
									</th>
									<th scope="col">{ t( 'bookingDates' ) }</th>
									<th scope="col">
										{ t( 'bookingQuantity' ) }
									</th>
									<th scope="col">{ t( 'status' ) }</th>
									<th scope="col">
										<span className="screen-reader-text">
											{ t( 'bookingActions' ) }
										</span>
									</th>
								</tr>
							</thead>
							<tbody>
								{ rows.map( ( row ) => (
									<tr key={ row.id }>
										<td>{ campaignOf( row ) }</td>
										<td>
											{ row.from } – { row.to }
										</td>
										<td>
											{ row.quantity.toLocaleString() }
										</td>
										<td>
											{ t( `booking_${ row.status }` ) }
										</td>
										<td>
											{ row.next.map( ( action ) => (
												<Button
													key={ action }
													variant="link"
													disabled={ busy }
													onClick={ () =>
														void move(
															row.id,
															'confirmed' ===
																action
																? 'confirm'
																: 'release'
														)
													}
												>
													{ 'confirmed' === action
														? t( 'confirmBooking' )
														: t(
																'releaseBooking'
														  ) }
												</Button>
											) ) }
										</td>
									</tr>
								) ) }
							</tbody>
						</table>
					) }
				</>
			) }
		</Modal>
	);
}
