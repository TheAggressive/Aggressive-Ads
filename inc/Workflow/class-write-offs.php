<?php
/**
 * Writing off an invoice that will not be paid.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use WP_Error;

/**
 * Staff mark an open invoice uncollectible.
 *
 * Stripe is told first and is the record: the invoice it answers with is
 * applied through `Stripe_Events`, which posts the write-off exactly as it
 * does when the invoice is marked in Stripe's dashboard. The webhook that
 * follows finds the invoice already uncollectible and changes nothing, and a
 * payment that arrives later still reverses the write-off first.
 */
final class Write_Offs {

	/** Longest reason kept, in characters. */
	public const REASON_MAX = Credit_Notes::REASON_MAX;

	/**
	 * Constructor.
	 *
	 * @param Invoice_Repository $invoices Invoices.
	 * @param Stripe_Client      $stripe   Stripe.
	 * @param Stripe_Events      $events   Applies what Stripe answers.
	 * @param Audit_Repository   $audit    Audit log.
	 * @param Rate_Limiter       $limiter  The money-action limit.
	 */
	public function __construct(
		private readonly Invoice_Repository $invoices,
		private readonly Stripe_Client $stripe,
		private readonly Stripe_Events $events,
		private readonly Audit_Repository $audit,
		private readonly Rate_Limiter $limiter
	) {
	}

	/**
	 * Marks an open invoice uncollectible in Stripe and writes it off.
	 *
	 * @param int    $invoice_id Local invoice.
	 * @param string $reason     Why, for the audit log.
	 * @return array{state: string}|WP_Error The invoice's state after.
	 */
	public function mark_uncollectible( int $invoice_id, string $reason ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to write off invoices.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$reason = trim( $reason );

		if ( '' === $reason || mb_strlen( $reason ) > self::REASON_MAX ) {
			return new WP_Error( 'aggr_write_off_invalid', __( 'Give a reason for writing off this invoice.', 'aggressive-ads' ), array( 'status' => 400 ) );
		}

		$invoice = $this->invoices->find( $invoice_id );

		if ( null === $invoice ) {
			return new WP_Error( 'aggr_invoice_not_found', __( 'That invoice does not exist.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		if ( Invoice_Repository::OPEN !== $invoice['state'] ) {
			return new WP_Error( 'aggr_invoice_not_open', __( 'Only an issued invoice that is still unpaid can be written off.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$allowed = $this->limiter->attempt( Rate_Limiter::ACTION_BILLING_MONEY, get_current_user_id() );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$current = $this->stripe->request(
			'POST',
			'invoices/' . rawurlencode( $invoice['provider_invoice'] ) . '/mark_uncollectible',
			array(),
			// A double click or a retry after a timeout marks it once.
			'aggr-uc-' . hash( 'sha256', Invoices::site_key() . '|' . $invoice['id'] )
		);

		if ( is_wp_error( $current ) ) {
			$this->record( 'invoice.write_off_failed', 'Stripe refused or did not answer a write-off.', $invoice, array( 'code' => $current->get_error_code() ), Audit_Event::OUTCOME_FAILED );

			return $current;
		}

		if ( ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() ) {
			return new WP_Error( 'aggr_invoice_not_found', __( 'That invoice does not exist.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		$projected = $this->events->apply( $invoice, $current );

		if ( is_wp_error( $projected ) || 'other_site' === $projected ) {
			return is_wp_error( $projected ) ? $projected : new WP_Error( 'aggr_invoice_not_found' );
		}
		$this->record( 'invoice.written_off', 'Staff wrote off an unpaid invoice.', $invoice, array( 'reason' => mb_substr( $reason, 0, self::REASON_MAX ) ) );

		$after = $this->invoices->find( $invoice_id );

		return array( 'state' => null === $after ? Invoice_Repository::UNCOLLECTIBLE : $after['state'] );
	}

	/**
	 * Audits a staff write-off: ids, codes and the reason given.
	 *
	 * @param string               $event   Event name.
	 * @param string               $message Fixed summary.
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param array<string, mixed> $context Extra ids and codes.
	 * @param string               $outcome Audit outcome.
	 */
	private function record( string $event, string $message, array $invoice, array $context, string $outcome = Audit_Event::OUTCOME_OK ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: $outcome,
				object_type: 'invoice',
				object_id: (int) $invoice['id'],
				org_id: (int) $invoice['org_id'],
				message: $message,
				context: array(
					'provider_invoice' => (string) $invoice['provider_invoice'],
				) + $context,
				actor_user_id: get_current_user_id()
			)
		);
	}
}
