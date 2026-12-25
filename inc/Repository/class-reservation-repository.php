<?php
/**
 * Time-bounded claims against a placement's forecast supply.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Reservation_Plan;
use Aggressive\Ads\Domain\Reservation_Rules;
use Aggressive\Ads\Domain\Utc_Day;
use Aggressive\Ads\Install\Planning_Schema;
use Aggressive\Ads\Install\Schema;

/**
 * Books inventory, gives it back, and answers what is left.
 *
 * **The check and the write happen under an advisory lock, and that is the
 * declared consistency model.** The contract requires reservation checks to be
 * atomic and the tolerated oversell bound to be measured rather than assumed;
 * a lock makes the bound zero by construction, which is a stronger claim than
 * any reasoning about isolation levels and is checkable by reading one method.
 *
 * The obvious alternative — `INSERT … SELECT` with the capacity sum in a
 * `WHERE` — reads as atomic and is not: under `REPEATABLE READ` both of two
 * concurrent bookings see the same snapshot, both find room, and both insert.
 * The oversell is silent, appears only under load, and is exactly the failure
 * this phase exists to prevent.
 *
 * The cost is serialising bookings per placement and window. Reservations are
 * made by people negotiating a campaign, not on the fill path, so that costs
 * nothing at the rate they actually happen — which is why the same primitive
 * would be the wrong choice for delivery and is the right one here.
 * `Repository\Rate_Limit_Repository` and `Campaign_Repository` use it for the
 * same reason.
 */
final class Reservation_Repository {

	/** Rows one listing returns. */
	public const MAX_ROWS = 100;

	/** Seconds a booking will wait for another booking to finish. */
	private const LOCK_TIMEOUT = 3;

	/** Fully prefixed table name. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . Schema::RESERVATIONS_TABLE;
	}

	/** Creates or upgrades the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Planning_Schema::reservations_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Whether the table exists. */
	public function table_exists(): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe; a cached answer is how a missing table looks present.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping this plugin's own table on uninstall. The name is built from $wpdb->prefix and a class constant; identifiers cannot be bound as parameters.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Opportunities already spoken for in one window: its days added up.
	 *
	 * Every reservation that overlaps the window counts the share of its plan
	 * that falls inside it, not only one booked for the same dates. Two
	 * campaigns sharing half a month share that half month's supply, and a sum
	 * over identical windows never saw them meet.
	 *
	 * @param int    $placement   Placement post id.
	 * @param string $opportunity `Domain\Opportunity` kind.
	 * @param string $from_utc    First day of the window, `Y-m-d`.
	 * @param string $to_utc      Last day of the window, `Y-m-d`.
	 * @return int
	 */
	public function committed( int $placement, string $opportunity, string $from_utc, string $to_utc ): int {
		return array_sum( $this->committed_days( $placement, $opportunity, $from_utc, $to_utc ) );
	}

	/**
	 * What is spoken for on each day of a window.
	 *
	 * Only statuses `Domain\Reservation_Rules` says consume capacity count,
	 * asked rather than restated. A reservation without a usable plan counts
	 * its whole quantity on each of its days (`Reservation_Plan::unplanned()`).
	 * Every day of the window is present, zero when nothing is booked.
	 *
	 * @param int    $placement   Placement post id.
	 * @param string $opportunity `Domain\Opportunity` kind.
	 * @param string $from_utc    First day of the window, `Y-m-d`.
	 * @param string $to_utc      Last day of the window, `Y-m-d`.
	 * @return array<string, int> Day to opportunities committed; empty for a window that is not one.
	 */
	public function committed_days( int $placement, string $opportunity, string $from_utc, string $to_utc ): array {
		return ( $this->committed_days_by_placement( array( $placement ), $opportunity, $from_utc, $to_utc ) ?? array() )[ $placement ] ?? array();
	}

	/**
	 * What is spoken for in one window, for many placements, in one query.
	 *
	 * The batched form of {@see self::committed()}, for the same reason the
	 * forecast has one: a screen listing the catalogue would otherwise issue a
	 * query per placement.
	 *
	 * Placements with nothing booked are absent rather than zero. A caller
	 * building rows supplies its own default, and inventing a row here would
	 * make "no reservations" and "no such placement" the same answer.
	 *
	 * @param array<int, int> $placements  Placement post ids.
	 * @param string          $opportunity `Domain\Opportunity` kind.
	 * @param string          $from_utc    First day of the window, `Y-m-d`.
	 * @param string          $to_utc      Last day of the window, `Y-m-d`.
	 * @return array<int, int> Placement id to opportunities committed.
	 */
	public function committed_by_placement( array $placements, string $opportunity, string $from_utc, string $to_utc ): array {
		$out = array();

		foreach ( $this->committed_days_by_placement( $placements, $opportunity, $from_utc, $to_utc, false ) ?? array() as $placement => $days ) {
			$out[ $placement ] = array_sum( $days );
		}

		return $out;
	}

