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
use WP_Error;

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

		if ( null === $local ) {
			$this->retry( $event, 'aggr_invoice_read_failed' );

			return;
		}

		if ( 0 === $local ) {
			$this->events->settle( $id, Provider_Event_Repository::IGNORED, 'not_ours' );

			return;
		}

		$outcome = $this->refresh( $local );

		if ( is_wp_error( $outcome ) ) {
			$this->retry( $event, (string) $outcome->get_error_code() );

			return;
		}

		$this->events->settle( $id, 'other_site' === $outcome ? Provider_Event_Repository::IGNORED : Provider_Event_Repository::PROCESSED, 'other_site' === $outcome ? $outcome : '' );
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

			if ( null === $ids ) {
				++$outcome['failed'];

				break;
			}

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
					++$outcome['failed'];

					continue;
				}

				$to = $this->refresh( $id );

				if ( is_wp_error( $to ) || 'other_site' === $to ) {
					++$outcome['failed'];

					continue;
				}

				++$outcome['checked'];

				// Even a terminal invoice can have a credit or reversal that
				// was interrupted or whose webhook never reached us.
				$synced = $this->credits->sync( $invoice );

				if ( 'processed' !== $synced ) {
					++$outcome['failed'];
				}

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

		// Refunds the card network had not settled when last read.
		$outcome['failed'] += $this->credits->reconcile_pending();

		update_option( self::RECONCILE_CURSOR, $after, false );
		update_option( self::RECONCILED_OPTION, $outcome, false );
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
	 * @return string|WP_Error The state it moved to, or '' when unchanged, or a projection failure.
	 */
	public function apply( array $invoice, array $current ): string|WP_Error {
		return $this->refresh( (int) $invoice['id'] );
	}

	/**
	 * Reads Stripe inside the invoice lock so an older response cannot
	 * overwrite a newer local projection.
	 *
	 * @param int $id Local invoice.
	 * @return string|WP_Error
	 */
	private function refresh( int $id ): string|WP_Error {
		if ( ! $this->invoices->claim_projection_lock( $id ) ) {
			return new WP_Error( 'aggr_invoice_busy' );
		}

		try {
			$invoice = $this->invoices->find( $id );

			if ( null === $invoice || Invoice_Repository::PENDING === $invoice['state'] ) {
				return new WP_Error( 'aggr_invoice_not_issued_yet' );
			}

			$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $invoice['provider_invoice'] ) );

			if ( is_wp_error( $current ) ) {
				return $current;
			}

			if ( ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() ) {
				return 'other_site';
			}

			return $this->project( $invoice, $current );
		} finally {
			$this->invoices->release_projection_lock( $id );
		}
	}

	/**
	 * Applies the invoice as Stripe has it now.
	 *
	 * @param array<string, mixed> $invoice The local invoice, issued.
	 * @param array<string, mixed> $current Stripe's invoice.
	 * @return string|WP_Error The state it moved to, or '' when unchanged, or a projection failure.
	 */
	private function project( array $invoice, array $current ): string|WP_Error {
		if ( ( $current['id'] ?? '' ) !== $invoice['provider_invoice'] || ( strtoupper( (string) ( $current['currency'] ?? '' ) ) !== $invoice['currency'] ) || ( $current['total'] ?? null ) !== (int) $invoice['total_minor'] ) {
			return new WP_Error( 'aggr_invoice_mismatch' );
		}

		$status = (string) ( $current['status'] ?? '' );
		if ( 'paid' === $status && ! is_int( $current['amount_paid'] ?? null ) ) {
			return new WP_Error( 'aggr_invoice_amount_mismatch' );
		}

		$before = (string) $invoice['state'];

		if ( ! in_array( $before, array( Invoice_Repository::OPEN, Invoice_Repository::UNCOLLECTIBLE, Invoice_Repository::PAID, Invoice_Repository::VOID ), true ) || ( in_array( $before, array( Invoice_Repository::PAID, Invoice_Repository::VOID ), true ) && $before !== $status ) || ( Invoice_Repository::UNCOLLECTIBLE === $before && 'open' === $status ) ) {
			return new WP_Error( 'aggr_invoice_state_conflict' );
		}

		$order = $this->orders->find( (int) $invoice['order_id'] );

		if ( null === $order || $order['org_id'] !== (int) $invoice['org_id'] || $order['campaign_id'] !== (int) $invoice['campaign_id'] || $order['currency'] !== $invoice['currency'] ) {
			return new WP_Error( 'aggr_invoice_order_mismatch' );
		}

		$finalised = $this->ensure_finalised( $invoice );

		if ( is_wp_error( $finalised ) ) {
			return $finalised;
		}

		// Credits on an unpaid invoice change the receivable that a void or
		// write-off closes. Project them before computing that amount.
		if ( (int) ( $current['pre_payment_credit_notes_amount'] ?? 0 ) > 0 ) {
			$synced = $this->credits->sync( $invoice );

			if ( 'processed' !== $synced ) {
				return is_wp_error( $synced ) ? $synced : new WP_Error( 'aggr_credit_projection_failed' );
			}
		}

		$result = match ( $status ) {
			'paid'          => $this->paid( $invoice, (int) ( $current['amount_paid'] ?? -1 ), is_string( $current['charge'] ?? null ) ? $current['charge'] : '' ),
			'void'          => $this->voided( $invoice ),
			'uncollectible' => $this->uncollectible( $invoice ),
			'open'          => true,
			default         => new WP_Error( 'aggr_invoice_status_unknown' ),
		};

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$target = match ( $status ) {
			'paid' => Order_Repository::PAID,
			'void' => Order_Repository::VOID,
			default => Order_Repository::INVOICED,
		};

		// A payment received after a local cancellation is accounted for
		// without reopening the cancelled commercial order.
		if ( Order_Repository::VOID !== $order['state'] && $target !== $order['state'] && ! $this->orders->transition( $order['id'], array( Order_Repository::OPEN, Order_Repository::INVOICED ), $target ) ) {
			return new WP_Error( 'aggr_order_projection_failed' );
		}

		$expected_sale = Order_Repository::KIND_SALE === $order['kind'] && Order_Repository::VOID !== $target && Order_Repository::VOID !== $order['state'] ? $order['id'] : 0;

		if ( ! $this->eligibility->recompute( (int) $invoice['campaign_id'], $expected_sale ) ) {
			return new WP_Error( 'aggr_standing_projection_failed' );
		}

		if ( 'paid' === $status ) {
			$this->machine->settle( (int) $invoice['campaign_id'] );
		}

		if ( $before !== $status ) {
			$this->record( 'paid' === $status && Order_Repository::VOID === $order['state'] ? 'invoice.paid_after_void' : 'invoice.' . $status, 'Stripe invoice state and accounting projected.', $invoice, array() );
		}

		return $before === $status ? '' : $status;
	}

	/**
	 * Posts a payment and records its invoice state, with replay on every retry.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 * @param int                  $amount Stripe's paid amount.
	 * @param string               $charge Stripe charge reference.
	 * @return true|WP_Error
	 */
	private function paid( array $invoice, int $amount, string $charge ): true|WP_Error {
		if ( $amount < 0 || $amount > (int) $invoice['total_minor'] || ( Invoice_Repository::PAID === $invoice['state'] && $amount !== (int) $invoice['amount_paid_minor'] ) ) {
			return new WP_Error( 'aggr_invoice_amount_mismatch' );
		}

		$reversed = $this->reverse_write_off( $invoice );

		if ( is_wp_error( $reversed ) ) {
			return $reversed;
		}

		if ( $amount > 0 ) {
			$posted = $this->ledger->post( Ledger_Postings::payment( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, (string) $invoice['provider_invoice'] ) );

			if ( is_wp_error( $posted ) ) {
				return $posted;
			}

			$reference = $this->movements->payment_reference( (int) $invoice['id'] );

			if ( is_wp_error( $reference ) ) {
				return $reference;
			}

			if ( '' === $reference ) {
				$reference = '' === $charge ? (string) $invoice['provider_invoice'] : $charge;
			} elseif ( '' !== $charge && $reference !== $charge && $reference !== $invoice['provider_invoice'] ) {
				return new WP_Error( 'aggr_movement_conflict' );
			}

			$movement = $this->movements->project(
				array(
					'kind'          => Money_Movement_Repository::PAYMENT,
					'org_id'        => (int) $invoice['org_id'],
					'invoice_id'    => (int) $invoice['id'],
					'provider_ref'  => $reference,
					'provider_note' => '',
					'currency'      => (string) $invoice['currency'],
					'amount'        => $amount,
					'state'         => Money_Movement_Repository::SUCCEEDED,
					'occurred_at'   => time(),
				)
			);

			if ( is_wp_error( $movement ) ) {
				return $movement;
			}
		}

		return Invoice_Repository::PAID === $invoice['state'] || $this->invoices->record_paid( (int) $invoice['id'], $amount ) ? true : new WP_Error( 'aggr_invoice_projection_failed' );
	}

	/**
	 * Posts a void before committing the invoice state.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 * @return true|WP_Error
	 */
	private function voided( array $invoice ): true|WP_Error {
		$reversed = $this->reverse_write_off( $invoice );

		if ( is_wp_error( $reversed ) ) {
			return $reversed;
		}

		$credited = $this->movements->credited( (int) $invoice['id'] );

		if ( null === $credited ) {
			return new WP_Error( 'aggr_movement_read_failed' );
		}

		$amount = (int) $invoice['total_minor'] - $credited;

		if ( $amount > 0 ) {
			$posted = $this->ledger->post( Ledger_Postings::invoice_voided( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, (string) $invoice['provider_invoice'] ) );

			if ( is_wp_error( $posted ) ) {
				return $posted;
			}
		}

		return $amount >= 0 && ( Invoice_Repository::VOID === $invoice['state'] || $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN, Invoice_Repository::UNCOLLECTIBLE ), Invoice_Repository::VOID ) ) ? true : new WP_Error( 'aggr_invoice_projection_failed' );
	}

	/**
	 * Posts a write-off before recording the uncollectible invoice.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 * @return true|WP_Error
	 */
	private function uncollectible( array $invoice ): true|WP_Error {
		$posting = $this->write_off( $invoice );

		if ( is_wp_error( $posting ) ) {
			return $posting;
		}

		$posted = $this->ledger->post( $posting );

		if ( is_wp_error( $posted ) ) {
			return $posted;
		}

		return Invoice_Repository::UNCOLLECTIBLE === $invoice['state'] || $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN ), Invoice_Repository::UNCOLLECTIBLE ) ? true : new WP_Error( 'aggr_invoice_projection_failed' );
	}

	/**
	 * Reverses a write-off by its immutable posting, even on a terminal replay.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 * @return int|WP_Error
	 */
	private function reverse_write_off( array $invoice ): int|WP_Error {
		$key      = 'write_off:' . $invoice['provider_invoice'];
		$why      = 'write_off_reversed:' . $invoice['provider_invoice'];
		$reversed = $this->ledger->reverse_existing( $key, (int) $invoice['org_id'], $why );

		// If an older worker recorded uncollectible before writing the
		// posting, or stopped after the header, finish the original first.
		if ( ( 0 === $reversed && Invoice_Repository::UNCOLLECTIBLE === $invoice['state'] ) || ( is_wp_error( $reversed ) && 'aggr_ledger_incomplete' === $reversed->get_error_code() ) ) {
			$posting = $this->write_off( $invoice );

			if ( is_wp_error( $posting ) ) {
				return $posting;
			}

			$posted = $this->ledger->post( $posting );

			if ( is_wp_error( $posted ) ) {
				return $posted;
			}

			return $this->ledger->reverse_existing( $key, (int) $invoice['org_id'], $why );
		}

		return $reversed;
	}

	/**
	 * An invoice's write-off: what was left to pay.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 */
	private function write_off( array $invoice ): \Aggressive\Ads\Domain\Ledger_Transaction|WP_Error {
		$credited = $this->movements->credited( (int) $invoice['id'] );

		if ( null === $credited ) {
			return new WP_Error( 'aggr_movement_read_failed' );
		}

		return Ledger_Postings::write_off( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['amount_due_minor'] - $credited, (string) $invoice['provider_invoice'] );
	}

	/**
	 * Ensures the original invoice posting exists in full.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 * @return int|WP_Error
	 */
	private function ensure_finalised( array $invoice ): int|WP_Error {
		return $this->ledger->post( Ledger_Postings::invoice_finalised( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['total_minor'], (string) $invoice['provider_invoice'] ) );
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
			if ( ! $this->events->settle( (int) $event['id'], Provider_Event_Repository::FAILED, $code ) ) {
				return;
			}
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
