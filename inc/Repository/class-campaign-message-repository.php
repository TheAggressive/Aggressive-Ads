<?php
/**
 * Persistence for the messages on a campaign.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Publisher_Schema;

/**
 * One append-only conversation per campaign.
 *
 * **Who may read a row is decided in the query.** An advertiser's reads take
 * the organization they are authorized for and add `visibility = 'advertiser'`
 * to the SQL, so a caller that forgets a check still cannot receive an
 * internal message or another organization's. Staff reads take only the
 * campaign, because staff are authorized for the campaign itself.
 *
 * Nothing here edits a body except redaction, which blanks it once and records
 * who did it and why. Rows go only with their campaign or the plugin.
 */
final class Campaign_Message_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_campaign_messages';

	/** Only staff ever see it. */
	public const INTERNAL = 'internal';

	/** Staff and the campaign's advertiser see it. */
	public const ADVERTISER = 'advertiser';

	/** Something a person wrote. */
	public const KIND_MESSAGE = 'message';

	/** Why a reviewer asked for changes or refused something; the advertiser's current answer. */
	public const KIND_FEEDBACK = 'feedback';

	/** Written by a member of staff. */
	public const AUTHOR_STAFF = 'staff';

	/** Written by a member of the campaign's organization. */
	public const AUTHOR_ADVERTISER = 'advertiser';

	/** Written by the plugin. */
	public const AUTHOR_SYSTEM = 'system';

	/** The longest body stored, matching the notes fields it replaced. */
	public const MAX_BODY = 2000;

	/** The longest redaction reason stored. */
	public const MAX_REASON = 500;

	/** How many messages one page returns. */
	public const PAGE = 25;

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Publisher_Schema::messages_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * Appends one message.
	 *
	 * A row with an `origin` that is already stored is not written again, and
	 * the call returns zero: that is the idempotency the plugin's own writes
	 * rely on, not a failure.
	 *
	 * @param array{campaign_id: int, org_id: int, visibility: string, kind?: string, author_id: int, author_kind: string, body: string, origin?: string|null, created_at_ts?: int} $fields The message.
	 * @return int The new row's id, or zero when nothing was written.
	 */
	public function insert( array $fields ): int {
		$visibility  = (string) $fields['visibility'];
		$kind        = (string) ( $fields['kind'] ?? self::KIND_MESSAGE );
		$author_kind = (string) $fields['author_kind'];

		if (
			(int) $fields['campaign_id'] <= 0
			|| ! in_array( $visibility, array( self::INTERNAL, self::ADVERTISER ), true )
			|| ! in_array( $kind, array( self::KIND_MESSAGE, self::KIND_FEEDBACK ), true )
			|| ! in_array( $author_kind, array( self::AUTHOR_STAFF, self::AUTHOR_ADVERTISER, self::AUTHOR_SYSTEM ), true )
		) {
			return 0;
		}

		$origin = isset( $fields['origin'] ) && '' !== (string) $fields['origin'] ? (string) $fields['origin'] : null;

		global $wpdb;

		$row = array(
			'campaign_id'   => (int) $fields['campaign_id'],
			'org_id'        => (int) $fields['org_id'],
			'visibility'    => $visibility,
			'kind'          => $kind,
			'author_id'     => (int) $fields['author_id'],
			'author_kind'   => $author_kind,
			'body'          => mb_substr( (string) $fields['body'], 0, self::MAX_BODY ),
			'created_at_ts' => (int) ( $fields['created_at_ts'] ?? time() ),
		);

		if ( null === $origin ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only write.
			$written = $wpdb->insert( $this->table_name(), $row, array( '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%d' ) );

			return 1 === $written ? (int) $wpdb->insert_id : 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Append-only write; INSERT IGNORE on the origin key is the idempotency guard.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (campaign_id, org_id, visibility, kind, author_id, author_kind, body, created_at_ts, origin) VALUES (%d, %d, %s, %s, %d, %s, %s, %d, %s)',
				$this->table_name(),
				$row['campaign_id'],
				$row['org_id'],
				$row['visibility'],
				$row['kind'],
				$row['author_id'],
				$row['author_kind'],
				$row['body'],
				$row['created_at_ts'],
				$origin
			)
		);

		return 1 === $written ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * One page of a campaign's messages for staff, oldest first.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $before_id   Only messages older than this id; zero for the newest page.
	 * @return array{items: list<array<string, mixed>>, has_older: bool}
	 */
	public function for_staff( int $campaign_id, int $before_id = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A conversation read where it was just written; a cached page would hide the reply.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE campaign_id = %d AND id < %d ORDER BY id DESC LIMIT %d',
				$this->table_name(),
				$campaign_id,
				$before_id > 0 ? $before_id : PHP_INT_MAX,
				self::PAGE + 1
			),
			ARRAY_A
		);

		return self::page( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One page of what an advertiser may read, oldest first.
	 *
	 * The organization and the visibility are both in the SQL: a campaign id
	 * from another organization, or an internal message, returns nothing.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $org_id      The organization the reader is authorized for.
	 * @param int $before_id   Only messages older than this id; zero for the newest page.
	 * @return array{items: list<array<string, mixed>>, has_older: bool}
	 */
	public function for_advertiser( int $campaign_id, int $org_id, int $before_id = 0 ): array {
		if ( $org_id <= 0 ) {
			return array(
				'items'     => array(),
				'has_older' => false,
			);
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tenant- and visibility-scoped read; never cached across users.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE campaign_id = %d AND org_id = %d AND visibility = %s AND id < %d ORDER BY id DESC LIMIT %d',
				$this->table_name(),
				$campaign_id,
				$org_id,
				self::ADVERTISER,
				$before_id > 0 ? $before_id : PHP_INT_MAX,
				self::PAGE + 1
			),
			ARRAY_A
		);

		return self::page( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One message, or null.
	 *
	 * @param int $id Message.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read before a write that must see the current row.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table_name(), $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Whether a row with this origin is stored.
	 *
	 * @param string $origin Origin key.
	 * @return bool
	 */
	public function has_origin( string $origin ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checked straight after the write it confirms.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE origin = %s', $this->table_name(), $origin ) );
	}

	/**
	 * The review team's latest feedback on a campaign, or an empty string.
	 *
	 * Feedback is always advertiser-visible, and a redacted one counts as
	 * none: the advertiser is not shown an empty "notes from the review team".
	 *
	 * @param int $campaign_id Campaign.
	 * @return string
	 */
	public function latest_feedback( int $campaign_id ): string {
		return $this->latest_feedback_for( array( $campaign_id ) )[ $campaign_id ] ?? '';
	}

	/**
	 * The latest feedback for several campaigns in one query.
	 *
	 * @param array<int, int> $campaign_ids Campaigns.
	 * @return array<int, string> Feedback by campaign id; campaigns with none are absent.
	 */
	public function latest_feedback_for( array $campaign_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $campaign_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$table        = $this->table_name();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The IN list is built from %d placeholders only.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read beside the status it explains.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.campaign_id, m.body FROM %i m
				INNER JOIN (
					SELECT campaign_id, MAX(id) AS id FROM %i
					WHERE campaign_id IN ( {$placeholders} ) AND kind = %s
					GROUP BY campaign_id
				) latest ON latest.id = m.id
				WHERE m.redacted_at_ts IS NULL",
				$table,
				$table,
				...array_merge( $ids, array( self::KIND_FEEDBACK ) )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$feedback = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$feedback[ (int) $row['campaign_id'] ] = (string) $row['body'];
		}

		return $feedback;
	}

	/**
	 * Blanks one message's body, once.
	 *
	 * Conditional on the message belonging to the campaign and not being
	 * redacted already, so two staff redacting at once record one redaction.
	 *
	 * @param int    $id          Message.
	 * @param int    $campaign_id The campaign it must belong to.
	 * @param int    $user_id     Who redacted it.
	 * @param string $reason      Why.
	 * @return bool Whether this call redacted it.
	 */
	public function redact( int $id, int $campaign_id, int $user_id, string $reason ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional single-row update; the WHERE clause is the guard.
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET body = '', redacted_at_ts = %d, redacted_by = %d, redaction_reason = %s WHERE id = %d AND campaign_id = %d AND redacted_at_ts IS NULL",
				$this->table_name(),
				time(),
				$user_id,
				mb_substr( $reason, 0, self::MAX_REASON ),
				$id,
				$campaign_id
			)
		);

		return 1 === $updated;
	}

	/**
	 * A batch of the retired notes fields, oldest meta row first.
	 *
	 * Schema 47 reads these once to carry them into the log.
	 *
	 * @param array<int, string> $keys  Retired meta keys.
	 * @param int                $after Meta id to read after.
	 * @param int                $limit Rows at most.
	 * @return list<array{meta_id: int, campaign_id: int, key: string, value: string}>
	 */
	public function retired_notes_after( array $keys, int $after, int $limit ): array {
		global $wpdb;

		if ( array() === $keys ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One-time upgrade read of the plugin's own retired meta; the key placeholders are generated and every value is bound.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, post_id, meta_key, meta_value FROM %i WHERE meta_key IN ({$placeholders}) AND meta_id > %d ORDER BY meta_id ASC LIMIT %d", array_merge( array( $wpdb->postmeta ), $keys, array( $after, $limit ) ) ), ARRAY_A );

		return array_map(
			static fn ( array $row ): array => array(
				'meta_id'     => (int) $row['meta_id'],
				'campaign_id' => (int) $row['post_id'],
				'key'         => (string) $row['meta_key'],
				'value'       => (string) $row['meta_value'],
			),
			is_array( $rows ) ? array_values( $rows ) : array()
		);
	}

	/**
	 * Deletes one retired notes row once it has been carried.
	 *
	 * @param int $meta_id Meta row.
	 * @return void
	 */
	public function delete_retired_note( int $meta_id ): void {
		delete_metadata_by_mid( 'post', $meta_id );
	}

	/**
	 * Removes a campaign's messages with the campaign itself.
	 *
	 * @param int $campaign_id Campaign.
	 * @return void
	 */
	public function delete_for_campaign( int $campaign_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup owned by this repository.
		$wpdb->delete( $this->table_name(), array( 'campaign_id' => $campaign_id ), array( '%d' ) );
	}

	/**
	 * The newest-first rows of one query as a chronological page.
	 *
	 * @param array<int, array<string, mixed>> $rows Up to one more than a page, newest first.
	 * @return array{items: list<array<string, mixed>>, has_older: bool}
	 */
	private static function page( array $rows ): array {
		$has_older = count( $rows ) > self::PAGE;

		return array(
			'items'     => array_map( array( self::class, 'shape' ), array_reverse( array_slice( $rows, 0, self::PAGE ) ) ),
			'has_older' => $has_older,
		);
	}

	/**
	 * One row with its types.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array{id: int, campaign_id: int, org_id: int, visibility: string, kind: string, author_id: int, author_kind: string, body: string, created_at_ts: int, redacted: bool, redacted_at_ts: int, redacted_by: int, redaction_reason: string}
	 */
	private static function shape( array $row ): array {
		return array(
			'id'               => (int) $row['id'],
			'campaign_id'      => (int) $row['campaign_id'],
			'org_id'           => (int) $row['org_id'],
			'visibility'       => (string) $row['visibility'],
			'kind'             => (string) $row['kind'],
			'author_id'        => (int) $row['author_id'],
			'author_kind'      => (string) $row['author_kind'],
			'body'             => (string) $row['body'],
			'created_at_ts'    => (int) $row['created_at_ts'],
			'redacted'         => null !== $row['redacted_at_ts'],
			'redacted_at_ts'   => (int) $row['redacted_at_ts'],
			'redacted_by'      => (int) $row['redacted_by'],
			'redaction_reason' => (string) $row['redaction_reason'],
		);
	}
}
