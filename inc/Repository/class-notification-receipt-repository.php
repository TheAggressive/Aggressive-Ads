<?php
/**
 * Durable campaign notification delivery receipts.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

/**
 * Serializes claims for a recipient delivery. A pending claim survives an
 * interruption, when it is impossible to know whether the transport accepted
 * a message. Completed receipts retain their existing format.
 */
final class Notification_Receipt_Repository {

	/**
	 * Claims a delivery.
	 *
	 * @param int    $campaign Campaign.
	 * @param string $receipt Stable delivery key.
	 * @return bool|null True when claimed, false when completed, null when busy, uncertain or unavailable.
	 */
	public function reserve( int $campaign, string $receipt ): ?bool {
		global $wpdb;

		$lock = 'aggr_notice_' . get_current_blog_id() . '_' . substr( hash( 'sha256', $campaign . ':' . $receipt ), 0, 32 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site- and recipient-scoped serialization of the receipt check and insert.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return null;
		}

		try {
			$key = Campaign_Repository::META_NOTIFICATION_RECEIPT;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read exact protected receipt values under the lock, distinguishing failure from absence.
			$values = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s AND meta_value IN (%s, %s)', $wpdb->postmeta, $campaign, $key, $receipt, 'pending:' . $receipt ) );

			if ( '' !== $wpdb->last_error ) {
				return null;
			}

			if ( in_array( $receipt, $values, true ) ) {
				return false;
			}

			if ( in_array( 'pending:' . $receipt, $values, true ) ) {
				return null;
			}

			return false !== add_post_meta( $campaign, $key, 'pending:' . $receipt ) ? true : null;
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases this connection's receipt lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Records the transport's successful response.
	 *
	 * @param int    $campaign Campaign.
	 * @param string $receipt Delivery key.
	 */
	public function complete( int $campaign, string $receipt ): bool {
		return false !== update_post_meta( $campaign, Campaign_Repository::META_NOTIFICATION_RECEIPT, $receipt, 'pending:' . $receipt );
	}

	/**
	 * Releases a known unsuccessful send so it can be retried.
	 *
	 * @param int    $campaign Campaign.
	 * @param string $receipt Delivery key.
	 */
	public function release( int $campaign, string $receipt ): bool {
		return delete_post_meta( $campaign, Campaign_Repository::META_NOTIFICATION_RECEIPT, 'pending:' . $receipt );
	}
}
