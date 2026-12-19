<?php
/**
 * An order for every campaign sold, recorded when it is approved.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Order_Repository;

/**
 * Records what an approval sold: the campaign's price, currency and terms.
 *
 * **After the approval, never in its way.** Commercial_Eligibility calls it
 * from the transition's domain event rather than as one of its effects, so an
 * approval is never refused for a billing reason; a sale that cannot be
 * recorded leaves the campaign held as unrecorded, for an override.
 *
 * **The amount is the campaign's own snapshot** (`_aggr_budget_cents`, from the
 * package when it was chosen), never anything a request supplied.
 *
 * **Off until billing is.** With the billing module off, approval records
 * nothing, which is every site until P19 lets a publisher turn it on.
 *
 * Approving the same campaign again keeps its open order if the sale is
 * unchanged, voids and replaces it if the price or currency moved, and voids
 * it if there is no longer anything to bill. An
 * order already invoiced is never replaced here: changing what was billed is a
 * provider action (credit note) and a P20 workflow.
 *
 * **One already paid for is not sold again.** A campaign submitted with a
 * prepaid code gets no order and no invoice: the publisher has the money, and
 * the code is the record of it.
 *
 * **A campaign that never ran owes nothing.** When one ends or is cancelled
 * without ever having gone live, its unpaid order is voided. A paid one is
 * left for staff to refund and recorded so they can find it.
 */
final class Orders {

	/**
	 * Constructor.
	 *
	 * @param Order_Repository         $orders    Order persistence.
	 * @param Campaign_Repository      $campaigns Campaign persistence.
	 * @param Commercial_Accounts      $accounts  Billing terms.
	 * @param Settings                 $settings  The billing switch.
	 * @param Audit_Repository         $audit     Audit persistence.
	 * @param Invoices                 $invoices  Issues each order's invoice.
	 * @param Make_Good_Repository     $make_goods Which campaigns are owed, not sold.
	 * @param Campaign_Code_Repository $codes  Which campaigns were paid for already.
	 */
	public function __construct(
		private readonly Order_Repository $orders,
		private readonly Campaign_Repository $campaigns,
		private readonly Commercial_Accounts $accounts,
		private readonly Settings $settings,
		private readonly Audit_Repository $audit,
		private readonly Invoices $invoices,
		private readonly Make_Good_Repository $make_goods,
		private readonly Campaign_Code_Repository $codes
	) {
	}

	/**
	 * Whether a campaign has something to bill: a price, a currency and an owner.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function billed( int $campaign_id ): bool {
		return null !== $this->sale( $campaign_id );
	}

	/**
	 * Records the sale an approval made, or keeps the one already recorded.
	 *
	 * @param int $campaign_id Campaign.
	 * @return int The open order's id, or 0 when nothing is billed.
	 */
	public function record_sale( int $campaign_id ): int {
		if ( ! $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) ) {
			return 0;
		}

		// Not recorded rather than guessed: an order here could invoice
		// somebody who has paid. The campaign stays held as unrecorded.
		$prepaid = $this->codes->is_prepaid( $campaign_id );

		if ( is_wp_error( $prepaid ) ) {
			$this->record( 'order.not_recorded', 'Whether the campaign was already paid for could not be read, so no sale was recorded.', 0, $this->campaigns->org_id( $campaign_id ), $campaign_id, Audit_Event::OUTCOME_FAILED );

			return 0;
		}

		$sale = $prepaid ? null : $this->sale( $campaign_id );

		if ( null === $sale ) {
			$this->void_unsold( $campaign_id );

			return 0;
		}

		[ 'amount' => $amount, 'currency' => $currency, 'org_id' => $org_id ] = $sale;

		$open = $this->orders->open_for_campaign( $campaign_id );

		if ( null !== $open ) {
			if ( $open['amount_minor'] === $amount && $open['currency'] === $currency ) {
				// Recorded before invoices existed, it has none yet; queueing
				// one that has is a no-op.
				if ( Order_Repository::OPEN === $open['state'] ) {
					$this->invoices->queue( $open['id'] );
				}

				return $open['id'];
			}

			if ( Order_Repository::OPEN !== $open['state'] || ! $this->orders->void_open( $open['id'] ) ) {
				$this->record( 'order.reapproved_after_billing', 'A campaign was approved again after it was invoiced; the order was left as billed.', $open['id'], $org_id, $campaign_id );

				return $open['id'];
			}

			$this->record( 'order.voided', 'The sale changed on re-approval; the open order was voided and replaced.', $open['id'], $org_id, $campaign_id );
		}

		$terms = $this->accounts->terms_for( $org_id );
		$id    = $this->orders->create(
			array(
				'org_id'       => $org_id,
				'campaign_id'  => $campaign_id,
				'currency'     => $currency,
				'amount_minor' => $amount,
				'terms'        => $terms['terms'],
				'net_days'     => $terms['net_days'],
				'created_by'   => get_current_user_id(),
			)
		);

		if ( 0 === $id ) {
			// A racing approval recorded it first.
			return $this->orders->open_for_campaign( $campaign_id )['id'] ?? 0;
		}

		$this->record( 'order.created', 'Approval recorded a sale.', $id, $org_id, $campaign_id );
		$this->invoices->queue( $id );

