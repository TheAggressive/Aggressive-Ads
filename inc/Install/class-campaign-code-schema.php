<?php
/**
 * Code tables (schema 53; prepaid codes in 54).
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

/**
 * DDL, columns and index names for codes and their uses.
 *
 * See [codes](../../docs/platform-codes.md). A code is never edited, only
 * ended, so what a campaign was sold with can always be read back.
 */
final class Campaign_Code_Schema {

	public const CODES_TABLE = 'aggr_codes';
	public const USES_TABLE  = 'aggr_code_uses';

	/**
	 * Columns per table, for the shape test.
	 *
	 * @return array<string, list<string>>
	 */
	public static function columns(): array {
		return array(
			self::CODES_TABLE => array( 'id', 'code', 'percent', 'amount_minor', 'currency', 'package_ids', 'first_only', 'starts_at', 'ends_at', 'max_uses', 'max_per_org', 'kind', 'secret_hash', 'org_id', 'payment_ref', 'paid_at', 'note', 'state', 'created_by', 'created_at' ),
			self::USES_TABLE  => array( 'id', 'campaign_id', 'code_id', 'org_id', 'package_id', 'list_price_minor', 'price_minor', 'currency', 'state', 'created_at', 'updated_at' ),
		);
	}

	/**
	 * Index names per table, for the shape test.
	 *
	 * @return array<string, list<string>>
	 */
	public static function index_names(): array {
		return array(
			self::CODES_TABLE => array( 'PRIMARY', 'code', 'secret_hash' ),
			self::USES_TABLE  => array( 'PRIMARY', 'campaign', 'code_state' ),
		);
	}

	/**
	 * Both tables' DDL, keyed by unprefixed name.
	 *
	 * @param string $prefix          Table prefix.
	 * @param string $charset_collate Charset clause.
	 * @return array<string, string>
	 */
	public static function ddl( string $prefix, string $charset_collate ): array {
		$codes = $prefix . self::CODES_TABLE;
		$uses  = $prefix . self::USES_TABLE;

		return array(
			self::CODES_TABLE => "CREATE TABLE {$codes} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	code varchar(40) NOT NULL,
	percent tinyint(3) unsigned NOT NULL DEFAULT 0,
	amount_minor bigint(20) NOT NULL DEFAULT 0,
	currency char(3) NOT NULL DEFAULT '',
	package_ids varchar(1000) NOT NULL DEFAULT '',
	first_only tinyint(1) unsigned NOT NULL DEFAULT 0,
	starts_at bigint(20) unsigned NOT NULL DEFAULT 0,
	ends_at bigint(20) unsigned NOT NULL,
	max_uses int(10) unsigned NOT NULL DEFAULT 0,
	max_per_org int(10) unsigned NOT NULL DEFAULT 0,
	kind varchar(16) NOT NULL DEFAULT 'discount',
	secret_hash char(64) DEFAULT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	payment_ref varchar(190) NOT NULL DEFAULT '',
	paid_at bigint(20) unsigned NOT NULL DEFAULT 0,
	note varchar(500) NOT NULL DEFAULT '',
	state varchar(16) NOT NULL,
	created_by bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at bigint(20) unsigned NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY code (code),
	UNIQUE KEY secret_hash (secret_hash)
) {$charset_collate};",
			self::USES_TABLE  => "CREATE TABLE {$uses} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	campaign_id bigint(20) unsigned NOT NULL,
	code_id bigint(20) unsigned NOT NULL,
	org_id bigint(20) unsigned NOT NULL,
	package_id bigint(20) unsigned NOT NULL,
	list_price_minor bigint(20) NOT NULL,
	price_minor bigint(20) NOT NULL,
	currency char(3) NOT NULL,
	state varchar(16) NOT NULL,
	created_at bigint(20) unsigned NOT NULL,
	updated_at bigint(20) unsigned NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY campaign (campaign_id),
	KEY code_state (code_id,state,org_id)
) {$charset_collate};",
		);
	}
}
