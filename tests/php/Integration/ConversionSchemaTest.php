<?php
/**
 * The conversion tables install as declared.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Install\Schema_Conversions;
use Aggressive\Ads\Repository\Conversion_Credential_Repository;
use Aggressive\Ads\Repository\Conversion_Definition_Repository;
use Aggressive\Ads\Repository\Conversion_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use WP_UnitTestCase;

/**
 * The conversion tables install with the shapes the code declares.
 *
 * `WP_UnitTestCase` rewrites `CREATE TABLE` and `DROP TABLE` into their
 * `TEMPORARY` forms, so a "drop it and reinstall" test proves nothing here.
 * These assert what is provable: dbDelta is idempotent, and the shapes MySQL
 * created are the ones the code declares. `SHOW COLUMNS` and `SHOW INDEX` do
 * resolve temporary tables, which is what makes those assertions real.
 */
final class ConversionSchemaTest extends WP_UnitTestCase {

	/**
	 * Conversion ledger persistence.
	 *
	 * @var Conversion_Repository
	 */
	private Conversion_Repository $conversions;

	/**
	 * Reporting projection.
	 *
	 * @var Rollup_Repository
	 */
	private Rollup_Repository $rollups;

	public function set_up(): void {
		parent::set_up();

		$this->conversions = new Conversion_Repository();
		$this->rollups     = new Rollup_Repository();

		$this->conversions->install_table();
	}

	/**
	 * The definitions table's shape is the shape the schema declares.
	 */
	public function test_the_definitions_table_matches_the_declared_schema(): void {
		global $wpdb;

		$definitions = new Conversion_Definition_Repository();
		$definitions->install_table();

		$table = $definitions->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

		$this->assertNotEmpty( $columns, 'The fixture table must exist before its shape is asserted.' );

		sort( $columns );
		$declared = Schema_Conversions::conversion_definitions_columns();
		sort( $declared );

		$this->assertSame( $declared, $columns );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$rows = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );

		$key = array_values( array_filter( $rows, static fn ( array $row ): bool => 'public_key' === $row['Key_name'] ) );

		$this->assertNotEmpty( $key, 'The public key must be indexed before its uniqueness means anything.' );

		foreach ( $key as $part ) {
			$this->assertSame( '0', (string) $part['Non_unique'], 'public_key must be UNIQUE, or two definitions could share a reporting credential.' );
		}

		/*
		 * And the whole index set, not only the key this test was written
		 * about. `Schema_Conversions::conversion_definitions_index_names()` was declared
		 * beside the DDL and had no consumer at all — seven of the nine
		 * `*_index_names()` methods were asserted somewhere and these two were
		 * not — so any index but `public_key` could disappear silently, taking
		 * a query plan with it and failing nothing.
		 */
		$this->assertSame(
			Schema_Conversions::conversion_definitions_index_names(),
			array_values( array_unique( array_column( $rows, 'Key_name' ) ) )
		);
	}

	/**
	 * The ledger's shape is the shape the schema declares.
	 *
	 * Asserted through `SHOW COLUMNS` and `SHOW INDEX` rather than a row count,
	 * because a column this code names and MySQL does not have is a write that
	 * fails at runtime and nowhere earlier.
	 */
	public function test_the_installed_table_matches_the_declared_schema(): void {
		global $wpdb;

		$table = $this->conversions->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

		$this->assertNotEmpty( $columns, 'The fixture table must exist before its shape is asserted.' );

		sort( $columns );
		$declared = Schema_Conversions::conversions_columns();
		sort( $declared );

		$this->assertSame( $declared, $columns );
	}

	/**
	 * The rollup column arrives, and arrives nullable.
	 *
	 * Nullability is the assertion that matters. A `NOT NULL DEFAULT 0` column
	 * would install just as cleanly and would report every day before P12 as a
	 * campaign that converted nobody — a different, and more alarming, claim
	 * than "nobody was counting".
	 */
	public function test_the_rollup_gains_a_nullable_conversions_column(): void {
		global $wpdb;

		$this->rollups->install_table();

		$table = $this->rollups->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$column = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'conversions'", ARRAY_A );

		$this->assertIsArray( $column, 'The rollup projection has no conversions column.' );
		$this->assertSame( 'YES', $column['Null'], 'History must be able to say "not measured".' );
		$this->assertNull( $column['Default'] );
	}

	/**
	 * Installing twice must be a no-op, because dbDelta runs on every repair.
	 *
	 * Asserted as a column and index count rather than as "it did not throw": a
	 * repeated dbDelta that added a duplicate index would not throw either, and
	 * dbDelta never drops one, so it would stay.
	 */
	public function test_installing_twice_changes_nothing(): void {
		global $wpdb;

		$this->conversions->install_table();
		$this->conversions->install_table();

		$table = $this->conversions->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

		$this->assertCount( count( Schema_Conversions::conversions_columns() ), $columns );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$rows  = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
		$names = array_values( array_unique( array_column( $rows, 'Key_name' ) ) );

		$this->assertCount(
			count( Schema_Conversions::conversions_index_names() ),
			$names,
			'A repeated dbDelta added an index. It adds and never drops, so this would stay.'
		);
	}
	/**
	 * The credential table's shape is the shape the schema declares.
	 *
	 * `token_hash` being UNIQUE is the assertion that matters. It is the lookup
	 * for every presented bearer, so a non-unique index would mean one secret
	 * could resolve to two credentials — and which organization a report was
	 * scoped to would depend on row order.
	 *
	 * @return void
	 */
	public function test_the_credential_table_matches_the_declared_schema(): void {
		global $wpdb;

		$credentials = new Conversion_Credential_Repository();
		$credentials->install_table();

		$table = $credentials->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );

		$this->assertNotEmpty( $columns, 'The fixture table must exist before its shape is asserted.' );

		sort( $columns );
		$declared = Schema_Conversions::conversion_credentials_columns();
		sort( $declared );

		$this->assertSame( $declared, $columns );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection in a test.
		$rows = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );

		$key = array_values( array_filter( $rows, static fn ( array $row ): bool => 'token_hash' === $row['Key_name'] ) );

		$this->assertNotEmpty( $key, 'The verifier must be indexed, or every report is a table scan.' );

		foreach ( $key as $part ) {
			$this->assertSame(
				'0',
				(string) $part['Non_unique'],
				'token_hash must be UNIQUE, or one secret could resolve to two credentials.'
			);
		}

		// The whole index set, for the reason given on the definitions table.
		$this->assertSame(
			Schema_Conversions::conversion_credentials_index_names(),
			array_values( array_unique( array_column( $rows, 'Key_name' ) ) )
		);
	}
}
