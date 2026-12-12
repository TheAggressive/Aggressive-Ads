<?php
/**
 * Stripe's webhook events: stored on arrival, projected by a worker.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Ledger_Postings;
use Aggressive\Ads\Domain\Stripe_Signature;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Storage\Secret_Box;

/**
 * What Stripe tells the plugin about its invoices, and what that changes.
 *
 * **Durable first.** A request is verified (signature, five-minute
 * tolerance, size), stored once per event id with its payload sealed, and
 * answered before anything is processed. An unsigned or stale request stores
 * nothing; a redelivered one stores nothing more.
 *
 * **The object, not the event.** Stripe does not promise order, so the worker
 * reads the invoice as it is now and projects that; an invoice only moves
 * forward (open → paid, void or uncollectible; uncollectible → paid or void),
 * so a late event cannot undo a newer state.
 *
 * **Paid releases the campaign.** The invoice and order become paid, the
 * payment is posted to the ledger, the campaign's standing is recomputed and
 * it is settled at once: one whose start date has arrived goes live now.
 */
final class Stripe_Events implements Service {

	/** The worker's cron hook. */
	public const HOOK = 'aggr_process_stripe_events';

	/** Largest request body accepted, in bytes. */
	public const MAX_BODY = 262144;

	/** Events processed per run. */
	public const BATCH = 50;

	/** Attempts before an event is given up as failed. */
	public const MAX_ATTEMPTS = 6;

	/** Event payloads are emptied after this many days; the rows are kept. */
	public const PAYLOAD_DAYS = 90;

	/** Event types this plugin acts on; the rest are ignored. */
	public const HANDLED = array( 'invoice.paid', 'invoice.payment_succeeded', 'invoice.voided', 'invoice.marked_uncollectible' );

	/**
	 * Constructor.
	 *
	 * @param Provider_Event_Repository $events      The inbox.
	 * @param Invoice_Repository        $invoices    Invoice persistence.
	 * @param Order_Repository          $orders      Order persistence.
	 * @param Stripe_Client             $stripe      Stripe's API.
	 * @param Stripe_Credentials        $credentials The signing secret.
	 * @param Secret_Box                $box         Seals stored payloads.
	 * @param Ledger                    $ledger      The commercial ledger.
	 * @param Commercial_Eligibility    $eligibility The standing.
	 * @param Campaign_State_Machine    $machine     The lifecycle.
	 * @param Audit_Repository          $audit       Audit persistence.
	 */
	public function __construct(
		private readonly Provider_Event_Repository $events,
		private readonly Invoice_Repository $invoices,
		private readonly Order_Repository $orders,
		private readonly Stripe_Client $stripe,
		private readonly Stripe_Credentials $credentials,
		private readonly Secret_Box $box,
		private readonly Ledger $ledger,
		private readonly Commercial_Eligibility $eligibility,
		private readonly Campaign_State_Machine $machine,
		private readonly Audit_Repository $audit
	) {
	}

	/** Runs the worker on its hook and keeps it scheduled. */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/** Schedules the hourly safety-net run. */
	public function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Removes the schedule. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/** Whether the endpoint can verify anything: a signing secret is set. */
	public function accepting(): bool {
		return null !== $this->credentials->get( Stripe_Credentials::WEBHOOK_SECRET );
	}

