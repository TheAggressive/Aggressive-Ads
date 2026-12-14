<?php
/**
 * Tables for the publisher's work on a campaign (P20).
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

/**
 * DDL and the shape tests hold the tables to.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Publisher_Schema {

	/**
	 * Columns `aggr_campaign_messages` must have.
	 *
	 * @return list<string>
	 */
	public static function messages_columns(): array {
		return array(
			'id',
			'campaign_id',
			'org_id',
			'visibility',
			'kind',
			'author_id',
			'author_kind',
			'body',
			'origin',
			'created_at_ts',
			'redacted_at_ts',
			'redacted_by',
			'redaction_reason',
		);
	}

	/**
	 * Index names `aggr_campaign_messages` must have.
	 *
	 * @return list<string>
	 */
	public static function messages_index_names(): array {
		return array( 'PRIMARY', 'origin', 'campaign', 'campaign_visible' );
	}

	/**
	 * One campaign's conversation between staff and its advertiser.
	 *
	 * Append-only. `origin` is NULL for anything a person writes and a stable
	 * key for a row the plugin writes on someone's behalf, such as the notes
	 * carried over from the fields this table replaced; the unique key is what
	 * makes writing one twice impossible, so a step that is retried cannot
	 * duplicate it. MySQL lets any number of NULLs share a unique key.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Charset and collation.
	 * @return string
	 */
	public static function messages_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	campaign_id bigint(20) unsigned NOT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	visibility varchar(16) NOT NULL,
	kind varchar(16) NOT NULL DEFAULT 'message',
	author_id bigint(20) unsigned NOT NULL DEFAULT 0,
	author_kind varchar(16) NOT NULL,
	body text NOT NULL,
	origin varchar(80) DEFAULT NULL,
	created_at_ts bigint(20) unsigned NOT NULL,
	redacted_at_ts bigint(20) unsigned DEFAULT NULL,
	redacted_by bigint(20) unsigned NOT NULL DEFAULT 0,
	redaction_reason varchar(500) NOT NULL DEFAULT '',
	PRIMARY KEY  (id),
	UNIQUE KEY origin (origin),
	KEY campaign (campaign_id,id),
	KEY campaign_visible (campaign_id,visibility,id)
) {$charset_collate};";
	}
}
