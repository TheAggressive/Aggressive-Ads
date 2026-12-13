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
use Aggressive\Ads\Repository\Money_Movement_Repository;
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

	/** The daily reconciliation's cron hook. */
	public const RECONCILE_HOOK = 'aggr_reconcile_stripe';

	/** Where the last reconciliation's outcome is kept. */
	public const RECONCILED_OPTION = 'aggr_stripe_reconciled';

	/** Invoices reconciliation reads per run, at most. */
	public const RECONCILE_LIMIT = 1000;

	/**
	 * Where reconciliation stopped, so the next run carries on from there
	 * rather than re-reading the same oldest invoices every day.
	 */
	public const RECONCILE_CURSOR = 'aggr_stripe_reconcile_cursor';

	/** Event types this plugin acts on; the rest are ignored. */
	public const HANDLED = array( 'invoice.paid', 'invoice.payment_succeeded', 'invoice.voided', 'invoice.marked_uncollectible', 'credit_note.created', 'credit_note.updated', 'credit_note.voided', 'charge.refund.updated' );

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
	 * @param Credit_Notes              $credits     Credits and refunds.
	 * @param Money_Movement_Repository $movements   Payments, credits and refunds.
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
		private readonly Audit_Repository $audit,
		private readonly Credit_Notes $credits,
		private readonly Money_Movement_Repository $movements
	) {
	}

	/** Runs the worker on its hook and keeps it scheduled. */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::RECONCILE_HOOK, array( $this, 'reconcile' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/** Schedules the hourly safety-net run and the daily reconciliation. */
	public function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}

		if ( false === wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::RECONCILE_HOOK );
		}
	}

	/** Removes the schedules. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::RECONCILE_HOOK );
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

		if ( ! str_starts_with( $event['type'], 'invoice.' ) ) {
			$outcome = str_starts_with( $event['type'], 'credit_note.' )
				? $this->credits->on_credit_note( $event['object_ref'] )
				: $this->credits->on_refund( $event['object_ref'] );

			if ( is_wp_error( $outcome ) ) {
				$this->retry( $event, (string) $outcome->get_error_code() );
			} else {
				$this->events->settle( $id, 'processed' === $outcome ? Provider_Event_Repository::PROCESSED : Provider_Event_Repository::IGNORED, 'processed' === $outcome ? '' : $outcome );
			}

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

		$this->project( $invoice, $current );
		$this->events->settle( $id, Provider_Event_Repository::PROCESSED );
	}

	/**
	 * Checks every invoice still awaiting payment against Stripe, and
	 * corrects any that moved without an event reaching this site.
	 *
	 * The webhook is the fast path; this is the one that does not depend on
	 * it. A correction goes through the same projection as an event, and is
	 * audited as one.
	 *
	 * At most `$limit` invoices a run, starting after where the last run
	 * stopped and wrapping round at the end, so a site with more than that
	 * waiting still has every one checked within a few days, and the newest
	 * are not starved behind invoices that stay uncollectible for good.
	 *
	 * @param int $limit Most invoices to read this run.
	 */
	public function reconcile( int $limit = self::RECONCILE_LIMIT ): void {
		if ( null === $this->credentials->get( Stripe_Credentials::SECRET_KEY ) ) {
			return;
		}

		$outcome = array(
			'at'        => time(),
			'checked'   => 0,
			'corrected' => 0,
			'failed'    => 0,
		);
		$start   = (int) get_option( self::RECONCILE_CURSOR, 0 );
		$after   = $start;
		$wrapped = 0 === $start;
		$read    = 0;

		while ( $read < $limit ) {
			$ids = $this->invoices->awaiting_payment( $after, min( 100, $limit - $read ) );

			if ( array() === $ids ) {
				if ( $wrapped ) {
					$after = 0;

					break;
				}

				$wrapped = true;
				$after   = 0;

				continue;
			}

			foreach ( $ids as $id ) {
				if ( $wrapped && $start > 0 && $id > $start ) {
					// Round to where this run began: every invoice was read.
					break 2;
				}

				$after = $id;
				++$read;
				$invoice = $this->invoices->find( $id );

				if ( null === $invoice ) {
					continue;
				}

				$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( (string) $invoice['provider_invoice'] ) );

				if ( is_wp_error( $current ) || ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() ) {
					++$outcome['failed'];

					continue;
				}

				++$outcome['checked'];
				$to = $this->project( $invoice, $current );

				if ( '' !== $to ) {
					++$outcome['corrected'];
					$this->record(
						'billing.reconciled',
						'Reconciliation found the invoice had changed in Stripe and corrected it.',
						$invoice,
						array(
							'from' => $invoice['state'],
							'to'   => $to,
						)
					);
				}
			}
		}

		update_option( self::RECONCILE_CURSOR, $after, false );
		update_option( self::RECONCILED_OPTION, $outcome, false );

		// Refunds the card network had not settled when last read.
		$this->credits->reconcile_pending();
	}

	/**
	 * Puts every failed event back to be processed, for staff who have fixed
	 * what made it fail.
	 *
	 * @return int|\WP_Error How many.
	 */
	public function retry_failed(): int|\WP_Error {
		if ( ! current_user_can( \Aggressive\Ads\Security\Capabilities::MANAGE_BILLING ) ) {
			return new \WP_Error( 'aggr_forbidden', __( 'You do not have permission to retry Stripe events.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$count = $this->events->requeue_failed();

		if ( $count > 0 ) {
			wp_schedule_single_event( time(), self::HOOK );
			$this->audit->insert(
				new Audit_Event(
					event: 'billing.stripe_events_retried',
					object_type: 'plugin',
					message: 'Failed Stripe events were put back to be processed.',
					context: array( 'events' => $count ),
					actor_user_id: get_current_user_id()
				)
			);
		}

		return $count;
	}

	/**
	 * Applies an invoice Stripe has just answered with, for a staff action
	 * that changed it there, through the same projection as an event.
	 *
	 * The caller has already checked the invoice is this site's.
	 *
	 * @param array<string, mixed> $invoice The local invoice, issued.
	 * @param array<string, mixed> $current Stripe's invoice.
	 * @return string The state it moved to, or '' when nothing changed.
	 */
	public function apply( array $invoice, array $current ): string {
		return $this->project( $invoice, $current );
	}

	/**
	 * Applies the invoice as Stripe has it now.
	 *
	 * @param array<string, mixed> $invoice The local invoice, issued.
	 * @param array<string, mixed> $current Stripe's invoice.
	 * @return string The state it moved to, or '' when nothing changed.
	 */
	private function project( array $invoice, array $current ): string {
		$status = (string) ( $current['status'] ?? '' );
		$moved  = match ( $status ) {
			'paid'          => $this->paid( $invoice, (int) ( $current['amount_paid'] ?? 0 ), is_string( $current['charge'] ?? null ) ? $current['charge'] : '' ),
			'void'          => $this->voided( $invoice ),
			'uncollectible' => $this->uncollectible( $invoice ),
			default         => false,
		};

		return $moved ? $status : '';
	}

	/**
	 * An invoice paid in full: the order, the ledger, and the campaign.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param int                  $amount  What Stripe says was paid: less
	 *                                      than the total when account credit
	 *                                      covered part, nothing when it
	 *                                      covered all.
	 * @param string               $charge  Stripe's charge, when a card paid.
	 */
	private function paid( array $invoice, int $amount, string $charge ): bool {
		if ( ! $this->invoices->record_paid( (int) $invoice['id'], $amount ) ) {
			return false;
		}

		if ( Invoice_Repository::UNCOLLECTIBLE === $invoice['state'] ) {
			$this->reverse_write_off( $invoice );
		}

		$order = $this->orders->find( (int) $invoice['order_id'] );

		// Still open when the payment lands before the issuing worker moved
		// it to invoiced: one statement takes it from either.
		if ( null !== $order ) {
			$this->orders->transition( $order['id'], array( Order_Repository::INVOICED, Order_Repository::OPEN ), Order_Repository::PAID );
		}

		$this->ensure_finalised( $invoice );
		$posted = $amount > 0 ? $this->ledger->post( Ledger_Postings::payment( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, (string) $invoice['provider_invoice'] ) ) : 0;

		if ( $amount > 0 ) {
			$this->movements->project(
				array(
					'kind'          => Money_Movement_Repository::PAYMENT,
					'org_id'        => (int) $invoice['org_id'],
					'invoice_id'    => (int) $invoice['id'],
					'provider_ref'  => '' === $charge ? (string) $invoice['provider_invoice'] : $charge,
					'provider_note' => '',
					'currency'      => (string) $invoice['currency'],
					'amount'        => $amount,
					'state'         => Money_Movement_Repository::SUCCEEDED,
					'occurred_at'   => time(),
				)
			);
		}

		$this->record(
			Order_Repository::VOID === ( $order['state'] ?? '' ) ? 'invoice.paid_after_void' : 'invoice.paid',
			'Stripe reported the invoice paid.',
			$invoice,
			is_wp_error( $posted ) ? array( 'ledger_error' => $posted->get_error_code() ) : array()
		);

		$this->eligibility->recompute( (int) $invoice['campaign_id'] );
		$this->machine->settle( (int) $invoice['campaign_id'] );

		return true;
	}

	/**
	 * An invoice voided in Stripe: nothing is owed and the order is closed.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 */
	private function voided( array $invoice ): bool {
		if ( ! $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN, Invoice_Repository::UNCOLLECTIBLE ), Invoice_Repository::VOID ) ) {
			return false;
		}

		if ( Invoice_Repository::UNCOLLECTIBLE === $invoice['state'] ) {
			$this->reverse_write_off( $invoice );
		}

		$this->ensure_finalised( $invoice );
		// The total, not what was left to pay: Stripe gives back any account
		// credit a voided invoice had used, so the ledger does too. Less what
		// credit notes already took off it (a downgrade credited before
		// payment), which reduced the receivable when it was posted.
		$this->ledger->post( Ledger_Postings::invoice_voided( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['total_minor'] - $this->movements->credited( (int) $invoice['id'] ), (string) $invoice['provider_invoice'] ) );
		$this->orders->transition( (int) $invoice['order_id'], array( Order_Repository::INVOICED, Order_Repository::OPEN ), Order_Repository::VOID );
		$this->record( 'invoice.voided', 'The invoice was voided in Stripe.', $invoice, array() );
		$this->eligibility->recompute( (int) $invoice['campaign_id'] );

		return true;
	}

	/**
	 * An invoice marked uncollectible in Stripe: what was owed is written off.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 */
	private function uncollectible( array $invoice ): bool {
		if ( ! $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN ), Invoice_Repository::UNCOLLECTIBLE ) ) {
			return false;
		}

		$this->ensure_finalised( $invoice );
		$posted = $this->ledger->post( $this->write_off( $invoice ) );

		$this->record( 'invoice.uncollectible', 'The invoice was marked uncollectible in Stripe and written off.', $invoice, is_wp_error( $posted ) ? array( 'ledger_error' => $posted->get_error_code() ) : array() );

		return true;
	}

	/**
	 * Reverses an invoice's write-off before it is paid or voided after all,
	 * so the receivable is not credited twice.
	 *
	 * Posting the write-off again returns the transaction already posted
	 * under its key, which the correction then mirrors exactly.
	 *
	 * @param array<string, mixed> $invoice The local invoice, as it was: uncollectible.
	 */
	private function reverse_write_off( array $invoice ): void {
		$write_off = $this->write_off( $invoice );
		$posted    = $this->ledger->post( $write_off );

		if ( is_int( $posted ) ) {
			$this->ledger->post( Ledger_Postings::correction( $posted, (int) $invoice['org_id'], $write_off->entries, 'write_off_reversed:' . $invoice['provider_invoice'] ) );
		}
	}

	/**
	 * An invoice's write-off: what was left to pay, less what was paid and
	 * what credit notes took off it.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 */
	private function write_off( array $invoice ): \Aggressive\Ads\Domain\Ledger_Transaction {
		return Ledger_Postings::write_off( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['amount_due_minor'] - (int) $invoice['amount_paid_minor'] - $this->movements->credited( (int) $invoice['id'] ), (string) $invoice['provider_invoice'] );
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
		$this->ledger->post( Ledger_Postings::invoice_finalised( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['total_minor'], (string) $invoice['provider_invoice'] ) );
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
