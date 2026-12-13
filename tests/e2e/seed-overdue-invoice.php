<?php
/**
 * A campaign sold and invoiced, its invoice a day past due and unpaid, for
 * the Billing screen's overdue filter and write-off test.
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

echo (int) aggr_e2e_invoice( 'e2e-overdue-invoice', 'E2E overdue invoice', 'E2E-0002', false, time() - DAY_IN_SECONDS );
