<?php
/**
 * A single proposal.
 *
 * Resolved here, before the document starts, so a proposal the caller may not
 * read is answered with a real 404 status.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Proposals_View_Data;
use Aggressive\Ads\Portal\Router;

$aggr_request = Plugin::instance()->container()->get( Router::class )->request();

// Another organization's proposal is the same null as one that does not
// exist, so ids cannot be probed for.
$aggr_view_data = Plugin::instance()->container()->get( Proposals_View_Data::class );

// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only choice of view.
$aggr_wants_order = isset( $_GET['view'] ) && 'order' === sanitize_key( wp_unslash( $_GET['view'] ) );
$aggr_order       = null !== $aggr_request && $aggr_wants_order ? $aggr_view_data->insertion_order( $aggr_request->object_id ) : null;
$aggr_offer       = null === $aggr_request || $aggr_wants_order ? null : $aggr_view_data->offer( $aggr_request->object_id );

if ( null !== $aggr_order ) {
	$aggr_screen = AGGR_PLUGIN_DIR . 'templates/portal/screens/insertion-order.php';
	/* translators: %d: proposal number. */
	$aggr_title = sprintf( __( 'Insertion order #%d', 'aggressive-ads' ), (int) $aggr_order['number'] );
} elseif ( null === $aggr_offer ) {
	status_header( 404 );
	nocache_headers();

	$aggr_screen = AGGR_PLUGIN_DIR . 'templates/portal/screens/proposal-not-found.php';
	$aggr_title  = __( 'Proposal not found', 'aggressive-ads' );
} else {
	$aggr_screen = AGGR_PLUGIN_DIR . 'templates/portal/screens/proposal.php';
	/* translators: %d: proposal number. */
	$aggr_title = sprintf( __( 'Proposal #%d', 'aggressive-ads' ), (int) $aggr_offer['id'] );
}

require AGGR_PLUGIN_DIR . 'templates/portal/base.php';
