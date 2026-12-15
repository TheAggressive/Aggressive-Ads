<?php
/**
 * Database schema definitions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

/**
 * Produces the plugin's DDL as a string, and executes nothing.
 *
 * Returning SQL rather than running it is what lets the installer tests assert
 * the declared shape without a migration, and compare it against SHOW INDEX
 * afterwards. See docs/data-schema.md and
 * docs/data-schema.md.
 */
final class Schema {

	/**
	 * The schema version, bumped whenever a migration is added.
	 *
	 * Drives the migration walker in Upgrader.
	 */
	public const DB_VERSION = 48;

	/**
	 * The oldest stored schema this build can adopt.
	 *
	 * The upgrade history before it was retired: a fresh install builds the
	 * whole schema at once, and a database older than this cannot be brought
	 * forward. Such a site is told to delete the plugin and install it again,
	 * and the plugin stays inactive until it does. A migration added from here
	 * on raises DB_VERSION and leaves this alone.
	 */
	public const BASELINE = 44;

	/**
	 * The audit table's name, without the site's table prefix.
	 */
	public const AUDIT_TABLE = 'aggr_audit_log';

	/**
	 * What a reviewer decided about one revision, and why.
	 *
	 * Append-only, and deliberately not the audit log: the audit log is a
	 * record of everything that happened, read by an administrator looking
	 * into something. This is a product surface — the reviewer's own history
	 * and the advertiser's answer to "what happened to my ad" — and a screen
	 * that has to filter an audit stream to draw it will drift from what was
	 * actually decided. See docs/platform-p17-creative-experience.md.
	 */
	public const CREATIVE_DECISIONS_TABLE = 'aggr_creative_decisions';

	/** Organization identity, invitation, and access-request registry. */
	public const ORG_ACCESS_TABLE = 'aggr_org_access';

	/** Append-only fill impressions and clicks. */
	public const EVENTS_TABLE = 'aggr_events';

	/** Campaign/placement/day counters. Pacing reads this; lifetime tiles do too. */
	public const ROLLUPS_TABLE = 'aggr_rollups';

	/**
	 * Campaign/placement/quarter-hour counters. Org-scoped reports read this so a local
	 * day can be summed without moving the daily pacing "today".
	 */
	public const REPORT_BUCKETS_TABLE = 'aggr_report_buckets';

	/** Personal report preferences and current delivery state. */
	public const REPORT_SUBSCRIPTIONS_TABLE = 'aggr_report_subscriptions';

	/** Per-placement, per-day decision outcomes. See docs/platform-p13-event-analytics-schema.md. */
	public const DECISION_ROLLUPS_TABLE = 'aggr_decision_rollups';

	/** Immutable, versioned supply forecasts. Staff-only; never an advertiser response. */
	public const FORECASTS_TABLE = 'aggr_forecasts';

	/** Time-bounded claims against forecast supply. */
	public const RESERVATIONS_TABLE = 'aggr_reservations';

	/** Append-only attributed conversions. Deliberately not a row in aggr_events. */
	public const CONVERSIONS_TABLE = 'aggr_conversions';

	/** What a publisher declares a conversion to be. Trusted server configuration. */
	public const CONVERSION_DEFINITIONS_TABLE = 'aggr_conversion_definitions';

	/**
	 * Bearer credentials for server-to-server conversion reporting.
	 */
	public const CONVERSION_CREDENTIALS_TABLE = 'aggr_conversion_credentials';

	/** Delivery strategies owned by campaigns. */
	public const LINE_ITEMS_TABLE = 'aggr_line_items';

