<?php
/**
 * One submitted campaign on its own placement, for the staff booking spec.
 *
 * Rebuilt every run with its bookings removed, so the spec always starts from
 * a placement nothing holds. The placement is new and has no traffic, so its
 * forecast is unknown and a hold needs no oversell reason: the reason path is
 * the integration suite's to prove.
 *
 * Echoes "campaign-id placement-id", or 0 when the fixture could not be made.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-campaign.php';

$aggr_booking_slug      = 'e2e-staff-booking';
$aggr_booking_placement = 'e2e-booking-banner';

$aggr_booking_old = get_page_by_path( $aggr_booking_slug, OBJECT, Post_Types::CAMPAIGN );

if ( $aggr_booking_old instanceof WP_Post ) {
	global $wpdb;

	$aggr_booking_table = Plugin::instance()->container()->get( Reservation_Repository::class )->table_name();

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Disposable fixture cleanup on a prefix-derived table.
	$wpdb->delete( $aggr_booking_table, array( 'campaign_id' => $aggr_booking_old->ID ), array( '%d' ) );
	aggr_e2e_delete_campaign_post( $aggr_booking_old );
}

$aggr_booking_org   = get_posts(
	array(
		'post_type'      => Post_Types::ORGANIZATION,
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'posts_per_page' => 1,
	)
);
$aggr_booking_admin = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);

if ( array() === $aggr_booking_org || array() === $aggr_booking_admin ) {
	echo '0';

	return;
}

wp_set_current_user( (int) $aggr_booking_admin[0] );

$aggr_booking_placements = new Placement_Repository();
$aggr_booking_existing   = get_page_by_path( $aggr_booking_placement, OBJECT, Post_Types::PLACEMENT );
$aggr_booking_slot       = $aggr_booking_existing instanceof WP_Post
	? $aggr_booking_existing->ID
	: $aggr_booking_placements->create( 'E2E booking banner', $aggr_booking_placement );

if ( is_wp_error( $aggr_booking_slot ) || ! $aggr_booking_placements->save(
	$aggr_booking_slot,
	array(
		'name'       => 'E2E booking banner',
		'slug'       => $aggr_booking_placement,
		'size'       => '728x90',
		'is_active'  => true,
		'sort_order' => 0,
	)
) ) {
	echo '0';

	return;
}

$aggr_booking_campaign = wp_insert_post(
	array(
		'post_type'   => Post_Types::CAMPAIGN,
		'post_status' => Post_Statuses::SUBMITTED,
		'post_title'  => 'E2E staff booking',
		'post_name'   => $aggr_booking_slug,
	)
);

if ( ! is_int( $aggr_booking_campaign ) || $aggr_booking_campaign <= 0 ) {
	echo '0';

	return;
}

$aggr_booking_start = strtotime( gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS ) . ' 00:00:00 UTC' );

update_post_meta( $aggr_booking_campaign, Campaign_Repository::META_ORG_ID, (int) $aggr_booking_org[0] );
update_post_meta( $aggr_booking_campaign, Campaign_Repository::META_START_TS, $aggr_booking_start );
update_post_meta( $aggr_booking_campaign, Campaign_Repository::META_END_TS, $aggr_booking_start + 10 * DAY_IN_SECONDS - 1 );
add_post_meta( $aggr_booking_campaign, Campaign_Repository::META_PLACEMENT_ID, $aggr_booking_slot );

echo (int) $aggr_booking_campaign . ' ' . (int) $aggr_booking_slot;
