<?php
/**
 * Settles a package change on a sold campaign.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Package_Change_Settlement;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Order_Repository;

/**
 * When staff approve an upgrade or a downgrade, the new package's value still
 * to run less the old one's still unused — each price as the advertiser was
 * shown it when the change was proposed, each on its own flight — is settled
 * (`Domain\Package_Change_Settlement`).
 *
 * **An upgrade** is an order of its own for the difference, invoiced in
 * Stripe like any sale under the organization's terms. It never holds the
 * campaign: it is already sold, and stopping a running campaign for money is
 * P20's decision, not this one.
 *
 * **A downgrade** is account credit on the sale's invoice: on its customer
 * balance once paid, off what is owed while it is not. It is recorded as an
 * order of its own first, so a credit that cannot be given yet (the sale's
 * invoice not issued, or Stripe unreachable) is given by the hourly run
 * later, once.
 *
 * Only a campaign with a recorded sale is settled; one sold before billing
 * was on, or for nothing, has no price to settle from, and is audited.
 */
final class Package_Change_Billing implements Service {

	/** Hourly run that gives credits that had to wait. */
	public const HOOK = 'aggr_settle_package_credits';

	/** Credits given per run. */
	public const BATCH = 50;

	/**
	 * Wires the workflow.
	 *
	 * @param Order_Repository    $orders    Orders.
	 * @param Invoice_Repository  $invoices  Invoices.
	 * @param Invoices            $invoicing Issues invoices.
	 * @param Credit_Notes        $credits   Credits.
	 * @param Commercial_Accounts $accounts  Billing terms.
	 * @param Campaign_Repository $campaigns Campaigns.
	 * @param Settings            $settings  Whether billing is on.
	 * @param Audit_Repository    $audit     Audit log.
	 */
	public function __construct(
		private readonly Order_Repository $orders,
		private readonly Invoice_Repository $invoices,
		private readonly Invoices $invoicing,
		private readonly Credit_Notes $credits,
		private readonly Commercial_Accounts $accounts,
		private readonly Campaign_Repository $campaigns,
		private readonly Settings $settings,
		private readonly Audit_Repository $audit
	) {
	}

	/** Listens for approved package changes and keeps the run scheduled. */
	public function init(): void {
		add_action( Campaign_Change_Manager::PACKAGE_CHANGED, array( $this, 'on_approved' ), 10, 3 );
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/** Schedules the hourly run. */
	public function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/** Removes the schedule. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Settles an approved package change.
	 *
	 * @param int                  $campaign_id Campaign, already moved to its new package.
	 * @param array<string, mixed> $prices      Both prices as proposed: from_cents,
	 *                                          from_currency, to_cents, to_currency.
	 * @param int                  $from_end    The flight's end before the change.
	 */
	public function on_approved( int $campaign_id, array $prices, int $from_end ): void {
		if ( ! $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) ) {
			return;
		}

		$sale = $this->orders->open_for_campaign( $campaign_id );

		if ( null === $sale || Order_Repository::VOID === $sale['state'] ) {
			$this->record( 'order.change_unbilled', 'A package change was approved on a campaign with no recorded sale; nothing was charged or credited.', 0, (int) $this->campaigns->org_id( $campaign_id ), $campaign_id );

			return;
		}

		$currency = (string) ( $prices['to_currency'] ?? '' );

		if ( $currency !== $sale['currency'] || ( $prices['from_currency'] ?? '' ) !== $sale['currency'] ) {
			$this->record( 'order.change_not_settled', 'A package change between currencies was approved; settle it by hand.', $sale['id'], $sale['org_id'], $campaign_id );

			return;
		}

		$settlement = Package_Change_Settlement::of(
			(int) ( $prices['from_cents'] ?? 0 ),
			(int) ( $prices['to_cents'] ?? 0 ),
			$this->campaigns->start_ts( $campaign_id ),
			$from_end,
			$this->campaigns->end_ts( $campaign_id ),
			time()
		);

		if ( null === $settlement ) {
			return;
		}

		$terms = $this->accounts->terms_for( $sale['org_id'] );
		$id    = $this->orders->create_change(
			array(
				'kind'         => Package_Change_Settlement::CHARGE === $settlement['kind'] ? Order_Repository::KIND_CHARGE : Order_Repository::KIND_CREDIT,
				'parent_id'    => $sale['id'],
				'org_id'       => $sale['org_id'],
				'campaign_id'  => $campaign_id,
				'currency'     => $currency,
				'amount_minor' => $settlement['amount'],
				'terms'        => $terms['terms'],
				'net_days'     => $terms['net_days'],
				'created_by'   => get_current_user_id(),
			)
		);

		if ( 0 === $id ) {
			$this->record( 'order.change_not_settled', 'A package change could not be recorded for billing; settle it by hand.', $sale['id'], $sale['org_id'], $campaign_id, Audit_Event::OUTCOME_FAILED );

			return;
		}

		$context = array(
			'amount_minor'     => $settlement['amount'],
			'difference_minor' => $settlement['difference'],
			'currency'         => $currency,
			'sale_order_id'    => $sale['id'],
		);

		if ( Package_Change_Settlement::CHARGE === $settlement['kind'] ) {
			$this->record( 'order.change_charged', 'An upgrade was approved; the difference is invoiced.', $id, $sale['org_id'], $campaign_id, Audit_Event::OUTCOME_OK, $context );
			$this->invoicing->queue( $id );

			return;
		}

		$this->record( 'order.change_credit_due', 'A downgrade was approved; the difference is credited to the organization.', $id, $sale['org_id'], $campaign_id, Audit_Event::OUTCOME_OK, $context );
		$this->give( $id );
	}

