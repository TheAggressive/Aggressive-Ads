<?php
/**
 * Read-back verification of forward migration schema requirements.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use RuntimeException;

/** A migration may advance only after its required structure is readable. */
final class Schema_Integrity_Repository {

	/**
	 * Checks required columns and named indexes against the installed table.
	 *
	 * @param string   $table   Prefix-derived table.
	 * @param string[] $columns Expected columns.
	 * @param string[] $indexes Expected index names.
	 * @throws RuntimeException When schema verification fails.
	 *
	 * @phpstan-param list<string> $columns
	 * @phpstan-param list<string> $indexes
	 */
	public static function require_shape( string $table, array $columns, array $indexes ): void {
		$actual_columns = self::read_names( 'SHOW COLUMNS FROM %i', $table, 'Field' );

		if ( null === $actual_columns || array() !== array_diff( $columns, $actual_columns ) ) {
			throw new RuntimeException( 'Required database columns are unavailable.' );
		}

		$actual_indexes = self::read_names( 'SHOW INDEX FROM %i', $table, 'Key_name' );

		if ( null === $actual_indexes || array() !== array_diff( $indexes, $actual_indexes ) ) {
			throw new RuntimeException( 'Required database indexes are unavailable.' );
		}
	}

	/**
	 * Reads one column of a table-structure statement.
	 *
	 * @param string $sql    SHOW statement with one table placeholder.
	 * @param string $table  Prefix-derived table.
	 * @param string $column Result column to keep.
	 * @return string[]|null Null when the read failed.
	 *
	 * @phpstan-return list<string>|null
	 */
	private static function read_names( string $sql, string $table, string $column ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Verify structure after dbDelta rather than assuming its statements succeeded; the statement is a fixed literal from this class.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $table ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		return array_values( array_map( 'strval', array_column( $rows, $column ) ) );
	}
}
