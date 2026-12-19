<?php
/**
 * A draft the E2E advertiser can put a discount code on and submit.
 *
 * One placement, one package and one stored ad, so only the review step is
 * left. Rebuilt every run; deleting the earlier draft deletes its use of a code.
 *
 * Prints the campaign's id.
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
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Storage\Private_Storage;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-campaign.php';

$aggr_advertiser = get_user_by( 'login', 'advertiser' );

if ( ! $aggr_advertiser instanceof WP_User ) {
	WP_CLI::error( 'The E2E advertiser does not exist; seed-users.php runs first.' );
}

$aggr_orgs = Plugin::instance()->container()->get( Org_Repository::class )->org_ids_for_user( $aggr_advertiser->ID );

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

$aggr_placement = $aggr_fixture( Post_Types::PLACEMENT, 'e2e-code-leaderboard', 'E2E code leaderboard' );
update_post_meta( $aggr_placement, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_placement, Placement_Repository::META_SIZE, '728x90' );

$aggr_package = $aggr_fixture( Post_Types::PACKAGE, 'e2e-code-package', 'E2E Code month' );
delete_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID );
add_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID, $aggr_placement );
update_post_meta( $aggr_package, Package_Repository::META_DURATION_DAYS, 30 );
update_post_meta( $aggr_package, Package_Repository::META_PRICE_CENTS, 45000 );
update_post_meta( $aggr_package, Package_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_package, Package_Repository::META_IS_ACTIVE, 1 );

aggr_e2e_delete_campaign( 'e2e-code-flight' );

$aggr_zone     = wp_timezone()->getName();
$aggr_start    = Campaign_Rules::day_start_ts( time() + ( 10 * DAY_IN_SECONDS ), $aggr_zone );
$aggr_campaign = (int) wp_insert_post(
	array(
		'post_type'   => Post_Types::CAMPAIGN,
		'post_status' => Post_Statuses::DRAFT,
		'post_name'   => 'e2e-code-flight',
		'post_title'  => 'E2E code flight',
		'post_author' => $aggr_advertiser->ID,
	)
);

update_post_meta( $aggr_campaign, Campaign_Repository::META_ORG_ID, $aggr_org );
update_post_meta( $aggr_campaign, Campaign_Repository::META_PACKAGE_ID, $aggr_package );
update_post_meta( $aggr_campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
update_post_meta( $aggr_campaign, Campaign_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_campaign, Campaign_Repository::META_START_TS, $aggr_start );
update_post_meta( $aggr_campaign, Campaign_Repository::META_END_TS, Campaign_Rules::fixed_end_ts( $aggr_start, 30, $aggr_zone ) );
update_post_meta( $aggr_campaign, Campaign_Repository::META_DEFAULT_CLICK_URL, 'https://example.com/e2e-code' );
add_post_meta( $aggr_campaign, Campaign_Repository::META_PLACEMENT_ID, $aggr_placement );

$aggr_creatives = Plugin::instance()->container()->get( Creative_Repository::class );
$aggr_creative  = $aggr_creatives->create(
	$aggr_campaign,
	$aggr_org,
	$aggr_placement,
	array(
		'kind'      => 'image',
		'click_url' => 'https://example.com/e2e-code',
		'alt_text'  => 'E2E code ad',
		'size'      => '728x90',
	)
);

$aggr_image = imagecreatetruecolor( 728, 90 );
ob_start();
imagepng( $aggr_image );
$aggr_path = wp_tempnam( 'aggr-e2e-code' );
file_put_contents( $aggr_path, (string) ob_get_clean() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- A temporary fixture file under the temp directory.

$aggr_stored = Plugin::instance()->container()->get( Private_Storage::class )->store( $aggr_path, 'png' );
wp_delete_file( $aggr_path );

if ( ! is_array( $aggr_stored ) ) {
	WP_CLI::error( 'The code fixture could not store its ad.' );
}

$aggr_creatives->record_upload(
	$aggr_creative,
	array(
		'path'   => $aggr_stored['path'],
		'token'  => $aggr_stored['token'],
		'sha256' => $aggr_stored['sha256'],
		'bytes'  => $aggr_stored['bytes'],
		'mime'   => 'image/png',
		'width'  => 728,
		'height' => 90,
		'name'   => 'code.png',
	)
);

echo (int) $aggr_campaign;
