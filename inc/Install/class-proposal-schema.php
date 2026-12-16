<?php
/**
 * Proposal tables (schema 50).
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

/**
 * DDL, columns and index names for proposals, their versions and lines.
 *
 * See [proposals](../../docs/platform-proposals.md). A sent version is never
 * edited; a line converts to at most one campaign, enforced by `campaign`.
 *
 * A version's terms live in `lines_json`, so saving a draft is one
 * conditional UPDATE (the plugin relies on single statements, not
 * transactions; see `Ledger_Repository`). The lines table holds the same lines
 * once the version is sent, for conversion and lookups.
 */
final class Proposal_Schema {

	public const PROPOSALS_TABLE = 'aggr_proposals';
	public const VERSIONS_TABLE  = 'aggr_proposal_versions';
	public const LINES_TABLE     = 'aggr_proposal_lines';

	/**
	 * Columns per table, for the shape test.
	 *
	 * @return array<string, list<string>>
	 */
	public static function columns(): array {
		return array(
			self::PROPOSALS_TABLE => array( 'id', 'org_id', 'owner_id', 'state', 'current_version', 'sent_version', 'requested_by', 'request_note', 'created_at_ts', 'updated_at_ts' ),
			self::VERSIONS_TABLE  => array( 'id', 'proposal_id', 'version', 'currency', 'total_minor', 'terms_hash', 'lines_json', 'note', 'discount_approved_by', 'discount_approved_at', 'discount_reason', 'discount_hash', 'expires_at_ts', 'sent_by', 'sent_at_ts', 'decided_by', 'decided_at_ts', 'decision', 'decision_note' ),
			self::LINES_TABLE     => array( 'id', 'version_id', 'line_no', 'package_id', 'list_price_minor', 'price_minor', 'start_ts', 'end_ts', 'goal_type', 'goal_amount', 'campaign_id', 'converted_at_ts', 'conversion_error' ),
		);
	}

	/**
	 * Index names per table, for the shape test.
	 *
	 * @return array<string, list<string>>
	 */
	public static function index_names(): array {
		return array(
			self::PROPOSALS_TABLE => array( 'PRIMARY', 'org_state', 'state_updated' ),
			self::VERSIONS_TABLE  => array( 'PRIMARY', 'proposal_version' ),
			self::LINES_TABLE     => array( 'PRIMARY', 'version_line', 'campaign' ),
		);
	}

	/**
	 * The three tables' DDL, keyed by unprefixed name.
	 *
	 * @param string $prefix          Table prefix.
	 * @param string $charset_collate Charset clause.
	 * @return array<string, string>
	 */
	public static function ddl( string $prefix, string $charset_collate ): array {
		$proposals = $prefix . self::PROPOSALS_TABLE;
		$versions  = $prefix . self::VERSIONS_TABLE;
		$lines     = $prefix . self::LINES_TABLE;

		return array(
			self::PROPOSALS_TABLE => "CREATE TABLE {$proposals} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	org_id bigint(20) unsigned NOT NULL,
	owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
	state varchar(20) NOT NULL,
	current_version int(10) unsigned NOT NULL DEFAULT 1,
	sent_version int(10) unsigned NOT NULL DEFAULT 0,
	requested_by bigint(20) unsigned NOT NULL DEFAULT 0,
	request_note varchar(2000) NOT NULL DEFAULT '',
	created_at_ts bigint(20) unsigned NOT NULL,
	updated_at_ts bigint(20) unsigned NOT NULL,
	PRIMARY KEY  (id),
	KEY org_state (org_id,state,id),
	KEY state_updated (state,updated_at_ts)
) {$charset_collate};",
			self::VERSIONS_TABLE  => "CREATE TABLE {$versions} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	proposal_id bigint(20) unsigned NOT NULL,
	version int(10) unsigned NOT NULL,
	currency char(3) NOT NULL DEFAULT '',
	total_minor bigint(20) NOT NULL DEFAULT 0,
	terms_hash char(64) NOT NULL DEFAULT '',
	lines_json longtext NOT NULL,
	note text NOT NULL,
	discount_approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
	discount_approved_at bigint(20) unsigned NOT NULL DEFAULT 0,
	discount_reason varchar(500) NOT NULL DEFAULT '',
	discount_hash char(64) NOT NULL DEFAULT '',
	expires_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	sent_by bigint(20) unsigned NOT NULL DEFAULT 0,
	sent_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	decided_by bigint(20) unsigned NOT NULL DEFAULT 0,
	decided_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	decision varchar(20) NOT NULL DEFAULT '',
	decision_note varchar(2000) NOT NULL DEFAULT '',
	PRIMARY KEY  (id),
	UNIQUE KEY proposal_version (proposal_id,version)
) {$charset_collate};",
			self::LINES_TABLE     => "CREATE TABLE {$lines} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	version_id bigint(20) unsigned NOT NULL,
	line_no tinyint(3) unsigned NOT NULL,
	package_id bigint(20) unsigned NOT NULL,
	list_price_minor bigint(20) NOT NULL DEFAULT 0,
	price_minor bigint(20) NOT NULL DEFAULT 0,
	start_ts bigint(20) unsigned NOT NULL,
	end_ts bigint(20) unsigned NOT NULL,
	goal_type varchar(20) NOT NULL DEFAULT '',
	goal_amount bigint(20) unsigned NOT NULL DEFAULT 0,
	campaign_id bigint(20) unsigned DEFAULT NULL,
	converted_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	conversion_error varchar(60) NOT NULL DEFAULT '',
	PRIMARY KEY  (id),
	UNIQUE KEY version_line (version_id,line_no),
	UNIQUE KEY campaign (campaign_id)
) {$charset_collate};",
		);
	}
}