	/**
	 * Verifies and stores one delivery.
	 *
	 * @param string $signature The Stripe-Signature header.
	 * @param string $payload   The raw body.
	 * @return array{status: int, code: string} The HTTP status to answer and why.
	 */
	public function receive( string $signature, string $payload ): array {
		$secret = $this->credentials->get( Stripe_Credentials::WEBHOOK_SECRET );

		if ( null === $secret ) {
			return array(
				'status' => 404,
				'code'   => 'aggr_stripe_webhook_off',
			);
		}

		if ( strlen( $payload ) > self::MAX_BODY ) {
			return array(
				'status' => 413,
				'code'   => 'aggr_stripe_event_too_large',
			);
		}

		if ( ! Stripe_Signature::verify( $signature, $payload, $secret, time() ) ) {
			return array(
				'status' => 400,
				'code'   => 'aggr_stripe_signature',
			);
		}

		$event  = json_decode( $payload, true );
		$id     = is_array( $event ) && is_string( $event['id'] ?? null ) ? $event['id'] : '';
		$type   = is_array( $event ) && is_string( $event['type'] ?? null ) ? $event['type'] : '';
		$object = is_array( $event ) && is_string( $event['data']['object']['id'] ?? null ) ? $event['data']['object']['id'] : '';

		if ( 1 !== preg_match( '/^evt_[A-Za-z0-9]{1,180}$/', $id ) || '' === $type ) {
			return array(
				'status' => 400,
				'code'   => 'aggr_stripe_event_malformed',
			);
		}

		$sealed = $this->box->seal( $payload, $this->purpose() );
		$stored = null === $sealed ? null : $this->events->store( 'stripe', $id, $type, $object, $sealed, hash( 'sha256', $payload ) );

		if ( null === $stored ) {
			// Stripe retries anything but a 2xx, so nothing is lost by refusing.
			return array(
				'status' => 500,
				'code'   => 'aggr_stripe_event_not_stored',
			);
		}

		if ( $stored ) {
			wp_schedule_single_event( time(), self::HOOK );
		}

		return array(
			'status' => 200,
			'code'   => $stored ? 'stored' : 'duplicate',
		);
	}

	/** Processes every event whose attempt is due, then trims old payloads. */
	public function run(): void {
		foreach ( $this->events->due( self::BATCH ) as $id ) {
			$this->process( $id );
		}

		$this->events->purge_payloads( time() - self::PAYLOAD_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * Projects one stored event.
	 *
	 * @param int $id Inbox row.
	 */
	public function process( int $id ): void {
		$event = $this->events->find( $id );

		if ( null === $event || Provider_Event_Repository::RECEIVED !== $event['state'] ) {
			return;
		}

		if ( ! in_array( $event['type'], self::HANDLED, true ) ) {
			$this->events->settle( $id, Provider_Event_Repository::IGNORED, 'unhandled_type' );

			return;
		}

		$local = $this->invoices->id_for_provider( $event['object_ref'] );

		if ( 0 === $local ) {
			$this->events->settle( $id, Provider_Event_Repository::IGNORED, 'not_ours' );

			return;
		}

		$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $event['object_ref'] ) );

		if ( is_wp_error( $current ) ) {
			$this->retry( $event, (string) $current->get_error_code() );

			return;
		}

		if ( ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() ) {
			// A copy of this site's database elsewhere: not this site's to act on.
			$this->events->settle( $id, Provider_Event_Repository::IGNORED, 'other_site' );

			return;
		}

		$invoice = $this->invoices->find( $local );

		if ( null === $invoice ) {
			$this->events->settle( $id, Provider_Event_Repository::IGNORED, 'not_ours' );

			return;
		}

		if ( Invoice_Repository::PENDING === $invoice['state'] ) {
			// Stripe has moved on before the issuing worker recorded it as
			// issued; settling now would lose the payment.
			$this->retry( $event, 'aggr_invoice_not_issued_yet' );

			return;
		}

		match ( $current['status'] ?? '' ) {
			'paid'          => $this->paid( $invoice, (int) ( $current['amount_paid'] ?? 0 ) ),
			'void'          => $this->voided( $invoice ),
			'uncollectible' => $this->uncollectible( $invoice ),
			default         => null,
		};

		$this->events->settle( $id, Provider_Event_Repository::PROCESSED );
	}

	/**
	 * An invoice paid in full: the order, the ledger, and the campaign.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param int                  $amount  What Stripe says was paid.
	 */
	private function paid( array $invoice, int $amount ): void {
		if ( ! $this->invoices->record_paid( (int) $invoice['id'], $amount ) ) {
			return;
		}

		$order = $this->orders->find( (int) $invoice['order_id'] );

		// Still open when the payment lands before the issuing worker moved
		// it to invoiced: one statement takes it from either.
		if ( null !== $order ) {
			$this->orders->transition( $order['id'], array( Order_Repository::INVOICED, Order_Repository::OPEN ), Order_Repository::PAID );
		}

		$this->ensure_finalised( $invoice );
		$posted = $this->ledger->post( Ledger_Postings::payment( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, (string) $invoice['provider_invoice'] ) );

		$this->record(
			Order_Repository::VOID === ( $order['state'] ?? '' ) ? 'invoice.paid_after_void' : 'invoice.paid',
			'Stripe reported the invoice paid.',
			$invoice,
			is_wp_error( $posted ) ? array( 'ledger_error' => $posted->get_error_code() ) : array()
		);

		$this->eligibility->recompute( (int) $invoice['campaign_id'] );
		$this->machine->settle( (int) $invoice['campaign_id'] );
	}

