<?php
/**
 * Migration walker behaviour.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Upgrade;

use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Install\Upgrader;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Roles;
use RuntimeException;
use WP_UnitTestCase;

/**
 * The walker's failure behaviour is the part that matters, and it is normally
 * first exercised during a real production upgrade — which is the worst
 * possible time to discover it is wrong. The migration map is a constructor
 * argument specifically so it can be driven here instead.
 */
final class UpgraderTest extends WP_UnitTestCase {

	/**
	 * Audit persistence.
	 *
	 * @var Audit_Repository
	 */
	private Audit_Repository $audit;

	/**
	 * Installer collaborator.
	 *
	 * @var Installer
	 */
	private Installer $installer;

	/**
	 * Steps recorded by the test migrations, in the order they ran.
	 *
	 * @var array<int, int>
	 */
	private array $ran = array();

	/**
	 * Builds collaborators and clears any lock left by another test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->audit     = new Audit_Repository();
		$this->installer = new Installer( $this->audit, new Roles() );
		$this->ran       = array();

		delete_option( Installer::OPTION_UPGRADE_LOCK );
	}

	/**
	 * Builds a migration step that records having run.
	 *
	 * @param int $version The version the step produces.
	 * @return callable(): void
	 */
	private function recording_step( int $version ): callable {
		return function () use ( $version ): void {
			$this->ran[] = $version;
		};
	}

	/**
	 * Builds a migration step that fails, as a bad ALTER would.
	 *
	 * @param string $message Failure message.
	 * @return callable(): void
	 */
	private function failing_step( string $message ): callable {
		return static function () use ( $message ): void {
			throw new RuntimeException( $message );
		};
	}

	/**
	 * Puts the site one version behind so the upgrader has work to do.
	 *
	 * @param int $db_version The db version to pretend is stored.
	 * @return void
	 */
	private function pretend_site_is_behind( int $db_version = Schema::BASELINE ): void {
		$this->installer->install();

		update_option( Installer::OPTION_DB_VERSION, $db_version );
		update_option( Installer::OPTION_PLUGIN_VERSION, '0.0.1' );
	}

	/**
	 * With every version current, the upgrader does nothing at all.
	 *
	 * This runs on every request, so "nothing to do" must be genuinely cheap
	 * and genuinely inert.
	 *
	 * @return void
	 */
	public function test_does_nothing_when_versions_are_current(): void {
		$this->installer->install();

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array( 999 => $this->recording_step( 999 ) )
		);

		$this->assertFalse( $upgrader->needs_work() );

		$upgrader->maybe_upgrade();

