<?php
/**
 * Deleting the plugin from a network cleans every site and the shared accounts.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Multisite;

use Aggressive\Ads\Install\Uninstaller;
use Aggressive\Ads\Repository\User_Repository;
use WP_UnitTestCase;

/**
 * Table drops are recorded, never run: they cannot be rolled back, and the
 * other tests share these tables. See Integration\UninstallTest.
 */
final class NetworkUninstallTest extends WP_UnitTestCase {

	/** Roles are restored with the options table; the object holding them is not. */
	public function tear_down(): void {
		parent::tear_down();

		unset( $GLOBALS['wp_roles'] );
		wp_roles();
	}

	public function test_every_site_and_the_shared_accounts_are_cleaned(): void {
		$users = new User_Repository();
		$user  = self::factory()->user->create();
		$sites = array( get_current_blog_id(), (int) self::factory()->blog->create() );
		$hook  = Uninstaller::cron_hooks()[0];

		$this->assertTrue( $users->store_acting_as( $user, 7, time() + HOUR_IN_SECONDS ) );

		foreach ( $sites as $site ) {
			Uninstaller::on_site( $site, static fn () => wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook, array( 9 ) ) );
		}

		$dropped = array();
		add_filter(
			'query',
			static function ( string $query ) use ( &$dropped ): string {
				if ( 1 !== preg_match( '/^\s*DROP TABLE IF EXISTS `?(\w+)`?/', $query, $match ) ) {
					return $query;
				}

				$dropped[] = $match[1];

				return 'SELECT 1';
			},
			1
		);

		$told = array();
		Uninstaller::run_network(
			static function () use ( &$told ): void {
				$told[] = get_current_blog_id();
			}
		);

		foreach ( $sites as $site ) {
			$this->assertContains( $site, $told, 'A site was not told its schema had gone, so its content choice was ignored.' );

			Uninstaller::on_site(
				$site,
				function () use ( $hook, $dropped ): void {
					global $wpdb;

					$this->assertContains( $wpdb->prefix . 'aggr_audit_log', $dropped );
					$this->assertFalse( wp_next_scheduled( $hook, array( 9 ) ), 'A job survived on one of the sites.' );
				}
			);
		}

		$this->assertSame( '', get_user_meta( $user, User_Repository::META_ACTING_AS, true ), 'An account record survived a network uninstall.' );
	}
}
