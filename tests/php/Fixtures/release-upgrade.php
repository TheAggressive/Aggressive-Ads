<?php
/**
 * Cross-process artifact upgrade acceptance. Seed runs on the published 1.5.0
 * plugin; verify runs on the candidate, so the fixture cannot install new DDL.
 * Called only in the disposable artifact environment by bin/ci/artifact.sh.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Creative_Manager;
use Aggressive\Ads\Workflow\Creative_Promoter;
use Aggressive\Ads\Workflow\Creative_Change_Manager;

/**
 * Fixed messages avoid exposing fixture data on a failing CI run.
 *
 * @param bool   $condition Required invariant.
 * @param string $message Fixed diagnostic.
 * @throws RuntimeException When an acceptance invariant fails.
 */
function aggr_upgrade_require( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

aggr_upgrade_require( 'local' === wp_get_environment_type() && '1' === get_option( 'aggr_upgrade_acceptance_disposable' ), 'Upgrade acceptance requires its explicitly marked disposable site.' );
$phase = $args[0] ?? '';
aggr_upgrade_require( in_array( $phase, array( 'seed', 'verify', 'modern-seed', 'modern-verify' ), true ), 'Unknown upgrade acceptance phase.' );
$container = Plugin::instance()->container();
$campaigns = $container->get( Campaign_Repository::class );
$creatives = $container->get( Creative_Repository::class );
$orgs      = $container->get( Org_Repository::class );

if ( 'seed' === $phase ) {
	aggr_upgrade_require( '1.5.0' === AGGR_VERSION && 17 === Schema::DB_VERSION && 17 === Installer::stored_db_version(), 'Seed must execute against the actual stable release and schema.' );
	$admin = get_user_by( 'login', 'admin' );
	aggr_upgrade_require( $admin instanceof WP_User, 'Disposable administrator is missing.' );
	wp_set_current_user( $admin->ID );
	$owner = wp_insert_user(
		array(
			'user_login' => 'upgrade-owner',
			'user_email' => 'upgrade-owner@example.test',
			'user_pass'  => wp_generate_password( 32 ),
			'role'       => Roles::ADVERTISER,
		)
	);
	aggr_upgrade_require( is_int( $owner ), 'Fixture advertiser was not created.' );
	add_role(
		'upgrade_triage',
		'Upgrade triage',
		array(
			'read'                  => true,
			'aggr_review_campaigns' => true,
		)
	);
	$triage = wp_insert_user(
		array(
			'user_login' => 'upgrade-triage',
			'user_email' => 'upgrade-triage@example.test',
			'user_pass'  => wp_generate_password( 32 ),
			'role'       => 'upgrade_triage',
		)
	);
	aggr_upgrade_require( is_int( $triage ), 'Fixture triage user was not created.' );
	$org = $orgs->create_for_owner( 'Upgrade advertiser', $owner );
	aggr_upgrade_require( is_int( $org ) && $org > 0, 'Fixture organization was not created.' );
	$placements = $container->get( Placement_Repository::class );
	$placement  = $placements->create( 'Upgrade banner', 'upgrade-banner' );
	aggr_upgrade_require(
		is_int( $placement ) && $placements->save(
			$placement,
			array(
				'name'       => 'Upgrade banner',
				'slug'       => 'upgrade-banner',
				'size'       => '728x90',
				'is_active'  => true,
				'sort_order' => 0,
			)
		),
		'Fixture placement was not saved.'
	);
	$packages = $container->get( Package_Repository::class );
	$package  = $packages->create( 'Upgrade package' );
	aggr_upgrade_require(
		is_int( $package ) && $packages->save(
			$package,
			array(
				'name'            => 'Upgrade package',
				'placement_ids'   => array( $placement ),
				'duration_days'   => 30,
				'custom_duration' => false,
				'price_cents'     => 45000,
				'currency'        => 'USD',
				'is_active'       => true,
				'is_default'      => false,
			)
		),
		'Fixture package was not saved.'
	);
	$campaign = $campaigns->create_draft( $org, $owner, 'Upgrade campaign' );
	aggr_upgrade_require( is_int( $campaign ), 'Fixture campaign was not created.' );
	aggr_upgrade_require(
		true === $campaigns->update_draft(
			$campaign,
			array(
				'package_id'    => $package,
				'placement_ids' => array( $placement ),
				'budget_cents'  => 45000,
				'currency'      => 'USD',
				'start_ts'      => time() - DAY_IN_SECONDS,
				'end_ts'        => time() + 30 * DAY_IN_SECONDS,
			)
		),
		'Fixture campaign terms were not saved.'
	);
	$image = imagecreatetruecolor( 728, 90 );
	$temp  = wp_tempnam( 'upgrade.png' );
	imagepng( $image, $temp );
	$file = array(
		'name'     => 'upgrade.png',
		'tmp_name' => $temp,
		'error'    => UPLOAD_ERR_OK,
	);
	try {
		wp_set_current_user( $owner );
		$upload = $container->get( Creative_Manager::class )->upload( $campaign, $placement, $file, 'https://example.com/upgrade', 'Upgrade advertisement' );
		aggr_upgrade_require( is_array( $upload ), 'Stable campaign upload failed.' );
		$creative = (int) $upload['id'];
		wp_set_current_user( $admin->ID );
		aggr_upgrade_require( ! is_wp_error( $container->get( Creative_Promoter::class )->promote( $creative ) ), 'Stable publication failed.' );
		wp_update_post(
			array(
				'ID'          => $campaign,
				'post_status' => 'aggr_live',
			)
		);
		wp_set_current_user( $owner );
		$replacement = $container->get( Creative_Change_Manager::class )->request( $creative, $file, 'https://example.com/pending', 'Pending advertisement' );
		aggr_upgrade_require( is_array( $replacement ), 'Stable pending replacement failed.' );
		$pending = (int) $replacement['id'];
	} finally {
		unlink( $temp );
	}

	// Exercise the stable release's real scheduled backfills before capturing
	// the baseline. No candidate schema or projection values are seeded here.
	$container->get( Aggressive\Ads\Install\Line_Item_Migrator::class )->run();
	$container->get( Aggressive\Ads\Install\Creative_Assignment_Migrator::class )->run();
	$baseline_fill  = $container->get( Aggressive\Ads\Workflow\Fill_Service::class )->for_slug( 'upgrade-banner' );
	$baseline_token = $container->get( Aggressive\Ads\Workflow\Fill_Token::class )->parse( (string) ( $baseline_fill['creative']['token'] ?? '' ) );
	$selected       = $baseline_token['creative_id'] ?? 0;
	aggr_upgrade_require( $creative === $selected, 'Stable fixture did not serve before upgrade.' );

	$rollups = $container->get( Rollup_Repository::class );
	for ( $i = 0; $i < 3; ++$i ) {
		aggr_upgrade_require( $rollups->increment( 'impressions', $placement, $campaign, '2026-08-28' ), 'Stable measurement write failed.' );
	}
	$attachment = (int) get_post_meta( $creative, '_aggr_attachment_id', true );
	$ids        = compact( 'owner', 'triage', 'org', 'placement', 'package', 'campaign', 'creative', 'pending', 'attachment' );
	$meta       = array();
	foreach ( array( $org, $placement, $package, $campaign, $creative, $pending ) as $id ) {
		$meta[ $id ] = get_post_meta( $id );
	}
	update_option(
		'aggr_upgrade_acceptance_fixture',
		array(
			'ids'             => $ids,
			'meta'            => $meta,
			'attachment_hash' => hash_file( 'sha256', get_attached_file( $attachment ) ),
		),
		false
	);
	echo "Stable release fixture created with real publication, private revision and measurement writers.\n";
	return;
}

$fixture = get_option( 'aggr_upgrade_acceptance_fixture' );
aggr_upgrade_require( is_array( $fixture ), 'Stable fixture is missing.' );
$ids = $fixture['ids'];
if ( 'verify' === $phase ) {
	aggr_upgrade_require( null === ( new Aggressive\Ads\Repository\Report_Subscription_Repository() )->for_member( $ids['org'], $ids['owner'] ), 'Upgrade silently subscribed an advertiser to reports.' );
}

aggr_upgrade_require( Schema::DB_VERSION === Installer::stored_db_version(), 'Candidate migrations did not finish.' );
foreach ( $fixture['meta'] as $id => $meta ) {
	$current = get_post_meta( (int) $id );
	foreach ( $meta as $key => $values ) {
		aggr_upgrade_require( isset( $current[ $key ] ) && $values === $current[ $key ], 'Upgrade changed existing object metadata.' );
	}
}
aggr_upgrade_require( 'aggr_live' === $campaigns->status( $ids['campaign'] ), 'Upgrade changed the active campaign status.' );
aggr_upgrade_require( hash_equals( $fixture['attachment_hash'], hash_file( 'sha256', get_attached_file( $ids['attachment'] ) ) ), 'Approved artwork changed.' );
$stored = $creatives->storage_details( $ids['pending'] );
aggr_upgrade_require( is_array( $stored ), 'Pending private artwork metadata was lost.' );
$private = $container->get( Aggressive\Ads\Storage\Private_Storage::class )->read( $stored['path'], 2097152 );
aggr_upgrade_require( is_string( $private ) && hash_equals( $stored['sha256'], hash( 'sha256', $private ) ), 'Pending private artwork was lost or changed.' );
wp_set_current_user( $ids['owner'] );
aggr_upgrade_require( current_user_can( 'edit_aggr_campaign', $ids['campaign'] ) && ! current_user_can( 'aggr_publish' ), 'Upgrade changed advertiser authority.' );
wp_set_current_user( $ids['triage'] );
aggr_upgrade_require( current_user_can( 'aggr_review_campaigns' ) && ! current_user_can( 'aggr_publish' ), 'Upgrade merged review and publication authority.' );
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
aggr_upgrade_require( current_user_can( 'aggr_publish' ) && current_user_can( 'aggr_review_campaigns' ), 'Upgrade lost separate staff capabilities.' );
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cross-version assertion reads the authoritative persisted counter rather than installing or repairing it.
$total = $wpdb->get_var( $wpdb->prepare( 'SELECT SUM(impressions) FROM %i WHERE campaign_id=%d AND day_utc=%s', $container->get( Rollup_Repository::class )->table_name(), $ids['campaign'], '2026-08-28' ) );
aggr_upgrade_require( '3' === $total, 'Upgrade reset historical measurement.' );
$fills    = $container->get( Aggressive\Ads\Workflow\Fill_Service::class );
$fill     = $fills->for_slug( 'upgrade-banner' );
$token    = $container->get( Aggressive\Ads\Workflow\Fill_Token::class )->parse( (string) ( $fill['creative']['token'] ?? '' ) );
$selected = $token['creative_id'] ?? 0;
aggr_upgrade_require( $ids['creative'] === $selected && $fills->accepts( $token ), 'The upgraded live campaign did not fill with its approved creative.' );
$batch    = $fills->for_slots( array( 'upgrade-banner' ) );
$token    = $container->get( Aggressive\Ads\Workflow\Fill_Token::class )->parse( (string) ( $batch['upgrade-banner']['creative']['token'] ?? '' ) );
$selected = $token['creative_id'] ?? 0;
aggr_upgrade_require( $ids['creative'] === $selected && $fills->accepts( $token ), 'The upgraded live campaign did not fill through the page batch.' );
echo "Stable-to-candidate identities, artwork, private revisions, counters, authority and native fill preserved.\n";


if ( 'modern-seed' === $phase ) {
	$subscriptions = new Aggressive\Ads\Repository\Report_Subscription_Repository();
	aggr_upgrade_require( $subscriptions->save( $ids['org'], $ids['owner'], 'weekly', 'UTC', time() + WEEK_IN_SECONDS ), 'Candidate report preference was not saved.' );
	$booking = $container->get( Aggressive\Ads\Workflow\Booking_Service::class )->book(
		array(
			'placement'   => $ids['placement'],
			'opportunity' => 'page',
			'from'        => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
			'to'          => gmdate( 'Y-m-d', time() + WEEK_IN_SECONDS ),
			'campaign'    => $ids['campaign'],
			'org'         => $ids['org'],
			'quantity'    => 100,
		),
		'Disposable acceptance fixture with no supply history.'
	);
	aggr_upgrade_require( is_array( $booking ), 'Candidate reservation was not saved.' );
	$reservations = $container->get( Aggressive\Ads\Repository\Reservation_Repository::class );
	update_option(
		'aggr_upgrade_acceptance_modern',
		array(
			'subscription' => $subscriptions->for_member( $ids['org'], $ids['owner'] ),
			'reservation'  => $reservations->find( $booking['id'] ),
		),
		false
	);
	echo "Candidate report preference and staff reservation created for reinstall acceptance.\n";
} elseif ( 'modern-verify' === $phase ) {
	$modern = get_option( 'aggr_upgrade_acceptance_modern' );
	aggr_upgrade_require( is_array( $modern ), 'Candidate reinstall fixture is missing.' );
	$subscription = ( new Aggressive\Ads\Repository\Report_Subscription_Repository() )->for_member( $ids['org'], $ids['owner'] );
	aggr_upgrade_require( $modern['subscription'] === $subscription, 'Reinstall changed report preferences.' );
	aggr_upgrade_require( $modern['reservation'] === $container->get( Aggressive\Ads\Repository\Reservation_Repository::class )->find( (int) $modern['reservation']['id'] ), 'Reinstall changed inventory reservations.' );
	echo "Candidate reinstall preserved report preferences and reservations.\n";
}
