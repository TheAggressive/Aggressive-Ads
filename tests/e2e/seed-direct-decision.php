<?php
/**
 * Campaigns for staff to decide: two waiting for review with their artwork
 * stored, and a live one whose advertiser has asked for it to be paused.
 *
 * Rebuilt on every run, because deciding them is what the test does.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Campaign_Request_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Storage\Private_Storage;
use Aggressive\Ads\Workflow\Creative_Uploader;

$aggr_advertiser = get_user_by( 'login', 'advertiser' );

if ( ! $aggr_advertiser instanceof WP_User ) {
	WP_CLI::error( 'The E2E advertiser does not exist; seed-users.php runs first.' );
}

$aggr_orgs = Plugin::instance()->container()->get( Org_Repository::class )->org_ids_for_user( $aggr_advertiser->ID );

if ( array() === $aggr_orgs ) {
	WP_CLI::error( 'The E2E advertiser has no organization.' );
}

$aggr_org = (int) $aggr_orgs[0];

$aggr_placement = get_page_by_path( 'e2e-decision-leaderboard', OBJECT, Post_Types::PLACEMENT );

if ( ! $aggr_placement instanceof WP_Post ) {
	$aggr_placement_id = (int) wp_insert_post(
		array(
			'post_type'   => Post_Types::PLACEMENT,
			'post_status' => 'publish',
			'post_name'   => 'e2e-decision-leaderboard',
			'post_title'  => 'E2E decision leaderboard',
		)
	);
} else {
	$aggr_placement_id = $aggr_placement->ID;
}

update_post_meta( $aggr_placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_placement_id, Placement_Repository::META_SIZE, '728x90' );

$aggr_package = get_page_by_path( 'e2e-decision-launch', OBJECT, Post_Types::PACKAGE );

if ( ! $aggr_package instanceof WP_Post ) {
	$aggr_package_id = (int) wp_insert_post(
		array(
			'post_type'   => Post_Types::PACKAGE,
			'post_status' => 'publish',
			'post_name'   => 'e2e-decision-launch',
			'post_title'  => 'E2E decision launch',
		)
	);
} else {
	$aggr_package_id = $aggr_package->ID;
}

delete_post_meta( $aggr_package_id, Package_Repository::META_PLACEMENT_ID );
add_post_meta( $aggr_package_id, Package_Repository::META_PLACEMENT_ID, $aggr_placement_id );
update_post_meta( $aggr_package_id, Package_Repository::META_DURATION_DAYS, 30 );
update_post_meta( $aggr_package_id, Package_Repository::META_PRICE_CENTS, 45000 );
update_post_meta( $aggr_package_id, Package_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_package_id, Package_Repository::META_IS_ACTIVE, 1 );

require_once __DIR__ . '/fixture-campaign.php';

/*
 * Makes one campaign with one ad and its file. A closure rather than a
 * function, so requiring the seed twice in one process cannot redeclare it.
 */
$aggr_make = static function ( string $slug, string $title, string $status, string $starts ) use ( $aggr_advertiser, $aggr_org, $aggr_package_id, $aggr_placement_id ): int {
	aggr_e2e_delete_campaign( $slug );

	$start    = ( new DateTimeImmutable( $starts, wp_timezone() ) )->getTimestamp();
	$campaign = (int) wp_insert_post(
		array(
			'post_type'   => Post_Types::CAMPAIGN,
			'post_status' => $status,
			'post_name'   => $slug,
			'post_title'  => $title,
			'post_author' => $aggr_advertiser->ID,
		)
	);

	update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $aggr_org );
	update_post_meta( $campaign, Campaign_Repository::META_PACKAGE_ID, $aggr_package_id );
	update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
	update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
	update_post_meta( $campaign, Campaign_Repository::META_START_TS, $start );
	update_post_meta( $campaign, Campaign_Repository::META_END_TS, Campaign_Rules::fixed_end_ts( $start, 30, wp_timezone()->getName() ) );
	update_post_meta( $campaign, Campaign_Repository::META_DEFAULT_CLICK_URL, 'https://example.com/e2e-decision' );
	update_post_meta( $campaign, Campaign_Repository::META_SUBMITTED_AT, time() );
	add_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $aggr_placement_id );

	$container = Plugin::instance()->container();
	$creatives = $container->get( Creative_Repository::class );
	$creative  = $creatives->create(
		$campaign,
		$aggr_org,
		$aggr_placement_id,
		array(
			'kind'      => 'image',
			'click_url' => 'https://example.com/e2e-decision',
			'alt_text'  => 'E2E decision ad',
			'size'      => '728x90',
		)
	);

	$image = imagecreatetruecolor( 728, 90 );
	$temp  = wp_tempnam( 'aggr-e2e-decision' );

	imagefill( $image, 0, 0, (int) imagecolorallocate( $image, 240, 90, 40 ) );
	imagepng( $image, $temp );

	$accepted = ( new Creative_Uploader( $container->get( Private_Storage::class ) ) )->accept(
		array(
			'name'     => 'e2e-leaderboard.png',
			'tmp_name' => $temp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => (int) filesize( $temp ),
		),
		Upload_Rules::CEILING_MAX_BYTES
	);

	wp_delete_file( $temp );

	if ( is_array( $accepted ) ) {
		$creatives->record_upload( $creative, $accepted );
	}

	return $campaign;
};

$aggr_live = $aggr_make( 'e2e-decision-asked', 'E2E asked to pause', Post_Statuses::LIVE, 'yesterday midnight' );

Plugin::instance()->container()->get( Campaign_Request_Repository::class )->set_action_request( $aggr_live, Post_Statuses::PAUSED, 'Our opening moved.', $aggr_advertiser->ID );

echo wp_json_encode(
	array(
		'approve' => $aggr_make( 'e2e-decision-approve', 'E2E approve at once', Post_Statuses::SUBMITTED, '+10 days midnight' ),
		'reject'  => $aggr_make( 'e2e-decision-reject', 'E2E reject at once', Post_Statuses::SUBMITTED, '+10 days midnight' ),
		'asked'   => $aggr_live,
	)
);