	/** Gives the credits that had to wait. */
	public function run(): void {
		foreach ( $this->orders->open_credits( self::BATCH ) as $id ) {
			$this->give( $id );
		}
	}

	/**
	 * Gives a downgrade's credit against its sale's invoice, once.
	 *
	 * @param int $id The credit order.
	 */
	public function give( int $id ): void {
		$order = $this->orders->find( $id );

		if ( null === $order || Order_Repository::KIND_CREDIT !== $order['kind'] || Order_Repository::OPEN !== $order['state'] ) {
			return;
		}

		$invoice = $this->invoices->for_order( $order['parent_id'] );

		// Not issued yet: there is nothing in Stripe to credit against. The
		// hourly run tries again.
		if ( null === $invoice || Invoice_Repository::PENDING === $invoice['state'] ) {
			return;
		}

		if ( ! in_array( $invoice['state'], array( Invoice_Repository::OPEN, Invoice_Repository::PAID ), true ) ) {
			// Voided, cancelled or written off: nothing is owed to credit against.
			if ( $this->orders->transition( $id, Order_Repository::OPEN, Order_Repository::VOID ) ) {
				$this->record( 'order.change_credit_void', 'A downgrade\'s credit was not given: the sale\'s invoice is no longer owed.', $id, $order['org_id'], $order['campaign_id'] );
			}

			return;
		}

		$credited = $this->credits->credit_against( $invoice, $order['amount_minor'], 'aggr-change-' . Invoices::site_key() . '-' . $id );

		if ( is_wp_error( $credited ) ) {
			// Stripe unreachable or refusing: the hourly run tries again.
			return;
		}

		$given = $credited['amount'];

		// Nothing left on the invoice to credit (already credited or refunded
		// in full), or not this site's: closed rather than retried forever.
		if ( 0 === $given ) {
			if ( $this->orders->transition( $id, Order_Repository::OPEN, Order_Repository::VOID ) ) {
				$this->record( 'order.change_credit_void', 'A downgrade\'s credit was not given: nothing was left to credit on the sale\'s invoice.', $id, $order['org_id'], $order['campaign_id'] );
			}

			return;
		}

		if ( $this->orders->transition( $id, Order_Repository::OPEN, Order_Repository::CREDITED ) ) {
			$this->record(
				'order.change_credited',
				$given < $order['amount_minor'] ? 'A downgrade was credited, less than the difference: the sale\'s invoice had less left to credit.' : 'A downgrade was credited.',
				$id,
				$order['org_id'],
				$order['campaign_id'],
				Audit_Event::OUTCOME_OK,
				array(
					'credited_minor' => $given,
					'due_minor'      => $order['amount_minor'],
				)
			);
		}
	}

	/**
	 * Audits a settlement: ids and amounts, no prices from outside the order.
	 *
	 * @param string               $event       Event name.
	 * @param string               $message     Fixed summary.
	 * @param int                  $order_id    Order, or 0.
	 * @param int                  $org_id      Organization.
	 * @param int                  $campaign_id Campaign.
	 * @param string               $outcome     Audit outcome.
	 * @param array<string, mixed> $context     Extra ids and amounts.
	 */
	private function record( string $event, string $message, int $order_id, int $org_id, int $campaign_id, string $outcome = Audit_Event::OUTCOME_OK, array $context = array() ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: $outcome,
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $org_id,
				message: $message,
				context: array( 'order_id' => $order_id ) + $context,
				actor_user_id: get_current_user_id()
			)
		);
	}
}
