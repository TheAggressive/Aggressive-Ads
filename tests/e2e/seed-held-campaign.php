<?php
/**
 * One campaign waiting for payment, for the billing spec.
 *
 * Billing is switched on through the same workflow the Settings screen calls,
 * which grandfathers every campaign already sold. So the fixture is created in
 * review, billing is switched on, and only then is it approved, through the
 * listener a real approval reaches. Created already approved, it would be
 * grandfathered and never held.
 *
 * Its organization is put on prepay terms first, through the workflow, in case
 * a run of the terms test stopped with it on invoice.
 *
 * Rebuilt every run, so the spec always finds it held rather than released by
 * the previous run. Echoes the campaign id, or 0 when it could not be held.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Workflow\Billing_Switch;
use Aggressive\Ads\Workflow\Commercial_Accounts;
use Aggressive\Ads\Workflow\Commercial_Eligibility;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-campaign.php';

$aggr_slug = 'e2e-awaiting-payment';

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

$aggr_org_id = (int) $aggr_org[0];
$aggr_c      = Plugin::instance()->container();

// Terms and the switch are both capability-checked in their workflows.
wp_set_current_user( (int) $aggr_admin[0] );

$aggr_terms = $aggr_c->get( Commercial_Accounts::class )->terms_for( $aggr_org_id );

if ( Billing_Terms::PREPAY !== $aggr_terms['terms'] ) {
	$aggr_c->get( Commercial_Accounts::class )->set_terms( $aggr_org_id, Billing_Terms::PREPAY, 0, $aggr_terms['revision'] );
}

$aggr_campaign_id = wp_insert_post(
	array(
		'post_type'   => Post_Types::CAMPAIGN,
		'post_status' => Post_Statuses::REVIEW,
		'post_title'  => 'E2E awaiting payment',
		'post_name'   => $aggr_slug,
	)
);

if ( ! is_int( $aggr_campaign_id ) || $aggr_campaign_id <= 0 ) {
	echo '0';

	return;
}

update_post_meta( $aggr_campaign_id, Campaign_Repository::META_ORG_ID, $aggr_org_id );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_BUDGET_CENTS, 45000 );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_START_TS, time() + WEEK_IN_SECONDS );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_END_TS, time() + 2 * WEEK_IN_SECONDS );

if ( is_wp_error( $aggr_c->get( Billing_Switch::class )->set( true ) ) ) {
	echo '0';

	return;
}

// Approved, and scheduled because its start date is a week away.
wp_update_post(
	array(
		'ID'          => $aggr_campaign_id,
		'post_status' => Post_Statuses::SCHEDULED,
	)
);
$aggr_c->get( Commercial_Eligibility::class )->on_transition( $aggr_campaign_id, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

$aggr_hold = $aggr_c->get( Commercial_Eligibility::class )->hold( $aggr_campaign_id, Post_Statuses::SCHEDULED );

echo true === ( $aggr_hold['held'] ?? false ) ? (int) $aggr_campaign_id : '0';
