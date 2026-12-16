<?php
/**
 * What the server sees when the inventory test's availability answer is not
 * the one expected: the forecast and reservations for the fixture placement,
 * the site timezone and clock, and the repository's own answer.
 *
 * Attached to the failing test's report, never run otherwise. The caller sets
 * $aggr_diag_placement, $aggr_diag_from and $aggr_diag_to before requiring it.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Inventory_Availability_Repository;
use Aggressive\Ads\Install\Schema;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! isset( $aggr_diag_placement, $aggr_diag_from, $aggr_diag_to ) ) {
	exit( 1 );
}

global $wpdb;

$aggr_diag_zone  = wp_timezone();
$aggr_diag_start = ( new DateTimeImmutable( $aggr_diag_from . ' 00:00:00', $aggr_diag_zone ) )->getTimestamp();
$aggr_diag_end   = ( new DateTimeImmutable( $aggr_diag_to . ' 23:59:59', $aggr_diag_zone ) )->getTimestamp();

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Diagnostic read of the fixture's own rows.
echo wp_json_encode(
	array(
		'timezone'     => $aggr_diag_zone->getName(),
		'now_utc'      => gmdate( 'Y-m-d H:i:s' ),
		'window'       => array( $aggr_diag_from, $aggr_diag_to, gmdate( 'Y-m-d H:i:s', $aggr_diag_start ), gmdate( 'Y-m-d H:i:s', $aggr_diag_end ) ),
		'latest'       => ( new Forecast_Repository() )->latest( (int) $aggr_diag_placement, 'page', (string) $aggr_diag_from, (string) $aggr_diag_to ),
		'forecasts'    => $wpdb->get_results( $wpdb->prepare( 'SELECT window_start, window_end, version, estimate, made_at FROM %i WHERE placement_id = %d', $wpdb->prefix . 'aggr_forecasts', $aggr_diag_placement ), ARRAY_A ),
		'reservations' => $wpdb->get_results( $wpdb->prepare( 'SELECT window_start, window_end, status, quantity FROM %i WHERE placement_id = %d', $wpdb->prefix . Schema::RESERVATIONS_TABLE, $aggr_diag_placement ), ARRAY_A ),
		'assessed'     => ( new Inventory_Availability_Repository() )->assess( array( (int) $aggr_diag_placement ), $aggr_diag_start, $aggr_diag_end, time() ),
	),
	JSON_PRETTY_PRINT
);
// phpcs:enable
