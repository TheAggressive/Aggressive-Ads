<?php
/**
 * Deleting the plugin takes everything it stored, except the business record.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Uninstaller;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use WP_UnitTestCase;

/**
 * Two kinds of check. The declarations are compared with what the source
 * schedules and stores, so the next job or account record cannot be forgotten;
 * and the real `uninstall.php` is run, so a step nobody calls fails too.
 *
 * Running it is safe only because of `swallow_drops()`: a dropped table cannot
 * be rolled back, and `UninstallOptionsTest` records what that did to the rest
 * of the suite. Options, cron and account records are rows, which roll back.
 */
final class UninstallTest extends WP_UnitTestCase {

	/**
	 * Tables the uninstaller asked to drop.
	 *
	 * @var list<string>
	 */
	private array $dropped = array();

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

	/** A job on the schedule that uninstall does not know about would fire forever. */
	public function test_every_hook_the_source_schedules_is_declared_for_uninstall(): void {
		$scheduled = array();

		foreach ( $this->sources() as $file => $source ) {
			preg_match_all( "/const (?:string )?\w*HOOK\s*=\s*'(aggr_\w+)'/", $source, $constants );
			array_push( $scheduled, ...$constants[1] );

			// A hook named any other way is one the search above cannot see.
			preg_match_all( '/(?:wp_schedule_event|wp_schedule_single_event|->delivery->schedule_retry)\((.*?)\);/s', $source, $calls );

			foreach ( $calls[1] as $arguments ) {
				$this->assertTrue(
					1 === preg_match( '/self::\w*HOOK\b/', $arguments ) || str_ends_with( $file, 'class-notification-delivery.php' ),
					"{$file} schedules a hook that is not one of its own HOOK constants."
				);
			}
		}

		$this->assertGreaterThan( 10, count( $scheduled ), 'The search found no hooks, so it checked nothing.' );
		$this->assertSame(
			array(),
			array_values( array_diff( $scheduled, Uninstaller::cron_hooks() ) ),
			'These jobs would survive uninstall. Add them to Uninstaller::cron_hooks().'
		);

		foreach ( $scheduled as $hook ) {
			$this->assertTrue( has_action( $hook ), "{$hook} is scheduled and nothing listens for it." );
		}
	}

	/** The same, for what is stored against a WordPress account. */
	public function test_every_account_record_the_source_writes_is_declared_for_uninstall(): void {
		$written = array();

		foreach ( $this->sources() as $file => $source ) {
			preg_match_all( "/(?:update|add)_user_(?:meta|option)\(\s*[^,]+,\s*([^,]+),|(?:update|add)_metadata\(\s*'user',\s*[^,]+,\s*([^,]+),/", $source, $calls, PREG_SET_ORDER );

			foreach ( $calls as $call ) {
				$key = trim( (string) end( $call ) );

				$this->assertMatchesRegularExpression( '/^self::META_\w+$/', $key, "{$file} writes an account record under a key this cannot check." );
				$this->assertStringEndsWith( 'class-user-repository.php', $file, 'Account records are written by User_Repository only.' );

				$written[] = constant( User_Repository::class . '::' . substr( $key, 6 ) );
			}
		}

		$this->assertNotEmpty( $written, 'The search found no account records, so it checked nothing.' );
		$this->assertSame(
			array(),
			array_values( array_diff( $written, User_Repository::meta_keys() ) ),
			'These would survive uninstall. Add them to User_Repository::meta_keys().'
		);
	}

	/**
	 * The same, for options. `UninstallOptionsTest` sweeps the ones a test site
	 * happens to hold; a cursor written only once a page fills was never there.
	 */
	public function test_every_option_the_source_names_is_declared_for_uninstall(): void {
		$named = array();

		foreach ( $this->sources() as $source ) {
			preg_match_all( '/\b(?:get|add|update)_option\(\s*(?:\'(aggr_\w+)\'|(\\\\?[A-Za-z_\\\\]+)::(\w+))/', $source, $calls, PREG_SET_ORDER );

			foreach ( $calls as $call ) {
				$named[] = '' !== $call[1] ? $call[1] : $this->constant_in( $source, $call[2], $call[3] );
			}
		}

		$named = array_unique( array_filter( $named, static fn ( string $option ): bool => str_starts_with( $option, 'aggr_' ) ) );

		$this->assertGreaterThan( 15, count( $named ), 'The search found too few options to have worked.' );
		$this->assertSame(
			array(),
			array_values( array_diff( $named, Installer::options() ) ),
			'These options would survive uninstall. Add them to Installer::options().'
		);
	}