		return $id;
	}

	/**
	 * Settles the order of a campaign that ended or was cancelled.
	 *
	 * Only one that never went live: a campaign that ran, under invoice terms,
	 * a release or before billing was on, still owes what it was sold for.
	 * Runs whether billing is on or not, so an order left from when it was on
	 * is not invoiced later for a campaign that never ran.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function settle_unrun( int $campaign_id ): void {
		if ( $this->campaigns->first_live_at( $campaign_id ) > 0 ) {
			return;
		}

		$order = $this->orders->open_for_campaign( $campaign_id );

		if ( null === $order ) {
			return;
		}

		if ( Order_Repository::PAID === $order['state'] ) {
			$this->record( 'order.paid_unrun', 'A paid campaign ended without running; the order is left for a refund decision.', $order['id'], $order['org_id'], $campaign_id );

			return;
		}

		if ( Order_Repository::OPEN === $order['state'] && $this->orders->void_open( $order['id'] ) ) {
			$this->invoices->void_for_order( $order['id'] );
			$this->record( 'order.voided', 'The campaign ended without running; its unpaid order was voided.', $order['id'], $order['org_id'], $campaign_id );
			$this->void_changes( $campaign_id, $order['org_id'] );

			return;
		}

		// Invoiced: void it in Stripe first; an order whose invoice is still
		// payable there stays as it is, and the failure is audited.
		if ( Order_Repository::INVOICED === $order['state'] && $this->invoices->void_for_order( $order['id'] ) && $this->orders->transition( $order['id'], Order_Repository::INVOICED, Order_Repository::VOID ) ) {
			$this->record( 'order.voided', 'The campaign ended without running; its invoice and order were voided.', $order['id'], $order['org_id'], $campaign_id );
			$this->void_changes( $campaign_id, $order['org_id'] );
		}
	}

	/**
	 * Voids what a never-run campaign's package changes still had to settle:
	 * an upgrade not yet paid, a downgrade credit not yet given. One already
	 * paid or credited is left as it is, with the sale's records.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $org_id      Its organization.
	 */
	private function void_changes( int $campaign_id, int $org_id ): void {
		foreach ( $this->orders->changes_for( $campaign_id ) as $change ) {
			$voided = false;

			if ( Order_Repository::OPEN === $change['state'] && $this->orders->void_open( $change['id'] ) ) {
				// An upgrade queued but not yet issued: cancel its Stripe draft.
				$this->invoices->void_for_order( $change['id'] );
				$voided = true;
			} elseif ( Order_Repository::INVOICED === $change['state'] ) {
				$voided = $this->invoices->void_for_order( $change['id'] ) && $this->orders->transition( $change['id'], Order_Repository::INVOICED, Order_Repository::VOID );
			}

			if ( $voided ) {
				$this->record( 'order.voided', 'The campaign ended without running; a package change it had not settled was voided.', $change['id'], $org_id, $campaign_id );
			}
		}
	}

	/**
	 * Voids the open order of a campaign re-approved with nothing to bill.
	 *
	 * Left open, it would hold the campaign for payment of a sale that no
	 * longer exists. One already invoiced is left as billed, as on any
	 * re-approval.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function void_unsold( int $campaign_id ): void {
		$open = $this->orders->open_for_campaign( $campaign_id );

		if ( null === $open ) {
			return;
		}

		if ( Order_Repository::OPEN !== $open['state'] || ! $this->orders->void_open( $open['id'] ) ) {
			$this->record( 'order.reapproved_after_billing', 'A campaign was approved again after it was invoiced; the order was left as billed.', $open['id'], $open['org_id'], $campaign_id );

			return;
		}

		$this->record( 'order.voided', 'Nothing is billed on re-approval; the open order was voided.', $open['id'], $open['org_id'], $campaign_id );
	}

	/**
	 * What a campaign sells for, or null when there is nothing to bill.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{amount: int, currency: string, org_id: int}|null
	 */
	private function sale( int $campaign_id ): ?array {
		$amount   = $this->campaigns->budget_cents( $campaign_id );
		$currency = strtoupper( $this->campaigns->currency( $campaign_id ) );
		$org_id   = $this->campaigns->org_id( $campaign_id );

		// A free campaign, or one without a priced package.
		if ( $amount <= 0 || 1 !== preg_match( '/^[A-Z]{3}$/', $currency ) || $org_id <= 0 ) {
			return null;
		}

		// A make-good flight carries its source's budget, because a campaign
		// needs one, but it is delivery already owed: nothing is sold.
		if ( $this->make_goods->is_make_good( $campaign_id ) ) {
			return null;
		}

		// Paid outside the plugin. A failed read is not an answer, so it counts
		// as something to bill and the campaign is held.
		if ( true === $this->codes->is_prepaid( $campaign_id ) ) {
			return null;
		}

		return array(
			'amount'   => $amount,
			'currency' => $currency,
			'org_id'   => $org_id,
		);
	}

	/**
	 * Audits an order event, without amounts.
	 *
	 * @param string $event       Event name.
	 * @param string $message     Fixed summary.
	 * @param int    $order_id    Order.
	 * @param int    $org_id      Organization.
	 * @param int    $campaign_id Campaign.
	 * @param string $outcome     Audit outcome.
	 */
	private function record( string $event, string $message, int $order_id, int $org_id, int $campaign_id, string $outcome = Audit_Event::OUTCOME_OK ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: $outcome,
				// Without an order, the campaign is where staff will look.
				object_type: $order_id > 0 ? 'order' : 'campaign',
				object_id: $order_id > 0 ? $order_id : $campaign_id,
				org_id: $org_id,
				message: $message,
				context: array( 'campaign_id' => $campaign_id ),
				actor_user_id: get_current_user_id()
			)
		);
	}
}
