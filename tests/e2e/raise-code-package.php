<?php
/**
 * Puts the E2E code package's price up. `seed-code-draft.php` puts it back.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Repository\Package_Repository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

$aggr_package = get_page_by_path( 'e2e-code-package', OBJECT, Post_Types::PACKAGE );

if ( ! $aggr_package instanceof WP_Post ) {
	WP_CLI::error( 'The E2E code package does not exist; seed-code-draft.php runs first.' );
}

update_post_meta( $aggr_package->ID, Package_Repository::META_PRICE_CENTS, 60000 );
