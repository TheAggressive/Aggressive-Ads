<?php
/**
 * Cross-process artifact acceptance. Seed runs on the published 1.5.0 plugin,
 * whose schema predates the candidate's baseline; `paused` runs on the
 * candidate over that data and `fresh` after the plugin was deleted and
 * installed again. Called only in the disposable artifact environment by
 * bin/ci/artifact.sh.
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
aggr_upgrade_require( in_array( $phase, array( 'seed', 'paused', 'fresh' ), true ), 'Unknown upgrade acceptance phase.' );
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

if ( 'paused' === $phase ) {
	$fixture = get_option( 'aggr_upgrade_acceptance_fixture' );
	aggr_upgrade_require( is_array( $fixture ), 'Stable fixture is missing.' );
	aggr_upgrade_require( 17 === Installer::stored_db_version() && Installer::predates_baseline(), 'The candidate migrated or stamped data older than its baseline.' );
	aggr_upgrade_require( false !== has_action( 'admin_notices', array( Plugin::instance(), 'show_reinstall_notice' ) ), 'The candidate did not tell the administrator to reinstall.' );
	aggr_upgrade_require( false === has_action( Aggressive\Ads\Workflow\Campaign_Clock::HOOK ), 'The candidate started its services over old data.' );
	foreach ( $fixture['meta'] as $id => $meta ) {
		$current = get_post_meta( (int) $id );
		foreach ( $meta as $key => $values ) {
			aggr_upgrade_require( isset( $current[ $key ] ) && $values === $current[ $key ], 'The paused candidate changed existing metadata.' );
		}
	}
	echo "The candidate paused over 1.5.0 data without changing it.\n";
	return;
}

aggr_upgrade_require( Schema::DB_VERSION === Installer::stored_db_version() && ! Installer::predates_baseline(), 'A clean install did not stamp the current schema.' );
aggr_upgrade_require( Roles::VERSION === Installer::stored_roles_version(), 'A clean install did not apply the role matrix.' );
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the rebuilt counter table directly.
aggr_upgrade_require( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $container->get( Rollup_Repository::class )->table_name() ) ), 'Deleting the plugin left its measurement behind.' );
wp_set_current_user( get_user_by( 'login', 'admin' )->ID );
aggr_upgrade_require( current_user_can( 'aggr_publish' ) && current_user_can( 'aggr_review_campaigns' ), 'A clean install did not grant staff capabilities.' );
echo "Deleting and installing the candidate again left a clean, current site.\n";
