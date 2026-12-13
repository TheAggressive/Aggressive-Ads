<?php
/**
 * Commercial accounts, orders and commercial eligibility.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

/**
 * DDL and the shape tests hold the tables to.
 *
 * **One open order per campaign, enforced by the database.** MySQL has no
 * partial unique index, so `open_campaign_id` carries the campaign id while an
 * order is not void and NULL once it is: a unique key over it lets any number
 * of void orders sit beside the one that counts.
 */
final class Billing_Schema {

	/**
	 * Columns `aggr_commercial_accounts` must have.
	 *
	 * @return list<string>
	 */
	public static function accounts_columns(): array {
		return array( 'id', 'org_id', 'terms', 'net_days', 'provider', 'provider_customer', 'revision', 'updated_by', 'created_at', 'updated_at' );
	}

	/**
	 * Index names `aggr_commercial_accounts` must have.
	 *
	 * @return list<string>
	 */
	public static function accounts_index_names(): array {
		return array( 'PRIMARY', 'org' );
	}

	/**
	 * Columns `aggr_orders` must have.
	 *
	 * @return list<string>
	 */
	public static function orders_columns(): array {
		return array( 'id', 'kind', 'parent_id', 'org_id', 'campaign_id', 'open_campaign_id', 'currency', 'amount_minor', 'terms', 'net_days', 'state', 'created_by', 'created_at', 'updated_at' );
	}

	/**
	 * Index names `aggr_orders` must have.
	 *
	 * @return list<string>
	 */
	public static function orders_index_names(): array {
		return array( 'PRIMARY', 'one_open_per_campaign', 'campaign', 'org_state' );
	}

	/**
	 * Columns `aggr_commercial_eligibility` must have.
	 *
	 * @return list<string>
	 */
	public static function eligibility_columns(): array {
		return array( 'campaign_id', 'state', 'basis', 'override_until', 'override_by', 'override_reason', 'updated_at' );
	}

	/**
	 * Index names `aggr_commercial_eligibility` must have.
	 *
	 * @return list<string>
	 */
	public static function eligibility_index_names(): array {
		return array( 'PRIMARY', 'state' );
	}

	/**
	 * Columns `aggr_invoices` must have.
	 *
	 * @return list<string>
	 */
	public static function invoices_columns(): array {
		return array( 'id', 'order_id', 'org_id', 'campaign_id', 'provider_invoice', 'provider_item', 'hosted_url', 'number', 'currency', 'total_minor', 'amount_due_minor', 'amount_paid_minor', 'due_at', 'state', 'attempts', 'key_generation', 'next_attempt_at', 'last_error_code', 'emailed_at', 'provider_updated_at', 'created_at', 'updated_at' );
	}

	/**
	 * Index names `aggr_invoices` must have.
	 *
	 * @return list<string>
	 */
	public static function invoices_index_names(): array {
		return array( 'PRIMARY', 'one_per_order', 'provider_invoice', 'state_due', 'campaign', 'org' );
	}

	/**
	 * Invoices: one per order, issued in Stripe by a worker.
	 *
	 * `provider_invoice` is NULL until Stripe has a draft, and unique once it
	 * does. `provider_item` records the line added to that draft, so a run
	 * interrupted between steps resumes rather than adding the line twice.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function invoices_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	order_id bigint(20) unsigned NOT NULL,
	org_id bigint(20) unsigned NOT NULL,
	campaign_id bigint(20) unsigned NOT NULL,
	provider_invoice varchar(191) DEFAULT NULL,
	provider_item varchar(191) NOT NULL DEFAULT '',
	hosted_url varchar(2048) NOT NULL DEFAULT '',
	number varchar(64) NOT NULL DEFAULT '',
	currency char(3) NOT NULL,
	total_minor bigint(20) unsigned NOT NULL DEFAULT 0,
	amount_due_minor bigint(20) unsigned NOT NULL DEFAULT 0,
	amount_paid_minor bigint(20) unsigned NOT NULL DEFAULT 0,
	due_at datetime DEFAULT NULL,
	state varchar(16) NOT NULL DEFAULT 'pending',
	attempts smallint(5) unsigned NOT NULL DEFAULT 0,
	key_generation smallint(5) unsigned NOT NULL DEFAULT 0,
	next_attempt_at datetime DEFAULT NULL,
	last_error_code varchar(64) NOT NULL DEFAULT '',
	emailed_at datetime DEFAULT NULL,
	provider_updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at datetime NOT NULL,
	updated_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY one_per_order (order_id),
	UNIQUE KEY provider_invoice (provider_invoice),
	KEY state_due (state,next_attempt_at),
	KEY campaign (campaign_id),
	KEY org (org_id,id)
) {$charset_collate};";
	}

	/**
	 * Columns `aggr_money_movements` must have.
	 *
	 * @return list<string>
	 */
	public static function movements_columns(): array {
		return array( 'id', 'kind', 'org_id', 'invoice_id', 'provider_ref', 'provider_note', 'currency', 'amount_minor', 'state', 'occurred_at', 'created_at', 'updated_at' );
	}

