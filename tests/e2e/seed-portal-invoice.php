<?php
/**
 * An open invoice for the seeded advertiser's own organization, for the
 * portal's billing page.
 *
 * Run through `wp eval-file`. Prints the local invoice id, or 0.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Org_Repository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

require_once __DIR__ . '/fixture-invoice.php';

$aggr_advertiser = get_user_by( 'email', 'advertiser@example.test' );
$aggr_orgs       = $aggr_advertiser instanceof WP_User ? Plugin::instance()->container()->get( Org_Repository::class )->org_ids_for_user( $aggr_advertiser->ID ) : array();

echo array() === $aggr_orgs ? '0' : (int) aggr_e2e_invoice( 'e2e-portal-invoice', 'E2E portal invoice', 'E2E-0003', false, time() + WEEK_IN_SECONDS, (int) $aggr_orgs[0] );
