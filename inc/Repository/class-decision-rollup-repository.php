<?php
/**
 * Per-placement, per-day decision outcome counters.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Domain\Decision_Outcome;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Utc_Day;
use Aggressive\Ads\Install\Schema;

/**
 * The only code that touches aggr_decision_rollups.
 *
 * Answers "why is this slot empty" from durable, bounded, per-day rows. See
 * docs/platform-p13-event-analytics-schema.md for why this replaced an option.
 */
final class Decision_Rollup_Repository {

	/**
	 * Fully prefixed table name.
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . Schema::DECISION_ROLLUPS_TABLE;
	}

	/**
	 * Creates or updates the decision rollups table.
	 */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Schema::decision_rollups_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/**
	 * Whether the decision rollups table exists.
	 */
	public function table_exists(): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema introspection on a custom table; caching existence is how a failed install looks healthy.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $found === $table;
	}

	/**
	 * Drops the decision rollups table. Uninstall only.
	 */
	public function drop_table(): void {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping this plugin's own table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Adds one request's counts, in a single statement.
	 *
	 * **One statement regardless of how many slots a page declared.** This runs
	 * on the public fill path, so its cost may not grow with what the page asks
	 * for; a page with six slots and three reasons is still one round trip.
	 *
	 * **The increment is the database's, not PHP's.** `ON DUPLICATE KEY UPDATE
	 * events = events + VALUES(events)` is atomic against the unique key, which
	 * is the property the option this replaced could not have: two overlapping
	 * decisions there read the same array and one write won, so counts were
	 * silently low under exactly the traffic that made them worth reading.
	 *
	 * Unstorable outcomes are dropped rather than written, so cardinality stays
	 * bounded by `Decision_Outcome` and no caller can grow the table by
	 * inventing a code.
	 *
	 * @param string             $day_utc    UTC day, `Y-m-d`.
	 * @param int                $placement  Placement post id.
	 * @param array<string, int> $increments  Outcome code => count.
	 * @param string             $opportunity `Domain\Opportunity` kind these counts describe.
	 * @return bool Whether a write was attempted and accepted.
	 */
	public function add( string $day_utc, int $placement, array $increments, string $opportunity = Opportunity::PAGE ): bool {
		global $wpdb;

		if ( $placement <= 0 || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day_utc ) ) {
			return false;
		}

		/*
		 * An unknown kind is stored as a page opportunity rather than refused.
		 *
		 * The alternative is dropping the whole write, and a counter that
		 * silently loses a request because a caller passed a typo is worse than
		 * one that files it under supply. The vocabulary is closed by
		 * `Domain\Opportunity`, so this is a guard against a programming
		 * mistake rather than against input.
		 */
		if ( ! Opportunity::is_valid( $opportunity ) ) {
			$opportunity = Opportunity::PAGE;
		}

		$values       = array();
		$placeholders = array();

		foreach ( $increments as $outcome => $count ) {
			if ( ! is_string( $outcome ) || ! Decision_Outcome::is_storable( $outcome ) ) {
				continue;
			}

			$amount = (int) $count;

			if ( $amount <= 0 ) {
				continue;
			}

			$placeholders[] = '(%s, %d, %s, %s, %d)';

			array_push( $values, $day_utc, $placement, $outcome, $opportunity, $amount );
		}

		if ( array() === $placeholders ) {
			return false;
		}

		$table = $this->table_name();

		$sql = "INSERT INTO {$table} (day_utc, placement_id, outcome, opportunity, events) VALUES "
			. implode( ', ', $placeholders )
			. ' ON DUPLICATE KEY UPDATE events = events + VALUES(events)';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom table; the placeholder list is built from a domain-bounded allowlist, never from input, and every value goes through prepare().
		$written = $wpdb->query( $wpdb->prepare( $sql, $values ) );

		return false !== $written;
	}

	/**
	 * Outcome totals for one placement across a closed day range.
	 *
	 * Bounded by the unique key's leading column and the day, so the read is an
	 * index range rather than work proportional to the table.
	 *
	 * @param int    $placement   Placement post id.
	 * @param string $from_utc    First UTC day, inclusive, `Y-m-d`.
	 * @param string $to_utc      Last UTC day, inclusive, `Y-m-d`.
	 * @param string $opportunity `Domain\Opportunity` kind, or '' for every kind.
	 * @return array<string, int> Outcome code => total, highest first.
	 */
	public function totals_for_placement( int $placement, string $from_utc, string $to_utc, string $opportunity = '' ): array {
		global $wpdb;

		if ( $placement <= 0 || ! Utc_Day::is_day( $from_utc ) || ! Utc_Day::is_day( $to_utc ) ) {
			return array();
		}

		$filter = self::opportunity_filter( $opportunity );

		if ( null === $filter ) {
			return array();
		}

		$table = $this->table_name();

		if ( '' === $filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder. A cached count is how a stale diagnostic looks healthy.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT outcome, SUM(events) AS total FROM {$table} WHERE placement_id = %d AND day_utc BETWEEN %s AND %s GROUP BY outcome", $placement, $from_utc, $to_utc ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder. A cached count is how a stale diagnostic looks healthy.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT outcome, SUM(events) AS total FROM {$table} WHERE placement_id = %d AND day_utc BETWEEN %s AND %s AND opportunity = %s GROUP BY outcome", $placement, $from_utc, $to_utc, $filter ), ARRAY_A );
		}

		return self::as_totals( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One outcome's daily counts for one placement, as a day-indexed series.
	 *
	 * The forecast's source read. `daily_outcomes()` would answer the same
	 * question, but it returns every outcome and both opportunity kinds — for a
	 * ninety-day history that is roughly two thousand rows to extract ninety
	 * numbers from, and the extraction would happen in the forecast's caller
	 * rather than in the index.
	 *
	 * **The kind is required**, for the reason `totals_by_placement()` gives:
	 * summing page and refresh opportunities puts a timer back into the supply
	 * figure, and a forecast built that way promises inventory a rotation
	 * invented.
	 *
	 * Stays inside an index range — the unique key leads on `placement_id` and
	 * the range bounds the days — so the cost grows with the window asked for
	 * rather than with the table.
	 *
	 * **A day with no row is absent, not zero.** The counters record what
	 * happened, so a day nothing happened on has nothing here to distinguish it
	 * from a day before this placement existed. Only a caller that knows when
	 * the placement was created can tell those apart, and
	 * `Workflow\Supply_History` is where that happens.
	 *
	 * @param int    $placement   Placement post id.
	 * @param string $outcome     `Domain\Decision_Outcome` code.
	 * @param string $opportunity `Domain\Opportunity` kind.
	 * @param string $from_utc    First UTC day, inclusive, `Y-m-d`.
	 * @param string $to_utc      Last UTC day, inclusive, `Y-m-d`.
	 * @return array<string, int> UTC day to events, ascending.
	 */
	public function daily_events_for_placement( int $placement, string $outcome, string $opportunity, string $from_utc, string $to_utc ): array {
		global $wpdb;

		if ( $placement <= 0 || ! Utc_Day::is_day( $from_utc ) || ! Utc_Day::is_day( $to_utc ) ) {
			return array();
		}

		if ( ! Decision_Outcome::is_storable( $outcome ) || ! Opportunity::is_valid( $opportunity ) ) {
			return array();
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder. A cached series is how a stale forecast looks fresh.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day_utc, SUM(events) AS events FROM {$table} WHERE placement_id = %d AND day_utc BETWEEN %s AND %s AND outcome = %s AND opportunity = %s GROUP BY day_utc ORDER BY day_utc ASC", $placement, $from_utc, $to_utc, $outcome, $opportunity ), ARRAY_A );

		$series = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$day = (string) ( $row['day_utc'] ?? '' );

			if ( '' === $day ) {
				continue;
			}

			$series[ $day ] = (int) ( $row['events'] ?? 0 );
		}

		return $series;
	}

	/**
	 * The first day these counters recorded anything, site-wide.
	 *
	 * Before it, a missing row says nothing about a placement: the counters
	 * were not running, or retention has removed what they wrote.
	 * `day_outcome` leads on the day, so this reads one index entry.
	 *
	 * @return string UTC day, `Y-m-d`, or '' when nothing has been recorded.
	 */
	public function first_recorded_day(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; a cached answer would keep a forecast blind after counting starts.
		$day = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(day_utc) FROM %i', $this->table_name() ) );

		return is_string( $day ) && Utc_Day::is_day( $day ) ? $day : '';
	}

	/**
	 * Outcome totals for every placement in a range, in one query.
	 *
	 * The utilisation view needs the same figures `totals_for_placement()`
	 * returns, but for every placement at once. Calling that method in a loop
	 * would issue one query per placement — two hundred of them on a site at
	 * the catalogue ceiling — for a screen that is meant to be a glance.
	 *
	 * **The kind is required**, for the reason `Admin\Report_Data::figures()`
	 * spells out: summing page and refresh together puts a timer back into the
	 * supply figure, and a utilisation number built that way says a placement
	 * is busier than its inventory actually is.
	 *
	 * Stays inside an index range — the unique key leads on `placement_id` and
	 * the range bounds the days — so the cost grows with the window asked for
	 * rather than with the table.
	 *
	 * @param string $from_utc    First UTC day, inclusive, `Y-m-d`.
	 * @param string $to_utc      Last UTC day, inclusive, `Y-m-d`.
	 * @param string $opportunity `Domain\Opportunity` kind.
	 * @return array<int, array<string, int>> Placement id to outcome totals.
	 */
	public function totals_by_placement( string $from_utc, string $to_utc, string $opportunity ): array {
		global $wpdb;

		if ( ! Utc_Day::is_day( $from_utc ) || ! Utc_Day::is_day( $to_utc ) ) {
			return array();
		}

		// Unlike the other readers, an empty kind is refused rather than
		// treated as "every kind". A caller that forgot to say gets nothing,
		// instead of a number that silently merges the two.
		if ( ! Opportunity::is_valid( $opportunity ) ) {
			return array();
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder. A cached count is how a stale diagnostic looks healthy.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT placement_id, outcome, SUM(events) AS total FROM {$table} WHERE day_utc BETWEEN %s AND %s AND opportunity = %s GROUP BY placement_id, outcome", $from_utc, $to_utc, $opportunity ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$by_placement = array();

		foreach ( $rows as $row ) {
			$placement = (int) ( $row['placement_id'] ?? 0 );
			$outcome   = (string) ( $row['outcome'] ?? '' );

			if ( $placement <= 0 || '' === $outcome ) {
				continue;
			}

			$by_placement[ $placement ][ $outcome ] = (int) ( $row['total'] ?? 0 );
		}

		return $by_placement;
	}

	/**
	 * Per-day outcome rows for a range, site-wide or for one placement.
	 *
	 * The shape an export wants and a screen does not: long format, one row per
	 * day, outcome and inventory kind, so a reader can pivot it without the
	 * column set changing whenever a new reason first occurs. Grouping without
	 * the kind is how a refresh became a page opportunity on the only surface
	 * that read these counters.
	 *
	 * Both variants stay inside an index range. Filtered by placement the
	 * unique key leads on `placement_id`; site-wide, `day_outcome` leads on the
	 * day the range bounds. Neither grows with the table — only with the window
	 * asked for, which is what makes an export safe to offer at all.
	 *
	 * @param string $from_utc  First UTC day, inclusive, `Y-m-d`.
	 * @param string $to_utc    Last UTC day, inclusive, `Y-m-d`.
	 * @param int    $placement Placement post id, or 0 for every placement.
	 * @return list<array{day: string, placement_id: int, outcome: string, opportunity: string, events: int}>
	 */
	public function daily_outcomes( string $from_utc, string $to_utc, int $placement = 0 ): array {
		global $wpdb;

		if ( ! Utc_Day::is_day( $from_utc ) || ! Utc_Day::is_day( $to_utc ) ) {
			return array();
		}

		$table = $this->table_name();

		if ( $placement > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day_utc, placement_id, outcome, opportunity, SUM(events) AS events FROM {$table} WHERE placement_id = %d AND day_utc BETWEEN %s AND %s GROUP BY day_utc, placement_id, outcome, opportunity ORDER BY day_utc ASC, outcome ASC, opportunity ASC", $placement, $from_utc, $to_utc ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day_utc, placement_id, outcome, opportunity, SUM(events) AS events FROM {$table} WHERE day_utc BETWEEN %s AND %s GROUP BY day_utc, placement_id, outcome, opportunity ORDER BY day_utc ASC, placement_id ASC, outcome ASC, opportunity ASC", $from_utc, $to_utc ), ARRAY_A );
		}

		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$out[] = array(
				'day'          => (string) ( $row['day_utc'] ?? '' ),
				'placement_id' => (int) ( $row['placement_id'] ?? 0 ),
				'outcome'      => (string) ( $row['outcome'] ?? '' ),
				'opportunity'  => (string) ( $row['opportunity'] ?? Opportunity::PAGE ),
				'events'       => (int) ( $row['events'] ?? 0 ),
			);
		}

		return $out;
	}

	/**
	 * Outcome totals across every placement for a closed day range.
	 *
	 * @param string $from_utc    First UTC day, inclusive, `Y-m-d`.
	 * @param string $to_utc      Last UTC day, inclusive, `Y-m-d`.
	 * @param string $opportunity `Domain\Opportunity` kind, or '' for every kind.
	 * @return array<string, int> Outcome code => total, highest first.
	 */
	public function totals( string $from_utc, string $to_utc, string $opportunity = '' ): array {
		global $wpdb;

		if ( ! Utc_Day::is_day( $from_utc ) || ! Utc_Day::is_day( $to_utc ) ) {
			return array();
		}

		$filter = self::opportunity_filter( $opportunity );

		if ( null === $filter ) {
			return array();
		}

		$table = $this->table_name();

		if ( '' === $filter ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder. A cached count is how a stale diagnostic looks healthy.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT outcome, SUM(events) AS total FROM {$table} WHERE day_utc BETWEEN %s AND %s GROUP BY outcome", $from_utc, $to_utc ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name; every value is a placeholder. A cached count is how a stale diagnostic looks healthy.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT outcome, SUM(events) AS total FROM {$table} WHERE day_utc BETWEEN %s AND %s AND opportunity = %s GROUP BY outcome", $from_utc, $to_utc, $filter ), ARRAY_A );
		}

		return self::as_totals( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Deletes counters for days on or before a UTC day, in one bounded batch.
	 *
	 * Bounded rather than unlimited for the reason every purge here is: an
	 * unbounded delete on a table this size is a lock somebody notices.
	 *
	 * @param string $through_utc Last UTC day to delete, inclusive.
	 * @param int    $limit       Maximum rows to delete.
	 * @return int Rows deleted.
	 */
	public function purge_through( string $through_utc, int $limit ): int {
		global $wpdb;

		if ( ! Utc_Day::is_day( $through_utc ) || $limit <= 0 ) {
			return 0;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table, prefix-derived name, prepared values.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day_utc <= %s LIMIT %d", $through_utc, $limit ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Shapes grouped rows into a sorted total map.
	 *
	 * Sorted here rather than by every reader, because every reader wants the
	 * same thing first: the outcome to look at.
	 *
	 * **Ties break on the outcome name, not on whatever order the database
	 * grouped them in.** `arsort` alone leaves equal counts in result order,
	 * which MySQL does not promise and which therefore reshuffles between
	 * refreshes — on a diagnostic somebody is comparing to the last time they
	 * looked, that reads as the numbers having changed when they have not.
	 *
	 * @param array<int, array<string, mixed>> $rows Grouped rows.
	 * @return array<string, int>
	 */
	private static function as_totals( array $rows ): array {
		$totals = array();

		foreach ( $rows as $row ) {
			$outcome = (string) ( $row['outcome'] ?? '' );

			if ( '' === $outcome ) {
				continue;
			}

			$totals[ $outcome ] = (int) ( $row['total'] ?? 0 );
		}

		uksort(
			$totals,
			static function ( string $a, string $b ) use ( $totals ): int {
				$by_count = $totals[ $b ] <=> $totals[ $a ];

				return 0 !== $by_count ? $by_count : strcmp( $a, $b );
			}
		);

		return $totals;
	}


	/**
	 * A kind the read may filter on, or null when the caller named one that
	 * does not exist.
	 *
	 * **Empty means every kind, and that is the diagnostic default.** A forgotten
	 * filter still answers "how many decisions happened". A screen that is
	 * talking about *supply* has to pass `Opportunity::PAGE` itself — mixing
	 * the two on that surface is the defect this column exists to prevent.
	 * An invented kind returns nothing rather than falling through to page,
	 * so a typo cannot silently report the wrong inventory.
	 *
	 * @param string $opportunity Requested kind, or ''.
	 */
	private static function opportunity_filter( string $opportunity ): ?string {
		if ( '' === $opportunity ) {
			return '';
		}

		return Opportunity::is_valid( $opportunity ) ? $opportunity : null;
	}
}
