<?php
/**
 * Make-good credits for under-delivered campaigns.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use WP_Error;

/**
 * Resolves a shortfall with money instead of delivery.
 *
 * The amount is computed, never typed: the undelivered share of the sale's
 * invoice total, rounded down, and never more than Stripe says is left to
 * credit on that invoice. It is issued as a P19 credit note, so the webhook,
 * ledger and daily reconciliation treat it like any other.
 *
 * Moving money is billing work, not review: this needs aggr_manage_billing,
 * which reviewers do not hold. The shortfall is claimed before Stripe is
 * called, and the Stripe request is keyed by the shortfall, so a double
 * click, a retry or two staff at once credit once.
 *
 * @phpstan-import-type Shortfall from Shortfall_Repository
 */
final class Shortfall_Credits {

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Repository      $shortfalls Shortfall rows.
	 * @param Order_Repository          $orders     The campaign's sale.
	 * @param Invoice_Repository        $invoices   The sale's invoice.
	 * @param Credit_Notes              $credits    Issues the credit in Stripe.
	 * @param Money_Movement_Repository $movements  Links the recorded credit.
	 * @param Rate_Limiter              $limiter    Bounds staff money actions.
	 * @param Audit_Repository          $audit      Audit trail.
	 */
	public function __construct(
		private readonly Shortfall_Repository $shortfalls,
		private readonly Order_Repository $orders,
		private readonly Invoice_Repository $invoices,
		private readonly Credit_Notes $credits,
		private readonly Money_Movement_Repository $movements,
		private readonly Rate_Limiter $limiter,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * What a credit would give, so staff see the amount before confirming.
	 *
	 * Reads only. Stripe may give less if the invoice has less left to
	 * credit; `credit()` reports what was actually given.
	 *
	 * @param int $shortfall_id Shortfall.
	 * @return array{amount: int, currency: string}|WP_Error
	 */
	public function quote( int $shortfall_id ): array|WP_Error {
		$assessed = $this->assess( $shortfall_id );

		return is_wp_error( $assessed )
			? $assessed
			: array(
				'amount'   => $assessed['amount'],
				'currency' => $assessed['invoice']['currency'],
			);
	}

	/**
	 * Credits the undelivered share of a shortfall's sale.
	 *
	 * @param int    $shortfall_id Shortfall.
	 * @param string $reason       Optional note for the audit log.
	 * @return array{amount: int, currency: string}|WP_Error What was credited.
	 */
	public function credit( int $shortfall_id, string $reason = '' ): array|WP_Error {
		$assessed = $this->assess( $shortfall_id );

		if ( is_wp_error( $assessed ) ) {
			return $assessed;
		}

		[ 'shortfall' => $shortfall, 'invoice' => $invoice, 'amount' => $amount ] = $assessed;

		$allowed = $this->limiter->attempt( Rate_Limiter::ACTION_BILLING_MONEY, get_current_user_id() );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$reason = mb_substr( trim( sanitize_textarea_field( $reason ) ), 0, Shortfalls::MAX_REASON );

		if ( ! $this->shortfalls->claim( $shortfall_id, Shortfall_Repository::CREDITED, get_current_user_id(), $reason, time() ) ) {
			return self::error( 'aggr_shortfall_not_open', __( 'This shortfall has already been resolved, or is not finished yet.', 'aggressive-ads' ), 409 );
		}

		$credited = $this->credits->credit_against(
			$invoice,
			$amount,
			'aggr-shortfall-' . Invoices::site_key() . '-' . $shortfall_id,
			array( 'aggr_shortfall' => (string) $shortfall_id )
		);

		if ( is_wp_error( $credited ) || $credited['amount'] < 1 ) {
			// An ambiguous Stripe response or local projection failure may already
			// have moved money. Keep the original compensation claim recoverable.
			if ( ! is_wp_error( $credited ) || in_array( $credited->get_error_code(), array( 'aggr_stripe_rejected', 'aggr_stripe_unauthorized', 'aggr_stripe_forbidden' ), true ) ) {
				$this->shortfalls->release( $shortfall_id, Shortfall_Repository::CREDITED );
			}

			$error = is_wp_error( $credited )
				? $credited
				: self::error( 'aggr_shortfall_nothing_to_credit', __( 'Nothing is left to credit on this campaign\'s invoice.', 'aggressive-ads' ), 409 );

			$this->record( 'shortfall.credit_failed', 'A shortfall credit did not complete locally.', $shortfall, Audit_Event::OUTCOME_FAILED, array( 'code' => (string) $error->get_error_code() ) );

			return $error;
		}

		$movement = $this->movements->id_of( Money_Movement_Repository::CREDIT, $credited['credit_note'] );

		if ( $movement <= 0 || ! $this->shortfalls->settle( $shortfall_id, Shortfall_Repository::CREDITED, $movement ) ) {
			return self::error( 'aggr_shortfall_credit_incomplete', __( 'Stripe recorded the credit, but local reconciliation is incomplete.', 'aggressive-ads' ), 503 );
		}

		$this->record(
			'shortfall.credited',
			$credited['amount'] < $amount
				? 'Under-delivery credited, less than the undelivered share: the invoice had less left to credit.'
				: 'Under-delivery credited.',
			$shortfall,
			Audit_Event::OUTCOME_OK,
			array(
				'invoice_id'     => $invoice['id'],
				'credit_note'    => $credited['credit_note'],
				'credited_minor' => $credited['amount'],
				'due_minor'      => $amount,
				'currency'       => $invoice['currency'],
				'reason'         => $reason,
			)
		);

		return array(
			'amount'   => $credited['amount'],
			'currency' => $invoice['currency'],
		);
	}

	/**
	 * Everything a credit needs, or why there can be none.
	 *
	 * @param int $shortfall_id Shortfall.
	 * @return array{shortfall: Shortfall, invoice: array<string, mixed>, amount: int}|WP_Error
	 */
	private function assess( int $shortfall_id ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to credit under-delivery.', 'aggressive-ads' ), 403 );
		}

		$shortfall = $this->shortfalls->find( $shortfall_id );

		if ( null === $shortfall ) {
			return self::error( 'aggr_shortfall_not_found', __( 'Under-delivery record not found.', 'aggressive-ads' ), 404 );
		}

		if ( Shortfall_Repository::UNDERDELIVERED !== $shortfall['state'] && ! ( Shortfall_Repository::CREDITED === $shortfall['state'] && 0 === $shortfall['credit_movement_id'] && $shortfall['resolved_at'] < time() - Shortfall_Repository::CLAIM_TIMEOUT ) ) {
			return self::error( 'aggr_shortfall_not_open', __( 'This shortfall has already been resolved, or is not finished yet.', 'aggressive-ads' ), 409 );
		}

		$invoice = $this->sale_invoice( $shortfall['campaign_id'] );

		if ( null === $invoice ) {
			return self::error( 'aggr_shortfall_no_invoice', __( 'This campaign has no issued invoice to credit. Make the delivery good with a free flight instead, or waive it.', 'aggressive-ads' ), 409 );
		}

		$amount = Shortfall_Rules::credit_amount( $invoice['total_minor'], $shortfall['goal'], $shortfall['delivered'] );

		if ( $amount < 1 ) {
			return self::error( 'aggr_shortfall_nothing_to_credit', __( 'Nothing is owed on this shortfall.', 'aggressive-ads' ), 409 );
		}

		return array(
			'shortfall' => $shortfall,
			'invoice'   => $invoice,
			'amount'    => $amount,
		);
	}

