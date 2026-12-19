<?php
/**
 * Under-delivered flights and how each was resolved.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Domain\Line_Item_Rules;
use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Install\Schema;

/**
 * The `aggr_delivery_shortfalls` table (P20).
 *
 * One row per line item. `at_risk` is a projection of a running flight and
 * may be deleted when it recovers; `underdelivered`, `met` and the resolved
 * states are facts, written once and never deleted. Resolving is a
 * conditional update from `underdelivered`, so it happens at most once.
 *
 * @phpstan-type Shortfall array{id: int, campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int, state: string, detected_at: int, resolved_at: int, resolved_by: int, resolution_reason: string, make_good_campaign_id: int, credit_movement_id: int}
 * @phpstan-type Flight array{id: int, campaign_id: int, organization_id: int, status: string, start_at_ts: int, end_at_ts: int, goal_type: string, goal_amount: int, pacing_mode: string}
 */
final class Shortfall_Repository {

	public const TABLE = 'aggr_delivery_shortfalls';

	/** Running and behind pace after half its flight. */
	public const AT_RISK = 'at_risk';

	/** Finished below the threshold; waiting for a staff decision. */
	public const UNDERDELIVERED = 'underdelivered';

	/** Finished at or above the threshold. Recorded so it is measured once. */
	public const MET = 'met';

	/** Resolved by a free make-good flight. */
	public const MADE_GOOD = 'made_good';

	/** Resolved by an account credit. */
	public const CREDITED = 'credited';

	/** Resolved with no compensation, with a reason. */
	public const WAIVED = 'waived';

	/** Every state. */
	public const STATES = array( self::AT_RISK, self::UNDERDELIVERED, self::MET, self::MADE_GOOD, self::CREDITED, self::WAIVED );

	/** Started by the install that created the table: earlier flights are never measured. */
	public const OPTION_SINCE = 'aggr_shortfalls_since';

	/** Seconds after which an unsettled claim is taken to have died. */
	public const CLAIM_TIMEOUT = 600;

	/**
	 * Prefixed table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates or repairs the table, and starts measuring from now on a site
	 * that has not started yet.
	 *
	 * @return void
	 */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Publisher_Schema::shortfalls_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
		Schema_Integrity_Repository::require_shape( $this->table_name(), Publisher_Schema::shortfalls_columns(), Publisher_Schema::shortfalls_index_names() );

