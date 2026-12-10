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
		return array( 'id', 'org_id', 'campaign_id', 'open_campaign_id', 'currency', 'amount_minor', 'terms', 'net_days', 'state', 'created_by', 'created_at', 'updated_at' );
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
