<?php
/**
 * Proposals, their versions and lines.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Install\Proposal_Schema;

/**
 * Reads and conditional writes for the three proposal tables.
 *
 * Every write that changes terms or state is one statement conditioned on the
 * state it expects (an unsent version, the terms hash the caller last read, a
 * proposal state), so two people acting at once get one outcome and the loser
 * is told, never silently overwritten.
 *
 * @phpstan-type Proposal array{id: int, org_id: int, owner_id: int, state: string, current_version: int, sent_version: int, requested_by: int, request_note: string, created_at_ts: int, updated_at_ts: int}
 * @phpstan-type Line array{line_no: int, package_id: int, list_price_minor: int, price_minor: int, start_ts: int, end_ts: int, goal_type: string, goal_amount: int, campaign_id: int, converted_at_ts: int, conversion_error: string}
 * @phpstan-type Terms array{agreement_valid: bool, proposal_id: int, org_id: int, owner_id: int, version_id: int, decided_by: int, currency: string, line_no: int, package_id: int, price_minor: int, start_ts: int, end_ts: int, goal_type: string, goal_amount: int}
 * @phpstan-type Version array{id: int, proposal_id: int, version: int, currency: string, total_minor: int, terms_hash: string, lines: list<Line>, note: string, discount_approved_by: int, discount_approved_at: int, discount_reason: string, discount_hash: string, expires_at_ts: int, sent_by: int, sent_at_ts: int, decided_by: int, decided_at_ts: int, decision: string, decision_note: string}
 */
final class Proposal_Repository {

	/** Prefixed proposals table. */
	public function proposals_table(): string {
		global $wpdb;
		return $wpdb->prefix . Proposal_Schema::PROPOSALS_TABLE;
	}

	/** Prefixed versions table. */
	public function versions_table(): string {
		global $wpdb;
		return $wpdb->prefix . Proposal_Schema::VERSIONS_TABLE;
	}

	/** Prefixed lines table. */
	public function lines_table(): string {
		global $wpdb;
		return $wpdb->prefix . Proposal_Schema::LINES_TABLE;
	}

	/** Creates or repairs the three tables. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( Proposal_Schema::ddl( $wpdb->prefix, $wpdb->get_charset_collate() ) as $name => $ddl ) {
			dbDelta( $ddl );
			Schema_Integrity_Repository::require_shape( $wpdb->prefix . $name, Proposal_Schema::columns()[ $name ], Proposal_Schema::index_names()[ $name ] );
		}
	}

	/** Drops the three tables. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		foreach ( array( $this->lines_table(), $this->versions_table(), $this->proposals_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Creates a proposal with an empty first version.
	 *
	 * @param int    $org_id   Buying organization.
	 * @param int    $owner_id Responsible staff user, or 0.
	 * @param string $state        `requested` or `draft`.
	 * @param int    $now          Unix time.
	 * @param int    $requested_by Advertiser who asked for it, or 0 when staff started it.
	 * @param string $request_note What they asked for.
	 * @return int Proposal id, or 0 when nothing was written.
	 */
	public function create( int $org_id, int $owner_id, string $state, int $now, int $requested_by = 0, string $request_note = '' ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into this plugin's own table.
		$inserted = $wpdb->insert(
			$this->proposals_table(),
			array(
				'org_id'          => $org_id,
				'owner_id'        => $owner_id,
				'state'           => $state,
				'current_version' => 1,
				'requested_by'    => $requested_by,
				'request_note'    => $request_note,
				'created_at_ts'   => $now,
				'updated_at_ts'   => $now,
			),
			array( '%d', '%d', '%s', '%d', '%d', '%s', '%d', '%d' )
		);

		if ( 1 !== $inserted ) {
			return 0;
		}

		$id = (int) $wpdb->insert_id;

		if ( ! $this->insert_version( $id, 1, '', '[]', Proposal_Rules::terms_hash( array(), '', '' ), 0, '' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Undoing the header of a proposal whose first version could not be written.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $this->proposals_table(), $id ) );
			return 0;
		}

