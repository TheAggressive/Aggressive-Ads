<?php
/**
 * Persistence for the provider event inbox.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Billing_Schema;

/**
 * Stores each provider event once, and what processing made of it.
 *
 * Every state change is guarded by the state it leaves, so two workers on one
 * event cannot both process it.
 */
final class Provider_Event_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_provider_events';

	/** Stored, not yet processed (or waiting to be retried). */
	public const RECEIVED = 'received';

	/** Projected. */
	public const PROCESSED = 'processed';

	/** Nothing for this site to do: another site's object, or a type it does not handle. */
	public const IGNORED = 'ignored';

	/** Gave up after the last retry; shown to staff. */
	public const FAILED = 'failed';

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Billing_Schema::events_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * Stores an event unless it is already stored.
	 *
	 * @param string $provider     `stripe`.
	 * @param string $event_id     The provider's event id.
	 * @param string $type         Event type.
	 * @param string $object_ref   The object it is about.
	 * @param string $payload      Sealed payload.
	 * @param string $payload_hash SHA-256 of the raw payload.
	 * @return bool|null True when stored now, false when it was already, null when the write failed.
	 */
	public function store( string $provider, string $event_id, string $type, string $object_ref, string $payload, string $payload_hash ): ?bool {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique provider/event key makes a redelivery store nothing.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (provider, event_id, type, object_ref, payload, payload_hash, state, next_attempt_at, received_at) VALUES (%s, %s, %s, %s, %s, %s, %s, %s, %s)',
				$this->table_name(),
				$provider,
				$event_id,
				substr( $type, 0, 64 ),
				substr( $object_ref, 0, 191 ),
				$payload,
				$payload_hash,
				self::RECEIVED,
				$now,
				$now
			)
		);

		return false === $written ? null : 1 === (int) $written;
	}

	/**
	 * Events waiting to be processed whose attempt is due, oldest first.
	 *
	 * @param int $limit Most to return.
	 * @return list<int>
	 */
	public function due( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A worker's batch, served by the state/next-attempt index.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE state = %s AND next_attempt_at <= %s ORDER BY id LIMIT %d', $this->table_name(), self::RECEIVED, gmdate( 'Y-m-d H:i:s' ), max( 1, $limit ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * One event.
	 *
	 * @param int $id Row id.
	 * @return array{id: int, provider: string, event_id: string, type: string, object_ref: string, payload: string, state: string, attempts: int}|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A worker must see the current state.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, provider, event_id, type, object_ref, payload, state, attempts FROM %i WHERE id = %d', $this->table_name(), $id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'id'         => (int) $row['id'],
			'provider'   => (string) $row['provider'],
			'event_id'   => (string) $row['event_id'],
			'type'       => (string) $row['type'],
			'object_ref' => (string) $row['object_ref'],
			'payload'    => (string) $row['payload'],
			'state'      => (string) $row['state'],
			'attempts'   => (int) $row['attempts'],
		);
	}

	/**
	 * Settles an event: processed, ignored or failed.
	 *
	 * @param int    $id    Row id.
	 * @param string $state PROCESSED, IGNORED or FAILED.
	 * @param string $code  Why, for IGNORED and FAILED; a code, never a message.
	 * @return bool Whether this call settled it.
	 */
	public function settle( int $id, string $state, string $code = '' ): bool {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded: only a received event is settled, once.
		$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, last_error_code = %s, next_attempt_at = NULL, processed_at = %s WHERE id = %d AND state = %s', $this->table_name(), $state, substr( $code, 0, 64 ), $now, $id, self::RECEIVED ) );

		return 1 === (int) $written;
	}

	/**
	 * Records a failed attempt and when to try again.
	 *
	 * @param int    $id      Row id.
	 * @param int    $next_at Unix seconds.
	 * @param string $code    Why.
	 */
	public function retry( int $id, int $next_at, string $code ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded retry bookkeeping.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = attempts + 1, next_attempt_at = %s, last_error_code = %s WHERE id = %d AND state = %s', $this->table_name(), gmdate( 'Y-m-d H:i:s', $next_at ), substr( $code, 0, 64 ), $id, self::RECEIVED ) );
	}

	/**
	 * Empties the payloads of settled events received before a time.
	 *
	 * The rows stay: they record that an event arrived and what it led to.
	 *
	 * @param int $before Unix seconds.
	 * @return int Payloads emptied.
	 */
	public function purge_payloads( int $before ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention of sealed provider payloads.
		$written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET payload = '' WHERE received_at < %s AND state <> %s AND payload <> ''", $this->table_name(), gmdate( 'Y-m-d H:i:s', $before ), self::RECEIVED ) );

		return (int) $written;
	}

	/**
	 * When the last event arrived, or 0 when none has.
	 */
	public function last_received(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One value for the health check.
		$at = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(received_at) FROM %i', $this->table_name() ) );

		return is_string( $at ) ? (int) strtotime( $at . ' UTC' ) : 0;
	}

	/**
	 * How many events are in a state.
	 *
	 * @param string $state A state constant.
	 */
	public function count_in( string $state ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count for the health check, served by the state index.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s', $this->table_name(), $state ) );
	}

	/**
	 * Puts every failed event back to be processed, from its first attempt.
	 *
	 * @return int How many.
	 */
	public function requeue_failed(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded: only failed events go back.
		$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, attempts = 0, next_attempt_at = %s, processed_at = NULL WHERE state = %s', $this->table_name(), self::RECEIVED, gmdate( 'Y-m-d H:i:s' ), self::FAILED ) );

		return (int) $written;
	}
}
