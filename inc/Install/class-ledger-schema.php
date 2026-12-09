<?php
/**
 * The commercial ledger's tables.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

/**
 * DDL and the shape tests hold the tables to.
 *
 * Two tables, so idempotency lives on the transaction rather than on each
 * entry: one unique key per commercial fact, and every entry of that fact
 * under it. Amounts are signed (a credit is negative), which is why
 * `amount_minor` is not unsigned where every other money column is.
 */
final class Ledger_Schema {

	/**
	 * Columns `aggr_ledger_transactions` must have.
	 *
	 * @return list<string>
	 */
	public static function transactions_columns(): array {
		return array( 'id', 'idempotency_key', 'org_id', 'kind', 'source_ref', 'corrects_id', 'fingerprint', 'created_at' );
	}

	/**
	 * Index names `aggr_ledger_transactions` must have.
	 *
	 * `idempotency` is what makes a replayed provider event post once; its loss
	 * would turn every webhook retry into a second payment on the books.
	 *
	 * @return list<string>
	 */
	public static function transactions_index_names(): array {
		return array( 'PRIMARY', 'idempotency', 'org_created' );
	}

	/**
	 * Columns `aggr_ledger_entries` must have.
	 *
	 * @return list<string>
	 */
	public static function entries_columns(): array {
		return array( 'id', 'transaction_id', 'line_no', 'org_id', 'account', 'currency', 'amount_minor', 'created_at' );
	}

	/**
	 * Index names `aggr_ledger_entries` must have.
	 *
	 * `transaction_line` lets an interrupted post be completed by inserting its
	 * lines again without duplicating one; `org_balance` is what a balance sums.
	 *
	 * @return list<string>
	 */
	public static function entries_index_names(): array {
		return array( 'PRIMARY', 'transaction_line', 'org_balance' );
	}

	/**
	 * Transaction headers.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function transactions_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	idempotency_key varchar(191) NOT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	kind varchar(32) NOT NULL,
	source_ref varchar(191) NOT NULL DEFAULT '',
	corrects_id bigint(20) unsigned NOT NULL DEFAULT 0,
	fingerprint char(64) NOT NULL,
	created_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY idempotency (idempotency_key),
	KEY org_created (org_id,created_at)
) {$charset_collate};";
	}

	/**
	 * Transaction entries.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function entries_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	transaction_id bigint(20) unsigned NOT NULL,
	line_no smallint(5) unsigned NOT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	account varchar(32) NOT NULL,
	currency char(3) NOT NULL,
	amount_minor bigint(20) NOT NULL,
	created_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY transaction_line (transaction_id,line_no),
	KEY org_balance (org_id,currency,account)
) {$charset_collate};";
	}
}