		add_option( self::OPTION_SINCE, time(), '', false );
	}

	/**
	 * Drops the table.
	 *
	 * @return void
	 */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * When measuring started.
	 *
	 * @return int
	 */
	public function since(): int {
		return (int) get_option( self::OPTION_SINCE, 0 );
	}

	/**
	 * One shortfall.
	 *
	 * @param int $id Shortfall id.
	 * @return Shortfall|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A primary read of this plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table_name(), $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * A line item's shortfall row.
	 *
	 * @param int $line_item_id Line item.
	 * @return Shortfall|null
	 */
	public function for_line_item( int $line_item_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A unique-key read of this plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE line_item_id = %d', $this->table_name(), $line_item_id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Running flights with a goal that can fall short, after a cursor.
	 *
	 * @param int $after Exclusive line-item id.
	 * @param int $limit Batch size.
	 * @return list<Flight>
	 */
	public function running_flights( int $after, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded sweep over the delivery_window index.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, campaign_id, organization_id, status, start_at_ts, end_at_ts, goal_type, goal_amount, pacing_mode
				FROM %i WHERE status = %s AND goal_type IN (%s, %s) AND goal_amount > 0 AND id > %d ORDER BY id ASC LIMIT %d',
				$wpdb->prefix . Schema::LINE_ITEMS_TABLE,
				Line_Item_Rules::LIVE,
				Shortfall_Rules::METRICS[0],
				Shortfall_Rules::METRICS[1],
				$after,
				$limit
			),
			ARRAY_A
		);

		return self::flights( $rows );
	}

	/**
	 * Finished flights with a goal that have not been measured yet.
	 *
	 * Only flights that ended after measuring started, and before `$before`:
	 * the caller passes the end of the last day whose delivery is final.
	 *
	 * @param int $since  Earliest end, inclusive.
	 * @param int $before Latest end, exclusive.
	 * @param int $limit  Batch size.
	 * @return list<Flight>
	 */
	public function unmeasured_flights( int $since, int $before, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded sweep; a flight leaves the set once its row is a fact.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT li.id, li.campaign_id, li.organization_id, li.status, li.start_at_ts, li.end_at_ts, li.goal_type, li.goal_amount, li.pacing_mode
				FROM %i li LEFT JOIN %i s ON s.line_item_id = li.id AND s.state <> %s
				WHERE li.status = %s AND li.goal_type IN (%s, %s) AND li.goal_amount > 0
				AND li.end_at_ts >= %d AND li.end_at_ts < %d AND s.id IS NULL
				ORDER BY li.id ASC LIMIT %d',
				$wpdb->prefix . Schema::LINE_ITEMS_TABLE,
				$this->table_name(),
				self::AT_RISK,
				Line_Item_Rules::COMPLETED,
				Shortfall_Rules::METRICS[0],
				Shortfall_Rules::METRICS[1],
				$since,
				$before,
				$limit
			),
			ARRAY_A
		);

		return self::flights( $rows );
	}

	/**
	 * Marks a running flight at risk, or refreshes its numbers.
	 *
	 * Never touches a row that is already a fact.
	 *
	 * @param array{campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int} $flight Measurement.
	 * @param int                                                                                                                    $now    Clock.
	 * @return bool Whether it was newly marked.
	 */
	public function mark_at_risk( array $flight, int $now ): bool {
		if ( $this->insert( $flight, self::AT_RISK, $now ) ) {
			return true;
		}

		$this->refresh_numbers( $flight );

		return false;
	}

	/**
	 * Which of these line items are flagged at risk now, with what delivery.
	 *
	 * One query for a batch, so the sweep writes only what changed.
	 *
	 * @param array<int, int> $line_item_ids Line items.
	 * @return array<int, int> Delivered so far, keyed by line-item id.
	 */
	public function at_risk_among( array $line_item_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $line_item_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$slots = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list is built from %d placeholders only, matching the spread ids.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique-key lookups for one sweep batch.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT line_item_id, delivered FROM %i WHERE line_item_id IN ( {$slots} ) AND state = %s",
				$this->table_name(),
				...array_merge( $ids, array( self::AT_RISK ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		$flagged = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$flagged[ (int) $row['line_item_id'] ] = (int) $row['delivered'];
		}

		return $flagged;
	}

	/**
	 * Removes a recovered flight's at-risk mark.
	 *
	 * @param int $line_item_id Line item.
	 * @return void
	 */
	public function clear_at_risk( int $line_item_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deletes only the projection state.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE line_item_id = %d AND state = %s', $this->table_name(), $line_item_id, self::AT_RISK ) );
	}

	/**
	 * Records a finished flight's measurement, once.
	 *
	 * @param array{campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int} $flight Measurement.
	 * @param string                                                                                                                 $state  UNDERDELIVERED or MET.
	 * @param int                                                                                                                    $now    Clock.
	 * @return bool Whether this call recorded it.
	 */
	public function record_final( array $flight, string $state, int $now ): bool {
		return $this->insert( $flight, $state, $now ) || $this->refresh( $flight, $state, $now );
	}

	/**
	 * Waives a shortfall, once.
	 *
	 * @param int    $id      Shortfall.
	 * @param int    $user_id Who decided.
	 * @param string $reason  Why.
	 * @param int    $now     Clock.
	 * @return bool Whether this call resolved it.
	 */
	public function waive( int $id, int $user_id, string $reason, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded resolution.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, resolved_at = %d, resolved_by = %d, resolution_reason = %s WHERE id = %d AND state = %s',
				$this->table_name(),
				self::WAIVED,
				$now,
				$user_id,
				mb_substr( $reason, 0, 500 ),
				$id,
				self::UNDERDELIVERED
			)
		);

		return 1 === (int) $done;
	}

	/**
	 * Claims an under-delivered shortfall for a make-good or a credit.
	 *
	 * The claim is the resolution: it moves the row out of `underdelivered`
	 * before any campaign is made or any money moves, so two staff acting at
	 * once cannot both compensate. Its link column stays NULL until settle()
	 * fills it; release() undoes a claim whose work failed.
	 *
	 * A claim left unsettled for CLAIM_TIMEOUT (the request died part-way) may
	 * be taken again, but only for the same resolution: a credit that may
	 * already have reached Stripe is retried as a credit, under the same
	 * idempotency key, never turned into a make-good as well.
	 *
	 * @param int    $id      Shortfall.
	 * @param string $state   MADE_GOOD or CREDITED.
	 * @param int    $user_id Who decided.
	 * @param string $reason  Why.
	 * @param int    $now     Clock.
	 * @return bool Whether this call holds the claim.
	 */
	public function claim( int $id, string $state, int $user_id, string $reason, int $now ): bool {
		global $wpdb;

		if ( ! in_array( $state, array( self::MADE_GOOD, self::CREDITED ), true ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded resolution.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, resolved_at = %d, resolved_by = %d, resolution_reason = %s
				WHERE id = %d AND (
					state = %s
					OR ( state = %s AND make_good_campaign_id IS NULL AND credit_movement_id IS NULL AND resolved_at < %d )
				)',
				$this->table_name(),
				$state,
				$now,
				$user_id,
				mb_substr( $reason, 0, 500 ),
				$id,
				self::UNDERDELIVERED,
				$state,
				$now - self::CLAIM_TIMEOUT
			)
		);

		return 1 === (int) $done;
	}

	/**
	 * Records what resolved a claimed shortfall.
	 *
	 * @param int    $id    Shortfall.
	 * @param string $state The state it was claimed as.
	 * @param int    $link  The make-good campaign, or the credit's money
	 *                      movement (0 when Stripe made the credit but it is
	 *                      not projected yet; still settled).
	 * @return bool Whether this call settled it.
	 */
	public function settle( int $id, string $state, int $link ): bool {
		global $wpdb;

		$column = self::MADE_GOOD === $state ? 'make_good_campaign_id' : 'credit_movement_id';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fills the link of a claim this request holds.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET %i = %d WHERE id = %d AND state = %s AND make_good_campaign_id IS NULL AND credit_movement_id IS NULL',
				$this->table_name(),
				$column,
				max( 0, $link ),
				$id,
				$state
			)
		);

		return 1 === (int) $done;
	}

	/**
	 * Returns an unsettled claim to `underdelivered`, because its work failed.
	 *
	 * @param int    $id    Shortfall.
	 * @param string $state The state it was claimed as.
	 * @return bool Whether this call released it.
	 */
	public function release( int $id, string $state ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Undoes a claim this request holds.
		$done = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET state = %s, resolved_at = 0, resolved_by = 0, resolution_reason = ''
				WHERE id = %d AND state = %s AND make_good_campaign_id IS NULL AND credit_movement_id IS NULL",
				$this->table_name(),
				self::UNDERDELIVERED,
				$id,
				$state
			)
		);

		return 1 === (int) $done;
	}

	/**
	 * Count claims whose compensation link is still missing after the retry interval.
	 *
	 * @param int $before Unix time.
	 * @return int|null Null on read failure.
	 */
	public function incomplete_before( int $before ): ?int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-indexed diagnostic of interrupted compensation.
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE resolved_at < %d AND state IN (%s, %s) AND make_good_campaign_id IS NULL AND credit_movement_id IS NULL', $this->table_name(), $before, self::MADE_GOOD, self::CREDITED ) );

		return null === $value ? null : (int) $value;
	}

	/**
	 * A page of shortfalls, newest first.
	 *
	 * @param string $state    One state, or '' for at risk and under-delivered.
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @return array{rows: list<Shortfall>, total: int}
	 */
	public function page( string $state, int $page, int $per_page ): array {
		global $wpdb;

		$states = '' === $state ? array( self::AT_RISK, self::UNDERDELIVERED ) : array( $state );
		$slots  = implode( ', ', array_fill( 0, count( $states ), '%s' ) );
		$offset = ( max( 1, $page ) - 1 ) * $per_page;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list is built from %s placeholders only, matching the spread values.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Paginated staff list over the state index.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE state IN ( {$slots} ) ORDER BY detected_at DESC, id DESC LIMIT %d OFFSET %d",
				$this->table_name(),
				...array_merge( $states, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count for the same filter.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state IN ( {$slots} )", $this->table_name(), ...$states )
		);
		// phpcs:enable

		return array(
			'rows'  => array_values( array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() ) ),
			'total' => $total,
		);
	}

	/**
	 * Shortfalls still waiting for a decision that were recorded before a time.
	 *
	 * @param int $before Detected before.
	 * @return int
	 */
	public function undecided_before( int $before ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site Health count over the state index.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE state = %s AND detected_at < %d',
				$this->table_name(),
				self::UNDERDELIVERED,
				$before
			)
		);
	}

	/**
	 * Inserts a row unless the line item has one.
	 *
	 * @param array{campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int} $flight Measurement.
	 * @param string                                                                                                                 $state  State.
	 * @param int                                                                                                                    $now    Clock.
	 * @return bool Whether a row was inserted.
	 */
	private function insert( array $flight, string $state, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique line_item key makes this once per flight.
		$done = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (campaign_id, line_item_id, org_id, metric, goal, delivered, threshold_pct, state, detected_at) VALUES (%d, %d, %d, %s, %d, %d, %d, %s, %d)',
				$this->table_name(),
				$flight['campaign_id'],
				$flight['line_item_id'],
				$flight['org_id'],
				$flight['metric'],
				$flight['goal'],
				$flight['delivered'],
				$flight['threshold_pct'],
				$state,
				$now
			)
		);

		return 1 === (int) $done;
	}

	/**
	 * Moves an at-risk row to a final state, with fresh numbers.
	 *
	 * @param array{campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int} $flight Measurement.
	 * @param string                                                                                                                 $state  State.
	 * @param int                                                                                                                    $now    Clock.
	 * @return bool Whether the row changed state.
	 */
	private function refresh( array $flight, string $state, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded: a fact is never rewritten.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET metric = %s, goal = %d, delivered = %d, threshold_pct = %d, state = %s, detected_at = %d WHERE line_item_id = %d AND state = %s',
				$this->table_name(),
				$flight['metric'],
				$flight['goal'],
				$flight['delivered'],
				$flight['threshold_pct'],
				$state,
				$now,
				$flight['line_item_id'],
				self::AT_RISK
			)
		);

		return (int) $wpdb->rows_affected > 0;
	}

	/**
	 * Updates an at-risk row's numbers, keeping when it was first flagged.
	 *
	 * @param array{campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int} $flight Measurement.
	 * @return void
	 */
	private function refresh_numbers( array $flight ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded: only the projection changes.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET metric = %s, goal = %d, delivered = %d, threshold_pct = %d WHERE line_item_id = %d AND state = %s',
				$this->table_name(),
				$flight['metric'],
				$flight['goal'],
				$flight['delivered'],
				$flight['threshold_pct'],
				$flight['line_item_id'],
				self::AT_RISK
			)
		);
	}

	/**
	 * Typed flight rows.
	 *
	 * @param mixed $rows Query result.
	 * @return list<Flight>
	 */
	private static function flights( mixed $rows ): array {
		$flights = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$flights[] = array(
				'id'              => (int) $row['id'],
				'campaign_id'     => (int) $row['campaign_id'],
				'organization_id' => (int) $row['organization_id'],
				'status'          => (string) $row['status'],
				'start_at_ts'     => (int) $row['start_at_ts'],
				'end_at_ts'       => (int) $row['end_at_ts'],
				'goal_type'       => (string) $row['goal_type'],
				'goal_amount'     => (int) $row['goal_amount'],
				'pacing_mode'     => (string) $row['pacing_mode'],
			);
		}

		return $flights;
	}

	/**
	 * A typed row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return Shortfall
	 */
	private static function shape( array $row ): array {
		return array(
			'id'                    => (int) $row['id'],
			'campaign_id'           => (int) $row['campaign_id'],
			'line_item_id'          => (int) $row['line_item_id'],
			'org_id'                => (int) $row['org_id'],
			'metric'                => (string) $row['metric'],
			'goal'                  => (int) $row['goal'],
			'delivered'             => (int) $row['delivered'],
			'threshold_pct'         => (int) $row['threshold_pct'],
			'state'                 => (string) $row['state'],
			'detected_at'           => (int) $row['detected_at'],
			'resolved_at'           => (int) $row['resolved_at'],
			'resolved_by'           => (int) $row['resolved_by'],
			'resolution_reason'     => (string) $row['resolution_reason'],
			'make_good_campaign_id' => (int) ( $row['make_good_campaign_id'] ?? 0 ),
			'credit_movement_id'    => (int) ( $row['credit_movement_id'] ?? 0 ),
		);
	}
}
