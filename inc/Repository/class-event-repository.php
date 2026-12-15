<?php
/**
 * Native fill events.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Domain\Measurement_Event_Type;
use Aggressive\Ads\Domain\Measurement_Rules;
use Aggressive\Ads\Install\Schema;

/**
 * The only code that touches aggr_events.
 */
final class Event_Repository {

	public const TYPE_SERVED = Measurement_Event_Type::TYPE_SERVED;
	public const TYPE_CLICK  = Measurement_Event_Type::TYPE_CLICK;
	/**
	 * Which ledger shape wrote a row.
	 *
	 * Stamped on every insert rather than inferred. A row's meaning depends on
	 * the vocabulary in force when it was written — P10 already redefined
	 * `impression` as `served` once — and a ledger that cannot say which shape
	 * it used forces every later reader to guess from the date. Rows written
	 * before this column read 0, which is exactly the honest answer: unknown.
	 *
	 * Bump when the meaning of an existing column or event changes, not when
	 * a column is added.
	 */
	public const SCHEMA_VERSION = 1;

	public const TYPE_REQUEST        = Measurement_Event_Type::TYPE_REQUEST;
	public const TYPE_FILL           = Measurement_Event_Type::TYPE_FILL;
	public const TYPE_NO_FILL        = Measurement_Event_Type::TYPE_NO_FILL;
	public const TYPE_VIEWABLE       = Measurement_Event_Type::TYPE_VIEWABLE;
	public const TYPE_CONVERSION     = Measurement_Event_Type::TYPE_CONVERSION;
	public const TYPE_VIDEO_START    = Measurement_Event_Type::TYPE_VIDEO_START;
	public const TYPE_VIDEO_COMPLETE = Measurement_Event_Type::TYPE_VIDEO_COMPLETE;

	public const TYPE_IMPRESSION = Measurement_Event_Type::LEGACY_IMPRESSION;

