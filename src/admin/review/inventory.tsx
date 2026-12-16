/**
 * The campaign's inventory: what each of its placements can supply for its
 * dates, and the holds staff place against them.
 *
 * It loads its own data rather than riding in the campaign payload. Only staff
 * who manage placements see it, and a forecast per placement is work the rest
 * of the screen should not wait for. Every write returns the whole panel, so
 * what is drawn is always what the ledger holds.
 */

import type { ReactElement } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { errorMessage, t } from '../shared/save';

/** Longest oversell reason the workflow keeps (Campaign_Bookings::REASON_MAX). */
const MAX_REASON = 500;

export type Booking = {
	id: number;
	placement: number;
	campaign_id: number;
	campaign: string;
	from: string;
	to: string;
	quantity: number;
	status: string;
	next: string[];
	stale: boolean;
};

type Row = {
	placement_id: number;
	name: string;
	forecast: number | null;
	confidence: string;
	committed: number;
	remaining: number | null;
	default: number;
	can_hold: boolean;
	bookings: Booking[];
};

type Plan = {
	campaign_id: number;
	window: { from: string; to: string };
	goal: { type: string; amount: number };
	rows: Row[];
};

type Refusal = { code?: string; message?: string };

/** A number for people: grouped, or a dash when there is none. */
function figure( value: number | null ): string {
	return null === value ? '—' : value.toLocaleString();
}

/** The label for a booking's status. */
export function statusLabel( status: string ): string {
	return t( `booking_${ status }` );
}

/** One placement's hold form, with the reason an oversell asks for. */
function HoldForm( {
	row,
	busy,
	onHold,
}: {
	row: Row;
	busy: boolean;
	onHold: ( quantity: number, reason: string ) => Promise< Refusal | null >;
} ): ReactElement {
	const [ quantity, setQuantity ] = useState(
		String( row.default > 0 ? row.default : '' )
	);
	const [ reason, setReason ] = useState( '' );
	const [ asking, setAsking ] = useState( false );
	const id = `aggr-hold-${ row.placement_id }`;
	const amount = Number( quantity );
	const valid = Number.isInteger( amount ) && amount > 0;

	const submit = async () => {
		const refusal = await onHold( amount, reason );

		if ( refusal && 'aggr_booking_oversell' === refusal.code ) {
			setAsking( true );
		}
	};

	return (
		<div className="aggr-form aggr-inventory-hold">
			<label htmlFor={ id }>{ t( 'holdQuantity' ) }</label>
			<input
				id={ id }
				type="number"
				min={ 1 }
				step={ 1 }
				inputMode="numeric"
				value={ quantity }
				onChange={ ( event ) => setQuantity( event.target.value ) }
			/>
			{ asking ? (
				<>
					<label htmlFor={ `${ id }-reason` }>
						{ t( 'holdReason' ) }
					</label>
					<textarea
						id={ `${ id }-reason` }
						rows={ 2 }
						maxLength={ MAX_REASON }
						value={ reason }
						onChange={ ( event ) =>
							setReason( event.target.value )
						}
					/>
				</>
			) : null }
			<Button
				variant="secondary"
				__next40pxDefaultSize
				disabled={
					busy || ! valid || ( asking && '' === reason.trim() )
				}
				onClick={ () => void submit() }
			>
				{ asking ? t( 'holdAnyway' ) : t( 'hold' ) }
			</Button>
		</div>
	);
}

export function InventoryPanel( {
	campaignId,
}: {
	campaignId: number;
} ): ReactElement {
	const [ plan, setPlan ] = useState< Plan | null >( null );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setPlan(
				await apiFetch< Plan >( {
					path: `/aggr/v1/campaigns/${ campaignId }/bookings`,
				} )
			);
			setFailure( '' );
		} catch ( reason ) {
			setFailure( errorMessage( reason ) );
		}
	}, [ campaignId ] );

	useEffect( () => {
		void load();
	}, [ load ] );

	const hold = async (
		placement: number,
		quantity: number,
		reason: string
	): Promise< Refusal | null > => {
		setBusy( true );

		try {
			setPlan(
				await apiFetch< Plan >( {
					path: `/aggr/v1/campaigns/${ campaignId }/bookings`,
					method: 'POST',
					data: { placement_id: placement, quantity, reason },
				} )
			);
			setFailure( '' );

			return null;
		} catch ( refusal ) {
			setFailure( errorMessage( refusal ) );

			return refusal as Refusal;
		} finally {
			setBusy( false );
		}
	};

	const move = async ( id: number, action: string ) => {
		setBusy( true );

		try {
			await apiFetch( {
				path: `/aggr/v1/bookings/${ id }/${ action }`,
				method: 'POST',
			} );
			await load();
		} catch ( reason ) {
			setFailure( errorMessage( reason ) );
		} finally {
			setBusy( false );
		}
	};

	return (
		<section className="aggr-panel" aria-labelledby="aggr-inventory">
			<h2 id="aggr-inventory" className="aggr-panel__head">
				{ t( 'inventory' ) }
			</h2>
			{ '' === failure ? null : (
				<p className="aggr-form__error" role="alert">
					{ failure }
				</p>
			) }
			{ null === plan ? (
				'' === failure ? (
					<p className="aggr-quiet">{ t( 'inventoryLoading' ) }</p>
				) : null
			) : (
				<>
					<p className="aggr-hint">
						{ t( 'inventoryWindow' )
							.replace( '%1$s', plan.window.from )
							.replace( '%2$s', plan.window.to ) }
					</p>
					{ 0 === plan.rows.length ? (
						<p className="aggr-quiet">
							{ t( 'inventoryNoPlacements' ) }
						</p>
					) : (
						<ul className="aggr-inventory-rows">
							{ plan.rows.map( ( row ) => (
								<li key={ row.placement_id }>
									<h3>{ row.name }</h3>
									<dl className="aggr-inventory-figures">
										<dt>{ t( 'inventoryForecast' ) }</dt>
										<dd>{ figure( row.forecast ) }</dd>
										<dt>{ t( 'inventoryCommitted' ) }</dt>
										<dd>{ figure( row.committed ) }</dd>
										<dt>{ t( 'inventoryRemaining' ) }</dt>
										<dd>{ figure( row.remaining ) }</dd>
									</dl>
									{ row.bookings.map( ( booking ) => (
										<p
											key={ booking.id }
											className="aggr-inventory-booking"
										>
											{ t( 'inventoryBooking' )
												.replace(
													'%1$s',
													figure( booking.quantity )
												)
												.replace(
													'%2$s',
													statusLabel(
														booking.status
													)
												) }
											{ booking.stale ? (
												<>
													{ ' ' }
													<strong>
														{ t(
															'inventoryStale'
														) }
													</strong>
												</>
											) : null }
											{ booking.next.map( ( action ) => (
												<Button
													key={ action }
													variant="link"
													disabled={ busy }
													onClick={ () =>
														void move(
															booking.id,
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
										</p>
									) ) }
									{ row.can_hold ? (
										<HoldForm
											row={ row }
											busy={ busy }
											onHold={ ( quantity, reason ) =>
												hold(
													row.placement_id,
													quantity,
													reason
												)
											}
										/>
									) : null }
								</li>
							) ) }
						</ul>
					) }
				</>
			) }
		</section>
	);
}
