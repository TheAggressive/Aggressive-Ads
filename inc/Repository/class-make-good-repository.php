<?php
/**
 * Which campaigns are make-good flights.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

/**
 * The make-good marker on a campaign.
 *
 * A make-good flight is delivery owed, not delivery sold: billing records no
 * sale for it, and only staff may change it. The marker names the campaign
 * whose shortfall it makes good. It is written once, by the make-good
 * workflow, and never copied: the copier writes an explicit field list.
 *
 * Post meta rather than a column, because the ownership filter reads it on
 * every capability check against a campaign, and WordPress primes a post's
 * meta with the post.
 */
final class Make_Good_Repository {

	/** The campaign a make-good flight makes good. */
	public const META_SOURCE = '_aggr_make_good_of';

	/**
	 * The campaign this one makes good, or 0 if it is not a make-good.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return int
	 */
	public function source_of( int $campaign_id ): int {
		return $campaign_id > 0 ? (int) get_post_meta( $campaign_id, self::META_SOURCE, true ) : 0;
	}

	/**
	 * Whether a campaign is a make-good flight.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return bool
	 */
	public function is_make_good( int $campaign_id ): bool {
		return $this->source_of( $campaign_id ) > 0;
	}

	/**
	 * Marks a campaign as making good another's shortfall.
	 *
	 * @param int $campaign_id The make-good flight.
	 * @param int $source_id   The campaign that under-delivered.
	 * @return bool Whether the marker is now set to that source.
	 */
	public function mark( int $campaign_id, int $source_id ): bool {
		if ( $campaign_id <= 0 || $source_id <= 0 ) {
			return false;
		}

		update_post_meta( $campaign_id, self::META_SOURCE, $source_id );

		return $this->source_of( $campaign_id ) === $source_id;
	}
}
