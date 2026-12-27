<?php
/**
 * What the plugin's tables hold about one person.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Proposal_Schema;
use Aggressive\Ads\Install\Schema;
use WP_Error;

/**
 * Person-keyed reads and deletes for WordPress's personal-data tools.
 *
 * Every other repository answers for a campaign or an organization and scopes
 * its SQL to one. This one answers for a person across all of them, so it is
 * kept apart: a query with no tenant predicate must not sit where a screen
 * could reach for it. Its only caller is `Workflow\Personal_Data`, which core
 * runs for an administrator handling a confirmed request.
 *
 * Reads return one page, oldest first, so a page does not shift while the
 * next is fetched. A failed read is a `WP_Error`, never an empty page: "we
 * hold nothing about you" must not be how a database fault is reported.
 */
final class Personal_Data_Repository {

	/** Rows in one page, and in one erasure batch. */
	public const PER_PAGE = 100;

	/**
	 * Invitations sent to an address, and access requests made by a person.
	 *
	 * @param string $email   Address the request is about.
	 * @param int    $user_id Their account, or 0 when they have none.
	 * @param int    $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	public function access( string $email, int $user_id, int $page ): array|WP_Error {
		global $wpdb;

		// An invitation stores no account id, so an absent account must match none of them rather than every row holding 0.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, org_id, kind, status, email, created_at_ts FROM %i WHERE kind IN (%s, %s) AND ( email = %s OR ( request_user_id > 0 AND request_user_id = %d ) ) ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Schema::ORG_ACCESS_TABLE, Org_Access_Repository::KIND_INVITE, Org_Access_Repository::KIND_REQUEST, $email, $user_id, self::PER_PAGE, self::offset( $page ) ), ARRAY_A );

		return self::page_of( $rows );
	}

	/**
	 * Report emails a person asked for.
	 *
	 * @param int $user_id Account.
	 * @param int $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	public function reports( int $user_id, int $page ): array|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, org_id, cadence, timezone FROM %i WHERE user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Schema::REPORT_SUBSCRIPTIONS_TABLE, $user_id, self::PER_PAGE, self::offset( $page ) ), ARRAY_A );

		return self::page_of( $rows );
	}

	/**
	 * Campaign messages a person wrote that the advertiser could see.
	 *
	 * Staff-only notes are left out: they are the publisher's remarks about
	 * somebody else, and exporting them would hand one person another's data.
	 *
	 * @param int $user_id Account.
	 * @param int $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	public function messages( int $user_id, int $page ): array|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, campaign_id, body, created_at_ts FROM %i WHERE author_id = %d AND visibility = %s ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Campaign_Message_Repository::TABLE, $user_id, Campaign_Message_Repository::ADVERTISER, self::PER_PAGE, self::offset( $page ) ), ARRAY_A );

		return self::page_of( $rows );
	}

	/**
	 * Whether a person wrote any staff-only note, which export leaves out and
	 * erasure must still own up to keeping.
	 *
	 * @param int $user_id Account.
	 */
	public function wrote_internal_notes( int $user_id ): bool|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current.
		$rows = self::page_of( $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE author_id = %d AND visibility = %s LIMIT 1', $wpdb->prefix . Campaign_Message_Repository::TABLE, $user_id, Campaign_Message_Repository::INTERNAL ), ARRAY_A ) );

		return is_wp_error( $rows ) ? $rows : array() !== $rows;
	}

