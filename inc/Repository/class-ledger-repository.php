<?php
/**
 * Persistence for the commercial ledger: insert and read, nothing else.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Domain\Ledger_Transaction;
use Aggressive\Ads\Install\Ledger_Schema;

/**
 * Writes balanced transactions once, and never changes them.
 *
 * **There is no update or delete here, on purpose.** A ledger row is a fact
 * about money that moved; correcting one is a new transaction that reverses
 * it (`Ledger_Postings::correction()`). Uninstall dropping the tables is the
 * only removal.
 *
 * **Atomic without `START TRANSACTION`.** The test harness runs every test
 * inside a transaction and MySQL commits an outer one when a new one begins,
 * so this relies on single statements instead: the header is inserted first,
 * its unique idempotency key making a replay find it; then every entry in one
 * multi-row `INSERT IGNORE`, which InnoDB applies whole or not at all, and
 * whose unique `(transaction_id, line_no)` means a second attempt — after an
 * interrupted post, or racing the first — adds nothing twice.
 */
final class Ledger_Repository {

	/** Table name suffix for headers. */
	public const TRANSACTIONS = 'aggr_ledger_transactions';

	/** Table name suffix for entries. */
	public const ENTRIES = 'aggr_ledger_entries';

	/** Prefixed headers table. */
	public function transactions_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TRANSACTIONS;
	}

	/** Prefixed entries table. */
	public function entries_table(): string {
		global $wpdb;

		return $wpdb->prefix . self::ENTRIES;
	}

	/** Creates or repairs both tables. */
	public function install_tables(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$collate = $wpdb->get_charset_collate();

		dbDelta( Ledger_Schema::transactions_table_ddl( $this->transactions_table(), $collate ) );
		dbDelta( Ledger_Schema::entries_table_ddl( $this->entries_table(), $collate ) );
	}

	/** Whether both tables exist. */
	public function tables_exist(): bool {
		global $wpdb;

		foreach ( array( $this->transactions_table(), $this->entries_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema probe; a cached answer is how a missing table looks present.
			if ( (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				return false;
			}
		}

		return true;
	}

	/** Drops both tables. Uninstall only. */
	public function drop_tables(): void {
		global $wpdb;

		foreach ( array( $this->entries_table(), $this->transactions_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; an identifier cannot be bound as a value, so it is passed as %i.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Inserts a transaction, or finds the one already posted under its key.
	 *
	 * The caller has validated it (`Workflow\Ledger::post()`).
	 *
	 * @param Ledger_Transaction $transaction A balanced transaction.
	 * @return array{id: int, created: bool, conflict: bool}|null The header id, whether this call wrote it, and whether the key belongs to a different transaction; null when the write failed.
	 */
	public function insert( Ledger_Transaction $transaction ): ?array {
		global $wpdb;

		$now         = gmdate( 'Y-m-d H:i:s' );
		$fingerprint = $transaction->fingerprint();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only insert into this plugin's ledger; a write has nothing to cache.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (idempotency_key, org_id, kind, source_ref, corrects_id, fingerprint, created_at) VALUES (%s, %d, %s, %s, %d, %s, %s)',
				$this->transactions_table(),
				$transaction->idempotency_key,
				$transaction->org_id,
				$transaction->kind,
				$transaction->source_ref,
				$transaction->corrects_id,
				$fingerprint,
				$now
			)
		);

		if ( false === $written ) {
			return null;
		}

		$created = 1 === (int) $written;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The header just written or already present; a cached miss would post twice.
		$header = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, fingerprint FROM %i WHERE idempotency_key = %s',
				$this->transactions_table(),
				$transaction->idempotency_key
			),
			ARRAY_A
		);

		if ( ! is_array( $header ) ) {
			return null;
		}

		$id = (int) $header['id'];

		if ( ! hash_equals( (string) $header['fingerprint'], $fingerprint ) ) {
			return array(
				'id'       => $id,
				'created'  => false,
				'conflict' => true,
			);
		}

		// Complete the entries whether this call wrote the header or found
		// one an interrupted post left behind. INSERT IGNORE on the line key
		// makes a complete set, or a racing writer's, a no-op.
		$values   = array();
		$bindings = array( $this->entries_table() );

		foreach ( array_values( $transaction->entries ) as $line => $entry ) {
			$values[] = '(%d, %d, %d, %s, %s, %d, %s)';
			array_push( $bindings, $id, $line + 1, $transaction->org_id, $entry['account'], $entry['currency'], $entry['amount'], $now );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One multi-row insert so the entries land together; every value is bound above.
		$lines = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (transaction_id, line_no, org_id, account, currency, amount_minor, created_at) VALUES ' . implode( ', ', $values ), $bindings ) );

		if ( false === $lines || array_values( $transaction->entries ) !== $this->entries( $id ) ) {
			return null;
		}

		return array(
			'id'       => $id,
			'created'  => $created,
			'conflict' => false,
		);
	}

	/**
	 * Finds a posting header, including one whose entries were interrupted.
	 *
	 * @param string $key Idempotency key.
	 * @return int|null Zero when absent, null on read failure.
	 */
	public function id_for_key( string $key ): ?int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique key; a missing header and a failed read have different recovery semantics.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE idempotency_key = %s', $this->transactions_table(), $key ) );

		return '' === $wpdb->last_error ? (int) $id : null;
	}

	/**
	 * The organization a transaction belongs to, or zero when there is none.
	 *
	 * @param int $transaction_id Header id.
	 */
	public function org_of( int $transaction_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ledger rows must be read from the table itself; a cached copy could show a balance the ledger no longer has.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT org_id FROM %i WHERE id = %d', $this->transactions_table(), $transaction_id ) );
	}

	/**
	 * One account's balance for an organization, in minor units.
	 *
	 * What an organization owes is its `receivable` balance.
	 *
	 * @param int    $org_id   Organization.
	 * @param string $currency ISO 4217 code.
	 * @param string $account  Ledger account.
	 */
	public function balance( int $org_id, string $currency, string $account ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A balance must be read from the ledger, not a cache of it.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(amount_minor), 0) FROM %i WHERE org_id = %d AND currency = %s AND account = %s',
				$this->entries_table(),
				$org_id,
				$currency,
				$account
			)
		);
	}

	/**
	 * Transactions whose entries do not sum to zero in some currency.
	 *
	 * Should always be empty: `Ledger::post()` refuses an unbalanced
	 * transaction. This is the check that proves it stayed that way.
	 *
	 * @param int $limit Most rows to return.
	 * @return array<int, array{transaction_id: int, currency: string, sum: int}>
	 */
	public function unbalanced( int $limit = 100 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integrity sweep over the ledger itself.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT transaction_id, currency, SUM(amount_minor) AS sum FROM %i GROUP BY transaction_id, currency HAVING SUM(amount_minor) <> 0 LIMIT %d',
				$this->entries_table(),
				max( 1, $limit )
			),
			ARRAY_A
		);

		return array_map(
			static fn ( array $row ): array => array(
				'transaction_id' => (int) $row['transaction_id'],
				'currency'       => (string) $row['currency'],
				'sum'            => (int) $row['sum'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Detects an interrupted header even when the posted entries sum to zero.
	 *
	 * @return bool Whether a header is incomplete or the check was unavailable.
	 */
	public function has_incomplete_header(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A health check using unique transaction/line keys.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT t.id FROM %i t WHERE NOT EXISTS ( SELECT 1 FROM %i e WHERE e.transaction_id = t.id AND e.line_no = 1 ) OR NOT EXISTS ( SELECT 1 FROM %i e WHERE e.transaction_id = t.id AND e.line_no = 2 ) LIMIT 1', $this->transactions_table(), $this->entries_table(), $this->entries_table() ) );

		return '' !== $wpdb->last_error || null !== $id;
	}

	/**
	 * A transaction's entries, in order.
	 *
	 * @param int $transaction_id Header id.
	 * @return array<int, array{account: string, currency: string, amount: int}>
	 */
	public function entries( int $transaction_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ledger rows must be read from the table itself; a cached copy could show a balance the ledger no longer has.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT account, currency, amount_minor FROM %i WHERE transaction_id = %d ORDER BY line_no',
				$this->entries_table(),
				$transaction_id
			),
			ARRAY_A
		);

		return array_map(
			static fn ( array $row ): array => array(
				'account'  => (string) $row['account'],
				'currency' => (string) $row['currency'],
				'amount'   => (int) $row['amount_minor'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}
}
