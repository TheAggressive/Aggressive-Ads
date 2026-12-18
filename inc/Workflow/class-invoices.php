<?php
/**
 * Issuing an order's invoice in Stripe.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Domain\Ledger_Postings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use WP_Error;

/**
 * Turns a queued invoice into a finalised Stripe invoice the advertiser pays.
 *
 * **Never in the approval's way.** Approving a campaign queues its invoice and
 * schedules the worker; nothing in the reviewer's request waits on Stripe.
 *
 * **Resumable, step by step.** Customer, draft, line, finalise, email. Each
 * step's Stripe id is recorded before the next is taken and each write carries
 * an idempotency key derived from the local invoice, so a run cut off midway
 * resumes where it stopped and never adds a second line or a second invoice.
 * The key carries a generation that moves on after Stripe gave a definite
 * answer (a refusal or a 5xx, which Stripe keeps for 24 hours under that key),
 * so a retry after the cause is fixed is not handed the old error; after a
 * timeout the outcome is unknown, so the same key is sent again and Stripe
 * returns what it did the first time.
 *
 * **Retried with backoff** — 5 minutes, 30 minutes, 2 hours, then daily — and
 * each failure keeps its error code for the staff screen. A prepay campaign
 * stays held all the while, which is the safe way to wait.
 *
 * **Only an open order is invoiced.** One voided meanwhile (re-approved at a
 * new price, or ended without running) has its invoice cancelled, and its
 * Stripe draft deleted if it got that far.
 */
final class Invoices implements Service {

	/** The worker's cron hook. */
	public const HOOK = 'aggr_issue_invoices';

	/** Invoices issued per run. */
	public const BATCH = 10;

	/** Option holding this site's stable id, as Stripe sees it. */
	public const SITE_OPTION = 'aggr_stripe_site_id';

	/**
	 * Failures that were Stripe's definite answer, after which a retry needs a
	 * new idempotency key. A timeout is not among them: Stripe may have done
	 * the work, and the same key is what returns it.
	 */
	private const ROTATE_ON = array( 'aggr_stripe_rejected', 'aggr_stripe_unauthorized', 'aggr_stripe_forbidden', 'aggr_stripe_unavailable' );

	/** Seconds before each retry, by attempts made; the last repeats. */
	public const BACKOFF = array( 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, DAY_IN_SECONDS );

