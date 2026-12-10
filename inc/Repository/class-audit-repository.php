<?php
/**
 * Audit log persistence.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Install\Schema;

/**
 * The only code that touches the audit table.
 *
 * This class also owns the table's creation, because installing it needs the
 * database handle and `$wpdb` appears nowhere outside inc/Repository/. Keeping
 * the DDL itself in Install\Schema — as a string, executed here — is what lets
 * the schema be asserted without running a migration.
 *
 * See docs/architecture.md and docs/data-schema.md.
 */
final class Audit_Repository {

	/**
	 * The fully prefixed table name.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . Schema::AUDIT_TABLE;
	}

	/**
	 * Creates or updates the audit table.
	 *
	 * Idempotent by way of dbDelta, which diffs the declared shape against the
	 * live one. Remember that dbDelta **adds but never drops**: removing a
	 * column or key needs an explicit ALTER in a numbered migration step.
	 *
	 * @return void
	 */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Schema::audit_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/**
	 * Deletes audit rows older than a cutoff, in one bounded batch.
	 *
	 * Refusals survive. `outcome = denied` is the record of somebody
	 * attempting what they were not allowed to, which is the row an
	 * investigation opens the log for; a retention window is about volume, and
	 * refusals are the part with none.
	 *
	 * Bounded and repeatable rather than a single unbounded DELETE: the sweep
	 * runs on a schedule, so it can take several passes, and a statement that
	 * locks a table of millions for the duration is how a retention policy
	 * takes a site down.
	 *
	 * @param int $cutoff_ts Delete rows created strictly before this timestamp.
	 * @param int $limit     Maximum rows to remove in this pass.
	 * @return int Rows deleted.
	 */
	public function delete_before( int $cutoff_ts, int $limit ): int {
		global $wpdb;

		if ( $cutoff_ts <= 0 || $limit <= 0 || ! $this->table_exists() ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom append-only table; the cutoff uses the created index and the limit bounds the lock.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at_ts > 0 AND created_at_ts < %d AND outcome != %s ORDER BY id ASC LIMIT %d',
				$this->table_name(),
				$cutoff_ts,
				Audit_Event::OUTCOME_DENIED,
				$limit
			)
		);

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Rebuilds the object index so it covers the organization predicate.
	 *
	 * The for_object() read filters on object_type, object_id *and* org_id,
	 * then orders by id. With org_id outside the index the optimizer chose an index_merge
	 * intersection of `object` and `org` and sorted the result: measured on a
	 * million rows with fifty thousand on one campaign, that examined 9,645
	 * rows and filesorted them to return fifty, at about 27ms. With org_id
	 * inside the index it is a backward index scan that stops at fifty, about
	 * 0.7ms — and no query hint, because the optimizer picks it unaided.
	 *
	 * dbDelta will not change the columns of an index that already exists, so
	 * the old one is dropped first and dbDelta recreates it from the DDL. The
	 * name is unchanged, so Schema::audit_index_names() still describes it.
	 *
	 * @return void
	 */
	public function migrate_object_index(): void {
		global $wpdb;

		if ( ! $this->table_exists() ) {
			$this->install_table();

			return;
		}

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection on this plugin's own table.
		$rows = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return;
		}

		$columns = array();

		foreach ( $rows as $row ) {
			if ( isset( $row['Key_name'], $row['Column_name'] ) && 'object' === $row['Key_name'] ) {
				$columns[] = (string) $row['Column_name'];
			}
		}

		// Already widened, or absent entirely — dbDelta handles the absent case.
		if ( array() === $columns || in_array( 'org_id', $columns, true ) ) {
			$this->install_table();

			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping the pre-9 index so dbDelta can recreate it with org_id.
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX object" );

		$this->install_table();
	}