		return $id;
	}

	/**
	 * One proposal.
	 *
	 * @param int $id Proposal.
	 * @return Proposal|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		if ( $id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A primary read; a cached state would let a stale send or accept through.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->proposals_table(), $id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * One version of a proposal, with its lines.
	 *
	 * @param int $proposal_id Proposal.
	 * @param int $version     Version number.
	 * @return Version|null
	 */
	public function version( int $proposal_id, int $version ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique-key read of this plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE proposal_id = %d AND version = %d', $this->versions_table(), $proposal_id, $version ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return $this->with_campaigns( array( self::shape_version( $row ) ) )[0];
	}

	/**
	 * The complete agreement required by conversion and insertion orders.
	 *
	 * @param array<string, mixed> $proposal Proposal.
	 * @phpstan-param Proposal $proposal
	 * @return Version|null
	 */
	public function accepted_version( array $proposal ): ?array {
		if ( Proposal_Rules::ACCEPTED !== $proposal['state'] || $proposal['sent_version'] !== $proposal['current_version'] ) {
			return null;
		}

		$version = $this->version( $proposal['id'], $proposal['sent_version'] );

		if ( null === $version || Proposal_Rules::ACCEPTED !== $version['decision'] || $version['decided_by'] <= 0 || $version['decided_at_ts'] < $version['sent_at_ts'] || $version['sent_at_ts'] <= 0 || $version['decided_at_ts'] >= $version['expires_at_ts'] || array() === $version['lines'] || ! hash_equals( $version['terms_hash'], Proposal_Rules::terms_hash( $version['lines'], $version['currency'], $version['note'] ) ) ) {
			return null;
		}

		return $version;
	}

	/**
	 * The version each proposal last sent, in one read, keyed by proposal.
	 * Proposals never sent are absent.
	 *
	 * @param int[] $ids Proposals.
	 * @return array<int, Version>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function sent_versions( array $ids ): array {
		return $this->versions_at( $ids, 'sent_version' );
	}

	/**
	 * The version each proposal is on now, sent or not, keyed by proposal.
	 *
	 * @param int[] $ids Proposals.
	 * @return array<int, Version>
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function current_versions( array $ids ): array {
		return $this->versions_at( $ids, 'current_version' );
	}

	/**
	 * One version per proposal, named by a proposal column, in one read.
	 *
	 * @param int[]  $ids    Proposals.
	 * @param string $column sent_version or current_version.
	 * @return array<int, Version>
	 *
	 * @phpstan-param list<int> $ids
	 * @phpstan-param 'sent_version'|'current_version' $column
	 */
	private function versions_at( array $ids, string $column ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$slots = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders for the ids.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded read on the proposal_version key instead of one per row.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.* FROM %i v JOIN %i p ON p.id = v.proposal_id AND v.version = p.%i WHERE p.id IN ({$slots})", $this->versions_table(), $this->proposals_table(), $column, ...$ids ), ARRAY_A );
		// phpcs:enable

		$out = array();

		foreach ( $this->with_campaigns( array_values( array_map( array( self::class, 'shape_version' ), is_array( $rows ) ? $rows : array() ) ) ) as $version ) {
			$out[ $version['proposal_id'] ] = $version;
		}

		return $out;
	}

	/**
	 * Replaces an unsent version's terms, if nobody changed them since they
	 * were read.
	 *
	 * @param int                      $version_id    Version row.
	 * @param string                   $expected_hash Terms hash the editor last read.
	 * @param string                   $currency      Currency of every line.
	 * @param array<int, array<mixed>> $lines        Lines, numbered from 1.
	 * @param string                   $note          Note shown to the advertiser.
	 * @param string                   $hash          The new terms hash.
	 * @return bool False when the version was sent or changed meanwhile.
	 *
	 * @phpstan-param list<Line> $lines
	 */
	public function save_draft( int $version_id, string $expected_hash, string $currency, array $lines, string $note, string $hash ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write; the WHERE clause is the concurrency check.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET currency = %s, total_minor = %d, terms_hash = %s, lines_json = %s, note = %s WHERE id = %d AND sent_at_ts = 0 AND terms_hash = %s',
				$this->versions_table(),
				$currency,
				Proposal_Rules::total( $lines ),
				$hash,
				(string) wp_json_encode( $lines ),
				$note,
				$version_id,
				$expected_hash
			)
		);

		return 1 === $updated || ( 0 === $updated && $hash === $expected_hash && $this->is_unsent_with_hash( $version_id, $hash ) );
	}

	/**
	 * Records a billing manager's approval of exactly these terms.
	 *
	 * @param int    $version_id    Version row.
	 * @param string $expected_hash Terms being approved.
	 * @param int    $user_id       Approver.
	 * @param string $reason        Why.
	 * @param int    $now           Unix time.
	 * @return bool
	 */
	public function approve_discount( int $version_id, string $expected_hash, int $user_id, string $reason, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write bound to the terms hash.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET discount_approved_by = %d, discount_approved_at = %d, discount_reason = %s, discount_hash = terms_hash WHERE id = %d AND sent_at_ts = 0 AND terms_hash = %s',
				$this->versions_table(),
				$user_id,
				$now,
				$reason,
				$version_id,
				$expected_hash
			)
		);

		return 1 === $updated;
	}

	/**
	 * Freezes a version as sent. Its line rows are written by write_lines().
	 *
	 * @param int    $version_id    Version row.
	 * @param string $expected_hash Terms being sent.
	 * @param int    $user_id       Sender.
	 * @param int    $now           Unix time.
	 * @param int    $expires_at    When the offer lapses.
	 * @return bool False when the version was sent or changed meanwhile.
	 */
	public function mark_sent( int $version_id, string $expected_hash, int $user_id, int $now, int $expires_at ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional write; freezing is what makes the terms immutable.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET sent_by = %d, sent_at_ts = %d, expires_at_ts = %d WHERE id = %d AND sent_at_ts = 0 AND terms_hash = %s',
				$this->versions_table(),
				$user_id,
				$now,
				$expires_at,
				$version_id,
				$expected_hash
			)
		);

		return 1 === $updated;
	}

	/**
	 * Writes a sent version's lines from its frozen terms. Safe to repeat:
	 * the unique line number makes a second run add nothing.
	 *
	 * @param int $version_id Version row.
	 * @return bool
	 */
	public function write_lines( int $version_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading the frozen terms to copy.
		$json = $wpdb->get_var( $wpdb->prepare( 'SELECT lines_json FROM %i WHERE id = %d AND sent_at_ts > 0', $this->versions_table(), $version_id ) );
		if ( ! is_string( $json ) ) {
			return false;
		}

		$lines = self::decode_lines( $json );

		if ( array() === $lines ) {
			return true;
		}

		$rows   = array();
		$values = array( $this->lines_table() );

		foreach ( $lines as $line ) {
			$rows[] = '(%d,%d,%d,%d,%d,%d,%d,%s,%d)';
			array_push( $values, $version_id, $line['line_no'], $line['package_id'], $line['list_price_minor'], $line['price_minor'], $line['start_ts'], $line['end_ts'], $line['goal_type'], $line['goal_amount'] );
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Generated placeholder rows, at most Proposal_Rules::MAX_LINES.
		$sql = $wpdb->prepare(
			'INSERT IGNORE INTO %i (version_id,line_no,package_id,list_price_minor,price_minor,start_ts,end_ts,goal_type,goal_amount) VALUES ' . implode( ',', $rows ),
			...$values
		);
		// phpcs:enable

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared just above; one statement, applied whole or not at all.
		return false !== $wpdb->query( $sql );
	}

	/**
	 * Moves a proposal between states, if it is in one of the expected ones.
	 *
	 * @param int                $id   Proposal.
	 * @param array<int, string> $from Acceptable current states.
	 * @param string             $to   New state.
	 * @param int                $now  Unix time.
	 * @return bool
	 */
	public function transition( int $id, array $from, string $to, int $now ): bool {
		global $wpdb;

		$slots = implode( ',', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders for the expected states.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional state change.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = %s, updated_at_ts = %d WHERE id = %d AND state IN ({$slots})", $this->proposals_table(), $to, $now, $id, ...$from ) );
		// phpcs:enable

		return 1 === $updated;
	}

	/**
	 * Starts the next version as a draft copy of the current one, so a sent,
	 * declined-for-changes or expired offer is revised without being edited.
	 *
	 * @param int                $id      Proposal.
	 * @param int                $current Version the caller read as current.
	 * @param array<int, string> $from    States a revision may start from.
	 * @param int                $now     Unix time.
	 * @return bool False when another revision or decision won.
	 */
	public function start_version( int $id, int $current, array $from, int $now ): bool {
		global $wpdb;

		$next = $current + 1;

		// A copy left by an interrupted earlier attempt is reused, not duplicated.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Copying the current terms into the next version.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (proposal_id,version,currency,total_minor,terms_hash,lines_json,note) SELECT proposal_id,%d,currency,total_minor,terms_hash,lines_json,note FROM %i WHERE proposal_id = %d AND version = %d',
				$this->versions_table(),
				$next,
				$this->versions_table(),
				$id,
				$current
			)
		);

		$copy = $this->version( $id, $next );

		if ( null === $copy || $copy['sent_at_ts'] > 0 ) {
			return false;
		}

		$slots = implode( ',', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders for the expected states.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional on the version the caller read.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET current_version = %d, state = %s, updated_at_ts = %d WHERE id = %d AND current_version = %d AND state IN ({$slots})", $this->proposals_table(), $next, Proposal_Rules::DRAFT, $now, $id, $current, ...$from ) );
		// phpcs:enable

		return 1 === $updated;
	}

	/**
	 * Marks the proposal sent with the version just frozen, if nobody revised
	 * or closed it meanwhile. `sent_version` is the version the advertiser
	 * sees from now on, even while staff draft the next one.
	 *
	 * @param int $id      Proposal.
	 * @param int $version Version sent.
	 * @param int $now     Unix time.
	 * @return bool
	 */
	public function mark_proposal_sent( int $id, int $version, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional state change.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, sent_version = %d, updated_at_ts = %d WHERE id = %d AND current_version = %d AND state IN (%s, %s)',
				$this->proposals_table(),
				Proposal_Rules::SENT,
				$version,
				$now,
				$id,
				$version,
				Proposal_Rules::DRAFT,
				Proposal_Rules::REQUESTED
			)
		);

		return 1 === $updated;
	}

	/**
	 * Records a member's answer atomically with the version's evidence.
	 *
	 * @param int    $id Proposal.
	 * @param int    $version Version answered.
	 * @param string $hash Terms hash.
	 * @param string $state Decision.
	 * @param int    $user_id Member.
	 * @param string $note Decision note.
	 * @param int    $now Unix time.
	 */
	public function decide( int $id, int $version, string $hash, string $state, int $user_id, string $note, int $now ): bool {
		return ( new Proposal_Decision_Repository( $this ) )->decide( $id, $version, $hash, $state, $user_id, $note, $now );
	}

	/**
	 * Serializes conversion before creating or updating drafts.
	 *
	 * @param int $id Proposal.
	 */
	public function claim_conversion_lock( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site-scoped advisory lock.
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'aggr_proposal_' . get_current_blog_id() . '_' . $id ) );
	}

	/**
	 * Releases the proposal conversion lock.
	 *
	 * @param int $id Proposal.
	 */
	public function release_conversion_lock( int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases this connection's lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'aggr_proposal_' . get_current_blog_id() . '_' . $id ) );
	}

	/**
	 * An organization's proposals that its members may see: those sent at
	 * least once, and those its members asked for. Newest first.
	 *
	 * @param int $org_id Organization.
	 * @param int $limit  Most to return.
	 * @return list<Proposal>
	 */
	public function for_org( int $org_id, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded read on the org_state index; the organization is part of the query, not a later filter.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE org_id = %d AND ( sent_version > 0 OR requested_by > 0 ) ORDER BY id DESC LIMIT %d',
				$this->proposals_table(),
				$org_id,
				$limit
			),
			ARRAY_A
		);

		return array_values( array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * A page of proposals for staff, newest activity first.
	 *
	 * @param string $state    A state, or '' for all.
	 * @param int    $page     From 1.
	 * @param int    $per_page Rows per page.
	 * @param string $search   Text in the organization's name, or a proposal's number; '' for all.
	 * @return array{rows: list<Proposal>, total: int}
	 */
	public function page( string $state, int $page, int $per_page, string $search = '' ): array {
		global $wpdb;

		$from  = '%i p';
		$where = '1 = 1';
		$args  = array( $this->proposals_table() );

		if ( '' !== $search ) {
			// "#12" as the list shows it, or 12. Anything else is no proposal's number.
			$number = ltrim( $search, '#' );
			$from  .= ' LEFT JOIN %i org ON org.ID = p.org_id';
			$where .= ' AND ( p.id = %d OR org.post_title LIKE %s OR org.post_title LIKE %s )';
			array_push( $args, $wpdb->posts, ctype_digit( $number ) ? (int) $number : 0, ...Post_Title::likes( $search ) );
		}

		if ( '' !== $state ) {
			$where .= ' AND p.state = %s';
			$args[] = $state;
		}

		$offset = ( max( 1, $page ) - 1 ) * $per_page;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Staff list, one bounded page; the join and conditions are the fixed fragments above and their values are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.* FROM {$from} WHERE {$where} ORDER BY p.updated_at_ts DESC, p.id DESC LIMIT %d OFFSET %d", ...array_merge( $args, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Count for the pager, over the same fixed fragments with their values bound.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$from} WHERE {$where}", ...$args ) );

		return array(
			'rows'  => array_values( array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() ) ),
			'total' => $total,
		);
	}

	/**
	 * Sent proposals whose current version has lapsed, with their organization.
	 *
	 * @param int $now   Unix time.
	 * @param int $limit Most to return.
	 * @return array<int, int> Organization by proposal.
	 */
	public function lapsed( int $now, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded sweep on the state index.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id, p.org_id FROM %i p JOIN %i v ON v.proposal_id = p.id AND v.version = p.current_version WHERE p.state = %s AND v.expires_at_ts > 0 AND v.expires_at_ts <= %d ORDER BY p.id LIMIT %d',
				$this->proposals_table(),
				$this->versions_table(),
				Proposal_Rules::SENT,
				$now,
				$limit
			),
			ARRAY_A
		);

		$out = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (int) $row['org_id'];
		}

		return $out;
	}

	/**
	 * Staff picking up an advertiser's request: it becomes a working draft
	 * owned by them. A request is created without an owner.
	 *
	 * @param int $id      Proposal.
	 * @param int $user_id Staff user.
	 * @param int $now     Unix time.
	 * @return bool Whether it was still a request.
	 */
	public function claim_request( int $id, int $user_id, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional state change.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, owner_id = %d, updated_at_ts = %d WHERE id = %d AND state = %s',
				$this->proposals_table(),
				Proposal_Rules::DRAFT,
				$user_id,
				$now,
				$id,
				Proposal_Rules::REQUESTED
			)
		);

		return 1 === $updated;
	}

	/**
	 * Inserts one version row.
	 *
	 * @param int    $proposal_id Proposal.
	 * @param int    $version     Version number.
	 * @param string $currency    Currency.
	 * @param string $lines_json  Encoded lines.
	 * @param string $hash        Terms hash.
	 * @param int    $total       Total.
	 * @param string $note        Note.
	 * @return bool
	 */
	private function insert_version( int $proposal_id, int $version, string $currency, string $lines_json, string $hash, int $total, string $note ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into this plugin's own table.
		return 1 === $wpdb->insert(
			$this->versions_table(),
			array(
				'proposal_id' => $proposal_id,
				'version'     => $version,
				'currency'    => $currency,
				'total_minor' => $total,
				'terms_hash'  => $hash,
				'lines_json'  => $lines_json,
				'note'        => $note,
			),
			array( '%d', '%d', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Whether a version is unsent and already holds these terms, so saving the
	 * same terms twice succeeds instead of reporting a conflict.
	 *
	 * @param int    $version_id Version row.
	 * @param string $hash       Terms hash.
	 * @return bool
	 */
	private function is_unsent_with_hash( int $version_id, string $hash ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Confirming a no-op write.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND sent_at_ts = 0 AND terms_hash = %s', $this->versions_table(), $version_id, $hash ) );
	}

	/**
	 * The accepted terms a campaign was converted from, or null when it was
	 * not converted from a proposal line. One read on the unique campaign key.
	 *
	 * @param int $campaign_id Campaign.
	 * @return Terms|\WP_Error|null
	 */
	public function terms_for_campaign( int $campaign_id ): array|\WP_Error|null {
		global $wpdb;

		if ( $campaign_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Unique-key read; a cached answer could unlock a campaign.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT p.state, p.sent_version, p.current_version, v.version, v.decision, v.decided_at_ts, v.sent_at_ts, v.expires_at_ts, l.converted_at_ts, l.version_id, l.line_no, l.package_id, l.price_minor, l.start_ts, l.end_ts, l.goal_type, l.goal_amount, v.currency, v.decided_by, p.id AS proposal_id, p.org_id, p.owner_id FROM %i l JOIN %i v ON v.id = l.version_id JOIN %i p ON p.id = v.proposal_id WHERE l.campaign_id = %d', $this->lines_table(), $this->versions_table(), $this->proposals_table(), $campaign_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return '' === $wpdb->last_error ? null : new \WP_Error( 'aggr_proposal_terms_unavailable', __( 'The proposal terms could not be read. Please try again.', 'aggressive-ads' ), array( 'status' => 503 ) );
		}

		return array(
			'agreement_valid' => (int) $row['converted_at_ts'] > 0 && Proposal_Rules::ACCEPTED === $row['state'] && Proposal_Rules::ACCEPTED === $row['decision'] && (int) $row['decided_by'] > 0 && (int) $row['sent_at_ts'] > 0 && (int) $row['decided_at_ts'] >= (int) $row['sent_at_ts'] && (int) $row['decided_at_ts'] < (int) $row['expires_at_ts'] && (int) $row['version'] === (int) $row['sent_version'] && (int) $row['version'] === (int) $row['current_version'],
			'proposal_id'     => (int) $row['proposal_id'],
			'org_id'          => (int) $row['org_id'],
			'owner_id'        => (int) $row['owner_id'],
			'version_id'      => (int) $row['version_id'],
			'decided_by'      => (int) $row['decided_by'],
			'currency'        => (string) $row['currency'],
			'line_no'         => (int) $row['line_no'],
			'package_id'      => (int) $row['package_id'],
			'price_minor'     => (int) $row['price_minor'],
			'start_ts'        => (int) $row['start_ts'],
			'end_ts'          => (int) $row['end_ts'],
			'goal_type'       => (string) $row['goal_type'],
			'goal_amount'     => (int) $row['goal_amount'],
		);
	}

	/**
	 * Finds an unlinked draft by the reference persisted with the post itself.
	 *
	 * @param string $slug Internal conversion reference.
	 * @param int    $author Accepting member.
	 * @return int|\WP_Error Zero when absent.
	 */
	public function conversion_draft( string $slug, int $author ): int|\WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed post_name lookup; a failed read cannot authorize a new draft.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name = %s AND post_type = %s AND post_status = %s AND post_author = %d LIMIT 2', $wpdb->posts, $slug, Post_Types::CAMPAIGN, Post_Statuses::DRAFT, $author ) );

		if ( '' !== $wpdb->last_error || count( $ids ) > 1 ) {
			return new \WP_Error( 'aggr_proposal_draft_unknown' );
		}

		return (int) ( $ids[0] ?? 0 );
	}

	/**
	 * Links a sent line to the campaign converted from it, if no campaign is
	 * linked yet. The unique campaign key and this condition together make a
	 * line convert at most once, however many converters race.
	 *
	 * @param int $version_id  Version row.
	 * @param int $line_no     Line number.
	 * @param int $campaign_id The new campaign.
	 * @return bool False when another conversion linked it first.
	 */
	public function link_line( int $version_id, int $line_no, int $campaign_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional single-table write; the commit point of a conversion.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET campaign_id = %d WHERE version_id = %d AND line_no = %d AND campaign_id IS NULL', $this->lines_table(), $campaign_id, $version_id, $line_no ) );

		return 1 === $updated;
	}

	/**
	 * Records that a line's campaign carries every accepted term.
	 *
	 * @param int $version_id Version row.
	 * @param int $line_no    Line number.
	 * @param int $now        Unix time.
	 * @return bool
	 */
	public function mark_converted( int $version_id, int $line_no, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Single-table write on the unique version_line key.
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET converted_at_ts = %d, conversion_error = '' WHERE version_id = %d AND line_no = %d AND campaign_id IS NOT NULL", $this->lines_table(), $now, $version_id, $line_no ) );

		return 1 === $updated;
	}

	/**
	 * Records why a line could not convert.
	 *
	 * @param int    $version_id Version row.
	 * @param int    $line_no    Line number.
	 * @param string $code       Error code.
	 * @return bool True only when the reason changed, so a line failing the
	 *              same way every hour is reported once.
	 */
	public function note_conversion_error( int $version_id, int $line_no, string $code ): bool {
		global $wpdb;

		$code = substr( $code, 0, 60 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional single-table write on the unique version_line key.
		$updated = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET conversion_error = %s WHERE version_id = %d AND line_no = %d AND converted_at_ts = 0 AND conversion_error <> %s', $this->lines_table(), $code, $version_id, $line_no, $code ) );

		return 1 === $updated;
	}

	/**
	 * Accepted proposals with a line not yet finished converting, after a
	 * cursor and oldest first: unlinked, or linked to a campaign whose terms
	 * were not all written.
	 *
	 * @param int $after Proposal id the last sweep stopped at.
	 * @param int $limit Most to return.
	 * @return list<int>|null
	 */
	public function unconverted( int $after, int $limit ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded sweep read; accepted proposals only.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT p.id FROM %i p JOIN %i v ON v.proposal_id = p.id AND v.version = p.sent_version JOIN %i l ON l.version_id = v.id WHERE p.id > %d AND p.state = %s AND l.converted_at_ts = 0 ORDER BY p.id ASC LIMIT %d', $this->proposals_table(), $this->versions_table(), $this->lines_table(), max( 0, $after ), Proposal_Rules::ACCEPTED, max( 1, $limit ) ) );

		return '' === $wpdb->last_error ? array_values( array_map( 'intval', $ids ) ) : null;
	}

	/**
	 * Finds accepted proposals with missing agreement evidence or overdue conversion.
	 *
	 * @param int $before Oldest allowable pending conversion time.
	 * @return bool Whether an incomplete agreement exists or the read failed.
	 */
	public function has_incomplete_agreements( int $before ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-scoped Site Health diagnostic using version and line keys.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT p.id FROM %i p LEFT JOIN %i v ON v.proposal_id = p.id AND v.version = p.sent_version WHERE p.state = %s AND (v.id IS NULL OR p.current_version <> p.sent_version OR v.decision <> %s OR v.decided_by = 0 OR v.sent_at_ts = 0 OR v.decided_at_ts < v.sent_at_ts OR v.decided_at_ts >= v.expires_at_ts OR (p.updated_at_ts < %d AND (NOT EXISTS ( SELECT 1 FROM %i l WHERE l.version_id = v.id ) OR EXISTS ( SELECT 1 FROM %i l WHERE l.version_id = v.id AND l.converted_at_ts = 0 )))) LIMIT 1', $this->proposals_table(), $this->versions_table(), Proposal_Rules::ACCEPTED, Proposal_Rules::ACCEPTED, $before, $this->lines_table(), $this->lines_table() ) );

		return '' !== $wpdb->last_error || null !== $id;
	}

	/**
	 * Fills each sent version's lines with the campaign converted from it,
	 * which lives in the lines table, in one read for all of them.
	 *
	 * @param array<int, array<string, mixed>> $versions Versions.
	 * @return list<Version>
	 *
	 * @phpstan-param list<Version> $versions
	 */
	private function with_campaigns( array $versions ): array {
		global $wpdb;

		$sent = array();

		foreach ( $versions as $version ) {
			if ( $version['sent_at_ts'] > 0 ) {
				$sent[] = $version['id'];
			}
		}

		if ( array() === $sent ) {
			return $versions;
		}

		$slots = implode( ',', array_fill( 0, count( $sent ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholders for the version ids.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- At most MAX_LINES rows per version on the unique version_line key.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT version_id, line_no, campaign_id, converted_at_ts, conversion_error FROM %i WHERE version_id IN ({$slots})", $this->lines_table(), ...$sent ), ARRAY_A );
		// phpcs:enable

		$campaigns = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$campaigns[ (int) $row['version_id'] ][ (int) $row['line_no'] ] = array( (int) ( $row['campaign_id'] ?? 0 ), (int) $row['converted_at_ts'], (string) $row['conversion_error'] );
		}

		$filled = array();

		foreach ( $versions as $version ) {
			$lines = array();

			foreach ( $version['lines'] as $line ) {
				[ $line['campaign_id'], $line['converted_at_ts'], $line['conversion_error'] ] = $campaigns[ $version['id'] ][ $line['line_no'] ] ?? array( 0, 0, '' );
				$lines[] = $line;
			}

			$version['lines'] = $lines;
			$filled[]         = $version;
		}

		return $filled;
	}

	/**
	 * Decodes stored lines, dropping anything malformed.
	 *
	 * @param string $json Stored lines.
	 * @return list<Line>
	 */
	private static function decode_lines( string $json ): array {
		$raw = json_decode( $json, true );

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$lines = array();

		foreach ( $raw as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}

			$lines[] = array(
				'line_no'          => (int) ( $line['line_no'] ?? 0 ),
				'package_id'       => (int) ( $line['package_id'] ?? 0 ),
				'list_price_minor' => (int) ( $line['list_price_minor'] ?? 0 ),
				'price_minor'      => (int) ( $line['price_minor'] ?? 0 ),
				'start_ts'         => (int) ( $line['start_ts'] ?? 0 ),
				'end_ts'           => (int) ( $line['end_ts'] ?? 0 ),
				'goal_type'        => (string) ( $line['goal_type'] ?? '' ),
				'goal_amount'      => (int) ( $line['goal_amount'] ?? 0 ),
				'campaign_id'      => 0,
				'converted_at_ts'  => 0,
				'conversion_error' => '',
			);
		}

		return $lines;
	}

	/**
	 * Types a proposal row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Proposal
	 */
	private static function shape( array $row ): array {
		return array(
			'id'              => (int) $row['id'],
			'org_id'          => (int) $row['org_id'],
			'owner_id'        => (int) $row['owner_id'],
			'state'           => (string) $row['state'],
			'current_version' => (int) $row['current_version'],
			'sent_version'    => (int) $row['sent_version'],
			'requested_by'    => (int) $row['requested_by'],
			'request_note'    => (string) $row['request_note'],
			'created_at_ts'   => (int) $row['created_at_ts'],
			'updated_at_ts'   => (int) $row['updated_at_ts'],
		);
	}

	/**
	 * Types a version row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Version
	 */
	private static function shape_version( array $row ): array {
		return array(
			'id'                   => (int) $row['id'],
			'proposal_id'          => (int) $row['proposal_id'],
			'version'              => (int) $row['version'],
			'currency'             => (string) $row['currency'],
			'total_minor'          => (int) $row['total_minor'],
			'terms_hash'           => (string) $row['terms_hash'],
			'lines'                => self::decode_lines( (string) $row['lines_json'] ),
			'note'                 => (string) $row['note'],
			'discount_approved_by' => (int) $row['discount_approved_by'],
			'discount_approved_at' => (int) $row['discount_approved_at'],
			'discount_reason'      => (string) $row['discount_reason'],
			'discount_hash'        => (string) $row['discount_hash'],
			'expires_at_ts'        => (int) $row['expires_at_ts'],
			'sent_by'              => (int) $row['sent_by'],
			'sent_at_ts'           => (int) $row['sent_at_ts'],
			'decided_by'           => (int) $row['decided_by'],
			'decided_at_ts'        => (int) $row['decided_at_ts'],
			'decision'             => (string) $row['decision'],
			'decision_note'        => (string) $row['decision_note'],
		);
	}
}