	/**
	 * Currencies the plugin bills in Stripe: those it offers, each of which
	 * Stripe takes in the same minor unit as `Core\Currency`. A code added to
	 * the offer is refused here by name until it is checked and listed.
	 */
	public const STRIPE_CURRENCIES = array( 'USD', 'EUR', 'GBP', 'CAD', 'AUD', 'NZD', 'JPY', 'CNY', 'INR', 'CHF', 'SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'MXN', 'BRL', 'ZAR', 'SGD', 'HKD', 'AED', 'ILS', 'KRW', 'TRY' );

	/**
	 * Constructor.
	 *
	 * @param Invoice_Repository            $invoices  Invoice persistence.
	 * @param Order_Repository              $orders    Order persistence.
	 * @param Commercial_Account_Repository $accounts  Stripe customers.
	 * @param Org_Repository                $orgs      Organization names and owners.
	 * @param Campaign_Repository           $campaigns Campaign titles.
	 * @param Stripe_Client                 $stripe    Stripe's API.
	 * @param Ledger                        $ledger    The commercial ledger.
	 * @param Settings                      $settings  The billing switch.
	 * @param Audit_Repository              $audit     Audit persistence.
	 * @param Money_Movement_Repository     $movements Credits already taken off an invoice.
	 */
	public function __construct(
		private readonly Invoice_Repository $invoices,
		private readonly Order_Repository $orders,
		private readonly Commercial_Account_Repository $accounts,
		private readonly Org_Repository $orgs,
		private readonly Campaign_Repository $campaigns,
		private readonly Stripe_Client $stripe,
		private readonly Ledger $ledger,
		private readonly Settings $settings,
		private readonly Audit_Repository $audit,
		private readonly Money_Movement_Repository $movements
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

	/**
	 * Queues an order's invoice and asks the worker to run now.
	 *
	 * @param int $order_id Order, just recorded.
	 */
	public function queue( int $order_id ): void {
		$order = $this->orders->find( $order_id );

		if ( null === $order || Order_Repository::OPEN !== $order['state'] ) {
			return;
		}

		$queued = $this->invoices->queue( $order_id, $order['org_id'], $order['campaign_id'], $order['currency'], $order['amount_minor'] );

		if ( ! $queued && null === $this->invoices->for_order( $order_id ) ) {
			$this->audit->insert( new Audit_Event( event: 'invoice.queue_failed', outcome: Audit_Event::OUTCOME_FAILED, object_type: 'order', object_id: $order_id, org_id: $order['org_id'], message: 'The invoice could not be queued and will be retried.' ) );
		}

		wp_schedule_single_event( time(), self::HOOK );
	}

	/** Issues every invoice whose attempt is due, a batch at a time. */
	public function run(): void {
		if ( ! $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) ) {
			return;
		}

		$missing = $this->invoices->missing_orders( self::BATCH );

		foreach ( $missing ?? array() as $order_id ) {
			$this->queue( $order_id );
		}

		foreach ( $this->invoices->due( self::BATCH ) as $id ) {
			$this->issue( $id );
		}
	}

	/**
	 * Takes a pending invoice as far as it will go.
	 *
	 * @param int $id Invoice.
	 * @return bool Whether it was issued by this call.
	 */
	public function issue( int $id ): bool {
		if ( ! $this->invoices->claim_projection_lock( $id ) ) {
			return false;
		}

		try {
			return $this->issue_locked( $id );
		} finally {
			$this->invoices->release_projection_lock( $id );
		}
	}

	/**
	 * Issues an invoice while serializing other provider reads and mutations.
	 *
	 * @param int $id Local invoice.
	 */
	private function issue_locked( int $id ): bool {
		$invoice = $this->invoices->find( $id );

		if ( null === $invoice || Invoice_Repository::PENDING !== $invoice['state'] ) {
			return false;
		}

		$order = $this->orders->find( $invoice['order_id'] );

		if ( null === $order || Order_Repository::OPEN !== $order['state'] ) {
			$this->cancel( $invoice );

			return false;
		}

		if ( ! in_array( $invoice['currency'], self::STRIPE_CURRENCIES, true ) ) {
			return $this->fail( $invoice, new WP_Error( 'aggr_stripe_currency' ) );
		}

		$customer = $this->customer( $order['org_id'], $invoice );

		if ( is_wp_error( $customer ) ) {
			return $this->fail( $invoice, $customer );
		}

		$draft = $this->draft( $invoice, $order, $customer );

		if ( is_wp_error( $draft ) ) {
			return $this->fail( $invoice, $draft );
		}

		$final = $this->finalise( $invoice, $draft );

		if ( is_wp_error( $final ) ) {
			return $this->fail( $invoice, $final );
		}

		$total  = (int) ( $final['total'] ?? $invoice['total_minor'] );
		$posted = $this->ledger->post( Ledger_Postings::invoice_finalised( (int) $order['org_id'], (string) $invoice['currency'], $total, $draft ) );

		if ( is_wp_error( $posted ) ) {
			return $this->fail( $invoice, $posted );
		}

		$recorded = $this->invoices->record_issued(
			$id,
			array(
				'number'     => is_string( $final['number'] ?? null ) ? $final['number'] : '',
				'hosted_url' => is_string( $final['hosted_invoice_url'] ?? null ) ? $final['hosted_invoice_url'] : '',
				'total'      => (int) ( $final['total'] ?? $invoice['total_minor'] ),
				'amount_due' => (int) ( $final['amount_due'] ?? $invoice['amount_due_minor'] ),
				'due_at'     => (int) ( $final['due_date'] ?? time() ),
				'updated_at' => time(),
			)
		);

		if ( ! $recorded ) {
			// Cancelled while Stripe was finalising: what was issued is owed by nobody.
			if ( Invoice_Repository::CANCELLED === ( $this->invoices->find( $id )['state'] ?? '' ) && 'open' === ( $final['status'] ?? '' ) ) {
				$this->stripe->request( 'POST', 'invoices/' . rawurlencode( $draft ) . '/void', array(), self::key( $invoice, 'void' ) );
			}

			return false;
		}

		$payable = 'paid' !== ( $final['status'] ?? '' );

		return $this->issued( $invoice, $order, $draft, $payable );
	}

	/**
	 * Voids an order's invoice, for an order that will not be paid.
	 *
	 * @param int $order_id Order.
	 * @return bool Whether nothing is left to collect on it: never issued, or
	 *              voided in Stripe now or before.
	 */
	public function void_for_order( int $order_id ): bool {
		$invoice = $this->invoices->for_order( $order_id );

		if ( null === $invoice ) {
			return true;
		}

		$locked_id = $invoice['id'];

		if ( ! $this->invoices->claim_projection_lock( $locked_id ) ) {
			return false;
		}

		try {
			$invoice = $this->invoices->find( $invoice['id'] );

			return match ( $invoice['state'] ?? '' ) {
				Invoice_Repository::PENDING   => $this->cancel( $invoice ),
				Invoice_Repository::CANCELLED => true,
				Invoice_Repository::OPEN, Invoice_Repository::VOID => $this->void_issued( $invoice ),
				default => false,
			};
		} finally {
			$this->invoices->release_projection_lock( $locked_id );
		}
	}

	/**
	 * A stored invoice link, passed on only when it is Stripe's own https page,
	 * so no value in that column can become a link somewhere else.
	 *
	 * @param string $url The stored link.
	 * @return string The link, or ''.
	 */
	public static function stripe_url( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		return str_starts_with( $url, 'https://' ) && ( 'stripe.com' === $host || str_ends_with( $host, '.stripe.com' ) ) ? $url : '';
	}

	/**
	 * A campaign's current invoice, as a screen may show it.
	 *
	 * The link is passed on only when it is Stripe's own https page, so no
	 * value in that column can become a link somewhere else.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{state: string, number: string, due_at: int, url: string, attempts: int, next_attempt_at: int, error: string}|null
	 */
	public function for_campaign( int $campaign_id ): ?array {
		$order   = $this->orders->open_for_campaign( $campaign_id );
		$invoice = null === $order ? null : $this->invoices->for_order( $order['id'] );

		if ( null === $invoice ) {
			return null;
		}

		return array(
			'state'           => $invoice['state'],
			'number'          => $invoice['number'],
			'due_at'          => $invoice['due_at'],
			'url'             => self::stripe_url( $invoice['hosted_url'] ),
			'attempts'        => $invoice['attempts'],
			'next_attempt_at' => $invoice['next_attempt_at'],
			'error'           => $invoice['last_error_code'],
		);
	}

	/**
	 * The organization's Stripe customer, created the first time.
	 *
	 * A recorded customer is checked first: one the current key cannot see —
	 * deleted in Stripe, or made under another account or mode before the key
	 * was changed — is replaced rather than named on every invoice to come.
	 *
	 * @param int                  $org_id  Organization.
	 * @param array<string, mixed> $invoice The invoice it is for, which keys the request.
	 * @return string|WP_Error Customer id.
	 */
	private function customer( int $org_id, array $invoice ): string|WP_Error {
		$known = $this->accounts->find( $org_id )['provider_customer'] ?? '';

		if ( '' !== $known ) {
			$found = $this->stripe->request( 'GET', 'customers/' . rawurlencode( $known ) );

			if ( ! is_wp_error( $found ) && empty( $found['deleted'] ) ) {
				return $known;
			}

			if ( is_wp_error( $found ) && 404 !== ( $found->get_error_data()['stripe_status'] ?? 0 ) ) {
				return $found;
			}
		}

		$owner  = get_userdata( $this->orgs->owner_user_id( $org_id ) );
		$params = array(
			'name'     => $this->orgs->name( $org_id ),
			'metadata' => array(
				'aggr_org_id' => (string) $org_id,
				'aggr_site'   => self::site_key(),
			),
		);

		if ( false !== $owner && is_email( $owner->user_email ) ) {
			$params['email'] = $owner->user_email;
		}

		$created = $this->stripe->request( 'POST', 'customers', $params, self::key( $invoice, 'customer-' . $org_id ) );

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		$id       = (string) ( $created['id'] ?? '' );
		$recorded = '' === $known ? $this->accounts->record_customer( $org_id, $id ) : $this->accounts->replace_customer( $org_id, $known, $id );

		return '' === $recorded ? new WP_Error( 'aggr_customer_not_recorded' ) : $recorded;
	}

	/**
	 * The invoice's Stripe draft with its one line, made if not made yet.
	 *
	 * @param array<string, mixed> $invoice  The local invoice.
	 * @param array<string, mixed> $order    Its order.
	 * @param string               $customer Stripe customer.
	 * @return string|WP_Error Stripe invoice id.
	 */
	private function draft( array $invoice, array $order, string $customer ): string|WP_Error {
		$draft    = (string) $invoice['provider_invoice'];
		$currency = strtolower( (string) $invoice['currency'] );
		$title    = $this->campaigns->title( (int) $order['campaign_id'] );

		if ( Order_Repository::KIND_CHARGE === ( $order['kind'] ?? Order_Repository::KIND_SALE ) ) {
			/* translators: %s: campaign title. Shown on the advertiser's Stripe invoice. */
			$title = sprintf( __( 'Package change: %s', 'aggressive-ads' ), $title );
		}

		$metadata = array(
			'aggr_invoice_id'  => (string) $invoice['id'],
			'aggr_order_id'    => (string) $order['id'],
			'aggr_campaign_id' => (string) $order['campaign_id'],
			'aggr_site'        => self::site_key(),
		);

		if ( '' === $draft ) {
			$created = $this->stripe->request(
				'POST',
				'invoices',
				array(
					'customer'          => $customer,
					'currency'          => $currency,
					'collection_method' => 'send_invoice',
					// Prepay is due on receipt; the campaign waits for it either way.
					'days_until_due'    => Billing_Terms::INVOICE === $order['terms'] ? max( 1, (int) $order['net_days'] ) : 1,
					'auto_advance'      => 'false',
					'description'       => $title,
					'metadata'          => $metadata,
				),
				self::key( $invoice, 'create' )
			);

			if ( is_wp_error( $created ) ) {
				return $created;
			}

			$draft = (string) ( $created['id'] ?? '' );

			if ( '' === $draft || ! $this->invoices->record_step( (int) $invoice['id'], 'provider_invoice', $draft ) ) {
				return new WP_Error( 'aggr_invoice_not_recorded' );
			}
		}

		if ( '' === $invoice['provider_item'] ) {
			$item = $this->stripe->request(
				'POST',
				'invoiceitems',
				array(
					'customer'    => $customer,
					'invoice'     => $draft,
					'amount'      => (int) $invoice['total_minor'],
					'currency'    => $currency,
					'description' => $title,
					'metadata'    => $metadata,
				),
				self::key( $invoice, 'item' )
			);

			if ( is_wp_error( $item ) ) {
				return $item;
			}

			if ( ! $this->invoices->record_step( (int) $invoice['id'], 'provider_item', (string) ( $item['id'] ?? '' ) ) ) {
				return new WP_Error( 'aggr_invoice_not_recorded' );
			}
		}

		return $draft;
	}

	/**
	 * Finalises the draft, or finds it already finalised.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param string               $draft   Stripe invoice id.
	 * @return array<string, mixed>|WP_Error Stripe's invoice.
	 */
	private function finalise( array $invoice, string $draft ): array|WP_Error {
		$final = $this->stripe->request( 'POST', 'invoices/' . rawurlencode( $draft ) . '/finalize', array( 'auto_advance' => 'false' ), self::key( $invoice, 'finalize' ) );

		if ( is_wp_error( $final ) ) {
			// Finalised by an earlier run whose answer was lost: Stripe refuses
			// a second finalise, and the invoice itself says where it got to.
			$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $draft ) );

			if ( is_wp_error( $current ) || 'draft' === ( $current['status'] ?? 'draft' ) ) {
				return $final;
			}

			$final = $current;
		}

