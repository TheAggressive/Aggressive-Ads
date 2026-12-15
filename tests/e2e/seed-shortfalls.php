<?php
/**
 * Two finished flights that fell short of their impressions goal, for the
 * Under-delivery screen's browser test: one to make good, one to waive.
 *
 * Each has a placement, a package and a stored ad, so a make-good flight can
 * be copied from it and submitted. Rebuilt every run: earlier flights, their
 * make-goods and their shortfall rows are deleted first.
 *
 * Run through `wp eval-file`. Prints the two campaign ids, comma-separated.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Storage\Private_Storage;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-campaign.php';

$aggr_advertiser = get_user_by( 'login', 'advertiser' );

if ( ! $aggr_advertiser instanceof WP_User ) {
	WP_CLI::error( 'The E2E advertiser does not exist; seed-users.php runs first.' );
}

$aggr_container = Plugin::instance()->container();
$aggr_orgs      = $aggr_container->get( Org_Repository::class )->org_ids_for_user( $aggr_advertiser->ID );

if ( array() === $aggr_orgs ) {
	WP_CLI::error( 'The E2E advertiser has no organization.' );
}

$aggr_org = (int) $aggr_orgs[0];

$aggr_fixture = static function ( string $type, string $slug, string $title ): int {
	$found = get_page_by_path( $slug, OBJECT, $type );

	return $found instanceof WP_Post ? $found->ID : (int) wp_insert_post(
		array(
			'post_type'   => $type,
			'post_status' => 'publish',
			'post_name'   => $slug,
			'post_title'  => $title,
		)
	);
};

$aggr_placement = $aggr_fixture( Post_Types::PLACEMENT, 'e2e-short-leaderboard', 'E2E under-delivery leaderboard' );
update_post_meta( $aggr_placement, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_placement, Placement_Repository::META_SIZE, '728x90' );

$aggr_package = $aggr_fixture( Post_Types::PACKAGE, 'e2e-short-package', 'E2E Under-delivery' );
delete_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID );
add_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID, $aggr_placement );
update_post_meta( $aggr_package, Package_Repository::META_DURATION_DAYS, 30 );
update_post_meta( $aggr_package, Package_Repository::META_PRICE_CENTS, 45000 );
update_post_meta( $aggr_package, Package_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_package, Package_Repository::META_IS_ACTIVE, 1 );

$aggr_shortfalls = $aggr_container->get( Shortfall_Repository::class );
$aggr_shortfalls->install_table();

/**
 * Deletes an earlier run's flight, the make-goods made from it and its rows.
 *
 * @param string               $slug       Campaign post name.
 * @param Shortfall_Repository $shortfalls Where its rows are.
 */
$aggr_forget = static function ( string $slug, Shortfall_Repository $shortfalls ): void {
	global $wpdb;

	$old = get_page_by_path( $slug, OBJECT, Post_Types::CAMPAIGN );

	if ( ! $old instanceof WP_Post ) {
		return;
	}

	foreach ( get_posts(
		array(
			'post_type'   => Post_Types::CAMPAIGN,
			'post_status' => array_keys( get_post_stati() ),
			'meta_key'    => Make_Good_Repository::META_SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key -- Test fixture cleanup.
			'meta_value'  => (string) $old->ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test fixture cleanup.
			'numberposts' => 20,
		)
	) as $made ) {
		aggr_e2e_delete_campaign_post( $made );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture cleanup.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE campaign_id = %d', $shortfalls->table_name(), $old->ID ) );

	aggr_e2e_delete_campaign_post( $old );
};

/**
 * A completed flight with an ad, measured 400 of 1,000 impressions.
 *
 * @param string $slug  Campaign post name.
 * @param string $title Campaign title.
 * @return int Campaign id.
 */
$aggr_flight = static function ( string $slug, string $title ) use ( $aggr_forget, $aggr_shortfalls, $aggr_container, $aggr_advertiser, $aggr_org, $aggr_package, $aggr_placement ): int {
	$aggr_forget( $slug, $aggr_shortfalls );

	$zone     = wp_timezone()->getName();
	$start    = Campaign_Rules::day_start_ts( time() - ( 33 * DAY_IN_SECONDS ), $zone );
	$end      = Campaign_Rules::fixed_end_ts( $start, 30, $zone );
	$campaign = (int) wp_insert_post(
		array(
			'post_type'   => Post_Types::CAMPAIGN,
			'post_status' => Post_Statuses::COMPLETE,
			'post_name'   => $slug,
			'post_title'  => $title,
			'post_author' => $aggr_advertiser->ID,
		)
	);

	update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $aggr_org );
	update_post_meta( $campaign, Campaign_Repository::META_PACKAGE_ID, $aggr_package );
	update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
	update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
	update_post_meta( $campaign, Campaign_Repository::META_START_TS, $start );
	update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end );
	update_post_meta( $campaign, Campaign_Repository::META_DEFAULT_CLICK_URL, 'https://example.com/e2e-short' );
	add_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $aggr_placement );

	$creatives = $aggr_container->get( Creative_Repository::class );
	$creative  = $creatives->create(
		$campaign,
		$aggr_org,
		$aggr_placement,
		array(
			'kind'      => 'image',
			'click_url' => 'https://example.com/e2e-short',
			'alt_text'  => 'E2E under-delivery ad',
			'size'      => '728x90',
		)
	);

	$image = imagecreatetruecolor( 728, 90 );
	ob_start();
	imagepng( $image );
	$path = wp_tempnam( 'aggr-e2e-short' );
	file_put_contents( $path, (string) ob_get_clean() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- A temporary fixture file under the temp directory.

	$stored = $aggr_container->get( Private_Storage::class )->store( $path, 'png' );
	wp_delete_file( $path );

	if ( ! is_array( $stored ) ) {
		WP_CLI::error( 'The under-delivery fixture could not store its ad.' );
	}

	$creatives->record_upload(
		$creative,
		array(
			'path'   => $stored['path'],
			'token'  => $stored['token'],
			'sha256' => $stored['sha256'],
			'bytes'  => $stored['bytes'],
			'mime'   => 'image/png',
			'width'  => 728,
			'height' => 90,
			'name'   => 'short.png',
		)
	);

	$line_item = $aggr_container->get( Line_Item_Repository::class )->ensure_default( $campaign );

	if ( null === $line_item ) {
		WP_CLI::error( 'The under-delivery fixture has no line item.' );
	}

	$aggr_shortfalls->record_final(
		array(
			'campaign_id'   => $campaign,
			'line_item_id'  => (int) $line_item['id'],
			'org_id'        => $aggr_org,
			'metric'        => 'impressions',
			'goal'          => 1000,
			'delivered'     => 400,
			'threshold_pct' => 90,
		),
		Shortfall_Repository::UNDERDELIVERED,
		time()
	);

	return $campaign;
};

echo (int) $aggr_flight( 'e2e-short-make-good', 'E2E short flight to make good' ), ',', (int) $aggr_flight( 'e2e-short-waive', 'E2E short flight to waive' );
