<?php
/**
 * Persistence for what each approval sold.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Billing_Schema;

/**
 * Orders: one open per campaign, held to by the database (`Billing_Schema`).
 *
 * An order is never deleted. One that no longer describes the sale is voided,
 * which keeps it and frees its campaign for the next.
 *
 * A campaign's sale is the order its approval made. A package change approved
 * later adds an order of its own, under the sale (`parent_id`): a `charge` for
 * an upgrade's difference, invoiced like a sale, or a `credit` for a
 * downgrade's. Neither is the campaign's open order, so neither changes what
 * holds or releases it.
 */
final class Order_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_orders';

	public const OPEN     = 'open';
	public const INVOICED = 'invoiced';
	public const PAID     = 'paid';
	public const VOID     = 'void';

	/** A credit order once the credit has been given. */
	public const CREDITED = 'credited';

	/** What an approval sold. */
	public const KIND_SALE = 'sale';

	/** An upgrade's difference, invoiced. */
	public const KIND_CHARGE = 'charge';

	/** A downgrade's difference, credited. */
	public const KIND_CREDIT = 'credit';

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Billing_Schema::orders_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * A campaign's order that is not void, or null.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{id: int, org_id: int, currency: string, amount_minor: int, terms: string, net_days: int, state: string}|null
	 */
	public function open_for_campaign( int $campaign_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Whether a sale is already recorded must be read from the table; a cached miss would record it twice.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, org_id, currency, amount_minor, terms, net_days, state FROM %i WHERE open_campaign_id = %d', $this->table_name(), $campaign_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'           => (int) $row['id'],
			'org_id'       => (int) $row['org_id'],
			'currency'     => (string) $row['currency'],
			'amount_minor' => (int) $row['amount_minor'],
			'terms'        => (string) $row['terms'],
			'net_days'     => (int) $row['net_days'],
			'state'        => (string) $row['state'],
		);
	}

	/**
	 * Records a sale, unless the campaign already has an open order.
	 *
	 * @param array{org_id: int, campaign_id: int, currency: string, amount_minor: int, terms: string, net_days: int, created_by: int} $order The order.
	 * @return int The new order id, or 0 when the campaign already has one.
	 */
	public function create( array $order ): int {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique open-campaign key is the guard; INSERT IGNORE lets a racing second approval find it rather than error.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (org_id, campaign_id, open_campaign_id, currency, amount_minor, terms, net_days, state, created_by, created_at, updated_at) VALUES (%d, %d, %d, %s, %d, %s, %d, %s, %d, %s, %s)',
				$this->table_name(),
				$order['org_id'],
				$order['campaign_id'],
				$order['campaign_id'],
				$order['currency'],
				$order['amount_minor'],
				$order['terms'],
				$order['net_days'],
				self::OPEN,
				$order['created_by'],
				$now,
				$now
			)
		);

		return 1 === (int) $written ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Records a package change's charge or credit, under the campaign's sale.
	 *
	 * Never the campaign's open order: `open_campaign_id` stays empty.
	 *
	 * @param array{kind: string, parent_id: int, org_id: int, campaign_id: int, currency: string, amount_minor: int, terms: string, net_days: int, created_by: int} $order The order.
	 * @return int The new order id, or 0 when it could not be written.
	 */
	public function create_change( array $order ): int {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One insert per approved change.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (kind, parent_id, org_id, campaign_id, open_campaign_id, currency, amount_minor, terms, net_days, state, created_by, created_at, updated_at) VALUES (%s, %d, %d, %d, NULL, %s, %d, %s, %d, %s, %d, %s, %s)',
				$this->table_name(),
				$order['kind'],
				$order['parent_id'],
				$order['org_id'],
				$order['campaign_id'],
				$order['currency'],
				$order['amount_minor'],
				$order['terms'],
				$order['net_days'],
				self::OPEN,
				$order['created_by'],
				$now,
				$now
			)
		);

		return 1 === (int) $written ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Credit orders not given yet, oldest first.
	 *
	 * @param int $limit Most to return.
	 * @return list<int>
	 */
	public function open_credits( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The hourly run's batch.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE kind = %s AND state = %s ORDER BY id LIMIT %d', $this->table_name(), self::KIND_CREDIT, self::OPEN, max( 1, $limit ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * How many credit orders have waited longer than a cutoff.
	 *
	 * @param int $before Unix seconds.
	 */
	public function count_credits_waiting( int $before ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A health count; must be current.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE kind = %s AND state = %s AND created_at < %s', $this->table_name(), self::KIND_CREDIT, self::OPEN, gmdate( 'Y-m-d H:i:s', $before ) ) );
	}

	/**
	 * A campaign's package change orders, of any state.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<array{id: int, kind: string, state: string}>
	 */
	public function changes_for( int $campaign_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A campaign's few rows, by the campaign index.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, kind, state FROM %i WHERE campaign_id = %d AND kind != %s ORDER BY id', $this->table_name(), $campaign_id, self::KIND_SALE ), ARRAY_A );

		return array_values(
			array_map(
				static fn ( array $row ): array => array(
					'id'    => (int) $row['id'],
					'kind'  => (string) $row['kind'],
					'state' => (string) $row['state'],
				),
				is_array( $rows ) ? $rows : array()
			)
		);
	}

	/**
	 * Voids an open order, freeing its campaign for the next one.
	 *
	 * Only an order nobody has been invoiced for; voiding an invoiced one is a
	 * provider action (P19's invoice slice), not a database edit.
	 *
	 * @param int $order_id Order.
	 * @return bool Whether it was voided.
	 */
	public function void_open( int $order_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded update; a cache has nothing to offer a write.
		$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, open_campaign_id = NULL, updated_at = %s WHERE id = %d AND state = %s', $this->table_name(), self::VOID, gmdate( 'Y-m-d H:i:s' ), $order_id, self::OPEN ) );

		return 1 === (int) $written;
	}

	/**
	 * An order by id, whatever its state.
	 *
	 * @param int $order_id Order.
	 * @return array{id: int, kind: string, parent_id: int, org_id: int, campaign_id: int, currency: string, amount_minor: int, terms: string, net_days: int, state: string}|null
	 */
	public function find( int $order_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A worker deciding whether to invoice must see the current state.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, kind, parent_id, org_id, campaign_id, currency, amount_minor, terms, net_days, state FROM %i WHERE id = %d', $this->table_name(), $order_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'           => (int) $row['id'],
			'kind'         => (string) $row['kind'],
			'parent_id'    => (int) $row['parent_id'],
			'org_id'       => (int) $row['org_id'],
			'campaign_id'  => (int) $row['campaign_id'],
			'currency'     => (string) $row['currency'],
			'amount_minor' => (int) $row['amount_minor'],
			'terms'        => (string) $row['terms'],
			'net_days'     => (int) $row['net_days'],
			'state'        => (string) $row['state'],
		);
	}

	/**
	 * Moves an order between states, guarded by the one it is leaving.
	 *
	 * Several states may be given: one statement moves it from whichever it
	 * is in, so nothing can slip between two attempts. Voiding also frees the
	 * campaign for its next order.
	 *
	 * @param int                       $order_id Order.
	 * @param string|array<int, string> $from     State, or states, it may be in.
	 * @param string                    $to       State it enters.
	 * @return bool Whether this call moved it.
	 */
	public function transition( int $order_id, string|array $from, string $to ): bool {
		global $wpdb;

		$from         = array_values( (array) $from );
		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- State-guarded update; the state placeholders are generated and every value is bound.
		$written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = %s, open_campaign_id = IF(%s = %s, NULL, open_campaign_id), updated_at = %s WHERE id = %d AND state IN ({$placeholders})", array_merge( array( $this->table_name(), $to, $to, self::VOID, gmdate( 'Y-m-d H:i:s' ), $order_id ), $from ) ) );

		return 1 === (int) $written;
	}

	/**
	 * Every order in a state, by id.
	 *
	 * @param string $state A state constant.
	 * @return list<int>
	 */
	public function ids_in_state( string $state ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A one-off migration read, served by the org/state index's state column.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE state = %s ORDER BY id', $this->table_name(), $state ) );

		return array_values( array_map( 'intval', $ids ) );
	}
}
