<?php
/**
 * One campaign about to end and one advertiser who has not rebooked, for the
 * Opportunities screen's browser test.
 *
 * Each has its own organization, so no other fixture can book something for
 * the advertiser who has to have nothing booked. Rebuilt every run: the
 * campaigns and any dismissal of them are deleted first.
 *
 * Run through `wp eval-file`. Prints the two organization ids, comma-separated.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Sales_Opportunity_Repository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-campaign.php';

$aggr_container  = Plugin::instance()->container();
$aggr_org_names  = $aggr_container->get( Org_Repository::class );
$aggr_dismissals = $aggr_container->get( Sales_Opportunity_Repository::class );
$aggr_dismissals->install_table();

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

$aggr_placement = $aggr_fixture( Post_Types::PLACEMENT, 'e2e-opportunity-slot', 'E2E opportunity slot' );
update_post_meta( $aggr_placement, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_placement, Placement_Repository::META_SIZE, '728x90' );

$aggr_package = $aggr_fixture( Post_Types::PACKAGE, 'e2e-opportunity-package', 'E2E Opportunity month' );
delete_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID );
add_post_meta( $aggr_package, Package_Repository::META_PLACEMENT_ID, $aggr_placement );
update_post_meta( $aggr_package, Package_Repository::META_DURATION_DAYS, 30 );
update_post_meta( $aggr_package, Package_Repository::META_PRICE_CENTS, 45000 );
update_post_meta( $aggr_package, Package_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_package, Package_Repository::META_IS_ACTIVE, 1 );

/**
 * An organization with one campaign, ending some days from now.
 *
 * @param string $name   Organization name.
 * @param string $slug   Campaign post name.
 * @param string $title  Campaign title.
 * @param string $status Campaign status.
 * @param int    $ends   Days from now.
 * @return int Organization id.
 */
$aggr_seed = static function ( string $name, string $slug, string $title, string $status, int $ends ) use ( $aggr_org_names, $aggr_dismissals, $aggr_container, $aggr_package, $aggr_placement ): int {
	global $wpdb;

	$org = $aggr_org_names->matching_org_id( $name );
	$org = $org > 0 ? $org : $aggr_org_names->create_unowned( $name );

	if ( is_wp_error( $org ) ) {
		WP_CLI::error( 'The opportunity organization could not be created.' );
	}

	$old = get_page_by_path( $slug, OBJECT, Post_Types::CAMPAIGN );

	if ( $old instanceof WP_Post ) {
		aggr_e2e_delete_campaign_post( $old );
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture cleanup.
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE org_id = %d', $aggr_dismissals->table_name(), $org ) );

	$end      = time() + ( $ends * DAY_IN_SECONDS );
	$campaign = (int) wp_insert_post(
		array(
			'post_type'   => Post_Types::CAMPAIGN,
			'post_status' => $status,
			'post_name'   => $slug,
			'post_title'  => $title,
		)
	);

	update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $org );
	update_post_meta( $campaign, Campaign_Repository::META_PACKAGE_ID, $aggr_package );
	update_post_meta( $campaign, Campaign_Repository::META_START_TS, $end - ( 30 * DAY_IN_SECONDS ) );
	update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end );
	add_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $aggr_placement );

	if ( null === $aggr_container->get( Line_Item_Repository::class )->ensure_default( $campaign ) ) {
		WP_CLI::error( 'The opportunity fixture has no line item.' );
	}

	return $org;
};

echo (int) $aggr_seed( 'E2E Ending Org', 'e2e-opportunity-ending', 'E2E campaign about to end', Post_Statuses::LIVE, 6 ), ',', (int) $aggr_seed( 'E2E Lapsed Org', 'e2e-opportunity-lapsed', 'E2E campaign never repeated', Post_Statuses::COMPLETE, -45 );
