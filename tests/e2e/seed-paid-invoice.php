<?php
/**
 * A campaign sold and paid, for the Billing screen's browser test.
 *
 * Run through `wp eval-file`. Prints the local invoice id, or 0. No Stripe:
 * the invoice is recorded as issued and paid the way the webhook would, so the
 * screen has a paid row to offer the credit action on. The action itself then
 * reaches Stripe, which this site is not connected to, and must say so.
 *
 * Billing is switched on to record the sale and put back as it was found, so
 * seeding never leaves other specs' campaigns waiting for payment. The
 * invoice stays, which keeps the Billing screen in the sidebar.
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

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-campaign.php';

$aggr_slug = 'e2e-paid-invoice';

aggr_e2e_delete_campaign( $aggr_slug );

$aggr_org   = get_posts(
	array(
		'post_type'      => Post_Types::ORGANIZATION,
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'posts_per_page' => 1,
	)
);
$aggr_admin = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);

if ( array() === $aggr_org || array() === $aggr_admin ) {
	echo '0';

	return;
}

$aggr_c = Plugin::instance()->container();

wp_set_current_user( (int) $aggr_admin[0] );

$aggr_was_on = $aggr_c->get( Settings::class )->module_enabled( Settings_Schema::MODULE_BILLING );

if ( is_wp_error( $aggr_c->get( Billing_Switch::class )->set( true ) ) ) {
	echo '0';

	return;
}

$aggr_campaign_id = wp_insert_post(
	array(
		'post_type'   => Post_Types::CAMPAIGN,
		'post_status' => Post_Statuses::APPROVED,
		'post_title'  => 'E2E paid invoice',
		'post_name'   => $aggr_slug,
	)
);

if ( ! is_int( $aggr_campaign_id ) || $aggr_campaign_id <= 0 ) {
	echo '0';

	return;
}

update_post_meta( $aggr_campaign_id, Campaign_Repository::META_ORG_ID, (int) $aggr_org[0] );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_BUDGET_CENTS, 45000 );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_CURRENCY, 'USD' );

$aggr_c->get( Commercial_Eligibility::class )->on_transition( $aggr_campaign_id, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

$aggr_order = $aggr_c->get( Order_Repository::class )->open_for_campaign( $aggr_campaign_id );

if ( null === $aggr_order ) {
	echo '0';

	return;
}

$aggr_invoices = $aggr_c->get( Invoice_Repository::class );

if ( null === $aggr_invoices->for_order( $aggr_order['id'] ) ) {
	$aggr_c->get( Invoices::class )->queue( $aggr_order['id'] );
}

$aggr_invoice = $aggr_invoices->for_order( $aggr_order['id'] );

if ( null === $aggr_invoice ) {
	echo '0';

	return;
}

wp_clear_scheduled_hook( Invoices::HOOK );

$aggr_invoices->record_issued(
	$aggr_invoice['id'],
	array(
		'number'     => 'E2E-0001',
		'hosted_url' => 'https://invoice.stripe.com/i/e2e',
		'total'      => 45000,
		'amount_due' => 45000,
		'due_at'     => time() + DAY_IN_SECONDS,
		'updated_at' => time(),
	)
);
$aggr_invoices->record_paid( $aggr_invoice['id'], 45000 );

if ( ! $aggr_was_on ) {
	$aggr_c->get( Billing_Switch::class )->set( false );
}

echo Invoice_Repository::PAID === ( $aggr_invoices->find( $aggr_invoice['id'] )['state'] ?? '' ) ? (int) $aggr_invoice['id'] : '0';