	/**
	 * Quotes a person asked for.
	 *
	 * @param int $user_id Account.
	 * @param int $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	public function quote_requests( int $user_id, int $page ): array|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, org_id, request_note, created_at_ts FROM %i WHERE requested_by = %d ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Proposal_Schema::PROPOSALS_TABLE, $user_id, self::PER_PAGE, self::offset( $page ) ), ARRAY_A );

		return self::page_of( $rows );
	}

	/**
	 * Proposals a person answered.
	 *
	 * @param int $user_id Account.
	 * @param int $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	public function proposal_answers( int $user_id, int $page ): array|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, proposal_id, version, decision, decision_note, decided_at_ts FROM %i WHERE decided_by = %d ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Proposal_Schema::VERSIONS_TABLE, $user_id, self::PER_PAGE, self::offset( $page ) ), ARRAY_A );

		return self::page_of( $rows );
	}

	/**
	 * What the activity log records a person doing.
	 *
	 * The log's message and context are left out for the reason staff-only
	 * notes are: they describe the record acted on, which may be about
	 * somebody else.
	 *
	 * @param int $user_id Account.
	 * @param int $page    Page, from 1.
	 * @return list<array<string, string>>|WP_Error
	 */
	public function activity( int $user_id, int $page ): array|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A person's own records must be current; the actor index serves this predicate and order.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, event, outcome, actor_ip_hash, created_at_ts FROM %i WHERE actor_user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $wpdb->prefix . Schema::AUDIT_TABLE, $user_id, self::PER_PAGE, self::offset( $page ) ), ARRAY_A );

		return self::page_of( $rows );
	}

	/**
	 * Deletes one batch of a person's invitations and access requests.
	 *
	 * The activity log keeps the fact that an invitation was sent or refused,
	 * without the address. A row somebody is approving at this moment is left:
	 * taking it away would finish that approval against nothing. One whose
	 * approval died is not being approved, and goes.
	 *
	 * @param string $email   Address the request is about.
	 * @param int    $user_id Their account, or 0 when they have none.
	 * @return int|WP_Error Rows deleted.
	 */
	public function erase_access( string $email, int $user_id ): int|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded delete of one person's rows.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE kind IN (%s, %s) AND ( status <> %s OR resolved_at_ts < %d ) AND ( email = %s OR ( request_user_id > 0 AND request_user_id = %d ) ) ORDER BY id ASC LIMIT %d', $wpdb->prefix . Schema::ORG_ACCESS_TABLE, Org_Access_Repository::KIND_INVITE, Org_Access_Repository::KIND_REQUEST, Org_Access_Repository::STATUS_PROCESSING, time() - Org_Access_Repository::CLAIM_TTL, $email, $user_id, self::PER_PAGE ) );

		return self::deleted( $deleted );
	}

	/**
	 * Deletes a person's report emails.
	 *
	 * @param int $user_id Account.
	 * @return int|WP_Error Rows deleted.
	 */
	public function erase_reports( int $user_id ): int|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One person's preferences, at most one per organization.
		$deleted = $wpdb->delete( $wpdb->prefix . Schema::REPORT_SUBSCRIPTIONS_TABLE, array( 'user_id' => $user_id ), array( '%d' ) );

		return self::deleted( $deleted );
	}

	/**
	 * Rows to skip for a page.
	 *
	 * @param int $page Page, from 1.
	 */
	private static function offset( int $page ): int {
		return ( max( 1, $page ) - 1 ) * self::PER_PAGE;
	}

	/**
	 * A result set, or the failure behind an empty one.
	 *
	 * @param mixed $rows What wpdb returned.
	 * @return list<array<string, string>>|WP_Error
	 */
	private static function page_of( mixed $rows ): array|WP_Error {
		global $wpdb;

		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return new WP_Error( 'aggr_personal_data_unavailable', __( 'Advertising records could not be read. Please try again.', 'aggressive-ads' ) );
		}

		return array_map(
			static fn ( array $row ): array => array_map( 'strval', $row ),
			array_values( array_filter( $rows, 'is_array' ) )
		);
	}

	/**
	 * A delete's row count, or its failure.
	 *
	 * @param mixed $deleted What wpdb returned.
	 */
	private static function deleted( mixed $deleted ): int|WP_Error {
		return is_int( $deleted )
			? $deleted
			: new WP_Error( 'aggr_personal_data_not_erased', __( 'Advertising records could not be erased. Please try again.', 'aggressive-ads' ) );
	}
}