	/**
	 * Fully prefixed table name.
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . Schema::EVENTS_TABLE;
	}

	/**
	 * Creates or updates the events table.
	 */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Schema::events_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/**
	 * Whether the events table exists.
	 */
	public function table_exists(): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema introspection on a custom table; caching existence is how a failed install looks healthy.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $found === $table;
	}

	/**
	 * Drops the events table. Uninstall only.
	 */
	public function drop_table(): void {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping this plugin's own table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Records one measurement event. Duplicate (token_hash, event) returns false.
	 *
	 * @param string   $type         Measurement event type (canonical or legacy alias).
	 * @param int      $placement_id Placement id.
	 * @param int      $campaign_id  Campaign id, or 0 for house.
	 * @param int      $creative_id  Creative id, or 0 for house.
	 * @param string   $token_hash   64-char hex digest.
	 * @param string   $ip_hash      64-char hex digest.
	 * @param int|null $created_at_ts Timestamp shared with the projections, or now.
	 */
	public function insert( string $type, int $placement_id, int $campaign_id, int $creative_id, string $token_hash, string $ip_hash, ?int $created_at_ts = null ): bool {
		global $wpdb;

		$normalized = Measurement_Event_Type::normalize( $type );
		if ( null === $normalized ) {
			return false;
		}

		if ( ! Measurement_Rules::is_valid_token_hash( $token_hash ) || ! Measurement_Rules::is_valid_ip_hash( $ip_hash ) ) {
			return false;
		}

		$was_suppressing = $wpdb->suppress_errors( true );

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; $wpdb->insert with a format array is the write path. Duplicate (token_hash, event) is the replay refusal.
			$written = $wpdb->insert(
				$this->table_name(),
				array(
					'created_at_ts'  => $created_at_ts ?? time(),
					'event'          => $normalized,
					'placement_id'   => $placement_id,
					'campaign_id'    => $campaign_id,
					'creative_id'    => $creative_id,
					'token_hash'     => $token_hash,
					'ip_hash'        => $ip_hash,
					'schema_version' => self::SCHEMA_VERSION,
				),
				array( '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%d' )
			);
		} finally {
			$wpdb->suppress_errors( $was_suppressing );
		}

		return false !== $written;
	}

	/**
	 * Whether an exact event digest already exists.
	 *
	 * Used only to distinguish an expected replay from an infrastructure write
	 * failure after insert() returns false.
	 *
	 * @param string $type       Measurement event type.
	 * @param string $token_hash 64-char digest.
	 */
	public function exists( string $type, string $token_hash ): bool {
		global $wpdb;

		$normalized = Measurement_Event_Type::normalize( $type );
		if ( null === $normalized || ! Measurement_Rules::is_valid_token_hash( $token_hash ) ) {
			return false;
		}

		$table = $this->table_name();

		$was_suppressing = $wpdb->suppress_errors( true );

		try {
			if ( Measurement_Event_Type::TYPE_SERVED === $normalized ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Exact unique-key diagnostic with legacy impression alias.
				$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE token_hash = %s AND event IN (%s, %s) LIMIT 1", $token_hash, Measurement_Event_Type::TYPE_SERVED, Measurement_Event_Type::LEGACY_IMPRESSION ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Exact unique-key diagnostic after a failed ledger insert.
				$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE token_hash = %s AND event = %s LIMIT 1", $token_hash, $normalized ) );
			}
		} finally {
			$wpdb->suppress_errors( $was_suppressing );
		}

		return is_numeric( $id ) && (int) $id > 0;
	}

	/**
	 * The interaction a conversion may be credited to, for one fill token.
	 *
	 * A click outranks a view: both are attributable, and last-click is the
	 * model, so a fill that was seen and then clicked attributes to the click.
	 * `ORDER BY` rather than two queries because the unique key is
	 * `(token_hash, event)`, so both candidate rows sit together under one seek.
	 *
	 * Returns the server-recorded timestamp, which is what the attribution
	 * window is measured against — never the token's own expiry, which is five
	 * minutes and bounds something else entirely.
	 *
	 * @param string $token_hash 64-char digest.
	 * @return array{event: string, created_at_ts: int}|null
	 */
	public function interaction_for_token( string $token_hash ): ?array {
		global $wpdb;

		if ( ! Measurement_Rules::is_valid_token_hash( $token_hash ) ) {
			return null;
		}

		$table = $this->table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Single seek on the (token_hash, event) unique key; the table name is prefix + constant and every value is a placeholder.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT event, created_at_ts FROM {$table} WHERE token_hash = %s AND event IN (%s, %s) ORDER BY FIELD(event, %s, %s) LIMIT 1",
				$token_hash,
				Measurement_Event_Type::TYPE_CLICK,
				Measurement_Event_Type::TYPE_VIEWABLE,
				Measurement_Event_Type::TYPE_CLICK,
				Measurement_Event_Type::TYPE_VIEWABLE
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'event'         => (string) $row['event'],
			'created_at_ts' => (int) $row['created_at_ts'],
		);
	}

	/**
	 * Oldest event day in a closed UTC range.
	 *
	 * @param int $after_ts  Inclusive lower Unix timestamp.
	 * @param int $before_ts Exclusive upper Unix timestamp.
	 */
	public function earliest_day_between( int $after_ts, int $before_ts ): ?string {
		global $wpdb;

		if ( $after_ts < 0 || $before_ts <= $after_ts ) {
			return null;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Indexed range lookup for the rollup reconciliation watermark.
		$timestamp = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(created_at_ts) FROM {$table} WHERE created_at_ts >= %d AND created_at_ts < %d", $after_ts, $before_ts ) );

		return is_numeric( $timestamp ) && (int) $timestamp > 0 ? gmdate( 'Y-m-d', (int) $timestamp ) : null;
	}

	/**
	 * When the oldest event still stored was recorded.
	 *
	 * @return int UTC Unix seconds; 0 when there are no events.
	 */
	public function oldest_created_ts(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site Health read; MIN over the leading column of the `created` key is one index probe.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at_ts) FROM %i', $this->table_name() ) );
	}

	/**
	 * The table's approximate rows and bytes, from MySQL's statistics.
	 *
	 * Estimates, not a count: counting a large InnoDB table scans it.
	 *
	 * @return array{rows: int, bytes: int}
	 */
	public function footprint(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site Health read of the table's own statistics.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT TABLE_ROWS AS row_count, DATA_LENGTH + INDEX_LENGTH AS byte_count FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$this->table_name()
			),
			ARRAY_A
		);

		return array(
			'rows'  => is_array( $row ) ? (int) $row['row_count'] : 0,
			'bytes' => is_array( $row ) ? (int) $row['byte_count'] : 0,
		);
	}

	/**
	 * Deletes events older than the retention cutoff.
	 *
	 * @param int $before_ts UTC Unix seconds.
	 * @param int $limit     Maximum rows removed by one statement.
	 * @return int Rows deleted.
	 */
	public function purge_before( int $before_ts, int $limit = 10_000 ): int {
		global $wpdb;

		if ( $before_ts <= 0 || $limit < 1 || $limit > 100_000 ) {
			return 0;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Bounded retention delete on this plugin's table; the name is prefix + constant.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at_ts < %d ORDER BY id ASC LIMIT %d", $before_ts, $limit ) );

		return is_int( $deleted ) ? $deleted : 0;
	}
}
