<?php
/**
 * Seeds one proposal sent to the E2E advertiser's organization, at list price.
 *
 * Prints {"proposal": id, "package": id, "start": "Y-m-d"}. Earlier runs'
 * proposals for the organization are removed first, so the list shows one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Workflow\Proposals;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$aggr_advertiser = get_user_by( 'login', 'advertiser' );
$aggr_admin      = get_user_by( 'login', 'admin' );

if ( ! $aggr_advertiser instanceof WP_User || ! $aggr_admin instanceof WP_User ) {
	WP_CLI::error( 'The E2E users do not exist; seed-users.php runs first.' );
}

$aggr_container = Plugin::instance()->container();
$aggr_orgs      = $aggr_container->get( Org_Repository::class )->org_ids_for_user( $aggr_advertiser->ID );

if ( array() === $aggr_orgs ) {
	WP_CLI::error( 'The E2E advertiser has no organization.' );
}

$aggr_org  = (int) $aggr_orgs[0];
$aggr_rows = $aggr_container->get( Proposal_Repository::class );

global $wpdb;

// Earlier runs' proposals for this organization, with their versions and lines.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Disposable E2E site cleanup.
$aggr_old = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE org_id = %d', $aggr_rows->proposals_table(), $aggr_org ) ) );
foreach ( $aggr_old as $aggr_id ) {
	$wpdb->query( $wpdb->prepare( 'DELETE l FROM %i l JOIN %i v ON v.id = l.version_id WHERE v.proposal_id = %d', $aggr_rows->lines_table(), $aggr_rows->versions_table(), $aggr_id ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE proposal_id = %d', $aggr_rows->versions_table(), $aggr_id ) );
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $aggr_rows->proposals_table(), $aggr_id ) );
}
// phpcs:enable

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

$aggr_placement = $aggr_fixture( Post_Types::PLACEMENT, 'e2e-proposal-leaderboard', 'E2E proposal leaderboard' );
update_post_meta( $aggr_placement, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_placement, Placement_Repository::META_SIZE, '728x90' );

$aggr_package = $aggr_fixture( Post_Types::PACKAGE, 'e2e-proposal-package', 'E2E Proposal package' );
delete_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID );
add_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID, $aggr_placement );
update_post_meta( $aggr_package, Package_Repository::META_DURATION_DAYS, 30 );
update_post_meta( $aggr_package, Package_Repository::META_PRICE_CENTS, 45000 );
update_post_meta( $aggr_package, Package_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_package, Package_Repository::META_IS_ACTIVE, 1 );

$aggr_start = new DateTimeImmutable( 'today +14 days', wp_timezone() );

// Sent through the staff workflow, as an administrator would.
wp_set_current_user( $aggr_admin->ID );

$aggr_proposals = $aggr_container->get( Proposals::class );
$aggr_proposal  = $aggr_proposals->create( $aggr_org );

if ( is_wp_error( $aggr_proposal ) ) {
	WP_CLI::error( $aggr_proposal->get_error_message() );
}

$aggr_first = $aggr_rows->version( $aggr_proposal, 1 );
$aggr_saved = null === $aggr_first ? null : $aggr_proposals->save(
	$aggr_proposal,
	1,
	$aggr_first['terms_hash'],
	array(
		array(
			'package_id'  => $aggr_package,
			'start_ts'    => $aggr_start->getTimestamp(),
			'end_ts'      => 0,
			'price_minor' => 45000,
			'goal_type'   => '',
			'goal_amount' => 0,
		),
	),
	'Spring launch on the leaderboard.'
);

if ( ! is_array( $aggr_saved ) ) {
	WP_CLI::error( 'The E2E proposal could not be saved.' );
}

$aggr_sent = $aggr_proposals->send( $aggr_proposal, 1, $aggr_saved['terms_hash'], 14 );

if ( true !== $aggr_sent ) {
	WP_CLI::error( is_wp_error( $aggr_sent ) ? $aggr_sent->get_error_message() : 'The E2E proposal could not be sent.' );
}

WP_CLI::line(
	(string) wp_json_encode(
		array(
			'proposal' => $aggr_proposal,
			'package'  => $aggr_package,
			'start'    => $aggr_start->format( 'Y-m-d' ),
		)
	)
);