	/**
	 * The issued invoice for a campaign's sale.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array<string, mixed>|null An open or paid invoice, or null.
	 */
	private function sale_invoice( int $campaign_id ): ?array {
		$order = $this->orders->open_for_campaign( $campaign_id );

		if ( null === $order ) {
			return null;
		}

		$invoice = $this->invoices->for_order( $order['id'] );

		if ( null === $invoice || ! in_array( $invoice['state'], array( Invoice_Repository::OPEN, Invoice_Repository::PAID ), true ) ) {
			return null;
		}

		return $invoice;
	}

	/**
	 * Writes one audit row about a shortfall.
	 *
	 * @param string                                        $event     Event.
	 * @param string                                        $message   Message.
	 * @param array{id: int, campaign_id: int, org_id: int} $shortfall The shortfall.
	 * @param string                                        $outcome   Outcome.
	 * @param array<string, mixed>                          $context   Context.
	 */
	private function record( string $event, string $message, array $shortfall, string $outcome, array $context ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: $outcome,
				object_type: 'campaign',
				object_id: $shortfall['campaign_id'],
				org_id: $shortfall['org_id'],
				message: $message,
				context: array( 'shortfall_id' => $shortfall['id'] ) + $context,
				actor_user_id: get_current_user_id()
			)
		);
	}

	/**
	 * A REST-shaped error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
