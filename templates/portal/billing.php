<?php
/**
 * The billing screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aggr_screen = AGGR_PLUGIN_DIR . 'templates/portal/screens/billing.php';
$aggr_title  = __( 'Billing', 'aggressive-ads' );

require AGGR_PLUGIN_DIR . 'templates/portal/base.php';