	/** Uninstall as WordPress runs it, then again having asked for the content to go. */
	public function test_uninstalling_leaves_only_the_business_record(): void {
		global $wpdb;

		$tables   = $this->plugin_tables();
		$user     = self::factory()->user->create();
		$users    = new User_Repository();
		$campaign = self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::LIVE,
			)
		);

		Plugin::instance()->container()->get( Settings::class )->save( Plugin::instance()->container()->get( Settings::class )->get() );
		$this->assertTrue( $users->store_acting_as( $user, 7, time() + HOUR_IN_SECONDS ) );
		update_user_meta( $user, User_Repository::META_EMAIL_CHANGE, array( 'email' => 'new@example.com' ) );
		update_user_meta( $user, 'somebody_elses', 'kept' );

		foreach ( Uninstaller::cron_hooks() as $hook ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook );
			// As a retry is stored: with arguments.
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, $hook, array( $campaign, 2 ) );
		}
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'somebody_elses_job' );

		$this->assertGreaterThan( 20, count( $tables ) );
		$this->assertNotSame( array(), $this->stored_options() );
		$this->assertTrue( get_role( 'administrator' )->has_cap( Capabilities::all()[0] ) );

		$this->swallow_drops();

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( AGGR_PLUGIN_FILE ) );
		}

		require AGGR_PLUGIN_DIR . 'uninstall.php';

		sort( $this->dropped );
		$this->assertSame( $tables, $this->dropped, 'Uninstall and install disagree about which tables exist.' );
		$this->assertSame( array(), $this->stored_options(), 'Options survived uninstall.' );
		$this->assertSame( array(), $this->scheduled_hooks(), 'Jobs survived uninstall.' );
		$this->assertSame(
			array(),
			$wpdb->get_col( "SELECT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE '%aggr\\_%'" ),
			'Account records survived uninstall.'
		);

		foreach ( array_keys( Roles::definitions() ) as $role ) {
			$this->assertNull( get_role( $role ) );
		}
		foreach ( Capabilities::all() as $capability ) {
			$this->assertFalse( get_role( 'administrator' )->has_cap( $capability ), "Administrators kept {$capability}." );
		}

		$this->assertSame( 'kept', get_user_meta( $user, 'somebody_elses', true ) );
		$this->assertIsInt( wp_next_scheduled( 'somebody_elses_job' ) );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $campaign ), 'Campaigns are kept unless their deletion was asked for.' );

		aggr_uninstall_delete_content();

		$this->assertNull( get_post( $campaign ), 'Asked for, and the campaign is still there.' );
	}

	/**
	 * Every PHP file the plugin runs.
	 *
	 * @return array<string, string> Path to source.
	 */
	private function sources(): array {
		$sources = array();

		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( AGGR_PLUGIN_DIR . 'inc', \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$sources[ $file->getPathname() ] = (string) file_get_contents( $file->getPathname() );
			}
		}

		return $sources;
	}

	/**
	 * The value of a class constant, as one file refers to it.
	 *
	 * @param string $source   The file.
	 * @param string $owner    `self`, an imported or sibling class, or a full name.
	 * @param string $constant Constant.
	 */
	private function constant_in( string $source, string $owner, string $constant ): string {
		preg_match( '/^namespace ([\w\\\\]+);/m', $source, $namespace );

		if ( 'self' === $owner ) {
			preg_match( '/^(?:final |abstract |readonly )*(?:class|trait) (\w+)/m', $source, $own );
			$owner = $own[1];
		}

		if ( 1 === preg_match( '/^use ([\w\\\\]+\\\\' . preg_quote( $owner, '/' ) . ');/m', $source, $import ) ) {
			$owner = $import[1];
		} elseif ( ! str_starts_with( $owner, '\\' ) ) {
			$owner = $namespace[1] . '\\' . $owner;
		}

		return (string) ( new \ReflectionClassConstant( $owner, $constant ) )->getValue();
	}

	/** Records each table drop and runs a harmless query in its place. */
	private function swallow_drops(): void {
		add_filter(
			'query',
			function ( string $query ): string {
				if ( 1 !== preg_match( '/^\s*DROP TABLE IF EXISTS `?(\w+)`?/', $query, $match ) ) {
					return $query;
				}

				$this->dropped[] = $match[1];

				return 'SELECT 1';
			},
			1
		);
	}

	/**
	 * Tables installed on this site.
	 *
	 * @return list<string>
	 */
	private function plugin_tables(): array {
		global $wpdb;

		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'aggr_' ) . '%' ) );
		sort( $tables );

		return $tables;
	}

	/**
	 * Options the plugin owns.
	 *
	 * @return list<string>
	 */
	private function stored_options(): array {
		global $wpdb;

		return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'aggr\\_%'" );
	}

	/**
	 * Jobs of the plugin's still on the schedule.
	 *
	 * @return list<string>
	 */
	private function scheduled_hooks(): array {
		$hooks = array();

		foreach ( _get_cron_array() as $events ) {
			array_push( $hooks, ...array_keys( $events ) );
		}

		return array_values( array_filter( $hooks, static fn ( string $hook ): bool => str_starts_with( $hook, 'aggr_' ) ) );
	}
}
