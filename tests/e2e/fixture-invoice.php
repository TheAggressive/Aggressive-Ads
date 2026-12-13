<?php
/**
 * An invoice recorded the way Stripe's answers would record it, for the
 * Billing screen's browser tests.
 *
 * No Stripe: the sale is recorded with billing switched on, then the invoice
 * is recorded as issued (and, when asked, paid) the way the issuing worker
 * and the webhook would. The actions on the screen then reach Stripe, which
 * the test site is not connected to, and must say so.
 *
 * Billing is put back as it was found, so seeding never leaves other specs'
 * campaigns waiting for payment. The invoice stays, which keeps the Billing
 * screen in the sidebar.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Workflow\Billing_Switch;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;

require_once __DIR__ . '/fixture-campaign.php';

if ( ! function_exists( 'aggr_e2e_invoice' ) ) {
	/**
	 * Sells a fresh campaign and records its invoice issued.
	 *
	 * @param string $slug   Campaign post name; an earlier one is deleted.
	 * @param string $title  Campaign title.
	 * @param string $number Invoice number shown on the screen.
	 * @param bool   $paid   Whether to record it paid in full.
	 * @param int    $due_at Due date, Unix time.
	 * @param int    $org_id The organization sold to; 0 for the first one.
	 * @return int The local invoice id, or 0 when it could not be recorded.
	 */
	function aggr_e2e_invoice( string $slug, string $title, string $number, bool $paid, int $due_at, int $org_id = 0 ): int {
		aggr_e2e_delete_campaign( $slug );

		$org   = $org_id > 0 ? array( $org_id ) : get_posts(
			array(
				'post_type'      => Post_Types::ORGANIZATION,
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		$admin = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);

		if ( array() === $org || array() === $admin ) {
			return 0;
		}

		$c = Plugin::instance()->container();

		wp_set_current_user( (int) $admin[0] );

		$was_on = $c->get( Settings::class )->module_enabled( Settings_Schema::MODULE_BILLING );

		if ( is_wp_error( $c->get( Billing_Switch::class )->set( true ) ) ) {
			return 0;
		}

		try {
			$campaign_id = wp_insert_post(
				array(
					'post_type'   => Post_Types::CAMPAIGN,
					'post_status' => Post_Statuses::APPROVED,
					'post_title'  => $title,
					'post_name'   => $slug,
				)
			);

			if ( ! is_int( $campaign_id ) || $campaign_id <= 0 ) {
				return 0;
			}

			update_post_meta( $campaign_id, Campaign_Repository::META_ORG_ID, (int) $org[0] );
			update_post_meta( $campaign_id, Campaign_Repository::META_BUDGET_CENTS, 45000 );
			update_post_meta( $campaign_id, Campaign_Repository::META_CURRENCY, 'USD' );

			$c->get( Commercial_Eligibility::class )->on_transition( $campaign_id, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

			$order = $c->get( Order_Repository::class )->open_for_campaign( $campaign_id );

			if ( null === $order ) {
				return 0;
			}

			$invoices = $c->get( Invoice_Repository::class );

			if ( null === $invoices->for_order( $order['id'] ) ) {
				$c->get( Invoices::class )->queue( $order['id'] );
			}

			$invoice = $invoices->for_order( $order['id'] );

			if ( null === $invoice ) {
				return 0;
			}

			wp_clear_scheduled_hook( Invoices::HOOK );

			$invoices->record_issued(
				$invoice['id'],
				array(
					'number'     => $number,
					'hosted_url' => 'https://invoice.stripe.com/i/e2e',
					'total'      => 45000,
					'amount_due' => 45000,
					'due_at'     => $due_at,
					'updated_at' => time(),
				)
			);

			if ( $paid ) {
				$invoices->record_paid( $invoice['id'], 45000 );
			}

			$expected = $paid ? Invoice_Repository::PAID : Invoice_Repository::OPEN;

			$stored = $invoices->find( $invoice['id'] );

			return null !== $stored && $expected === $stored['state'] ? (int) $invoice['id'] : 0;
		} finally {
			if ( ! $was_on ) {
				$c->get( Billing_Switch::class )->set( false );
			}
		}
	}
}
