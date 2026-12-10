/**
 * A campaign billing holds for payment, and the control that releases it.
 *
 * The release posts to the override route, which checks the capability, the
 * 30-day limit and the reason, and audits it. It sends a number of days, not a
 * date, so the end time is counted on the server's clock.
 */

import type { ReactElement } from 'react';
import { useState } from '@wordpress/element';
import { Button, SelectControl } from '@wordpress/components';
import { t } from '../shared/save';
import { stripePageUrl } from '../shared/navigate';
import type { Payment } from './types';

/** Longest reason the workflow accepts (Commercial_Standing::MAX_REASON_LENGTH). */
const MAX_REASON = 500;

export function PaymentHold( {
	payment,
	busy,
	onRelease,
}: {
	payment: Payment;
	busy: boolean;
	onRelease: ( days: number, reason: string ) => void;
} ): ReactElement {
	const [ days, setDays ] = useState(
		String( payment.durations[ 0 ]?.value ?? 1 )
	);
	const [ reason, setReason ] = useState( '' );
	const invoiceUrl = payment.invoice
		? stripePageUrl( payment.invoice.url )
		: null;

	return (
		<section className="aggr-panel" aria-labelledby="aggr-payment">
			<h2 id="aggr-payment" className="aggr-panel__head">
				{ payment.held ? t( 'awaitingPayment' ) : t( 'released' ) }
			</h2>
			<p>{ payment.summary }</p>
			{ payment.invoice ? (
				<p>
					{ payment.invoice.summary }
					{ null === invoiceUrl ? null : (
						<>
							{ ' ' }
							<a
								href={ invoiceUrl }
								target="_blank"
								rel="noreferrer noopener"
							>
								{ t( 'viewInvoice' ) }
							</a>
						</>
					) }
				</p>
			) : null }
			{ payment.held ? null : (
				<p>
					{ t( 'releasedUntil' ).replace( '%s', payment.until ) }
					{ '' === payment.reason ? null : (
						<>
							<br />
							{ t( 'releaseReasonWas' ).replace(
								'%s',
								payment.reason
							) }
						</>
					) }
				</p>
			) }
			{ payment.can_release ? (
				<div className="aggr-form">
					<SelectControl
						label={ t( 'releaseFor' ) }
						value={ days }
						options={ payment.durations.map( ( duration ) => ( {
							value: String( duration.value ),
							label: duration.label,
						} ) ) }
						onChange={ setDays }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<label htmlFor="aggr-release-reason">
						{ t( 'releaseReason' ) }
					</label>
					<textarea
						id="aggr-release-reason"
						rows={ 3 }
						maxLength={ MAX_REASON }
						aria-describedby="aggr-release-reason-help"
						value={ reason }
						onChange={ ( event ) =>
							setReason( event.target.value )
						}
					/>
					<p id="aggr-release-reason-help" className="aggr-hint">
						{ t( 'releaseReasonHelp' ) }
					</p>
					<Button
						variant="secondary"
						__next40pxDefaultSize
						disabled={ busy || '' === reason.trim() }
						onClick={ () => onRelease( Number( days ), reason ) }
					>
						{ payment.held ? t( 'release' ) : t( 'changeRelease' ) }
					</Button>
				</div>
			) : null }
		</section>
	);
}
