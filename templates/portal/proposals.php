<?php
/**
 * The organization's proposals.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aggr_screen = AGGR_PLUGIN_DIR . 'templates/portal/screens/proposals.php';
$aggr_title  = __( 'Proposals', 'aggressive-ads' );

require AGGR_PLUGIN_DIR . 'templates/portal/base.php';
