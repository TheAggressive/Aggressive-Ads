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
	 */
	public function save_standing( int $campaign_id, string $state, string $basis ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-statement upsert; both IFs read the row's old basis, so a grandfathered row is left exactly as it was.
		$wpdb->query(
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
	}

	/**
	 * Removes a row billing no longer has an opinion about: a campaign re-sold free.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function forget( int $campaign_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A projection row, recomputable from orders; a grandfathered row has nothing to recompute it from and is kept.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE campaign_id = %d AND basis <> %s', $this->table_name(), $campaign_id, Commercial_Standing::BASIS_GRANDFATHERED ) );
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
	 */
	public function save_override( int $campaign_id, int $until, int $user_id, string $reason ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-statement upsert of the override columns; the stored standing is left as the order set it.
		$wpdb->query(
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
	}

	/**
	 * Marks every campaign already sold as grandfathered, in one statement.
	 *
	 * A campaign that already has a row keeps it: switching billing off and
	 * on again restores what was stored rather than forgiving it.
	 *
	 * @param array<int, string> $statuses Campaign statuses that count as sold.
	 * @return int How many campaigns were grandfathered.
	 */
	public function grandfather( array $statuses ): int {
		global $wpdb;

		if ( array() === $statuses ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$sql          = "INSERT IGNORE INTO %i (campaign_id, state, basis, updated_at) SELECT ID, %s, %s, %s FROM %i WHERE post_type = %s AND post_status IN ({$placeholders})";
		$args         = array_merge(
			array( $this->table_name(), Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_GRANDFATHERED, gmdate( 'Y-m-d H:i:s' ), $wpdb->posts, Post_Types::CAMPAIGN ),
			$statuses
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One INSERT … SELECT over however many campaigns exist; the placeholders are generated for the caller's status list and every value is bound.
		$written = $wpdb->query( $wpdb->prepare( $sql, $args ) );

		return is_int( $written ) ? $written : 0;
	}
}
