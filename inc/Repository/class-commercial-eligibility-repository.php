<?php
/**
 * Persistence for the commercial-eligibility projection.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Install\Billing_Schema;

/**
 * One row per campaign that billing has an opinion about.
 *
 * **A grandfathered row is never rewritten.** The guard is in the SQL, not
 * only in the caller, so a sale recorded while billing is being switched on
 * cannot turn a campaign sold before billing into one held for payment.
 */
final class Commercial_Eligibility_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_commercial_eligibility';

	/** Campaigns grandfathered per statement. */
	public const GRANDFATHER_BATCH = 500;

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Billing_Schema::eligibility_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * A campaign's row, or null when it has none.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{state: string, basis: string, override_until: int, override_by: int, override_reason: string}|null
	 */
	public function find( int $campaign_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The go-live guard; a stale cached row could release a campaign that is held.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT state, basis, override_until, override_by, override_reason FROM %i WHERE campaign_id = %d', $this->table_name(), $campaign_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		$until = is_string( $row['override_until'] ) ? strtotime( $row['override_until'] . ' UTC' ) : false;

		return array(
			'state'           => (string) $row['state'],
			'basis'           => (string) $row['basis'],
			'override_until'  => false === $until ? 0 : $until,
			'override_by'     => (int) $row['override_by'],
			'override_reason' => (string) $row['override_reason'],
		);
	}

	/**
	 * Records what a campaign's order says, keeping any override.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $state       `Commercial_Standing::ELIGIBLE` or `HELD`.
	 * @param string $basis       Why.
	 * @return bool Whether the statement ran.
	 */
	public function save_standing( int $campaign_id, string $state, string $basis ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-statement upsert; both IFs read the row's old basis, so a grandfathered row is left exactly as it was.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (campaign_id, state, basis, updated_at) VALUES (%d, %s, %s, %s)
				ON DUPLICATE KEY UPDATE state = IF(basis = %s, state, VALUES(state)), basis = IF(basis = %s, basis, VALUES(basis)), updated_at = VALUES(updated_at)',
				$this->table_name(),
				$campaign_id,
				$state,
				$basis,
				gmdate( 'Y-m-d H:i:s' ),
				Commercial_Standing::BASIS_GRANDFATHERED,
				Commercial_Standing::BASIS_GRANDFATHERED
			)
		);

		return false !== $written;
	}

	/**
	 * Removes a row billing no longer has an opinion about: a campaign re-sold free.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function forget( int $campaign_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A projection row, recomputable from orders; a grandfathered row has nothing to recompute it from and is kept.
		return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE campaign_id = %d AND basis <> %s', $this->table_name(), $campaign_id, Commercial_Standing::BASIS_GRANDFATHERED ) );
	}

	/**
	 * Releases a held campaign until a time, with a reason.
	 *
	 * A campaign with no row gets one, held as unrecorded: the override is
	 * the way out of a sale that failed to record, and must have somewhere to
	 * live.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $until       Unix seconds.
	 * @param int    $user_id     Who gave it.
	 * @param string $reason      Why.
	 * @return bool Whether the statement ran.
	 */
	public function save_override( int $campaign_id, int $until, int $user_id, string $reason ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-statement upsert of the override columns; the stored standing is left as the order set it.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (campaign_id, state, basis, override_until, override_by, override_reason, updated_at) VALUES (%d, %s, %s, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE override_until = VALUES(override_until), override_by = VALUES(override_by), override_reason = VALUES(override_reason), updated_at = VALUES(updated_at)',
				$this->table_name(),
				$campaign_id,
				Commercial_Standing::HELD,
				Commercial_Standing::BASIS_UNRECORDED,
				gmdate( 'Y-m-d H:i:s', $until ),
				$user_id,
				$reason,
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		return false !== $written;
	}

	/**
	 * Marks every campaign already sold as grandfathered.
	 *
	 * In batches of GRANDFATHER_BATCH by post ID: a read of the next IDs, then
	 * one multi-row INSERT IGNORE, so no statement grows with the site.
	 *
	 * A campaign that already has a row keeps it: switching billing off and
	 * on again restores what was stored rather than forgiving it. That is
	 * also what makes a failed run safe to repeat.
	 *
	 * @param array<int, string> $statuses Campaign statuses that count as sold.
	 * @return int|null How many campaigns were grandfathered, or null when a
	 *                  statement failed and some may not have been.
	 */
	public function grandfather( array $statuses ): ?int {
		global $wpdb;

		if ( array() === $statuses ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$select       = "SELECT ID FROM %i WHERE post_type = %s AND post_status IN ({$placeholders}) AND ID > %d ORDER BY ID LIMIT %d";
		$now          = gmdate( 'Y-m-d H:i:s' );
		$after        = 0;
		$total        = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One bounded page of campaign IDs by primary key; the status placeholders are generated for the caller's list and every value is bound.
			$ids = $wpdb->get_col( $wpdb->prepare( $select, array_merge( array( $wpdb->posts, Post_Types::CAMPAIGN ), $statuses, array( $after, self::GRANDFATHER_BATCH ) ) ) );

			if ( '' !== $wpdb->last_error ) {
				return null;
			}

			if ( array() === $ids ) {
				break;
			}

			$ids     = array_map( 'intval', $ids );
			$fetched = count( $ids );
			$rows    = implode( ', ', array_fill( 0, $fetched, '(%d, %s, %s, %s)' ) );
			$args    = array( $this->table_name() );

			foreach ( $ids as $id ) {
				array_push( $args, $id, Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_GRANDFATHERED, $now );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One multi-row insert of at most GRANDFATHER_BATCH rows; the row placeholders are generated and every value is bound.
			$written = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (campaign_id, state, basis, updated_at) VALUES {$rows}", $args ) );

			if ( false === $written ) {
				return null;
			}

			$total += (int) $written;
			$after  = $ids[ $fetched - 1 ];
		} while ( self::GRANDFATHER_BATCH === $fetched );

		return $total;
	}
}
