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
	/**
	 * The renewal table's columns, for the shape test.
	 *
	 * @return list<string>
	 */
	public static function renewals_columns(): array {
		return array(
			'id',
			'source_campaign_id',
			'renewal_campaign_id',
			'org_id',
			'state',
			'price_minor',
			'currency',
			'offered_at',
			'expires_at',
			'decided_at',
			'decided_by',
			'last_error_code',
		);
	}

	/**
	 * The renewal table's index names.
	 *
	 * @return list<string>
	 */
	public static function renewals_index_names(): array {
		return array( 'PRIMARY', 'source', 'renewal', 'state_expires', 'org_state' );
	}

	/**
	 * The renewal table.
	 *
	 * One row per flight, enforced by `source`: a renewal is offered,
	 * accepted, declined or expires once, and a retry after a failure reuses
	 * the row rather than making a second renewal campaign.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Charset clause.
	 * @return string
	 */
	public static function renewals_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	source_campaign_id bigint(20) unsigned NOT NULL,
	renewal_campaign_id bigint(20) unsigned DEFAULT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	state varchar(16) NOT NULL,
	price_minor bigint(20) NOT NULL DEFAULT 0,
	currency char(3) NOT NULL DEFAULT '',
	offered_at bigint(20) unsigned NOT NULL,
	expires_at bigint(20) unsigned NOT NULL,
	decided_at bigint(20) unsigned NOT NULL DEFAULT 0,
	decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
	last_error_code varchar(64) NOT NULL DEFAULT '',
	PRIMARY KEY  (id),
	UNIQUE KEY source (source_campaign_id),
	UNIQUE KEY renewal (renewal_campaign_id),
	KEY state_expires (state,expires_at),
	KEY org_state (org_id,state)
) {$charset_collate};";
	}

	/**
	 * The shortfall table's columns, for the shape test.
	 *
	 * @return list<string>
	 */
	public static function shortfalls_columns(): array {
		return array(
			'id',
			'campaign_id',
			'line_item_id',
			'org_id',
			'metric',
			'goal',
			'delivered',
			'threshold_pct',
			'state',
			'detected_at',
			'resolved_at',
			'resolved_by',
			'resolution_reason',
			'make_good_campaign_id',
			'credit_movement_id',
		);
	}

	/**
	 * The shortfall table's index names.
	 *
	 * @return list<string>
	 */
	public static function shortfalls_index_names(): array {
		return array( 'PRIMARY', 'line_item', 'state_detected', 'campaign' );
	}

	/**
	 * The shortfall table.
	 *
	 * One row per line item, enforced by `line_item`: a flight is measured
	 * once, and resolved at most once. An `at_risk` row is a projection that
	 * may be deleted; every other state is a fact.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Charset clause.
	 * @return string
	 */
	public static function shortfalls_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	campaign_id bigint(20) unsigned NOT NULL,
	line_item_id bigint(20) unsigned NOT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	metric varchar(16) NOT NULL,
	goal bigint(20) unsigned NOT NULL DEFAULT 0,
	delivered bigint(20) unsigned NOT NULL DEFAULT 0,
	threshold_pct tinyint(3) unsigned NOT NULL DEFAULT 0,
	state varchar(16) NOT NULL,
	detected_at bigint(20) unsigned NOT NULL,
	resolved_at bigint(20) unsigned NOT NULL DEFAULT 0,
	resolved_by bigint(20) unsigned NOT NULL DEFAULT 0,
	resolution_reason varchar(500) NOT NULL DEFAULT '',
	make_good_campaign_id bigint(20) unsigned DEFAULT NULL,
	credit_movement_id bigint(20) unsigned DEFAULT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY line_item (line_item_id),
	KEY state_detected (state,detected_at,id),
	KEY campaign (campaign_id)
) {$charset_collate};";
	}

	/**
	 * The dismissed-suggestions table's columns, for the shape test.
	 *
	 * @return list<string>
	 */
	public static function sales_dismissals_columns(): array {
		return array( 'id', 'kind', 'subject_id', 'fact', 'org_id', 'reason', 'dismissed_by', 'dismissed_at' );
	}

	/**
	 * The dismissed-suggestions table's index names.
	 *
	 * @return list<string>
	 */
	public static function sales_dismissals_index_names(): array {
		return array( 'PRIMARY', 'subject' );
	}

	/**
	 * Sales suggestions staff have set aside (#284).
	 *
	 * One row per subject, holding the fact it was dismissed on. A suggestion
	 * whose fact has changed since no longer matches its row, which is how it
	 * comes back.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Charset clause.
	 * @return string
	 */
	public static function sales_dismissals_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	kind varchar(32) NOT NULL,
	subject_id bigint(20) unsigned NOT NULL,
	fact bigint(20) unsigned NOT NULL,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	reason varchar(500) NOT NULL DEFAULT '',
	dismissed_by bigint(20) unsigned NOT NULL DEFAULT 0,
	dismissed_at bigint(20) unsigned NOT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY subject (kind,subject_id)
) {$charset_collate};";
	}
}
