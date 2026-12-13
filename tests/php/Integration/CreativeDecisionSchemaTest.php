<?php
/**
 * The table that keeps what a reviewer decided installs as declared.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Repository\Creative_Decision_Repository;
use WP_UnitTestCase;

/**
 * **This suite cannot prove a table was created by dropping it first** the way
 * an ordinary test would: `WP_UnitTestCase` rewrites `CREATE TABLE` and
 * `DROP TABLE` into their `TEMPORARY` forms, so a repository's `drop_table()`
 * drops nothing and `SHOW TABLES` cannot see what the suite created. The
 * rewrite is a `query` filter, so it is lifted around the statements that must
 * be real — the shape `DecisionRollupSchemaTest` records, and the reason the
 * install runs directly.
 */
final class CreativeDecisionSchemaTest extends WP_UnitTestCase {

	/**
	 * Installs the table for real, with the temporary-table rewrite lifted.
	 *
	 * @return void
	 */
	private function real_install(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );

		try {
			( new \Aggressive\Ads\Repository\Creative_Decision_Repository() )->install_table();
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
	 * @return void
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
	 *
	 * @return void
	 */
	public function test_the_installed_columns_are_the_declared_ones(): void {
		global $wpdb;

		$decisions = new Creative_Decision_Repository();

		$this->really_drop( $decisions->table_name() );
		$this->real_install();

		$table = $decisions->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection of this plugin's own table.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

		sort( $columns );

		$declared = Schema::creative_decisions_columns();
		sort( $declared );

		$this->assertSame( $declared, $columns );
	}
}
