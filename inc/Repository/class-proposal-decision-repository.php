<?php
/**
 * Atomic proposal decision and agreement evidence.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Proposal_Rules;

/** Persists a proposal's decision with the exact accepted version. */
final class Proposal_Decision_Repository {

	/**
	 * Constructor.
	 *
	 * @param Proposal_Repository $proposals Proposal tables.
	 */
	public function __construct( private readonly Proposal_Repository $proposals ) {
	}

	/**
	 * Records an organization member's answer to the offer they were shown.
	 *
	 * Both rows are changed by one guarded statement on MySQL. The version
	 * evidence and proposal state are one business fact.
	 *
	 * @param int    $id      Proposal.
	 * @param int    $version Version answered.
	 * @param string $hash    Terms hash the member was shown.
	 * @param string $state   ACCEPTED, DECLINED or CHANGES_REQUESTED.
	 * @param int    $user_id Member answering.
	 * @param string $note    Their message, or ''.
	 * @param int    $now     Unix time.
	 * @return bool
	 */
	public function decide( int $id, int $version, string $hash, string $state, int $user_id, string $note, int $now ): bool {
		global $wpdb;

		if ( $user_id <= 0 || ! in_array( $state, array( Proposal_Rules::ACCEPTED, Proposal_Rules::DECLINED, Proposal_Rules::CHANGES_REQUESTED ), true ) ) {
			return false;
		}

		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return $this->decide_sqlite( $id, $version, $hash, $state, $user_id, $note, $now );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One atomic update of the proposal and its immutable decision evidence.
		$written = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i p JOIN %i v ON v.proposal_id = p.id AND v.version = p.sent_version
				SET p.state = %s, p.updated_at_ts = %d, v.decided_by = %d, v.decided_at_ts = %d, v.decision = %s, v.decision_note = %s
				WHERE p.id = %d AND p.state = %s AND p.current_version = %d AND p.sent_version = %d AND v.sent_at_ts > 0 AND v.expires_at_ts > %d AND v.terms_hash = %s AND v.decided_at_ts = 0
				AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.org_id AND m.meta_key IN (%s, %s) AND m.meta_value = %s )
				AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = p.org_id AND m.meta_key = %s AND m.meta_value = %s )
				AND EXISTS ( SELECT 1 FROM %i o WHERE o.ID = p.org_id AND o.post_type = %s AND o.post_status <> %s )',
				$this->proposals->proposals_table(),
				$this->proposals->versions_table(),
				$state,
				$now,
				$user_id,
				$now,
				$state,
				$note,
				$id,
				Proposal_Rules::SENT,
				$version,
				$version,
				$now,
				$hash,
				$wpdb->postmeta,
				Org_Repository::META_OWNER_USER,
				Org_Repository::META_MEMBER_USER,
				(string) $user_id,
				$wpdb->postmeta,
				Org_Repository::META_ORG_STATE,
				Org_Repository::STATE_SUSPENDED,
				$wpdb->posts,
				Post_Types::ORGANIZATION,
				'trash'
			)
		);

		return 2 === $written;
	}

	/**
	 * Studio's SQLite driver does not translate multi-table updates.
	 * Its transaction encloses the same guarded writes.
	 *
	 * @param int    $id Proposal.
	 * @param int    $version Version.
	 * @param string $hash Terms hash.
	 * @param string $state Decision.
	 * @param int    $user_id Deciding member.
	 * @param string $note Decision note.
	 * @param int    $now Unix time.
	 */
	private function decide_sqlite( int $id, int $version, string $hash, string $state, int $user_id, string $note, int $now ): bool {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A transaction containing only the two local guarded writes.
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}

		$committed = false;

		try {
			$claimed = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET state = %s, updated_at_ts = %d
					WHERE id = %d AND state = %s AND current_version = %d AND sent_version = %d
						AND EXISTS ( SELECT 1 FROM %i WHERE proposal_id = %d AND version = %d AND sent_at_ts > 0 AND expires_at_ts > %d AND terms_hash = %s AND decided_at_ts = 0 )
						AND EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = org_id AND m.meta_key IN (%s, %s) AND m.meta_value = %s )
						AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.post_id = org_id AND m.meta_key = %s AND m.meta_value = %s )
						AND EXISTS ( SELECT 1 FROM %i o WHERE o.ID = org_id AND o.post_type = %s AND o.post_status <> %s )',
					$this->proposals->proposals_table(),
					$state,
					$now,
					$id,
					Proposal_Rules::SENT,
					$version,
					$version,
					$this->proposals->versions_table(),
					$id,
					$version,
					$now,
					$hash,
					$wpdb->postmeta,
					Org_Repository::META_OWNER_USER,
					Org_Repository::META_MEMBER_USER,
					(string) $user_id,
					$wpdb->postmeta,
					Org_Repository::META_ORG_STATE,
					Org_Repository::STATE_SUSPENDED,
					$wpdb->posts,
					Post_Types::ORGANIZATION,
					'trash'
				)
			);

			if ( 1 !== $claimed ) {
				return false;
			}

			$written = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET decided_by = %d, decided_at_ts = %d, decision = %s, decision_note = %s WHERE proposal_id = %d AND version = %d AND decided_at_ts = 0',
					$this->proposals->versions_table(),
					$user_id,
					$now,
					$state,
					$note,
					$id,
					$version
				)
			);

			$committed = 1 === $written && false !== $wpdb->query( 'COMMIT' );

			return $committed;
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
		// phpcs:enable
	}
}