		$this->assertSame( array(), $this->ran, 'A migration ran while every version was current.' );
	}

	/**
	 * A stale plugin version is enough to trigger the check.
	 *
	 * @return void
	 */
	public function test_a_stale_plugin_version_needs_work(): void {
		$this->installer->install();

		update_option( Installer::OPTION_PLUGIN_VERSION, '0.0.1' );

		$upgrader = new Upgrader( $this->installer, $this->audit );

		$this->assertTrue( $upgrader->needs_work() );
	}

	/**
	 * Steps run in ascending version order regardless of declaration order.
	 *
	 * A step added out of sequence during a merge must still run in the right
	 * place; relying on array literal order makes correctness a property of
	 * how a conflict was resolved.
	 *
	 * @return void
	 */
	public function test_migrations_run_in_version_order(): void {
		$this->pretend_site_is_behind();

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array(
				Schema::BASELINE + 3 => $this->recording_step( Schema::BASELINE + 3 ),
				Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ),
				Schema::BASELINE + 2 => $this->recording_step( Schema::BASELINE + 2 ),
			)
		);

		$upgrader->maybe_upgrade();

		$this->assertSame( array( Schema::BASELINE + 1, Schema::BASELINE + 2, Schema::BASELINE + 3 ), $this->ran );
		$this->assertSame( Schema::BASELINE + 3, (int) get_option( Installer::OPTION_DB_VERSION ) );
	}

	/**
	 * A step already applied is skipped.
	 *
	 * @return void
	 */
	public function test_already_applied_steps_are_skipped(): void {
		$this->pretend_site_is_behind( Schema::BASELINE + 2 );

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array(
				Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ),
				Schema::BASELINE + 2 => $this->recording_step( Schema::BASELINE + 2 ),
				Schema::BASELINE + 3 => $this->recording_step( Schema::BASELINE + 3 ),
			)
		);

		$upgrader->maybe_upgrade();

		$this->assertSame( array( Schema::BASELINE + 3 ), $this->ran );
	}

	/**
	 * A failing step stops the walk at the last version that succeeded.
	 *
	 * This is the whole reason each step stamps its own version. Resuming at
	 * the first unfinished step means a fatal never replays a completed ALTER;
	 * a single bump after the loop would re-run everything from the beginning,
	 * which is how one bad deploy becomes a corrupted schema.
	 *
	 * @return void
	 */
	public function test_a_failing_step_leaves_the_version_at_the_last_success(): void {
		$this->pretend_site_is_behind();

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array(
				Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ),
				Schema::BASELINE + 2 => $this->failing_step( 'ALTER failed' ),
				Schema::BASELINE + 3 => $this->recording_step( Schema::BASELINE + 3 ),
			)
		);

		$upgrader->maybe_upgrade();

		$this->assertSame( array( Schema::BASELINE + 1 ), $this->ran, 'The step after a failure ran.' );
		$this->assertSame( Schema::BASELINE + 1, (int) get_option( Installer::OPTION_DB_VERSION ) );
	}

	/**
	 * A failure is recorded rather than swallowed silently.
	 *
	 * @return void
	 */
	public function test_a_version_that_cannot_be_recorded_stops_the_walk(): void {
		$this->pretend_site_is_behind();

		$refuse = static fn ( mixed $value, mixed $old ): mixed => Schema::BASELINE + 2 === (int) $value ? $old : $value;
		add_filter( 'pre_update_option_' . Installer::OPTION_DB_VERSION, $refuse, 10, 2 );

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array(
				Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ),
				Schema::BASELINE + 2 => $this->recording_step( Schema::BASELINE + 2 ),
				Schema::BASELINE + 3 => $this->recording_step( Schema::BASELINE + 3 ),
			)
		);

		try {
			$upgrader->maybe_upgrade();
		} finally {
			remove_filter( 'pre_update_option_' . Installer::OPTION_DB_VERSION, $refuse, 10 );
		}

		$this->assertSame( array( Schema::BASELINE + 1, Schema::BASELINE + 2 ), $this->ran, 'A step ran after its predecessor was not recorded.' );
		$this->assertSame( Schema::BASELINE + 1, Installer::stored_db_version() );

		$upgrader->maybe_upgrade();
		$this->assertSame( Schema::BASELINE + 3, Installer::stored_db_version() );
	}

	public function test_a_failing_step_writes_a_failed_audit_row(): void {
		global $wpdb;

		$this->pretend_site_is_behind();

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array( Schema::BASELINE + 1 => $this->failing_step( 'ALTER failed' ) )
		);

		$upgrader->maybe_upgrade();

		$table = $this->audit->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( "SELECT * FROM {$table} WHERE event = 'plugin.upgrade_failed' ORDER BY id DESC LIMIT 1", ARRAY_A );

		$this->assertNotNull( $row );
		$this->assertSame( 'failed', $row['outcome'] );
		$this->assertSame( 'Database upgrade did not complete.', $row['message'] );
	}

	public function test_failed_forward_ddl_does_not_stamp_the_migration_complete(): void {
		global $wpdb;

		$this->pretend_site_is_behind( 50 );
		$proposals = new \Aggressive\Ads\Repository\Proposal_Repository();
		$table     = $proposals->lines_table();

		// The schema-50 fixture lacks the conversion columns.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN converted_at_ts, DROP COLUMN conversion_error', $table ) );

		$fail = static fn ( string $query ): string => str_contains( strtoupper( $query ), 'ALTER TABLE' ) && str_contains( $query, $table ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old  = $wpdb->suppress_errors( true );

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			\Aggressive\Ads\Install\Migration_Map::steps( \Aggressive\Ads\Plugin::instance()->container() )
		);

		try {
			$upgrader->maybe_upgrade();
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( 50, Installer::stored_db_version() );
		$this->assertFalse( get_option( Installer::OPTION_UPGRADE_LOCK ) );
		$upgrader->maybe_upgrade();
		$this->assertSame( Schema::DB_VERSION, Installer::stored_db_version() );
	}

	/**
	 * A site at the baseline walks every real step to the current version.
	 *
	 * The tests above each start one version behind, or use stand-in steps.
	 * This is the only one that runs the real map end to end, which is the
	 * path the 2.0.0 checklist names. A version with no step ends the walk
	 * short of `DB_VERSION`, and the site then reports an unfinished upgrade
	 * and holds its services on every request, so the map is checked for a
	 * gap before it is run.
	 *
	 * @return void
	 */
	public function test_a_baseline_site_walks_every_real_step_to_the_current_version(): void {
		global $wpdb;

		$steps = \Aggressive\Ads\Install\Migration_Map::steps( \Aggressive\Ads\Plugin::instance()->container() );
		$this->assertSame( range( Schema::BASELINE + 1, Schema::DB_VERSION ), array_keys( $steps ), 'Every version after the baseline needs exactly one step.' );

		$this->pretend_site_is_behind();
		( new Upgrader( $this->installer, $this->audit, $steps ) )->maybe_upgrade();

		$this->assertSame( Schema::DB_VERSION, Installer::stored_db_version() );
		$this->assertFalse( get_option( Installer::OPTION_UPGRADE_LOCK ) );

		$table = $this->audit->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$events = $wpdb->get_col( "SELECT event FROM {$table} WHERE event IN ( 'plugin.migrated', 'plugin.upgrade_failed' ) ORDER BY id" );

		$this->assertSame( array_fill( 0, count( $steps ), 'plugin.migrated' ), $events );
	}

	public function test_a_site_at_51_gains_dismissals_and_the_renewal_index(): void {
		global $wpdb;

		$this->pretend_site_is_behind( 51 );
		$renewals = ( new \Aggressive\Ads\Repository\Renewal_Repository() )->table_name();
		$indexes  = static fn (): array => array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $renewals ), ARRAY_A ), 'Key_name' );

		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX org_state', $renewals ) );
		$this->assertNotContains( 'org_state', $indexes() );

		$ran      = array();
		$watch    = static function ( string $query ) use ( &$ran ): string {
			$ran[] = $query;

			return $query;
		};
		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			\Aggressive\Ads\Install\Migration_Map::steps( \Aggressive\Ads\Plugin::instance()->container() )
		);

		add_filter( 'query', $watch );
		$upgrader->maybe_upgrade();
		remove_filter( 'query', $watch );

		$this->assertSame( Schema::DB_VERSION, Installer::stored_db_version() );
		$this->assertContains( 'org_state', $indexes() );

		// The step read the dismissals table back: it would have thrown, and
		// left the version behind, had the table not been there.
		$dismissals = ( new \Aggressive\Ads\Repository\Sales_Opportunity_Repository() )->table_name();
		$this->assertNotSame( array(), array_filter( $ran, static fn ( string $query ): bool => str_contains( $query, 'SHOW INDEX' ) && str_contains( $query, $dismissals ) ) );
	}

	public function test_a_site_at_52_gains_the_code_tables(): void {
		$this->pretend_site_is_behind( 52 );

		$ran      = array();
		$watch    = static function ( string $query ) use ( &$ran ): string {
			$ran[] = $query;

			return $query;
		};
		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			\Aggressive\Ads\Install\Migration_Map::steps( \Aggressive\Ads\Plugin::instance()->container() )
		);

		add_filter( 'query', $watch );
		$upgrader->maybe_upgrade();
		remove_filter( 'query', $watch );

		$this->assertSame( Schema::DB_VERSION, Installer::stored_db_version() );

		// The step read both tables back, so a missing one would have thrown.
		$codes = new \Aggressive\Ads\Repository\Campaign_Code_Repository();

		foreach ( array( $codes->codes_table(), $codes->uses_table() ) as $table ) {
			$this->assertNotSame( array(), array_filter( $ran, static fn ( string $query ): bool => str_contains( $query, 'SHOW INDEX' ) && str_contains( $query, $table ) ), $table );
		}
	}

	public function test_a_site_at_53_keeps_its_codes_as_discounts(): void {
		global $wpdb;

		$codes = new \Aggressive\Ads\Repository\Campaign_Code_Repository();
		$table = $codes->codes_table();

		// phpcs:disable WordPress.DB -- Puts this plugin's own table back to schema 53.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		$wpdb->query( "CREATE TABLE {$table} ( id bigint(20) unsigned NOT NULL AUTO_INCREMENT, code varchar(40) NOT NULL, percent tinyint(3) unsigned NOT NULL DEFAULT 0, amount_minor bigint(20) unsigned NOT NULL DEFAULT 0, currency char(3) NOT NULL DEFAULT '', package_ids text NOT NULL, first_only tinyint(1) NOT NULL DEFAULT 0, starts_at bigint(20) unsigned NOT NULL DEFAULT 0, ends_at bigint(20) unsigned NOT NULL, max_uses int(10) unsigned NOT NULL DEFAULT 0, max_per_org int(10) unsigned NOT NULL DEFAULT 0, note varchar(500) NOT NULL DEFAULT '', state varchar(16) NOT NULL, created_by bigint(20) unsigned NOT NULL DEFAULT 0, created_at bigint(20) unsigned NOT NULL, PRIMARY KEY  (id), UNIQUE KEY code (code) )" );
		$wpdb->query( "INSERT INTO {$table} (code, percent, package_ids, ends_at, state, created_at) VALUES ('SPRING20', 20, '', 2000000000, 'active', 1), ('SUMMER30', 30, '', 2000000000, 'active', 1)" );
		// phpcs:enable WordPress.DB

		$this->assertWPError( self::quietly( static fn () => $codes->find_by_secret( str_repeat( 'a', 64 ) ) ), 'The table starts without the new columns.' );

		$this->pretend_site_is_behind( 53 );
		( new Upgrader(
			$this->installer,
			$this->audit,
			\Aggressive\Ads\Install\Migration_Map::steps( \Aggressive\Ads\Plugin::instance()->container() )
		) )->maybe_upgrade();

		$this->assertSame( Schema::DB_VERSION, Installer::stored_db_version() );

		// Two codes without a hash, so the unique key allows any number of them.
		foreach ( array( 'SPRING20', 'SUMMER30' ) as $name ) {
			$code = $codes->find_by_code( $name );
			$this->assertIsArray( $code );
			$this->assertSame( array( 'discount', 0, '', 0 ), array( $code['kind'], $code['org_id'], $code['payment_ref'], $code['paid_at'] ) );
		}

		$this->assertNull( $codes->find_by_secret( str_repeat( 'a', 64 ) ) );
	}

	/**
	 * Runs something whose database error is expected.
	 *
	 * @param callable(): mixed $read What to run.
	 * @return mixed
	 */
	private static function quietly( callable $read ): mixed {
		global $wpdb;

		$before = $wpdb->suppress_errors( true );
		$found  = $read();
		$wpdb->suppress_errors( $before );

		return $found;
	}

	/**
	 * The lock is released even when a step throws.
	 *
	 * Without the finally, one failed upgrade wedges the site: the lock is
	 * never released and every later request declines to do anything.
	 *
	 * @return void
	 */
	public function test_the_lock_is_released_after_a_failure(): void {
		$this->pretend_site_is_behind();

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array( Schema::BASELINE + 1 => $this->failing_step( 'boom' ) )
		);

		$upgrader->maybe_upgrade();

		$this->assertFalse( get_option( Installer::OPTION_UPGRADE_LOCK ) );
	}

	/**
	 * A held lock stops a second request from migrating concurrently.
	 *
	 * @return void
	 */
	public function test_a_held_lock_prevents_a_concurrent_upgrade(): void {
		$this->pretend_site_is_behind();

		// Another request is mid-upgrade, right now.
		add_option( Installer::OPTION_UPGRADE_LOCK, time(), '', false );

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array( Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ) )
		);

		$upgrader->maybe_upgrade();

		$this->assertSame( array(), $this->ran, 'Two requests migrated at the same time.' );
	}

	/**
	 * A lock left by a request that died is cleared and the upgrade proceeds.
	 *
	 * @return void
	 */
	public function test_a_stale_lock_is_cleared(): void {
		$this->pretend_site_is_behind();

		// A lock from a request that fataled an hour ago.
		add_option( Installer::OPTION_UPGRADE_LOCK, time() - 3600, '', false );

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array( Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ) )
		);

		$upgrader->maybe_upgrade();

		$this->assertSame( array( Schema::BASELINE + 1 ), $this->ran, 'A stale lock permanently wedged the upgrade.' );
	}

	/**
	 * The upgrade lock is never autoloaded.
	 *
	 * It is written and deleted rather than read, and an autoloaded option that
	 * churns is a cache-invalidation cost for nothing.
	 *
	 * @return void
	 */
	public function test_the_lock_option_is_not_autoloaded(): void {
		global $wpdb;

		$this->pretend_site_is_behind();

		$observed = null;

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array(
				Schema::BASELINE + 1 => static function () use ( &$observed, $wpdb ): void {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$observed = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
							Installer::OPTION_UPGRADE_LOCK
						)
					);
				},
			)
		);

		$upgrader->maybe_upgrade();

		$this->assertNotNull( $observed, 'The lock was not held while a migration ran.' );
		$this->assertNotSame( 'yes', $observed );
	}

	/**
	 * Data older than the baseline is never migrated: no step exists for it.
	 *
	 * @return void
	 */
	public function test_a_database_older_than_the_baseline_is_left_alone(): void {
		$this->pretend_site_is_behind( Schema::BASELINE - 1 );

		$upgrader = new Upgrader(
			$this->installer,
			$this->audit,
			array( Schema::BASELINE + 1 => $this->recording_step( Schema::BASELINE + 1 ) )
		);

		$this->assertTrue( Installer::predates_baseline() );
		$this->assertFalse( $upgrader->needs_work(), 'Old data was treated as upgradable.' );

		$upgrader->maybe_upgrade();

		$this->assertSame( array(), $this->ran );
		$this->assertSame( Schema::BASELINE - 1, (int) get_option( Installer::OPTION_DB_VERSION ) );
	}

	/**
	 * Reactivating over old data must not stamp it current.
	 *
	 * Otherwise a deactivate and reactivate would serve from tables whose data
	 * was never converted.
	 *
	 * @return void
	 */
	public function test_reinstalling_over_data_older_than_the_baseline_does_not_stamp_it(): void {
		$this->pretend_site_is_behind( Schema::BASELINE - 1 );

		$this->installer->install();

		$this->assertSame( Schema::BASELINE - 1, (int) get_option( Installer::OPTION_DB_VERSION ) );
	}

	/**
	 * A fresh site and a site at the baseline are both supported.
	 *
	 * @return void
	 */
	public function test_only_a_stored_version_below_the_baseline_predates_it(): void {
		delete_option( Installer::OPTION_DB_VERSION );
		$this->assertFalse( Installer::predates_baseline(), 'A fresh site was refused.' );

		update_option( Installer::OPTION_DB_VERSION, Schema::BASELINE );
		$this->assertFalse( Installer::predates_baseline(), 'The baseline itself was refused.' );

		update_option( Installer::OPTION_DB_VERSION, 1 );
		$this->assertTrue( Installer::predates_baseline() );
	}

	/**
	 * A schema behind the code holds the plugin until the upgrade finishes,
	 * except a site whose data predates the baseline, which no upgrade fixes.
	 *
	 * @return void
	 */
	public function test_an_unfinished_upgrade_is_pending(): void {
		delete_option( Installer::OPTION_DB_VERSION );
		$this->assertTrue( Installer::upgrade_pending(), 'A site whose install failed was not held.' );

		update_option( Installer::OPTION_DB_VERSION, Schema::DB_VERSION - 1 );
		$this->assertTrue( Installer::upgrade_pending(), 'A half-finished upgrade was not held.' );

		update_option( Installer::OPTION_DB_VERSION, Schema::DB_VERSION );
		$this->assertFalse( Installer::upgrade_pending() );

		update_option( Installer::OPTION_DB_VERSION, Schema::DB_VERSION + 1 );
		$this->assertFalse( Installer::upgrade_pending(), 'Newer data than the code was held.' );

		update_option( Installer::OPTION_DB_VERSION, Schema::BASELINE - 1 );
		$this->assertFalse( Installer::upgrade_pending(), 'Data no upgrade can bring forward was reported as pending.' );
	}

	/**
	 * While the upgrade is unfinished, nothing reads the half-built schema, the
	 * administrator is told, and updates still arrive.
	 *
	 * Uses a plugin instance of its own: the shared one started its services
	 * when the suite booted.
	 *
	 * @return void
	 */
	public function test_an_unfinished_upgrade_holds_every_service_but_updates(): void {
		$class  = new \ReflectionClass( \Aggressive\Ads\Plugin::class );
		$plugin = $class->newInstanceWithoutConstructor();
		$class->getConstructor()->invoke( $plugin );
		$class->getMethod( 'register_services' )->invoke( $plugin );
		update_option( Installer::OPTION_DB_VERSION, Schema::DB_VERSION - 1 );
		// The updater stays off on a checkout; this asks whether it is started, not whether it may run.
		add_filter( 'aggr_enable_plugin_updates', '__return_true' );

		$plugin->init_services();

		$services = $plugin->container();
		$this->assertNotFalse( has_action( 'admin_notices', array( $plugin, 'show_upgrade_pending_notice' ) ) );
		$this->assertNotFalse( has_filter( 'pre_set_site_transient_update_plugins', array( $services->get( \Aggressive\Ads\Update\Plugin_Updates::class ), 'check' ) ), 'A release that fixes the upgrade could not arrive.' );
		$this->assertFalse( has_action( 'init', array( $services->get( \Aggressive\Ads\Core\Post_Types::class ), 'register' ) ), 'A service started on a half-built schema.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		$plugin->show_upgrade_pending_notice();
		$this->assertStringContainsString( 'database upgrade has not finished', (string) ob_get_clean() );
	}
}
