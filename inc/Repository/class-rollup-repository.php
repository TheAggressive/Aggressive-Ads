<?php
/**
 * Native fill rollups.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Schema;

/**
 * The table's schema, its writes, and the reads delivery itself makes.
 *
 * Org-scoped reporting reads live in `Rollup_Report_Repository`. Same table,
 * two review standards: this half is judged on contention and query budget on
 * the serving path, that half on tenant isolation and range bounds.
 */
final class Rollup_Repository {

	/**
	 * Local-day reporting projection. Constructed once so a fill does not
	 * allocate a repository per increment.
	 *
	 * @var Report_Bucket_Repository|null
	 */
	private ?Report_Bucket_Repository $report_buckets = null;

	/**
	 * The UTC day viewability measurement began, or '' when it has not.
	 *
	 * Recorded once by the migration rather than inferred, because "no viewable
	 * events that day" cannot distinguish a day nobody measured from a day
	 * nothing was seen.
	 */
	public const OPTION_VIEWABILITY_SINCE = 'aggr_viewability_since';

	/**
	 * Which projector wrote a row's counters.
	 *
	 * Stamped on every write so a day rebuilt by a later projector and a day
	 * written live are distinguishable. Without it a projection bug and real
	 * history look identical, and "is this number old code's answer?" has no
	 * way to be asked. Bump this when the projection's arithmetic changes, not
	 * when unrelated code moves.
	 */
	public const PROJECTOR_VERSION = 1;

