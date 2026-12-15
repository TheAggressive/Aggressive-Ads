<?php
/**
 * Persistence for money that moved through the payment provider.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Billing_Schema;

/**
 * Payments, credits and refunds as the provider has them.
 *
 * One row per provider object and kind. Rows are written only by projecting
 * what the provider holds, never from a staff request, and a state changes
 * only from the state it was read in, so two workers projecting one object
 * agree on which of them moved it.
 */
final class Money_Movement_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_money_movements';

	/** A payment of an invoice. */
	public const PAYMENT = 'payment';

	/** Account credit from a credit note: owed less, or credit for the next invoice. */
	public const CREDIT = 'credit';

	/** Money paid back to the card. */
	public const REFUND = 'refund';

	/** Part of a credit note settled outside the provider: recorded, never posted. */
	public const OUT_OF_BAND = 'out_of_band';

	/** Under way: a refund the card network has not settled. */
	public const PENDING = 'pending';

	/** Done, and posted to the ledger. */
	public const SUCCEEDED = 'succeeded';

	/** A refund that did not go through. */
	public const FAILED = 'failed';

	/** A credit note voided in the provider. */
	public const VOID = 'void';

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Billing_Schema::movements_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * Records a movement in the state the provider reports, and says what it
	 * was before.
	 *
	 * @param array{kind: string, org_id: int, invoice_id: int, provider_ref: string, provider_note: string, currency: string, amount: int, state: string, occurred_at: int} $movement What the provider holds.
	 * @return string|null The state it was in before this call ('' when it is
	 *                     new), or null when it could not be written. When the
	 *                     state did not change, the state it is in.
	 */
	public function project( array $movement ): ?string {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique kind/reference key records each provider object once.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (kind, org_id, invoice_id, provider_ref, provider_note, currency, amount_minor, state, occurred_at, created_at, updated_at) VALUES (%s, %d, %d, %s, %s, %s, %d, %s, %s, %s, %s)',
				$this->table_name(),
				$movement['kind'],
				$movement['org_id'],
				$movement['invoice_id'],
				substr( $movement['provider_ref'], 0, 191 ),
				substr( $movement['provider_note'], 0, 191 ),
				$movement['currency'],
				$movement['amount'],
				$movement['state'],
				gmdate( 'Y-m-d H:i:s', $movement['occurred_at'] ),
				$now,
				$now
			)
		);

		if ( false === $written ) {
			return null;
		}

		if ( 1 === (int) $written ) {
			return '';
		}

		$before = $this->state_of( $movement['kind'], $movement['provider_ref'] );

		if ( null === $before || $before === $movement['state'] ) {
			return $before;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Guarded by the state just read: of two workers, one moves it.
		$moved = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, updated_at = %s WHERE kind = %s AND provider_ref = %s AND state = %s', $this->table_name(), $movement['state'], $now, $movement['kind'], $movement['provider_ref'], $before ) );

		return 1 === (int) $moved ? $before : $movement['state'];
	}

	/**
	 * A movement's state.
	 *
	 * @param string $kind         Kind.
	 * @param string $provider_ref Provider object id.
	 */
	public function state_of( string $kind, string $provider_ref ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read by the unique key; the projection must see the current row.
		$state = $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE kind = %s AND provider_ref = %s', $this->table_name(), $kind, $provider_ref ) );

		return is_string( $state ) ? $state : null;
	}

	/**
	 * A movement's id, by its provider object.
	 *
	 * @param string $kind         Kind.
	 * @param string $provider_ref Provider object id.
	 * @return int Movement id, or 0 if it is not recorded.
	 */
	public function id_of( string $kind, string $provider_ref ): int {
		global $wpdb;

		if ( '' === $provider_ref ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read by the unique key.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE kind = %s AND provider_ref = %s', $this->table_name(), $kind, $provider_ref ) );
	}

	/**
	 * The invoice a provider object was recorded against.
	 *
	 * @param string $kind         Kind.
	 * @param string $provider_ref Provider object id.
	 * @return int Invoice id, or 0.
	 */
	public function invoice_of( string $kind, string $provider_ref ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read by the unique key.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT invoice_id FROM %i WHERE kind = %s AND provider_ref = %s', $this->table_name(), $kind, $provider_ref ) );
	}

	/**
	 * What credit notes took off each of some invoices, split into account
	 * credit and refunds that went through, in one query.
	 *
	 * @param array<int, int> $invoice_ids Invoices.
	 * @return array<int, array{credited: int, refunded: int}>
	 */
	public function settled_for( array $invoice_ids ): array {
		global $wpdb;

		$invoice_ids = array_values( array_unique( array_filter( array_map( 'intval', $invoice_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $invoice_ids ) {
			return array();
		}

		$in = implode( ', ', array_fill( 0, count( $invoice_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One page of invoices by the invoice index; the IN placeholders are generated and every value is bound.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT invoice_id, kind, COALESCE(SUM(amount_minor), 0) AS total FROM %i WHERE invoice_id IN ({$in}) AND kind IN (%s, %s) AND state = %s GROUP BY invoice_id, kind", array_merge( array( $this->table_name() ), $invoice_ids, array( self::CREDIT, self::REFUND, self::SUCCEEDED ) ) ), ARRAY_A );
		$sums = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$sums[ (int) $row['invoice_id'] ][ (string) $row['kind'] ] = (int) $row['total'];
		}

		$out = array();

		foreach ( $invoice_ids as $id ) {
			$out[ $id ] = array(
				'credited' => $sums[ $id ][ self::CREDIT ] ?? 0,
				'refunded' => $sums[ $id ][ self::REFUND ] ?? 0,
			);
		}

		return $out;
	}

	/**
	 * Account credit standing against an invoice: what it no longer owes.
	 *
	 * @param int $invoice_id Invoice.
	 * @return int Minor units.
	 */
	public function credited( int $invoice_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A sum over one invoice's rows, served by the invoice index.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(amount_minor), 0) FROM %i WHERE invoice_id = %d AND kind = %s AND state = %s', $this->table_name(), $invoice_id, self::CREDIT, self::SUCCEEDED ) );
	}

	/**
	 * Invoices with a movement the provider has not settled.
	 *
	 * @param int $limit Most to return.
	 * @return list<int> Invoice ids.
	 */
	public function invoices_pending( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The daily check's batch, served by the state index.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT invoice_id FROM %i WHERE state = %s ORDER BY invoice_id LIMIT %d', $this->table_name(), self::PENDING, max( 1, $limit ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * An invoice's movements, oldest first.
	 *
	 * @param int $invoice_id Invoice.
	 * @return list<array{kind: string, provider_ref: string, provider_note: string, currency: string, amount_minor: int, state: string, occurred_at: int}>
	 */
	public function for_invoice( int $invoice_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One invoice's rows, served by the invoice index.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT kind, provider_ref, provider_note, currency, amount_minor, state, occurred_at FROM %i WHERE invoice_id = %d ORDER BY id', $this->table_name(), $invoice_id ), ARRAY_A );

		return array_values(
			array_map(
				static fn ( array $row ): array => array(
					'kind'          => (string) $row['kind'],
					'provider_ref'  => (string) $row['provider_ref'],
					'provider_note' => (string) $row['provider_note'],
					'currency'      => (string) $row['currency'],
					'amount_minor'  => (int) $row['amount_minor'],
					'state'         => (string) $row['state'],
					'occurred_at'   => (int) strtotime( (string) $row['occurred_at'] . ' UTC' ),
				),
				is_array( $rows ) ? $rows : array()
			)
		);
	}
}
