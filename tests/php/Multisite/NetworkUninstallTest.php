<?php
/**
 * Deleting the plugin from a network cleans every site and the shared accounts.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Multisite;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Uninstaller;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Roles;
use WP_UnitTestCase;

/**
 * Table drops are recorded, never run: they cannot be rolled back, and the
 * other tests share these tables. See Integration\UninstallTest.
 */
final class NetworkUninstallTest extends WP_UnitTestCase {

	/**
	 * Roles are restored with the options table; the cached option and the object
	 * built from it are not, and the next test would run without them.
	 */
	public function tear_down(): void {
		parent::tear_down();

		wp_cache_flush();
		unset( $GLOBALS['wp_roles'] );

		$this->assertNotNull( get_role( Roles::ADVERTISER ), 'This test took the roles away from the ones after it.' );
	}

	public function test_every_site_and_the_shared_accounts_are_cleaned(): void {
		$users = new User_Repository();
		$user  = self::factory()->user->create();
		$sites = array( get_current_blog_id(), (int) self::factory()->blog->create() );
		$hook  = Uninstaller::cron_hooks()[0];
		// Each site chooses for itself whether its campaigns go too.
		$campaigns = array();
		$deletes   = array_combine( $sites, array( false, true ) );
		Uninstaller::on_site( $sites[1], static fn () => update_option( Installer::OPTION_DELETE_DATA, true ) );

		$this->assertTrue( $users->store_acting_as( $user, 7, time() + HOUR_IN_SECONDS ) );

		foreach ( $sites as $site ) {
			Uninstaller::on_site(
				$site,
				static function () use ( $hook, $site, &$campaigns ): void {
					wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook, array( 9 ) );
					$campaigns[ $site ] = self::factory()->post->create( array( 'post_type' => Post_Types::CAMPAIGN ) );
				}
			);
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

		// As the Delete link runs it: over admin-ajax.php, which is no network screen.
		$this->assertFalse( is_network_admin() );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( AGGR_PLUGIN_FILE ) );
		}

		require AGGR_PLUGIN_DIR . 'uninstall.php';

		foreach ( $sites as $site ) {
			Uninstaller::on_site(
				$site,
				function () use ( $hook, $dropped, $site, $deletes, $campaigns ): void {
					global $wpdb;

					$this->assertContains( $wpdb->prefix . 'aggr_audit_log', $dropped );
					$this->assertFalse( wp_next_scheduled( $hook, array( 9 ) ), 'A job survived on one of the sites.' );
					$gone = null === get_post( $campaigns[ $site ] );
					$this->assertSame( $deletes[ $site ], $gone, 'A site\'s choice about its content was ignored.' );
				}
			);
		}

		$this->assertSame( '', get_user_meta( $user, User_Repository::META_ACTING_AS, true ), 'An account record survived a network uninstall.' );
	}
}
