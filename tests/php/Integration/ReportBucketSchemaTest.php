<?php
/**
 * Quarter-hour rollups, so a report can be cut on a local day.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Repository\Report_Bucket_Repository;
use WP_UnitTestCase;

/**
 * Same shape as `CreativeDecisionSchemaTest`: the suite rewrites CREATE/DROP
 * into TEMPORARY forms, so the rewrite is lifted around the statements that
 * must be real.
 */
final class ReportBucketSchemaTest extends WP_UnitTestCase {

	/**
	 * Installs the table for real, with the temporary-table rewrite lifted.
	 *
	 * @return void
	 */
	private function real_install(): void {
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );

		try {
			( new \Aggressive\Ads\Repository\Report_Bucket_Repository() )->install_table();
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
	 */
	public function test_the_installed_columns_are_the_declared_ones(): void {
		global $wpdb;

		$hourly = new Report_Bucket_Repository();

		$this->really_drop( $hourly->table_name() );
		$this->real_install();

		$table = $hourly->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection of this plugin's own table.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

		sort( $columns );

		$declared = Schema::report_buckets_columns();
		sort( $declared );

		$this->assertSame( $declared, $columns );
	}

	/**
	 * Reporting has its own bucket key; daily pacing retains its existing key.
	 */
	public function test_the_unique_key_is_per_bucket(): void {
		global $wpdb;

		$hourly = new Report_Bucket_Repository();

		$this->really_drop( $hourly->table_name() );
		$this->real_install();

		$table = $hourly->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection of this plugin's own table.
		$indexes = $wpdb->get_col( "SHOW INDEX FROM {$table} WHERE Key_name = 'slot_creative_bucket'" );

		$this->assertNotEmpty( $indexes, 'The reporting bucket unique was not created.' );
	}
}