	/**
	 * Campaign line items.
	 *
	 * `default_key` is 1 only for the compatibility line item and NULL for all
	 * future siblings. MySQL permits multiple NULL values in a unique index, so
	 * this prevents two default rows without preventing P2 from adding multiple
	 * ordinary line items beneath the same campaign.
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Database charset and collation.
	 */
	public static function line_items_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
	organization_id bigint(20) unsigned NOT NULL DEFAULT 0,
	name varchar(191) NOT NULL DEFAULT '',
	name_is_derived tinyint(1) unsigned NOT NULL DEFAULT 1,
	status varchar(16) NOT NULL DEFAULT 'draft',
	start_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	end_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	pricing_model varchar(20) NOT NULL DEFAULT 'flat',
	goal_type varchar(20) NOT NULL DEFAULT 'none',
	goal_amount bigint(20) unsigned NOT NULL DEFAULT 0,
	budget_cents bigint(20) unsigned NOT NULL DEFAULT 0,
	daily_cap bigint(20) unsigned NOT NULL DEFAULT 0,
	lifetime_cap bigint(20) unsigned NOT NULL DEFAULT 0,
	priority smallint(5) unsigned NOT NULL DEFAULT 100,
	pacing_mode varchar(16) NOT NULL DEFAULT 'even',
	weight int(10) unsigned NOT NULL DEFAULT 100,
	targeting_rules longtext NULL,
	frequency_policy longtext NULL,
	delivery_settings longtext NULL,
	revision bigint(20) unsigned NOT NULL DEFAULT 1,
	default_key tinyint(1) unsigned NULL DEFAULT NULL,
	created_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	updated_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY campaign_default (campaign_id,default_key),
	KEY campaign_status (campaign_id,status,id),
	KEY organization_status (organization_id,status,id),
	KEY organization_report (organization_id,id),
	KEY delivery_window (status,start_at_ts,end_at_ts,id)
) {$charset_collate};";
	}

	/**
	 * P2 creative asset: tenant-owned identity, and nothing renderable.
	 *
	 * Deliberately thin. The asset exists so that "the same artwork, reused"
	 * has something concrete to point at — every revision of one piece of
	 * artwork shares an asset id — and so organization and site ownership have
	 * one home rather than being re-derived from whichever revision was asked
	 * about.
	 *
	 * Nothing renderable lives here on purpose. Bytes, click URL and alternative
	 * text belong to the revision, because those are what a publisher approves;
	 * see docs/platform-p2-creative-model.md.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Charset clause from wpdb.
	 * @return string
	 */
	public static function creative_assets_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	root_creative_id bigint(20) unsigned NOT NULL DEFAULT 0,
	organization_id bigint(20) unsigned NOT NULL DEFAULT 0,
	blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
	name varchar(191) NOT NULL DEFAULT '',
	created_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	updated_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY root_site (root_creative_id,blog_id),
	KEY organization_site (organization_id,blog_id,id)
) {$charset_collate};";
	}

	/**
	 * Creative decision table DDL.
	 *
	 * One row per decision, never updated. `reason` is the advertiser-facing
	 * explanation and is as durable as the decision it belongs to: deleting
	 * why something was refused is how the same creative gets resubmitted for
	 * ever.
	 *
	 * @param string $table_name       Prefixed table name.
	 * @param string $charset_collate  Charset and collation clause.
	 * @return string
	 */
	public static function creative_decisions_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	revision_id bigint(20) unsigned NOT NULL DEFAULT 0,
	campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
	organization_id bigint(20) unsigned NOT NULL DEFAULT 0,
	blog_id bigint(20) unsigned NOT NULL DEFAULT 0,
	decision varchar(20) NOT NULL DEFAULT '',
	reason text NOT NULL,
	actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	decided_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	KEY revision_site (revision_id,blog_id,id),
	KEY campaign_site (campaign_id,blog_id,id)
) {$charset_collate};";
	}

	/**
	 * Creative decision table columns.
	 *
	 * @return array<int, string>
	 */
	public static function creative_decisions_columns(): array {
		return array(
			'id',
			'revision_id',
			'campaign_id',
			'organization_id',
			'blog_id',
			'decision',
			'reason',
			'actor_user_id',
			'decided_at_ts',
		);
	}

	/**
	 * Creative asset table columns.
	 *
	 * @return array<int, string>
	 */
	public static function creative_assets_columns(): array {
		return array(
			'id',
			'root_creative_id',
			'organization_id',
			'blog_id',
			'name',
			'created_at_ts',
			'updated_at_ts',
		);
	}

	/**
	 * P2 creative assignment: one approved revision, on one line item and slot.
	 *
	 * This is the serving-path table, and its shape is derived from the query
	 * P3 will run rather than from what a creative happens to look like: line
	 * item, placement, status and delivery window, with a stable id last so
	 * ordering and pagination are deterministic.
	 *
	 * **The denormalized delivery columns are the point.** Native fill today
	 * reaches the same facts through seven-plus postmeta joins per ad, which is
	 * exactly what the P3 read contract forbids. Copying them onto the
	 * assignment at approval collapses that into one indexed row read.
	 *
	 * Duplication is normally how data drifts, and here it cannot: the source is
	 * an immutable revision. A revision's bytes, click URL and alternative text
	 * can never change, so a copy taken at approval is correct for as long as
	 * the assignment points at that revision. Editing means a new revision,
	 * which means a new approval, which writes a new copy.
	 *
	 * `start_at_ts` / `end_at_ts` of 0 mean "inherit the line item's window".
	 * A non-zero value must fall *within* the parent window and can only narrow
	 * it — an assignment may not extend delivery past what the campaign and line
	 * item authorize, which is an invariant rather than a validation nicety.
	 *
	 * `compat_key` is the nullable-unique trick `campaign_default` already uses
	 * on the line-item table: NULL values do not collide in a UNIQUE index, so
	 * one row per (line item, placement) can be marked as the compatibility
	 * assignment while everything else stays unconstrained. It makes concurrent
	 * lazy creation and the background migration idempotent by database rule
	 * rather than by application care.
	 *
	 * @param string $table_name      Prefixed table name.
	 * @param string $charset_collate Charset clause from wpdb.
	 * @return string
	 */
	public static function creative_assignments_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	line_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
	campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
	organization_id bigint(20) unsigned NOT NULL DEFAULT 0,
	asset_id bigint(20) unsigned NOT NULL DEFAULT 0,
	revision_id bigint(20) unsigned NOT NULL DEFAULT 0,
	placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
	status varchar(16) NOT NULL DEFAULT 'draft',
	weight int(10) unsigned NOT NULL DEFAULT 100,
	start_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	end_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	click_url text NULL,
	alt_text varchar(255) NOT NULL DEFAULT '',
	width smallint(5) unsigned NOT NULL DEFAULT 0,
	height smallint(5) unsigned NOT NULL DEFAULT 0,
	attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
	image_version tinyint(3) unsigned NOT NULL DEFAULT 0,
	image_sizes varchar(191) NOT NULL DEFAULT '',
	image_hash char(64) NOT NULL DEFAULT '',
	revision bigint(20) unsigned NOT NULL DEFAULT 1,
	operator_paused tinyint(1) unsigned NOT NULL DEFAULT 0,
	compat_key tinyint(1) unsigned NULL DEFAULT NULL,
	created_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	updated_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY line_item_placement_compat (line_item_id,placement_id,compat_key),
	KEY delivery (placement_id,status,start_at_ts,end_at_ts,id),
	KEY line_item_status (line_item_id,status,id),
	KEY campaign_status (campaign_id,status,id),
	KEY organization_status (organization_id,status,id),
	KEY revision_lookup (revision_id,id)
) {$charset_collate};";
	}

	/**
	 * Creative assignment table columns.
	 *
	 * @return array<int, string>
	 */
	public static function creative_assignments_columns(): array {
		return array(
			'id',
			'line_item_id',
			'campaign_id',
			'organization_id',
			'asset_id',
			'revision_id',
			'placement_id',
			'status',
			'weight',
			'start_at_ts',
			'end_at_ts',
			'click_url',
			'alt_text',
			'width',
			'height',
			'attachment_id',
			'image_version',
			'image_sizes',
			'image_hash',
			'revision',
			'operator_paused',
			'compat_key',
			'created_at_ts',
			'updated_at_ts',
		);
	}

	/**
	 * Line-item table columns.
	 *
	 * @return array<int, string>
	 */
	public static function line_items_columns(): array {
		return array(
			'id',
			'campaign_id',
			'organization_id',
			'name',
			'name_is_derived',
			'status',
			'start_at_ts',
			'end_at_ts',
			'pricing_model',
			'goal_type',
			'goal_amount',
			'budget_cents',
			'daily_cap',
			'lifetime_cap',
			'priority',
			'pacing_mode',
			'weight',
			'targeting_rules',
			'frequency_policy',
			'delivery_settings',
			'revision',
			'default_key',
			'created_at_ts',
			'updated_at_ts',
		);
	}

	/**
	 * Line-item table indexes.
	 *
	 * @return array<int, string>
	 */
	public static function line_items_index_names(): array {
		return array( 'PRIMARY', 'campaign_default', 'campaign_status', 'organization_status', 'organization_report', 'delivery_window' );
	}

	/**
	 * Organization identity and access workflow table.
	 *
	 * `active_key` is unique. Pending invitations/requests derive it from the
	 * organization, normalized email, and kind, making duplicate creation an
	 * atomic database refusal. Resolved rows replace it with a random digest so
	 * a later legitimate invitation may use the same address.
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Database charset and collation.
	 * @return string
	 */
	public static function org_access_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	kind varchar(16) NOT NULL DEFAULT '',
	status varchar(16) NOT NULL DEFAULT 'pending',
	email varchar(100) NOT NULL DEFAULT '',
	canonical_name varchar(191) NOT NULL DEFAULT '',
	request_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	created_by_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	resolved_by_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	created_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	expires_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	resolved_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	token_hash char(64) NOT NULL DEFAULT '',
	active_key char(64) NOT NULL DEFAULT '',
	PRIMARY KEY  (id),
	UNIQUE KEY token_hash (token_hash),
	UNIQUE KEY active_key (active_key),
	KEY org_status (org_id,status,id),
	KEY email_status (email,status,id),
	KEY user_status (request_user_id,status,id),
	KEY expiry (status,expires_at_ts)
) {$charset_collate};";
	}

	/**
	 * Organization access table columns.
	 *
	 * @return array<int, string>
	 */
	public static function org_access_columns(): array {
		return array(
			'id',
			'org_id',
			'kind',
			'status',
			'email',
			'canonical_name',
			'request_user_id',
			'created_by_user_id',
			'resolved_by_user_id',
			'created_at_ts',
			'expires_at_ts',
			'resolved_at_ts',
			'token_hash',
			'active_key',
		);
	}

	/**
	 * Organization access table indexes.
	 *
	 * @return array<int, string>
	 */
	public static function org_access_index_names(): array {
		return array( 'PRIMARY', 'token_hash', 'active_key', 'org_status', 'email_status', 'user_status', 'expiry' );
	}

	/**
	 * The audit log's CREATE TABLE statement.
	 *
	 * The formatting below is not style. dbDelta() parses SQL with regular
	 * expressions and is unforgiving in specific ways, all of which this string
	 * satisfies deliberately:
	 *
	 * - **Two spaces** after `PRIMARY KEY`. One space and dbDelta does not
	 *   recognize the key, and tries to add it again on every single run.
	 * - `KEY`, never `INDEX`. `INDEX` is valid MySQL and invisible to dbDelta.
	 * - Every key is **named**. An anonymous key cannot be diffed, so it gets
	 *   recreated forever.
	 * - One field per line, lowercase types matching what SHOW CREATE TABLE
	 *   reports back, so the diff is stable across runs.
	 *
	 * And the one people forget: **dbDelta adds but never drops.** Removing a
	 * column, key or table requires an explicit ALTER in a numbered migration
	 * step. Editing this string alone will not remove anything.
	 *
	 * Every index leads with its selective column and ends in `id`, so
	 * `ORDER BY id DESC LIMIT n` is satisfied from the index alone. The table
	 * is append-only and grows without bound; the query is always "most recent
	 * N for this object, actor or org", and these indexes make that cost
	 * proportional to rows returned rather than rows stored.
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Result of wpdb::get_charset_collate().
	 * @return string
	 */
	public static function audit_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	created_at datetime NOT NULL,
	created_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	actor_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
	actor_role varchar(60) NOT NULL DEFAULT '',
	actor_ip_hash char(64) NOT NULL DEFAULT '',
	request_id char(36) NOT NULL DEFAULT '',
	event varchar(64) NOT NULL DEFAULT '',
	object_type varchar(32) NOT NULL DEFAULT '',
	object_id bigint(20) unsigned NOT NULL DEFAULT 0,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	from_state varchar(32) NOT NULL DEFAULT '',
	to_state varchar(32) NOT NULL DEFAULT '',
	outcome varchar(16) NOT NULL DEFAULT 'ok',
	message varchar(255) NOT NULL DEFAULT '',
	context longtext NULL,
	PRIMARY KEY  (id),
	KEY object (object_type,object_id,org_id,id),
	KEY actor (actor_user_id,id),
	KEY org (org_id,id),
	KEY event (event,id),
	KEY created (created_at_ts)
) {$charset_collate};";
	}

	/**
	 * The index names the audit table must carry.
	 *
	 * Declared separately so an integration test can compare this list against
	 * SHOW INDEX on the real table. A dropped index does not break a query, it
	 * just makes it slow — which is invisible until the table is large, and by
	 * then nobody connects the two.
	 *
	 * @return array<int, string>
	 */
	public static function audit_index_names(): array {
		return array( 'PRIMARY', 'object', 'actor', 'org', 'event', 'created' );
	}

	/**
	 * The audit table's column names.
	 *
	 * @return array<int, string>
	 */
	public static function audit_columns(): array {
		return array(
			'id',
			'created_at',
			'created_at_ts',
			'actor_user_id',
			'actor_role',
			'actor_ip_hash',
			'request_id',
			'event',
			'object_type',
			'object_id',
			'org_id',
			'from_state',
			'to_state',
			'outcome',
			'message',
			'context',
		);
	}

	/**
	 * Impression and click events. (token_hash, event) is unique so a replay
	 * of the same event is a database refusal, while one fill may still
	 * record both an impression and a click.
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Database charset and collation.
	 * @return string
	 */
	public static function events_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	created_at_ts bigint(20) unsigned NOT NULL DEFAULT 0,
	event varchar(16) NOT NULL DEFAULT '',
	placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
	campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
	creative_id bigint(20) unsigned NOT NULL DEFAULT 0,
	token_hash char(64) NOT NULL DEFAULT '',
	ip_hash char(64) NOT NULL DEFAULT '',
	schema_version smallint(5) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY token_event (token_hash,event),
	KEY created (created_at_ts,id),
	KEY campaign_day (campaign_id,created_at_ts,id)
) {$charset_collate};";
	}

	/**
	 * Events table columns.
	 *
	 * @return array<int, string>
	 */
	public static function events_columns(): array {
		return array(
			'id',
			'created_at_ts',
			'event',
			'placement_id',
			'campaign_id',
			'creative_id',
			'token_hash',
			'ip_hash',
			'schema_version',
		);
	}

	/**
	 * Events table indexes.
	 *
	 * @return array<int, string>
	 */
	public static function events_index_names(): array {
		return array( 'PRIMARY', 'token_event', 'created', 'campaign_day' );
	}

	/**
	 * Per-day counters. Reporting reads this, never the event log.
	 *
	 * `viewables` is nullable on purpose, and it carries the whole reporting
	 * distinction: NULL means nobody was measuring, which is every row written
	 * before P11, while zero means we were and saw none. Projecting zero onto
	 * history would make an unimplemented feature look identical to a day on
	 * which not one ad was seen — the more alarming reading, and the wrong one.
	 *
	 * `conversions` is nullable for exactly that reason, one phase later. A day
	 * before P12 has no conversions to have counted, and a campaign reported as
	 * converting nobody is a different statement from one nobody was measuring.
	 *
	 * **`org_id` is a frozen fact, not a lookup.** Org totals used to be
	 * produced by joining `_aggr_org_id` off the campaign at read time, which
	 * made tenancy a *current* fact about the campaign rather than a historical
	 * fact about the delivery: moving a campaign between organizations moved
	 * last quarter's totals with it, in both directions, with nothing recording
	 * that it had. Tenancy decides who may read a number, so it is the one
	 * label that cannot be re-resolved. Written once at delivery and never
	 * re-derived — including by the reconciler, which repairs counters and
	 * leaves dimensions alone.
	 *
	 * **`projector_version` says which code wrote the counters.** A day rebuilt
	 * by a later projector and a day written live are otherwise
	 * indistinguishable, so a projection bug cannot be told from real history.
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Database charset and collation.
	 * @return string
	 */
	public static function rollups_table_ddl( string $table_name, string $charset_collate ): string {
		/*
		 * `creative_day` is declared last so a fresh install and an upgrade
		 * agree on index order. `dbDelta` appends a new index to an existing
		 * table rather than placing it where the DDL says, so listing it before
		 * `org_day` makes `SHOW INDEX` return one order on a site installed
		 * today and another on a site upgraded to it — and the schema assertion
		 * compares that order.
		 *
		 * The note lives here rather than inside the statement because `dbDelta`
		 * parses the DDL a line at a time and treats anything in the column list
		 * as a definition. A comment in there produced 382 errors across the
		 * suite, not a parse warning.
		 */

		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	day_utc date NOT NULL,
	placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
	campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
	line_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
	creative_id bigint(20) unsigned NOT NULL DEFAULT 0,
	org_id bigint(20) unsigned NOT NULL DEFAULT 0,
	impressions bigint(20) unsigned NOT NULL DEFAULT 0,
	clicks bigint(20) unsigned NOT NULL DEFAULT 0,
	viewables bigint(20) unsigned NULL DEFAULT NULL,
	conversions bigint(20) unsigned NULL DEFAULT NULL,
	projector_version smallint(5) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY slot_creative_day (placement_id,campaign_id,line_item_id,creative_id,day_utc),
	KEY campaign_day (campaign_id,day_utc),
	KEY line_item_day (line_item_id,day_utc),
	KEY org_day (org_id,day_utc),
	KEY org_campaign_line_day (org_id,campaign_id,line_item_id,day_utc),
	KEY creative_day (creative_id,day_utc),
	KEY day (day_utc)
) {$charset_collate};";
	}

	/**
	 * Rollups table columns.
	 *
	 * @return array<int, string>
	 */
	public static function rollups_columns(): array {
		return array(
			'id',
			'day_utc',
			'placement_id',
			'campaign_id',
			'line_item_id',
			'creative_id',
			'org_id',
			'impressions',
			'clicks',
			'viewables',
			'conversions',
			'projector_version',
		);
	}

	/**
	 * Rollups table indexes.
	 *
	 * @return array<int, string>
	 */
	public static function rollups_index_names(): array {
		return array( 'PRIMARY', 'slot_creative_day', 'campaign_day', 'line_item_day', 'org_day', 'org_campaign_line_day', 'creative_day', 'day' );
	}

	/**
	 * Per-placement, per-day decision outcomes.
	 *
	 * **Why a table rather than the option this replaces.** `Decision_Metrics`
	 * kept one growing serialized array and read-modify-wrote all of it on the
	 * fill path — 228 KB at a thousand placements, measured, growing linearly
	 * and pruned by nothing. Worse than the size, a read-modify-write loses
	 * concurrent increments, so the numbers were quietly lowest exactly when
	 * traffic made them worth reading.
	 *
	 * The unique key is what fixes both. `ON DUPLICATE KEY UPDATE` makes an
	 * increment atomic at the database, and a per-day row is something
	 * retention can prune and a reconciler can rebuild — neither of which a
	 * single running total can be.
	 *
	 * `outcome` holds a lifecycle name or a `No_Fill_Reason`, bounded by
	 * `Domain\Decision_Outcome`, so cardinality is decided by the domain rather
	 * than by whatever a caller passes.
	 *
	 * **`opportunity` widens the unique key rather than joining it**, because a
	 * page opportunity and a refresh of one are different inventory and must not
	 * share a row. It defaults to `page`, which is what every row written before
	 * P15 was: rotation existed, but nothing recorded that it had happened, so
	 * the honest reading of history is that all of it was counted as supply.
	 * That is stated rather than backfilled — no `UPDATE` can recover which
	 * historical fills were refreshes, and pretending otherwise would invent
	 * data.
	 *
	 * The old `slot_day_outcome` unique is dropped explicitly, in the migration
	 * *and* in `install_table()`, because `dbDelta` adds an index and never
	 * drops one. Left in place it would still enforce one row per outcome per
	 * day and the refresh split would fail on insert.
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Database charset and collation.
	 * @return string
	 */
	public static function decision_rollups_table_ddl( string $table_name, string $charset_collate ): string {
		return "CREATE TABLE {$table_name} (
	id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
	day_utc date NOT NULL,
	placement_id bigint(20) unsigned NOT NULL DEFAULT 0,
	outcome varchar(32) NOT NULL DEFAULT '',
	opportunity varchar(8) NOT NULL DEFAULT 'page',
	events bigint(20) unsigned NOT NULL DEFAULT 0,
	PRIMARY KEY  (id),
	UNIQUE KEY slot_day_outcome_kind (placement_id,day_utc,outcome,opportunity),
	KEY day_outcome (day_utc,outcome)
) {$charset_collate};";
	}

	/**
	 * Decision rollup columns.
	 *
	 * @return array<int, string>
	 */
	public static function decision_rollups_columns(): array {
		return array(
			'id',
			'day_utc',
			'placement_id',
			'outcome',
			'opportunity',
			'events',
		);
	}

	/**
	 * Decision rollup indexes.
	 *
	 * @return array<int, string>
	 */
	public static function decision_rollups_index_names(): array {
		return array( 'PRIMARY', 'slot_day_outcome_kind', 'day_outcome' );
	}

	/**
	 * Reporting buckets DDL. Declared on {@see Schema_Report_Buckets}; named here
	 * so there is still one place to answer "what tables exist".
	 *
	 * @param string $table_name      Fully prefixed table name.
	 * @param string $charset_collate Database charset and collation.
	 */
	public static function report_buckets_table_ddl( string $table_name, string $charset_collate ): string {
		return Schema_Report_Buckets::table_ddl( $table_name, $charset_collate );
	}

	/**
	 * Reporting buckets columns.
	 *
	 * @return list<string>
	 */
	public static function report_buckets_columns(): array {
		return Schema_Report_Buckets::columns();
	}

	/**
	 * Reporting buckets indexes.
	 *
	 * @return list<string>
	 */
	public static function report_buckets_index_names(): array {
		return Schema_Report_Buckets::index_names();
	}
}
