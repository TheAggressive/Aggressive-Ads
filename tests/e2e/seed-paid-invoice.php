<?php
/**
 * A campaign sold and paid, for the Billing screen's credit and refund test.
 *
 * Run through `wp eval-file`. Prints the local invoice id, or 0.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-invoice.php';

echo (int) aggr_e2e_invoice( 'e2e-paid-invoice', 'E2E paid invoice', 'E2E-0001', true, time() + DAY_IN_SECONDS );