	/**
	 * An invoice voided in Stripe: nothing is owed and the order is closed.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 */
	private function voided( array $invoice ): void {
		if ( ! $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN, Invoice_Repository::UNCOLLECTIBLE ), Invoice_Repository::VOID ) ) {
			return;
		}

		$this->ensure_finalised( $invoice );
		$this->ledger->post( Ledger_Postings::invoice_voided( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['amount_due_minor'], (string) $invoice['provider_invoice'] ) );
		$this->orders->transition( (int) $invoice['order_id'], array( Order_Repository::INVOICED, Order_Repository::OPEN ), Order_Repository::VOID );
		$this->record( 'invoice.voided', 'The invoice was voided in Stripe.', $invoice, array() );
		$this->eligibility->recompute( (int) $invoice['campaign_id'] );
	}

	/**
	 * An invoice marked uncollectible in Stripe. The write-off is posted by
	 * the slice that lets staff mark one; this records the state.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 */
	private function uncollectible( array $invoice ): void {
		if ( $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN ), Invoice_Repository::UNCOLLECTIBLE ) ) {
			$this->record( 'invoice.uncollectible', 'The invoice was marked uncollectible in Stripe.', $invoice, array() );
		}
	}

	/**
	 * Makes sure the invoice's finalisation is posted before anything that
	 * reverses or settles it.
	 *
	 * The issuing worker posts it as it records the invoice; posting it again
	 * returns the transaction already there, so this costs nothing then and
	 * keeps the ledger square if that worker stopped in between.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 */
	private function ensure_finalised( array $invoice ): void {
		$this->ledger->post( Ledger_Postings::invoice_finalised( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['amount_due_minor'], (string) $invoice['provider_invoice'] ) );
	}

	/**
	 * Schedules another attempt, or gives the event up after the last.
	 *
	 * @param array<string, mixed> $event The inbox row.
	 * @param string               $code  Why.
	 */
	private function retry( array $event, string $code ): void {
		$attempts = (int) $event['attempts'];

		if ( $attempts + 1 >= self::MAX_ATTEMPTS ) {
			$this->events->settle( (int) $event['id'], Provider_Event_Repository::FAILED, $code );
			$this->audit->insert(
				new Audit_Event(
					event: 'billing.stripe_event_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'plugin',
					message: 'A Stripe event could not be processed after every retry.',
					context: array(
						'event_id' => (string) $event['event_id'],
						'type'     => (string) $event['type'],
						'code'     => $code,
					)
				)
			);

			return;
		}

		$next = time() + Invoices::BACKOFF[ min( $attempts, count( Invoices::BACKOFF ) - 1 ) ];

		$this->events->retry( (int) $event['id'], $next, $code );

		if ( $next - time() < DAY_IN_SECONDS ) {
			wp_schedule_single_event( $next, self::HOOK );
		}
	}

	/**
	 * Audits an invoice event: ids and codes only.
	 *
	 * @param string               $event   Event name.
	 * @param string               $message Fixed summary.
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param array<string, mixed> $context Extra ids and codes.
	 */
	private function record( string $event, string $message, array $invoice, array $context ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				object_type: 'invoice',
				object_id: (int) $invoice['id'],
				org_id: (int) $invoice['org_id'],
				message: $message,
				context: array(
					'order_id'         => (int) $invoice['order_id'],
					'campaign_id'      => (int) $invoice['campaign_id'],
					'provider_invoice' => (string) $invoice['provider_invoice'],
				) + $context
			)
		);
	}

	/** What stored payloads are sealed for. */
	private function purpose(): string {
		return 'stripe-event:site:' . get_current_blog_id();
	}
}