		return in_array( $final['status'] ?? '', array( 'open', 'paid' ), true ) ? $final : new WP_Error( 'aggr_invoice_unexpected_state' );
	}

	/**
	 * Everything that follows an invoice being issued: the order, the ledger,
	 * the audit and Stripe's email.
	 *
	 * @param array<string, mixed> $invoice    The local invoice.
	 * @param array<string, mixed> $order      Its order.
	 * @param string               $draft      Stripe invoice id.
	 * @param bool                 $payable    Whether anything is left to pay:
	 *                                         not when credit covered it all.
	 */
	private function issued( array $invoice, array $order, string $draft, bool $payable ): bool {
		if ( ! $this->orders->transition( (int) $order['id'], Order_Repository::OPEN, Order_Repository::INVOICED ) ) {
			$now = $this->orders->find( (int) $order['id'] )['state'] ?? '';

			// Voided while Stripe was finalising: nothing is owed after all.
			// Paid first (a payment event can land before this): carry on.
			if ( Order_Repository::VOID === $now ) {
				return $this->void_issued( $this->invoices->find( (int) $invoice['id'] ) ?? $invoice );
			}

			if ( ! in_array( $now, array( Order_Repository::PAID, Order_Repository::INVOICED ), true ) ) {
				$this->record( 'invoice.order_projection_failed', 'The issued invoice is awaiting local order reconciliation.', $invoice, array(), Audit_Event::OUTCOME_FAILED );

				return false;
			}
		}

		$this->record( 'invoice.issued', 'An invoice was issued in Stripe.', $invoice, array( 'provider_invoice' => $draft ) );

		if ( ! $payable ) {
			// Account credit paid it in full; Stripe's paid event releases it.
			return true;
		}

		$sent = $this->stripe->request( 'POST', 'invoices/' . rawurlencode( $draft ) . '/send', array(), self::key( $invoice, 'send' ) );

		if ( is_wp_error( $sent ) ) {
			$this->record( 'invoice.not_emailed', 'Stripe did not email the invoice; its link is on the campaign.', $invoice, array( 'code' => $sent->get_error_code() ), Audit_Event::OUTCOME_FAILED );

			return true;
		}

		$this->invoices->record_emailed( (int) $invoice['id'] );

		return true;
	}

	/**
	 * Voids an issued invoice in Stripe and reverses its posting.
	 *
	 * @param array<string, mixed> $invoice The local invoice, open.
	 */
	private function void_issued( array $invoice ): bool {
		$draft   = (string) $invoice['provider_invoice'];
		$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $draft ) );

		if ( is_wp_error( $current ) || ( $current['metadata']['aggr_site'] ?? '' ) !== self::site_key() ) {
			return false;
		}

		$voided = 'void' === ( $current['status'] ?? '' ) ? $current : $this->stripe->request( 'POST', 'invoices/' . rawurlencode( $draft ) . '/void', array(), self::key( $invoice, 'void' ) );

		if ( is_wp_error( $voided ) ) {
			$this->record( 'invoice.void_failed', 'An invoice that is no longer owed could not be voided in Stripe.', $invoice, array( 'code' => $voided->get_error_code() ), Audit_Event::OUTCOME_FAILED );

			return false;
		}

		if ( 'void' !== ( $voided['status'] ?? '' ) || ( $voided['id'] ?? '' ) !== $draft ) {
			return false;
		}

		$finalised = $this->ledger->post( Ledger_Postings::invoice_finalised( (int) $invoice['org_id'], (string) $invoice['currency'], (int) $invoice['total_minor'], $draft ) );
		$credited  = $this->movements->credited( (int) $invoice['id'] );

		if ( is_wp_error( $finalised ) || null === $credited || (int) ( $voided['pre_payment_credit_notes_amount'] ?? 0 ) !== $credited ) {
			return false;
		}

		$amount = (int) $invoice['total_minor'] - $credited;

		if ( $amount < 0 || ( $amount > 0 && is_wp_error( $this->ledger->post( Ledger_Postings::invoice_voided( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, $draft ) ) ) ) ) {
			return false;
		}

		if ( Invoice_Repository::VOID === $invoice['state'] ) {
			return true;
		}

		if ( ! $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::OPEN ), Invoice_Repository::VOID ) ) {
			return false;
		}

		$this->record( 'invoice.voided', 'An invoice that is no longer owed was voided in Stripe.', $invoice, array( 'provider_invoice' => $draft ) );

		return true;
	}

	/**
	 * Cancels an invoice never recorded as issued, deleting its Stripe draft.
	 *
	 * Stripe deletes only drafts. One finalised meanwhile (the worker was
	 * part-way through) is voided instead, so nothing payable is left behind;
	 * if that cannot be done now, the invoice stays pending and the worker
	 * tries again, rather than marking it cancelled over a live invoice.
	 *
	 * @param array<string, mixed> $invoice The local invoice, pending.
	 * @return bool Whether nothing is left to collect on it.
	 */
	private function cancel( array $invoice ): bool {
		$draft = (string) $invoice['provider_invoice'];
		$how   = array();

		if ( '' !== $draft && is_wp_error( $this->stripe->request( 'DELETE', 'invoices/' . rawurlencode( $draft ) ) ) ) {
			$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $draft ) );

			if ( is_wp_error( $current ) ) {
				return $this->fail( $invoice, $current );
			}

			$status = (string) ( $current['status'] ?? '' );

			if ( 'draft' === $status ) {
				return $this->fail( $invoice, new WP_Error( 'aggr_invoice_draft_not_deleted' ) );
			}

			if ( in_array( $status, array( 'open', 'uncollectible' ), true ) ) {
				$voided = $this->stripe->request( 'POST', 'invoices/' . rawurlencode( $draft ) . '/void', array(), self::key( $invoice, 'void' ) );

				if ( is_wp_error( $voided ) ) {
					return $this->fail( $invoice, $voided );
				}

				$how = array( 'voided_in_stripe' => true );
			}

			if ( 'paid' === $status ) {
				// Paid in the moment its order was voided: the money is real.
				$this->record( 'invoice.paid_after_void', 'An invoice was paid in Stripe as its order was voided; refund it there.', $invoice, array( 'provider_invoice' => $draft ), Audit_Event::OUTCOME_FAILED );
			}
		}

		if ( $this->invoices->transition( (int) $invoice['id'], array( Invoice_Repository::PENDING ), Invoice_Repository::CANCELLED ) ) {
			$this->record( 'invoice.cancelled', 'An invoice was cancelled before it was issued: its order was voided.', $invoice, $how );
		}

		return true;
	}

	/**
	 * Records a failed attempt and schedules the next.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param WP_Error             $error   Why.
	 */
	private function fail( array $invoice, WP_Error $error ): bool {
		$attempts = (int) $invoice['attempts'];
		$next     = time() + self::BACKOFF[ min( $attempts, count( self::BACKOFF ) - 1 ) ];

		$this->invoices->record_failure( (int) $invoice['id'], $next, (string) $error->get_error_code(), in_array( $error->get_error_code(), self::ROTATE_ON, true ) );

		if ( $next - time() < DAY_IN_SECONDS ) {
			wp_schedule_single_event( $next, self::HOOK );
		}

		$this->record(
			'invoice.issue_failed',
			'An invoice could not be issued in Stripe yet; it will be retried.',
			$invoice,
			array(
				'code'    => $error->get_error_code(),
				'attempt' => $attempts + 1,
			),
			Audit_Event::OUTCOME_FAILED
		);

		return false;
	}

	/**
	 * Audits an invoice event: ids and codes, never an amount, an email or a link.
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
					'order_id'    => (int) $invoice['order_id'],
					'campaign_id' => (int) $invoice['campaign_id'],
				) + $context
			)
		);
	}

	/**
	 * An idempotency key for one step of one invoice, in its current
	 * generation, on this site.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param string               $step    The step.
	 */
	private static function key( array $invoice, string $step ): string {
		return 'aggr-' . self::site_key() . '-invoice-' . $invoice['id'] . '-g' . (int) $invoice['key_generation'] . '-' . $step;
	}

	/**
	 * This site, as Stripe sees it in idempotency keys and metadata.
	 *
	 * Generated once and kept, not derived from the address: moving the site
	 * to another domain must not make Stripe's events about its invoices look
	 * like another site's. A copy of the database carries the same id, which
	 * is one more reason a staging copy must never hold production's keys
	 * (stored keys are sealed with the site's salts, so on a copy with its own
	 * they do not open).
	 */
	public static function site_key(): string {
		$stored = get_option( self::SITE_OPTION, '' );

		if ( is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $stored ) ) {
			return $stored;
		}

		$fresh = bin2hex( random_bytes( 8 ) );

		// A racing request may have added it first; the stored one wins.
		if ( ! add_option( self::SITE_OPTION, $fresh, '', false ) ) {
			$stored = get_option( self::SITE_OPTION, '' );

			if ( is_string( $stored ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $stored ) ) {
				return $stored;
			}

			update_option( self::SITE_OPTION, $fresh, false );
		}

		return $fresh;
	}
}
