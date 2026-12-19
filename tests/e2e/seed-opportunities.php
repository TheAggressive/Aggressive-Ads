<?php
/**
 * One campaign about to end, one advertiser who has not rebooked, one ad losing
 * clicks and one advertiser a larger package would suit, for the Opportunities
 * screen's browser test.
 *
 * Each has its own organization, so no other fixture can book something for
 * the advertiser who has to have nothing booked. Rebuilt every run: the
 * campaigns and any dismissal of them are deleted first.
 *
 * Run through `wp eval-file`. Prints the ending, lapsed, clicks and upgrade
 * organization ids, comma-separated.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Admin\Forecast_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Sales_Opportunity_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Workflow\Rollup_Reconciler;
use Aggressive\Ads\Workflow\Sales_Opportunities;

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
 * @return array{org: int, campaign: int, item: int}
 */
$aggr_seed = static function ( string $name, string $slug, string $title, string $status, int $ends ) use ( $aggr_org_names, $aggr_dismissals, $aggr_container, $aggr_package, $aggr_placement ): array {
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
	update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
	update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
	update_post_meta( $campaign, Campaign_Repository::META_START_TS, $end - ( 30 * DAY_IN_SECONDS ) );
	update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end );
	add_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $aggr_placement );

	$item = $aggr_container->get( Line_Item_Repository::class )->ensure_default( $campaign );

	if ( null === $item ) {
		WP_CLI::error( 'The opportunity fixture has no line item.' );
	}

	return array(
		'org'      => $org,
		'campaign' => $campaign,
		'item'     => (int) $item['id'],
	);
};

$aggr_ending = $aggr_seed( 'E2E Ending Org', 'e2e-opportunity-ending', 'E2E campaign about to end', Post_Statuses::LIVE, 6 );
$aggr_lapsed = $aggr_seed( 'E2E Lapsed Org', 'e2e-opportunity-lapsed', 'E2E campaign never repeated', Post_Statuses::COMPLETE, -45 );
$aggr_clicks = $aggr_seed( 'E2E Fewer Clicks Org', 'e2e-opportunity-clicks', 'E2E campaign losing clicks', Post_Statuses::LIVE, 40 );
$aggr_served = $aggr_seed( 'E2E Upgrade Org', 'e2e-opportunity-upgrade', 'E2E campaign that delivered', Post_Statuses::COMPLETE, -4 );

// Two whole weeks of one ad, inside days already reconciled so no later
// reconciliation rebuilds them from an event ledger that has nothing.
if ( '' === $aggr_container->get( Rollup_Reconciler::class )->reconciled_through() ) {
	update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), false );
}

$aggr_weeks   = $aggr_container->get( Sales_Opportunities::class )->basis()->weeks;
$aggr_rollups = $aggr_container->get( Rollup_Repository::class );
$aggr_ad      = $aggr_container->get( Creative_Repository::class )->create( $aggr_clicks['campaign'], $aggr_clicks['org'], $aggr_placement, array( 'alt_text' => 'E2E autumn sale' ) );

if ( null === $aggr_weeks || 0 === $aggr_ad ) {
	WP_CLI::error( 'The ad losing clicks could not be made.' );
}

foreach ( array( 120, 60 ) as $aggr_week => $aggr_count ) {
	$aggr_rollups->increment( 'impressions', $aggr_placement, $aggr_clicks['campaign'], $aggr_weeks[ $aggr_week ], $aggr_clicks['item'], $aggr_clicks['org'], $aggr_ad );

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture; raising one real row's counts.
	$wpdb->query( $wpdb->prepare( 'UPDATE %i SET impressions = 10000, clicks = %d WHERE creative_id = %d AND day_utc = %s', $aggr_rollups->table_name(), $aggr_count, $aggr_ad, $aggr_weeks[ $aggr_week ] ) );
}

// A package with one more placement, both forecast, for an advertiser whose
// campaign met its goal.
$aggr_second = $aggr_fixture( Post_Types::PLACEMENT, 'e2e-opportunity-second', 'E2E second opportunity slot' );
update_post_meta( $aggr_second, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_second, Placement_Repository::META_SIZE, '300x250' );

$aggr_larger = $aggr_fixture( Post_Types::PACKAGE, 'e2e-opportunity-larger', 'E2E Opportunity takeover' );
delete_post_meta( $aggr_larger, Package_Repository::META_PLACEMENT_ID );
add_post_meta( $aggr_larger, Package_Repository::META_PLACEMENT_ID, $aggr_placement );
add_post_meta( $aggr_larger, Package_Repository::META_PLACEMENT_ID, $aggr_second );
update_post_meta( $aggr_larger, Package_Repository::META_DURATION_DAYS, 30 );
update_post_meta( $aggr_larger, Package_Repository::META_PRICE_CENTS, 90000 );
update_post_meta( $aggr_larger, Package_Repository::META_CURRENCY, 'USD' );
update_post_meta( $aggr_larger, Package_Repository::META_IS_ACTIVE, 1 );

$aggr_window = $aggr_container->get( Forecast_Data::class )->default_window();

foreach ( array( $aggr_placement, $aggr_second ) as $aggr_slot ) {
	$aggr_container->get( Forecast_Repository::class )->record(
		$aggr_slot,
		'page',
		$aggr_window['from'],
		$aggr_window['to'],
		array(
			'estimate'      => 100000,
			'optimistic'    => 120000,
			'confidence'    => 'high',
			'days_observed' => 30,
			'days_forecast' => 30,
		)
	);
}

$aggr_container->get( Shortfall_Repository::class )->record_final(
	array(
		'campaign_id'   => $aggr_served['campaign'],
		'line_item_id'  => $aggr_served['item'],
		'org_id'        => $aggr_served['org'],
		'metric'        => 'impressions',
		'goal'          => 1000,
		'delivered'     => 1000,
		'threshold_pct' => 90,
	),
	Shortfall_Repository::MET,
	time()
);

echo esc_html( implode( ',', array( $aggr_ending['org'], $aggr_lapsed['org'], $aggr_clicks['org'], $aggr_served['org'] ) ) );