	/**
	 * Each day's commitments for many placements, in one query, or null when
	 * storage failed.
	 *
	 * Null rather than empty, because a read that failed is not a placement
	 * with nothing booked: the claim refuses on it, and the calendar marks no
	 * day from it. The figures above answer a failed read as nothing booked,
	 * as `committed()` always has; they advise, and the claim re-reads here.
	 *
	 * @param array<int, int> $placements  Placement post ids.
	 * @param string          $opportunity `Domain\Opportunity` kind.
	 * @param string          $from_utc    First day of the window, `Y-m-d`.
	 * @param string          $to_utc      Last day of the window, `Y-m-d`.
	 * @param bool            $every       Whether every placement asked about is present, with every day.
	 * @param int             $except      A campaign whose own bookings are left out, or zero for none: what is left for it to move into.
	 * @return array<int, array<string, int>>|null Placement id to day to opportunities committed.
	 */
	public function committed_days_by_placement( array $placements, string $opportunity, string $from_utc, string $to_utc, bool $every = true, int $except = 0 ): ?array {
		global $wpdb;

		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $placements ), static fn ( int $id ): bool => $id > 0 ) ) );
		$days = Daily_Figures::days( $from_utc, $to_utc );

		if ( array() === $ids || null === $days || ! Opportunity::is_valid( $opportunity ) ) {
			return array();
		}

		$consuming = Reservation_Rules::consuming();
		$slots     = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$statuses  = implode( ',', array_fill( 0, count( $consuming ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Prefix-derived table. Both placeholder sets are generated — the ids from a bounded integer-cast list, the statuses from a closed domain vocabulary — and every value is bound; read inside the claim lock, so never cached.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT placement_id, window_start, window_end, quantity, daily FROM %i WHERE placement_id IN ({$slots}) AND opportunity = %s AND window_start <= %s AND window_end >= %s AND ( %d = 0 OR campaign_id <> %d ) AND status IN ({$statuses})", array_merge( array( $this->table_name() ), $ids, array( $opportunity, $to_utc, $from_utc, $except, $except ), $consuming ) ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$out = $every ? array_fill_keys( $ids, array_fill_keys( $days, 0 ) ) : array();

		foreach ( $rows as $row ) {
			$placement           = (int) $row['placement_id'];
			$out[ $placement ] ??= array_fill_keys( $days, 0 );

			foreach ( self::plan_of( $row, $days ) as $day => $share ) {
				if ( isset( $out[ $placement ][ $day ] ) ) {
					$out[ $placement ][ $day ] += $share;
				}
			}
		}

		return $out;
	}

	/**
	 * A stored reservation's plan, or its whole quantity on every day when
	 * the plan is missing or does not describe it.
	 *
	 * A window too long to plan, which only a reservation from before plans
	 * existed can have, is never listed day by day: it counts as unplanned on
	 * the days asked about that it covers.
	 *
	 * @param array<string, mixed> $row   A reservation row with its window, quantity and plan.
	 * @param array<int, string>   $asked The days being read.
	 * @return array<string, int>
	 */
	private static function plan_of( array $row, array $asked ): array {
		$start    = (string) $row['window_start'];
		$end      = (string) $row['window_end'];
		$days     = Daily_Figures::days( $start, $end );
		$quantity = (int) $row['quantity'];

		if ( null === $days ) {
			return Reservation_Plan::unplanned( $quantity, array_values( array_filter( $asked, static fn ( string $day ): bool => $day >= $start && $day <= $end ) ) );
		}

		$plan = is_string( $row['daily'] ?? null ) ? Daily_Figures::decode( $row['daily'], $days, $quantity ) : null;

		return $plan ?? Reservation_Plan::unplanned( $quantity, $days );
	}

	/**
	 * Claims inventory if the window has room, atomically.
	 *
	 * **The capacity check and the insert are one critical section.** Two staff
	 * booking the last thousand opportunities at the same moment would both
	 * pass a check made outside a lock, and the publisher would learn about it
	 * when the window failed to deliver.
	 *
	 * `daily` is the claim's plan (`Domain\Reservation_Plan`), one share per
	 * day of the window summing to the quantity, and is stored with it.
	 *
	 * `capacity` is the most each day may hold once this claim is added, and
	 * is supplied rather than read here, because what a placement can supply
	 * is a forecast and forecasting is not this class's job. That also lets a
	 * caller pass a deliberately raised figure when staff override an oversell
	 * warning — the override is recorded by naming the forecast version this
	 * claim was checked against. Every day the claim adds to is checked, and
	 * one over its figure refuses the claim.
	 *
	 * @param array{placement: int, opportunity: string, from: string, to: string, campaign: int, org: int, quantity: int, daily: array<string, int>, capacity: array<string, int>, forecast_version: int, exclusive?: bool, confirmed?: bool} $claim What to book.
	 * @return array{id: int, refused: string} Row id, or 0 with a reason.
	 */
	public function claim( array $claim ): array {
		global $wpdb;

		$refusal = $this->unbookable( $claim );

		if ( '' !== $refusal ) {
			return array(
				'id'      => 0,
				'refused' => $refusal,
			);
		}

		$lock = $this->lock_name( (int) $claim['placement'], (string) $claim['opportunity'] );

		if ( ! $this->acquire( $lock ) ) {
			return array(
				'id'      => 0,
				'refused' => 'busy',
			);
		}

		try {
			/*
			 * An exclusive claim is the campaign's only live one for this
			 * placement and window, checked under the same lock as capacity: a
			 * check made before it would let two clicks on Hold both pass and
			 * both insert. Opt-in, because the ledger itself allows a campaign
			 * several claims; it is staff booking that promises one.
			 */
			if ( ! empty( $claim['exclusive'] ) && $claim['campaign'] > 0 ) {
				$held = $this->campaign_holds( $claim );

				if ( null === $held || $held ) {
					return array(
						'id'      => 0,
						'refused' => $held ? 'duplicate' : 'read',
					);
				}
			}

			$taken = $this->committed_days_by_placement( array( $claim['placement'] ), $claim['opportunity'], $claim['from'], $claim['to'], true );

			if ( null === $taken ) {
				return array(
					'id'      => 0,
					'refused' => 'read',
				);
			}

			// Only the days this claim adds to: a day it puts nothing on is no fuller for it, oversold or not.
			foreach ( $claim['daily'] as $day => $share ) {
				if ( $share > 0 && $taken[ $claim['placement'] ][ $day ] + $share > $claim['capacity'][ $day ] ) {
					return array(
						'id'      => 0,
						'refused' => 'capacity',
					);
				}
			}

			$now = gmdate( 'Y-m-d H:i:s' );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; the surrounding advisory lock is the concurrency control.
			$written = $wpdb->insert(
				$this->table_name(),
				array(
					'placement_id'     => $claim['placement'],
					'opportunity'      => $claim['opportunity'],
					'window_start'     => $claim['from'],
					'window_end'       => $claim['to'],
					'campaign_id'      => $claim['campaign'],
					'org_id'           => $claim['org'],
					'quantity'         => $claim['quantity'],
					'status'           => ! empty( $claim['confirmed'] ) ? Reservation_Rules::CONFIRMED : Reservation_Rules::HELD,
					'forecast_version' => max( 0, $claim['forecast_version'] ),
					'daily'            => Daily_Figures::encode( $claim['daily'] ),
					'created_at'       => $now,
					'updated_at'       => $now,
				),
				array( '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s' )
			);

			return array(
				'id'      => false === $written ? 0 : (int) $wpdb->insert_id,
				'refused' => false === $written ? 'write' : '',
			);
		} finally {
			$this->release( $lock );
		}
	}

	/**
	 * Whether the claim's campaign already holds this placement and window.
	 *
	 * @param array{placement: int, opportunity: string, from: string, to: string, campaign: int} $claim The claim.
	 * @return bool|null
	 */
	private function campaign_holds( array $claim ): ?bool {
		global $wpdb;

		$consuming = Reservation_Rules::consuming();
		$marks     = implode( ', ', array_fill( 0, count( $consuming ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The status placeholders are generated from `Reservation_Rules::consuming()`; read inside the claim lock, so never cached.
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE campaign_id = %d AND placement_id = %d AND opportunity = %s AND window_start = %s AND window_end = %s AND status IN ({$marks}) LIMIT 1", array_merge( array( $this->table_name(), $claim['campaign'], $claim['placement'], $claim['opportunity'], $claim['from'], $claim['to'] ), $consuming ) ) );

		return '' === $wpdb->last_error ? null !== $found : null;
	}

	/**
	 * Moves one reservation to another status.
	 *
	 * The current status is part of the `WHERE`, so the transition is checked
	 * and applied in one statement. Reading the status, deciding, and then
	 * writing would let two requests both see `held` and both act on it —
	 * releasing a reservation somebody else had just confirmed.
	 *
	 * @param int    $id   Reservation row id.
	 * @param string $from Status it must currently hold.
	 * @param string $to   Status to move it to.
	 * @return bool Whether it moved.
	 */
	public function move( int $id, string $from, string $to ): bool {
		global $wpdb;

		if ( $id <= 0 || ! Reservation_Rules::may_move( $from, $to ) ) {
			return false;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prefix-derived table; every value is a placeholder. The status predicate is what makes the move atomic.
		$moved = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE id = %d AND status = %s", $to, gmdate( 'Y-m-d H:i:s' ), $id, $from ) );

		return is_int( $moved ) && $moved > 0;
	}

	/**
	 * Expires held reservations whose window has passed.
	 *
	 * Only holds. A confirmed reservation whose window ended is a delivered
	 * booking, not an abandoned one, and expiring it would rewrite history into
	 * something that looks like a claim nobody honoured.
	 *
	 * @param string $through_utc First day that has not passed, `Y-m-d`: holds
	 *                            whose window ended before it expire.
	 * @param int    $limit       Rows in one pass.
	 * @return int Rows expired.
	 */
	public function expire_through( string $through_utc, int $limit ): int {
		global $wpdb;

		if ( ! Utc_Day::is_day( $through_utc ) || $limit <= 0 ) {
			return 0;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prefix-derived table; every value is a placeholder.
		$expired = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE status = %s AND window_end < %s LIMIT %d", Reservation_Rules::EXPIRED, gmdate( 'Y-m-d H:i:s' ), Reservation_Rules::HELD, $through_utc, min( self::MAX_ROWS, $limit ) ) );

		return is_int( $expired ) ? $expired : 0;
	}

	/**
	 * One reservation, or null.
	 *
	 * @param int $id Reservation row id.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prefix-derived table; the id is a placeholder.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Reservations belonging to one organization, newest window first.
	 *
	 * @param int $org_id Organization post id.
	 * @param int $limit  Rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_org( int $org_id, int $limit = self::MAX_ROWS ): array {
		global $wpdb;

		if ( $org_id <= 0 || $limit <= 0 ) {
			return array();
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prefix-derived table; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE org_id = %d ORDER BY window_end DESC, id DESC LIMIT %d", $org_id, min( self::MAX_ROWS, $limit ) ), ARRAY_A );

		return self::shape_all( $rows );
	}

	/**
	 * Every reservation a campaign holds or held, newest window first.
	 *
	 * Read through the `campaign` key. Released and expired rows are included,
	 * because the campaign's booking panel shows what happened, not only what
	 * is still claimed.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return list<array<string, mixed>>
	 */
	public function for_campaign( int $campaign_id ): array {
		global $wpdb;

		if ( $campaign_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d ORDER BY window_end DESC, id DESC LIMIT %d', $this->table_name(), $campaign_id, self::MAX_ROWS ), ARRAY_A );

		return self::shape_all( $rows );
	}

	/**
	 * Active reservations by primary-key cursor, independent of the UI limit.
	 *
	 * @param int $after Last reservation id.
	 * @param int $campaign_id Campaign, or zero for the maintenance sweep.
	 * @return list<array<string, mixed>>|null Null when the read failed.
	 */
	public function active_page( int $after, int $campaign_id = 0 ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lifecycle page; a failed read must leave the cursor unchanged.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d AND campaign_id > 0 AND ( %d = 0 OR campaign_id = %d ) AND status IN (%s, %s) ORDER BY id LIMIT %d', $this->table_name(), $after, $campaign_id, $campaign_id, Reservation_Rules::HELD, Reservation_Rules::CONFIRMED, self::MAX_ROWS ), ARRAY_A );

		return '' === $wpdb->last_error ? self::shape_all( $rows ) : null;
	}

	/**
	 * Active reservations by id cursor, each with whether its plan is usable.
	 *
	 * Every campaign's and none, for the job that plans reservations made
	 * before plans existed. A plan that does not describe its row counts as
	 * none, the same test the reads apply. Windows already over are left out:
	 * no booking can still be decided against their days.
	 *
	 * @param int    $after   Last reservation id.
	 * @param string $through First day still open, `Y-m-d`.
	 * @return list<array{id: int, placement_id: int, opportunity: string, window_start: string, window_end: string, campaign_id: int, quantity: int, planned: bool}>|null Null when the read failed.
	 */
	public function planning_page( int $after, string $through ): ?array {
		global $wpdb;

		$consuming = Reservation_Rules::consuming();
		$marks     = implode( ', ', array_fill( 0, count( $consuming ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Maintenance page by primary key; the status placeholders are generated from `Reservation_Rules::consuming()` and every value is bound.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, placement_id, opportunity, window_start, window_end, campaign_id, quantity, daily FROM %i WHERE id > %d AND window_end >= %s AND status IN ({$marks}) ORDER BY id LIMIT %d", array_merge( array( $this->table_name(), $after, $through ), $consuming, array( self::MAX_ROWS ) ) ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		return array_values(
			array_map(
				static function ( array $row ): array {
					$days = Daily_Figures::days( (string) $row['window_start'], (string) $row['window_end'] );

					return array(
						'id'           => (int) $row['id'],
						'placement_id' => (int) $row['placement_id'],
						'opportunity'  => (string) $row['opportunity'],
						'window_start' => (string) $row['window_start'],
						'window_end'   => (string) $row['window_end'],
						'campaign_id'  => (int) $row['campaign_id'],
						'quantity'     => (int) $row['quantity'],
						'planned'      => null !== $days && is_string( $row['daily'] ) && null !== Daily_Figures::decode( $row['daily'], $days, (int) $row['quantity'] ),
					);
				},
				$rows
			)
		);
	}

	/**
	 * Stores a plan for an active reservation that has none.
	 *
	 * Under the placement's booking lock, because a plan moves commitments
	 * from one day to another and a claim reading the days at the same moment
	 * must see either the old counting or the new, not half of each. A plan
	 * that does not describe the row is refused, as is a row that already has
	 * a usable one: a plan is written once, like the claim it belongs to.
	 *
	 * @param int                $id   Reservation id.
	 * @param array<string, int> $plan Day to share.
	 * @return bool Whether it was stored.
	 */
	public function store_plan( int $id, array $plan ): bool {
		global $wpdb;

		$row = $id > 0 ? $this->find( $id ) : null;

		if ( null === $row || ! Reservation_Rules::consumes( $row['status'] ) ) {
			return false;
		}

		$days = Daily_Figures::days( $row['window_start'], $row['window_end'] );

		if ( null === $days || ! Daily_Figures::describes( $plan, $days, $row['quantity'] ) ) {
			return false;
		}

		$lock = $this->lock_name( $row['placement_id'], $row['opportunity'] );

		if ( ! $this->acquire( $lock ) ) {
			return false;
		}

		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; written under the placement's booking lock.
			$current = $wpdb->get_var( $wpdb->prepare( 'SELECT daily FROM %i WHERE id = %d', $this->table_name(), $id ) );

			if ( '' !== $wpdb->last_error || ( is_string( $current ) && null !== Daily_Figures::decode( $current, $days, $row['quantity'] ) ) ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; written under the placement's booking lock.
			$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET daily = %s WHERE id = %d', $this->table_name(), Daily_Figures::encode( $plan ), $id ) );

			return 1 === $written;
		} finally {
			$this->release( $lock );
		}
	}

	/**
	 * Reservations on a placement whose window overlaps the one given.
	 *
	 * Who has this placement during these days: the list behind a figure that
	 * counts only the part of each booking falling inside the window. Only
	 * statuses that still consume capacity are listed.
	 *
	 * @param int    $placement   Placement post id.
	 * @param string $opportunity `Domain\Opportunity` kind.
	 * @param string $from_utc    First day, `Y-m-d`.
	 * @param string $to_utc      Last day, `Y-m-d`.
	 * @return list<array<string, mixed>>
	 */
	public function overlapping( int $placement, string $opportunity, string $from_utc, string $to_utc ): array {
		global $wpdb;

		if ( $placement <= 0 || ! Opportunity::is_valid( $opportunity ) || ! Utc_Day::is_window( $from_utc, $to_utc ) ) {
			return array();
		}

		$consuming    = Reservation_Rules::consuming();
		$placeholders = implode( ',', array_fill( 0, count( $consuming ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Status placeholders are generated from the closed `Reservation_Rules::consuming()` vocabulary; every value is bound.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE placement_id = %d AND opportunity = %s AND window_start <= %s AND window_end >= %s AND status IN ({$placeholders}) ORDER BY window_start, id LIMIT %d", array_merge( array( $this->table_name(), $placement, $opportunity, $to_utc, $from_utc ), $consuming, array( self::MAX_ROWS ) ) ), ARRAY_A );

		return self::shape_all( $rows );
	}

	/**
	 * Why a claim cannot be booked at all, or '' when it can.
	 *
	 * Checked before the lock is taken, so a malformed claim never serialises
	 * anybody else's booking behind it.
	 *
	 * @param array<string, mixed> $claim Candidate claim.
	 */
	private function unbookable( array $claim ): string {
		if ( (int) ( $claim['placement'] ?? 0 ) <= 0 || ! Opportunity::is_valid( (string) ( $claim['opportunity'] ?? '' ) ) ) {
			return 'unknown_placement';
		}

		$days = Daily_Figures::days( (string) ( $claim['from'] ?? '' ), (string) ( $claim['to'] ?? '' ) );

		if ( null === $days ) {
			return 'window';
		}

		$quantity = (int) ( $claim['quantity'] ?? 0 );

		if ( ! Reservation_Rules::is_quantity( $quantity ) ) {
			return 'quantity';
		}

		if ( ! Daily_Figures::describes( $claim['daily'] ?? null, $days, $quantity ) ) {
			return 'plan';
		}

		$capacity = $claim['capacity'] ?? null;

		foreach ( $days as $day ) {
			if ( ! is_array( $capacity ) || ! is_int( $capacity[ $day ] ?? null ) || $capacity[ $day ] < 0 ) {
				return 'capacity';
			}
		}

		return '';
	}

	/**
	 * The advisory lock guarding one placement's inventory of one kind.
	 *
	 * Scoped to the placement, not the window: windows that overlap share the
	 * days they overlap on, so two claims on different but overlapping windows
	 * must not both read the same day's commitments and both find room. It was
	 * scoped to the exact window while only identical windows were compared.
	 * Bookings are made by people, so waiting for another booking of the same
	 * slot costs nothing. Scoped to the blog too, because a multisite network's
	 * tenants share a MySQL server and an unscoped name would let one site's
	 * booking block another's.
	 *
	 * @param int    $placement   Placement post id.
	 * @param string $opportunity `Domain\Opportunity` kind.
	 */
	private function lock_name( int $placement, string $opportunity ): string {
		return 'aggr_reserve_' . get_current_blog_id() . '_' . $placement . '_' . $opportunity;
	}

	/**
	 * Takes the advisory lock, waiting briefly.
	 *
	 * @param string $lock Lock name.
	 */
	private function acquire( string $lock ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The advisory lock is the atomic cross-request serialization primitive.
		return 1 === (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Name and timeout are prepared.
		);
	}

	/**
	 * Releases the advisory lock.
	 *
	 * @param string $lock Lock name.
	 */
	private function release( string $lock ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases only the exact advisory lock this request acquired.
		$wpdb->get_var(
			$wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Releases the exact prepared advisory lock.
		);
	}

	/**
	 * Rows as typed values.
	 *
	 * @param mixed $rows What `get_results()` returned.
	 * @return list<array<string, mixed>>
	 */
	private static function shape_all( mixed $rows ): array {
		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[] = self::shape( $row );
			}
		}

		return $out;
	}

	/**
	 * One row as typed values.
	 *
	 * @param array<string, mixed> $row Raw database row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		return array(
			'id'               => (int) ( $row['id'] ?? 0 ),
			'placement_id'     => (int) ( $row['placement_id'] ?? 0 ),
			'opportunity'      => (string) ( $row['opportunity'] ?? Opportunity::PAGE ),
			'window_start'     => (string) ( $row['window_start'] ?? '' ),
			'window_end'       => (string) ( $row['window_end'] ?? '' ),
			'campaign_id'      => (int) ( $row['campaign_id'] ?? 0 ),
			'org_id'           => (int) ( $row['org_id'] ?? 0 ),
			'quantity'         => (int) ( $row['quantity'] ?? 0 ),
			'status'           => (string) ( $row['status'] ?? Reservation_Rules::HELD ),
			'forecast_version' => (int) ( $row['forecast_version'] ?? 0 ),
			'created_at'       => (string) ( $row['created_at'] ?? '' ),
			'updated_at'       => (string) ( $row['updated_at'] ?? '' ),
		);
	}
}
