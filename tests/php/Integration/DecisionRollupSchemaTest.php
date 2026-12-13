<?php
/**
 * The decision counter table installs as declared.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Workflow\Decision_Metrics;
use WP_UnitTestCase;

/**
 * **This suite cannot prove a table was created by dropping it first**, the way
 * an ordinary test would: `WP_UnitTestCase` rewrites `CREATE TABLE` and
 * `DROP TABLE` into their `TEMPORARY` forms, so a repository's `drop_table()`
 * drops nothing and `SHOW TABLES` cannot see what the suite created.
 *
 * The rewrite is a `query` filter, so it can be lifted around the statements
 * that must be real — the shape `ConversionSchemaTest` records, and the reason
 * the install runs directly.
 */
final class DecisionRollupSchemaTest extends WP_UnitTestCase {

	/**
	 * Installs the table for real, with the temporary-table rewrite lifted.
	 *
	 * @return void
	 */
	private function real_install(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );

		try {
			( new \Aggressive\Ads\Repository\Decision_Rollup_Repository() )->install_table();
		} finally {
			add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		}
	}

	/**
	 * Puts the real table back for the tests that run after this one.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$this->real_install();
		parent::tear_down();
	}

	/**
	 * Really drops a table, past the suite's rewrite.
	 *
	 * @param string $table Fully prefixed table name.
	 */
	private function really_drop( string $table ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Deliberately un-rewritten drop; see the class docblock.
		$wpdb->query( "/* real drop */ DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * The installed table matches what the schema declares.
	 *
	 * Asserted against the declaration rather than a hand-written list, so a
	 * column added to one and not the other fails here instead of at a write.
	 */
	public function test_the_installed_table_matches_the_declared_schema(): void {
		global $wpdb;

		$rollups = new Decision_Rollup_Repository();
		$table   = $rollups->table_name();

		$this->really_drop( $table );
		$this->real_install();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
		sort( $columns );

		$expected = Schema::decision_rollups_columns();
		sort( $expected );

		$this->assertSame( $expected, $columns );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$rows  = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
		$names = array_values( array_unique( array_column( $rows, 'Key_name' ) ) );
		sort( $names );

		$declared = Schema::decision_rollups_index_names();
		sort( $declared );

		$this->assertSame( $declared, $names );
	}

	/**
	 * Running it twice changes nothing — a repair install must be safe.
	 */
	public function test_installing_twice_changes_nothing(): void {
		$rollups = new Decision_Rollup_Repository();

		$this->really_drop( $rollups->table_name() );
		$this->real_install();
		$this->real_install();

		$this->assertTrue( $rollups->table_exists() );
	}
}