	/**
	 * Fully prefixed table name.
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . Schema::ROLLUPS_TABLE;
	}

	/**
	 * Creates or updates the rollups table.
	 */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Schema::rollups_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
		$this->report_buckets()->install_table();
	}

	/**
	 * Whether the rollups table exists.
	 */
	public function table_exists(): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema introspection on a custom table; caching existence is how a failed install looks healthy.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $found === $table;
	}

	/**
	 * Distinct projector versions present in the projection.
	 *
	 * **The reader that makes `projector_version` load-bearing rather than
	 * decorative.** A column nothing looks at is a column that rots: this
	 * codebase already shipped `allow_s2s` stored, validated and exposed over
	 * REST while nothing set it, so every definition refused every server
	 * report. Writing a version and never reading one is the same shape.
	 *
	 * What it answers is "which code wrote these numbers", which is otherwise
	 * only answerable by opening the database. More than one version present
	 * means a rollout is mid-flight or a rollback happened, and the days
	 * written by the older projector are the ones to reproject.
	 *
	 * @return list<int> Versions found, ascending.
	 */
	public function projector_versions(): array {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Diagnostic over this plugin's own projection; a cached answer is how a stale rollout looks finished.
		$found = $wpdb->get_col( "SELECT DISTINCT projector_version FROM {$table} ORDER BY projector_version ASC" );

		return array_values( array_map( 'intval', is_array( $found ) ? $found : array() ) );
	}

	/**
	 * Drops the rollups table. Uninstall only.
	 */
	public function drop_table(): void {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping this plugin's own table on uninstall.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Increments today's counter for one slot, campaign and line item.
	 *
	 * @param string   $column       impressions|clicks|viewables|conversions.
	 * @param int      $placement_id Placement id.
	 * @param int      $campaign_id  Campaign id, or 0 for house.
	 * @param string   $day_utc      Optional UTC Y-m-d. Invalid values use today.
	 * @param int      $line_item_id Line item the delivery is spent against, or 0.
	 * @param int      $org_id       Owning organization, frozen onto the row.
	 * @param int      $creative_id  Revision that served, or 0 when none is known.
	 * @param int|null $occurred_at_ts Exact ledger timestamp, or midnight of the named day.
	 * @return bool
	 */
	public function increment( string $column, int $placement_id, int $campaign_id, string $day_utc = '', int $line_item_id = 0, int $org_id = 0, int $creative_id = 0, ?int $occurred_at_ts = null ): bool {
		global $wpdb;

		if ( ! in_array( $column, array( 'impressions', 'clicks', 'viewables', 'conversions' ), true ) ) {
			return false;
		}

		$table            = $this->table_name();
		$occurred_at_ts ??= '' === $day_utc ? time() : strtotime( $day_utc . ' 00:00:00 UTC' );
		$occurred_at_ts   = false === $occurred_at_ts ? time() : $occurred_at_ts;
		$day              = gmdate( 'Y-m-d', $occurred_at_ts );

		/*
		 * Both nullable columns exist to keep "nobody was measuring" apart from
		 * "nothing happened", and each is written the way that preserves it.
		 *
		 * `viewables` starts at 0 on any row a delivery, click or view touches,
		 * so the day is marked as measured even before anything is seen.
		 * COALESCE on update for the same reason: a row carried over from before
		 * the column existed becomes 0, not NULL + 1.
		 *
		 * `conversions` stays NULL unless this call *is* a conversion. Unlike
		 * viewability, a delivery is no evidence that conversion tracking is
		 * running — the publisher may have defined no conversion at all — so an
		 * impression must not mark the day as measured.
		 *
		 * And a conversion leaves `viewables` NULL rather than 0, which is the
		 * subtle half. A conversion is attributed to the day the outcome
		 * happened, routinely days after the click, so it can create a row for a
		 * day this site served nothing. Writing 0 there would invent a day of
		 * impressions nobody saw.
		 *
		 * Both are SQL literals rather than placeholders because
		 * `$wpdb->prepare()` cannot emit a real NULL: a null handed to `%s`
		 * becomes the empty string, which an unsigned bigint stores as 0 — the
		 * one value this is all avoiding. Neither literal is input; both come
		 * from comparing an already-allowlisted column name.
		 */
		$viewables_value   = 'conversions' === $column ? 'NULL' : (string) ( 'viewables' === $column ? 1 : 0 );
		$conversions_value = 'conversions' === $column ? '1' : 'NULL';

		/*
		 * `org_id` is set on insert and **filled but never changed** on update.
		 * It is a durable fact about the delivery, so a later write must not
		 * move it — but a row that predates the column, or one created by a
		 * conversion before any delivery resolved an organization, holds 0 and
		 * should take the first real answer that arrives.
		 */

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is prefix+constant; column and the two literals are allowlisted to impressions|clicks|viewables|conversions.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (day_utc, placement_id, campaign_id, line_item_id, creative_id, org_id, impressions, clicks, viewables, conversions, projector_version)
				VALUES (%s, %d, %d, %d, %d, %d, %d, %d, {$viewables_value}, {$conversions_value}, %d)
				ON DUPLICATE KEY UPDATE {$column} = COALESCE({$column}, 0) + 1,
					org_id = IF(org_id = 0, VALUES(org_id), org_id),
					projector_version = VALUES(projector_version)",
				$day,
				$placement_id,
				$campaign_id,
				$line_item_id,
				max( 0, $creative_id ),
				max( 0, $org_id ),
				'impressions' === $column ? 1 : 0,
				'clicks' === $column ? 1 : 0,
				self::PROJECTOR_VERSION
			)
		);
		// phpcs:enable

		$projected = $this->report_buckets()->increment(
			$column,
			$placement_id,
			$campaign_id,
			gmdate( 'Y-m-d H:i:s', $occurred_at_ts ),
			$line_item_id,
			$org_id,
			$creative_id
		);

		return false !== $written && $projected;
	}

	/**
	 * Rebuilds one closed UTC day's counters exactly from the event ledger.
	 *
	 * INSERT ... SELECT is one atomic statement. Re-running it is idempotent;
	 * it repairs a synchronous projection failure without replaying an event.
	 *
	 * @param string $day_utc Closed UTC Y-m-d.
	 */
	public function reconcile_day( string $day_utc ): bool {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day_utc ) ) {
			return false;
		}

		$start = strtotime( $day_utc . ' 00:00:00 UTC' );

		if ( false === $start ) {
			return false;
		}

		global $wpdb;

		$rollups = $this->table_name();
		$events  = $wpdb->prefix . Schema::EVENTS_TABLE;
		$end     = $start + DAY_IN_SECONDS;

		/*
		 * The event ledger records the creative, not the line item, so the
		 * attribution is recovered by joining the assignment that served it.
		 * That join is durable because withdrawal retires an assignment rather
		 * than deleting it — history keeps something to point at.
		 */
		$assignments = $wpdb->prefix . 'aggr_creative_assignments';

		/*
		 * A day before measurement began reconciles to NULL, not zero.
		 *
		 * Without this the reconciler destroys the distinction the column
		 * exists for: it walks from the earliest ledger day whenever there is
		 * no watermark, and every pre-P11 day has no viewable events, so
		 * `VALUES(viewables)` is 0. History would be rewritten from "nobody was
		 * measuring" to "not one ad was seen", which is the alarming reading
		 * and the false one.
		 */
		$since = (string) get_option( self::OPTION_VIEWABILITY_SINCE, '' );

		/*
		 * **Rows this day's ledger supersedes are removed before it is rebuilt.**
		 *
		 * `ON DUPLICATE KEY UPDATE` repairs a row the projection would land on
		 * again, and once the unique key carries a creative that is no longer
		 * the same row. A counter written at `creative_id = 0` — by a
		 * pre-dimension install, or by any increment that could not name the
		 * creative — is a different key from the one the ledger produces, so it
		 * survives the repair untouched and the day is counted twice: once
		 * unattributed and once per creative. Reconciliation would be adding
		 * impressions rather than correcting them.
		 *
		 * Scoped to the `(placement, campaign)` pairs this day's ledger actually
		 * has an opinion about, which is the difference between superseding and
		 * deleting. A day the ledger no longer covers — purged by retention —
		 * produces no pairs, so nothing is removed and the existing counters
		 * stand. That is the case where deleting first would be destroying
		 * history to replace it with zero.
		 *
		 * **Only rows the rebuild will not land on again.** A row whose creative
		 * this day's ledger still has is left for `ON DUPLICATE KEY UPDATE`,
		 * which is what preserves the frozen `org_id`: deleting it and
		 * reinserting would re-derive tenancy every night from current post
		 * meta, undoing the freeze by way of the machinery meant to guarantee
		 * accuracy. So the delete removes exactly the stale attributions — the
		 * `creative_id = 0` aggregate, or a creative that no longer served that
		 * day — and touches nothing the projection is about to correct.
		 *
		 * Conversions are rebuilt immediately afterwards from their own ledger,
		 * so removing their counter here costs nothing; a row holding only
		 * conversions belongs to a `(placement, campaign)` with no delivery
		 * events that day and is therefore not matched at all.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Both table names are prefix+constant; every value is a placeholder.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE r FROM {$rollups} r
				JOIN (
					SELECT DISTINCT placement_id, campaign_id
					FROM {$events}
					WHERE created_at_ts >= %d AND created_at_ts < %d
				) covered
					ON covered.placement_id = r.placement_id AND covered.campaign_id = r.campaign_id
				WHERE r.day_utc = %s
					AND NOT EXISTS (
						SELECT 1 FROM {$events} k
						WHERE k.created_at_ts >= %d AND k.created_at_ts < %d
							AND k.placement_id = r.placement_id
							AND k.campaign_id = r.campaign_id
							AND k.creative_id = r.creative_id
					)",
				$start,
				$end,
				$day_utc,
				$start,
				$end
			)
		);
		// phpcs:enable

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Idempotent projection repair between this plugin's two custom tables.
		$meta = $wpdb->postmeta;

		/*
		 * **The reconciler repairs counters and leaves dimensions alone.**
		 *
		 * `org_id` is filled when the row does not have one and never changed
		 * when it does. That asymmetry is the whole point of freezing it: this
		 * statement runs over closed days on a schedule, and re-deriving
		 * tenancy here would silently undo the freeze every night for anything
		 * that had since changed hands — the exact drift the column exists to
		 * stop, reintroduced by the machinery meant to guarantee accuracy.
		 *
		 * The join is `LEFT` for the same reason as the assignment one: a house
		 * fill has no organization and must still reconcile.
		 */
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$rollups} (day_utc, placement_id, campaign_id, line_item_id, creative_id, org_id, impressions, clicks, viewables, projector_version)
				SELECT %s, e.placement_id, e.campaign_id, COALESCE(a.line_item_id, 0), e.creative_id, COALESCE(MAX(m.meta_value), 0),
					SUM(CASE WHEN e.event IN (%s, %s) THEN 1 ELSE 0 END),
					SUM(CASE WHEN e.event = %s THEN 1 ELSE 0 END),
					IF(%s = '' OR %s < %s, NULL, SUM(CASE WHEN e.event = %s THEN 1 ELSE 0 END)),
					%d
				FROM {$events} e
				LEFT JOIN {$assignments} a
					ON a.revision_id = e.creative_id AND a.placement_id = e.placement_id
				LEFT JOIN {$meta} m
					ON m.post_id = e.campaign_id AND m.meta_key = %s
				WHERE e.created_at_ts >= %d AND e.created_at_ts < %d
				GROUP BY e.placement_id, e.campaign_id, COALESCE(a.line_item_id, 0), e.creative_id
				ON DUPLICATE KEY UPDATE impressions = VALUES(impressions), clicks = VALUES(clicks),
					viewables = IF(VALUES(viewables) = 0 AND viewables IS NULL, NULL, VALUES(viewables)),
					org_id = IF(org_id = 0, VALUES(org_id), org_id),
					projector_version = VALUES(projector_version)",
				$day_utc,
				Event_Repository::TYPE_SERVED,
				Event_Repository::TYPE_IMPRESSION,
				Event_Repository::TYPE_CLICK,
				$since,
				$day_utc,
				$since,
				Event_Repository::TYPE_VIEWABLE,
				self::PROJECTOR_VERSION,
				Campaign_Repository::META_ORG_ID,
				$start,
				$end
			)
		);
		// phpcs:enable

		return false !== $written && $this->reconcile_conversions( $day_utc, $start, $end ) && $this->report_buckets()->reconcile_span( $start, $end );
	}

	/**
	 * The reporting projection, allocated on first use.
	 */
	private function report_buckets(): Report_Bucket_Repository {
		return $this->report_buckets ??= new Report_Bucket_Repository();
	}

	/**
	 * Rebuilds one day's conversion counter from the conversion ledger.
	 *
	 * A second statement rather than a wider join, because conversions do not
	 * live in `aggr_events` and cannot: that table is unique on
	 * `(token_hash, event)`, which would permit one conversion per fill for all
	 * time. Joining two ledgers with different grains in one aggregate would
	 * multiply the impression counts by the number of conversions, which is the
	 * classic fan-out bug and would silently inflate every other column.
	 *
	 * Counted by `occurred_at_ts`, so a report that arrives late still lands on
	 * the day the outcome happened rather than the day the reporter sent it.
	 *
	 * **No measurement-boundary option, unlike viewability, and the asymmetry is
	 * the point.** That reconcile writes a row for every day that has *events*,
	 * so a pre-P11 day would be swept up and its `viewables` set to a measured
	 * zero — hence `OPTION_VIEWABILITY_SINCE`. This one selects from the
	 * conversion ledger, so a day with no conversions produces no rows, fires no
	 * `ON DUPLICATE KEY UPDATE`, and leaves an existing NULL exactly as it was.
	 * History is protected by the shape of the query rather than by a flag.
	 *
	 * A boundary option was written first and then deleted, because sabotaging
	 * it changed nothing: a guard that cannot fail is not protecting anything,
	 * and shipping one would have implied a safety this does not need.
	 *
	 * @param string $day_utc Closed UTC Y-m-d.
	 * @param int    $start   Inclusive lower Unix bound.
	 * @param int    $end     Exclusive upper Unix bound.
	 */
	private function reconcile_conversions( string $day_utc, int $start, int $end ): bool {
		global $wpdb;

		$rollups     = $this->table_name();
		$conversions = $wpdb->prefix . Schema::CONVERSIONS_TABLE;

		/*
		 * `line_item_id` is stored on the conversion row rather than recovered
		 * by a join, because it was resolved at ingestion from the assignment
		 * that served the fill. Re-deriving it here could disagree with the
		 * live projection if the assignment moved in between, and a reconcile
		 * that disagrees with the counter it repairs is worse than no reconcile.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Idempotent projection repair between this plugin's two custom tables.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$rollups} (day_utc, placement_id, campaign_id, line_item_id, creative_id, impressions, clicks, viewables, conversions)
				SELECT %s, c.placement_id, c.campaign_id, c.line_item_id, c.creative_id, 0, 0, NULL, COUNT(*)
				FROM {$conversions} c
				WHERE c.occurred_at_ts >= %d AND c.occurred_at_ts < %d
				GROUP BY c.placement_id, c.campaign_id, c.line_item_id, c.creative_id
				ON DUPLICATE KEY UPDATE conversions = VALUES(conversions)",
				$day_utc,
				$start,
				$end
			)
		);
		// phpcs:enable

		return false !== $written;
	}

	/**
	 * Clicks and conversions for one closed UTC day, across the whole site.
	 *
	 * The pair, because neither means anything alone: conversions without clicks
	 * is a site that served nothing, and clicks without conversions is either a
	 * quiet day or a reporting path that is not running. Only an operator
	 * looking at both can tell those apart, so only both are returned.
	 *
	 * `conversions` stays nullable all the way out, exactly as `viewables` does.
	 * Coalescing it to zero here would turn "no day was measured" into "nothing
	 * converted", which is the distinction the column exists for.
	 *
	 * Deliberately not organization-scoped: this answers an operator's question
	 * about the installation, not an advertiser's about their campaign.
	 *
	 * @param string $day_utc Closed UTC Y-m-d.
	 * @return array{clicks: int, conversions: int|null}
	 */
	public function day_conversions( string $day_utc ): array {
		$empty = array(
			'clicks'      => 0,
			'conversions' => null,
		);

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day_utc ) ) {
			return $empty;
		}

		global $wpdb;

		$table = $this->table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is prefix+constant; the day is prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(clicks), 0) AS clicks, SUM(conversions) AS conversions
				FROM {$table}
				WHERE day_utc = %s",
				$day_utc
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $row ) ) {
			return $empty;
		}

		return array(
			'clicks'      => (int) $row['clicks'],
			'conversions' => null === $row['conversions'] ? null : (int) $row['conversions'],
		);
	}

	/**
	 * Per-campaign totals for a trusted id list.
	 *
	 * Callers must pass only ids already authorized for the current user.
	 * This is a SUM, not an ownership check.
	 *
	 * @param array<int, int> $campaign_ids Campaign post ids.
	 * @return array<int, array{impressions: int, clicks: int}>
	 */
	/**
	 * Site-wide delivered and viewable counts for one UTC day.
	 *
	 * Not organization-scoped: this answers an operator's question about whether
	 * measurement is working at all, which is a property of the site rather than
	 * of a tenant.
	 *
	 * `viewables` stays nullable for the reason it is nullable everywhere else —
	 * a day nobody measured is not a day nothing was seen.
	 *
	 * @param string $day_utc UTC day, `Y-m-d`.
	 * @return array{impressions: int, viewables: int|null}
	 */
	public function day_viewability( string $day_utc ): array {
		$empty = array(
			'impressions' => 0,
			'viewables'   => null,
		);

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day_utc ) ) {
			return $empty;
		}

		global $wpdb;

		$table = $this->table_name();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is prefix+constant; the day is prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(impressions), 0) AS impressions, SUM(viewables) AS viewables
				FROM {$table}
				WHERE day_utc = %s",
				$day_utc
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( ! is_array( $row ) ) {
			return $empty;
		}

		return array(
			'impressions' => (int) $row['impressions'],
			'viewables'   => null === $row['viewables'] ? null : (int) $row['viewables'],
		);
	}

	/**
	 * Lifetime and same-day impressions per line item, for pacing.
	 *
	 * Keyed by line item because that is what carries a cap. Counting by
	 * campaign was correct only while every campaign had exactly one line item —
	 * the moment a second exists, each would count its siblings' impressions
	 * against its own cap and stop delivering early.
	 *
	 * One query for the whole candidate set rather than one per candidate: the
	 * decision path may not do work proportional to the number of candidates.
	 *
	 * The day is UTC, matching how rollups are keyed, so "today" means the same
	 * thing here as it does in the row being read.
	 *
	 * @param array<int, int> $line_item_ids Line-item ids.
	 * @param string          $day_utc       UTC day, `Y-m-d`; defaults to today.
	 * @return array<int, array{lifetime: int, today: int}> Keyed by line-item id.
	 */
	public function delivery_totals_for_line_items( array $line_item_ids, string $day_utc = '' ): array {
		$ids = array();

		foreach ( $line_item_ids as $line_item_id ) {
			$id = (int) $line_item_id;

			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		$ids = array_values( $ids );

		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$table        = $this->table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$day          = '' !== $day_utc ? $day_utc : gmdate( 'Y-m-d' );
		$args         = array_merge( array( $day ), $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name is prefix+constant; placeholders are a fixed %d list matching $ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT line_item_id,
					SUM(impressions) AS lifetime,
					SUM(CASE WHEN day_utc = %s THEN impressions ELSE 0 END) AS today
				FROM {$table}
				WHERE line_item_id IN ({$placeholders})
				GROUP BY line_item_id",
				...$args
			),
			ARRAY_A
		);
		// phpcs:enable

		$totals = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$totals[ (int) ( $row['line_item_id'] ?? 0 ) ] = array(
					'lifetime' => max( 0, (int) ( $row['lifetime'] ?? 0 ) ),
					'today'    => max( 0, (int) ( $row['today'] ?? 0 ) ),
				);
			}
		}

		return $totals;
	}

	/**
	 * Lifetime impressions and clicks per line item, for shortfall detection.
	 *
	 * A line item with no rows is absent; it delivered nothing.
	 *
	 * @param array<int, int> $line_item_ids Line-item ids.
	 * @return array<int, array{impressions: int, clicks: int}> Keyed by line-item id.
	 */
	public function goal_totals_for_line_items( array $line_item_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $line_item_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Placeholders are a fixed %d list matching the spread $ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT line_item_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks FROM %i WHERE line_item_id IN ({$placeholders}) GROUP BY line_item_id",
				$this->table_name(),
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable

		$totals = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$totals[ (int) $row['line_item_id'] ] = array(
				'impressions' => max( 0, (int) $row['impressions'] ),
				'clicks'      => max( 0, (int) $row['clicks'] ),
			);
		}

		return $totals;
	}

	/**
	 * Lifetime impressions, clicks and conversions per campaign.
	 *
	 * `conversions` is nullable for the reason the column is: a campaign that
	 * ran before P12 did not convert nobody, it was not being counted. A
	 * `COALESCE` here would turn an unmeasured campaign into a failed one.
	 *
	 * @param array<int, int> $campaign_ids Campaign post ids.
	 * @return array<int, array{impressions: int, clicks: int, conversions: int|null}> Keyed by campaign id.
	 */
	public function totals_for_campaigns( array $campaign_ids ): array {
		$ids = array();

		foreach ( $campaign_ids as $campaign_id ) {
			$id = (int) $campaign_id;

			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		$ids = array_values( $ids );

		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$table        = $this->table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name is prefix+constant; placeholders are a fixed %d list matching $ids.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT campaign_id, SUM(impressions) AS impressions, SUM(clicks) AS clicks,
					SUM(conversions) AS conversions
				FROM {$table}
				WHERE campaign_id IN ({$placeholders})
				GROUP BY campaign_id",
				...$ids
			),
			ARRAY_A
		);
		// phpcs:enable

		$totals = array();

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}

				$campaign_id = (int) $row['campaign_id'];

				$totals[ $campaign_id ] = array(
					'impressions' => (int) $row['impressions'],
					'clicks'      => (int) $row['clicks'],

					// SUM of all-NULL is NULL, which is the answer wanted: no
					// measured day contributed, so there is nothing to report.
					'conversions' => null === $row['conversions'] ? null : (int) $row['conversions'],
				);
			}
		}

		return $totals;
	}
}