	/**
	 * Index names `aggr_money_movements` must have.
	 *
	 * @return list<string>
	 */
	public static function movements_index_names(): array {
		return array( 'PRIMARY', 'kind_ref', 'invoice', 'state' );
	}

	/**
	 * Money that moved through the provider: payments, credits and refunds.
	 *
	 * One row per provider object, unique per kind, so projecting the same
	 * object twice records it once. A credit or refund keeps the credit note
	 * that made it in `provider_note`. Rows are projections of what the
	 * provider holds; the ledger is the financial record.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function movements_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	kind varchar(16) NOT NULL,
	org_id bigint(20) unsigned NOT NULL,
	invoice_id bigint(20) unsigned NOT NULL,
	provider_ref varchar(191) NOT NULL,
	provider_note varchar(191) NOT NULL DEFAULT '',
	currency char(3) NOT NULL,
	amount_minor bigint(20) unsigned NOT NULL,
	state varchar(16) NOT NULL,
	occurred_at datetime NOT NULL,
	created_at datetime NOT NULL,
	updated_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY kind_ref (kind,provider_ref),
	KEY invoice (invoice_id),
	KEY state (state)
) {$charset_collate};";
	}

	/**
	 * Columns `aggr_provider_events` must have.
	 *
	 * @return list<string>
	 */
	public static function events_columns(): array {
		return array( 'id', 'provider', 'event_id', 'type', 'object_ref', 'payload', 'payload_hash', 'state', 'attempts', 'next_attempt_at', 'last_error_code', 'received_at', 'processed_at' );
	}

	/**
	 * Index names `aggr_provider_events` must have.
	 *
	 * @return list<string>
	 */
	public static function events_index_names(): array {
		return array( 'PRIMARY', 'provider_event', 'state_due' );
	}

	/**
	 * The durable inbox of provider events.
	 *
	 * One row per provider event id, so a redelivery stores nothing. The
	 * payload is sealed and emptied after the retention period; the row stays
	 * as the record that the event arrived and what became of it.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function events_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	provider varchar(16) NOT NULL,
	event_id varchar(191) NOT NULL,
	type varchar(64) NOT NULL,
	object_ref varchar(191) NOT NULL DEFAULT '',
	payload longtext NOT NULL,
	payload_hash char(64) NOT NULL,
	state varchar(16) NOT NULL DEFAULT 'received',
	attempts smallint(5) unsigned NOT NULL DEFAULT 0,
	next_attempt_at datetime DEFAULT NULL,
	last_error_code varchar(64) NOT NULL DEFAULT '',
	received_at datetime NOT NULL,
	processed_at datetime DEFAULT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY provider_event (provider,event_id),
	KEY state_due (state,next_attempt_at)
) {$charset_collate};";
	}

	/**
	 * Commercial accounts.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function accounts_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	org_id bigint(20) unsigned NOT NULL,
	terms varchar(16) NOT NULL DEFAULT 'prepay',
	net_days smallint(5) unsigned NOT NULL DEFAULT 0,
	provider varchar(16) NOT NULL DEFAULT '',
	provider_customer varchar(191) NOT NULL DEFAULT '',
	revision int(10) unsigned NOT NULL DEFAULT 1,
	updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at datetime NOT NULL,
	updated_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY org (org_id)
) {$charset_collate};";
	}

	/**
	 * Orders.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function orders_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	kind varchar(16) NOT NULL DEFAULT 'sale',
	parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
	org_id bigint(20) unsigned NOT NULL,
	campaign_id bigint(20) unsigned NOT NULL,
	open_campaign_id bigint(20) unsigned DEFAULT NULL,
	currency char(3) NOT NULL,
	amount_minor bigint(20) unsigned NOT NULL,
	terms varchar(16) NOT NULL,
	net_days smallint(5) unsigned NOT NULL DEFAULT 0,
	state varchar(16) NOT NULL DEFAULT 'open',
	created_by bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at datetime NOT NULL,
	updated_at datetime NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY one_open_per_campaign (open_campaign_id),
	KEY campaign (campaign_id),
	KEY org_state (org_id,state)
) {$charset_collate};";
	}

	/**
	 * Commercial eligibility: the one row the go-live guard reads.
	 *
	 * Keyed by campaign, so the guard is a primary-key lookup. The override
	 * columns sit beside the stored state rather than replacing it, so an
	 * override expires by the clock without a write.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Site charset and collation.
	 */
	public static function eligibility_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	campaign_id bigint(20) unsigned NOT NULL,
	state varchar(16) NOT NULL,
	basis varchar(32) NOT NULL,
	override_until datetime DEFAULT NULL,
	override_by bigint(20) unsigned NOT NULL DEFAULT 0,
	override_reason varchar(500) NOT NULL DEFAULT '',
	updated_at datetime NOT NULL,
	PRIMARY KEY  (campaign_id),
	KEY state (state)
) {$charset_collate};";
	}
}