	/**
	 * Reports whether the audit table exists.
	 *
	 * @return bool
	 */
	public function table_exists(): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema introspection on a custom table; there is no WordPress API for it, and caching a table's existence is how a failed install looks healthy.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $found === $table;
	}

	/**
	 * Drops the audit table. Uninstall only.
	 *
	 * @return void
	 */
	public function drop_table(): void {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dropping this plugin's own table on uninstall. The name is built from $wpdb->prefix and a class constant; identifiers cannot be bound as parameters.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	/**
	 * Writes one audit row.
	 *
	 * The single write path, using $wpdb->insert() with an explicit format
	 * array. No string interpolation, ever. The DirectDatabaseQuery suppression
	 * appears on this method and nowhere else in the codebase; a second
	 * occurrence is a review failure.
	 *
	 * Returns the inserted id, or 0 when the write failed. **Failure is never
	 * thrown.** Audit is an observer: a business transaction that already
	 * succeeded must not be reversed because logging it did not.
	 *
	 * @param Audit_Event $event The event to record.
	 * @return int
	 */
	public function insert( Audit_Event $event ): int {
		global $wpdb;

		$now = time();

		$data = array(
			'created_at'    => gmdate( 'Y-m-d H:i:s', $now ),
			'created_at_ts' => $now,
			'actor_user_id' => $event->actor_user_id(),
			'actor_role'    => $this->actor_role( $event->actor_user_id() ),
			'actor_ip_hash' => $this->actor_ip_hash(),
			'request_id'    => $this->request_id(),
			'event'         => $event->event(),
			'object_type'   => $event->object_type(),
			'object_id'     => $event->object_id(),
			'org_id'        => $event->org_id(),
			'from_state'    => $event->from_state(),
			'to_state'      => $event->to_state(),
			'outcome'       => $event->outcome(),
			'message'       => $event->message(),
			'context'       => $this->encode_context( $event->context() ),
		);

		$formats = array( '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The audit log is a custom table with no WordPress API, and an append-only log must never be served from cache.
		$written = $wpdb->insert( $this->table_name(), $data, $formats );

		if ( false === $written ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * When each object first moved into a state, from the transition log.
	 *
	 * Only as far back as retention has kept; an object with no row left is
	 * missing from the result. Rows written before `created_at_ts` existed
	 * carry 0 there, so an object that entered the state only in such rows is
	 * returned with 0: it did enter it, at a time the log cannot say.
	 *
	 * @param string          $object_type Object type, for example campaign.
	 * @param array<int, int> $object_ids  Objects; at most 500 per call.
	 * @param string          $to_state    The state entered.
	 * @return array<int, int> Unix seconds by object id; 0 when the time is unknown.
	 */
	public function first_entered( string $object_type, array $object_ids, string $to_state ): array {
		global $wpdb;

		$ids = array_slice( array_values( array_filter( array_map( 'intval', $object_ids ), static fn ( int $id ): bool => $id > 0 ) ), 0, 500 );

		if ( array() === $ids ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$sql          = "SELECT object_id, COALESCE(MIN(NULLIF(created_at_ts, 0)), 0) AS first_ts FROM %i WHERE object_type = %s AND object_id IN ({$placeholders}) AND to_state = %s GROUP BY object_id";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- A one-off migration read served by the object index; the id placeholders are generated and every value is bound.
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $this->table_name(), $object_type ), $ids, array( $to_state ) ) ), ARRAY_A );
		$found = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$found[ (int) $row['object_id'] ] = (int) $row['first_ts'];
		}

		return $found;
	}

	/**
	 * Most recent audit events for one object.
	 *
	 * The object and organization predicates stay in SQL. Fetching a broad page
	 * and filtering it afterwards breaks the moment pagination arrives, and the
	 * audit log is too sensitive to ever make that an attractive shortcut.
	 *
	 * @param string $object_type Object type, for example campaign.
	 * @param int    $object_id   Object id.
	 * @param int    $org_id      Owning organization id.
	 * @param int    $limit       Maximum rows, capped defensively.
	 * @return array<int, array{id: int, created_at_ts: int, actor_user_id: int, actor_role: string, event: string, from_state: string, to_state: string, outcome: string, message: string}>
	 */
	public function for_object( string $object_type, int $object_id, int $org_id, int $limit = 50 ): array {
		global $wpdb;

		if ( '' === $object_type || $object_id <= 0 || $org_id < 0 ) {
			return array();
		}

		$limit = min( 100, max( 1, $limit ) );
		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom append-only table. Every predicate and the ordering are served by the object index, which carries org_id for exactly this query; see migrate_object_index().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, created_at_ts, actor_user_id, actor_role, event, from_state, to_state, outcome, message FROM %i WHERE object_type = %s AND object_id = %d AND org_id = %d ORDER BY id DESC LIMIT %d',
				$table,
				$object_type,
				$object_id,
				$org_id,
				$limit
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return array();
		}

		$events = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$events[] = array(
				'id'            => (int) ( $row['id'] ?? 0 ),
				'created_at_ts' => (int) ( $row['created_at_ts'] ?? 0 ),
				'actor_user_id' => (int) ( $row['actor_user_id'] ?? 0 ),
				'actor_role'    => (string) ( $row['actor_role'] ?? '' ),
				'event'         => (string) ( $row['event'] ?? '' ),
				'from_state'    => (string) ( $row['from_state'] ?? '' ),
				'to_state'      => (string) ( $row['to_state'] ?? '' ),
				'outcome'       => (string) ( $row['outcome'] ?? '' ),
				'message'       => (string) ( $row['message'] ?? '' ),
			);
		}

		return $events;
	}

	/**
	 * JSON-encodes the context, or null when there is nothing to record.
	 *
	 * @param array<string, mixed> $context Structured detail.
	 * @return string|null
	 */
	private function encode_context( array $context ): ?string {
		if ( array() === $context ) {
			return null;
		}

		$encoded = wp_json_encode( $context );

		return false === $encoded ? null : $encoded;
	}

	/**
	 * The acting user's primary role, for reading the log without a join.
	 *
	 * @param int $user_id Acting user, or 0 for the system.
	 * @return string
	 */
	private function actor_role( int $user_id ): string {
		if ( 0 === $user_id ) {
			return 'system';
		}

		$user = get_userdata( $user_id );

		if ( false === $user || array() === $user->roles ) {
			return '';
		}

		$role = reset( $user->roles );

		return is_string( $role ) ? $role : '';
	}

	/**
	 * A salted hash of the client address — never the address itself.
	 *
	 * A raw IP is personal data carrying a retention obligation. The hash still
	 * answers "was this the same client?", which is the only question the log
	 * is ever actually asked.
	 *
	 * @return string
	 */
	private function actor_ip_hash(): string {
		// phpcs:ignore WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__, WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders -- Validated as an IP two lines below, then hashed into an audit row. Never used for a caching, routing or authorization decision, and no forwarded-for header is consulted.
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/*
		 * Validated before hashing, not merely sanitised.
		 *
		 * A hash of a malformed value is indistinguishable from a hash of a
		 * real address once it is in the column: both are 64 hex characters,
		 * and the log then answers "was this the same client?" with something
		 * that was never a client at all. Refusing garbage keeps the empty
		 * string meaning "we do not know" rather than "we hashed nonsense".
		 *
		 * Note this is the connecting address. Behind a proxy or CDN it is the
		 * proxy's, and no forwarded-for header is trusted here — one that were
		 * would let a caller choose what the audit log records about them.
		 */
		if ( '' === $remote || false === filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		return hash( 'sha256', $remote . wp_salt( 'aggr_audit' ) );
	}

	/**
	 * One id per request, memoized.
	 *
	 * A single approval writes four or five rows; this is what proves they were
	 * one action rather than a coincidence.
	 *
	 * @return string
	 */
	private function request_id(): string {
		static $request_id = null;

		if ( null === $request_id ) {
			$request_id = wp_generate_uuid4();
		}

		return $request_id;
	}
}
