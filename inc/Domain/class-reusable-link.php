<?php
/**
 * The part of an earlier campaign's link that still fits the next one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Drops a campaign's own tracking tags from its destination.
 *
 * A link carries the name of the campaign it was made for: the tag builder
 * writes `utm_campaign`, and often the ad and the placement beside it. Offered
 * again whole, it would file the next campaign's visits under the last one's
 * name in the advertiser's own reports, which nobody would notice until they
 * were wrong. The page is what repeats; the tags are added again, filled in
 * from the new campaign.
 */
final class Reusable_Link {

	/**
	 * A destination without its `utm_` parameters.
	 *
	 * Parameter by parameter, as written. Parsing and rebuilding the query
	 * would re-encode values and collapse repeated names, and the result has
	 * to be the advertiser's own address, not a near copy of it.
	 *
	 * @param string $url A stored destination.
	 * @return string
	 */
	public static function without_tags( string $url ): string {
		$fragment_at = strpos( $url, '#' );
		$fragment    = false === $fragment_at ? '' : substr( $url, $fragment_at );
		$address     = false === $fragment_at ? $url : substr( $url, 0, $fragment_at );
		$parts       = explode( '?', $address, 2 );

		if ( ! isset( $parts[1] ) ) {
			return $url;
		}

		$kept = array_filter(
			explode( '&', $parts[1] ),
			static fn ( string $pair ): bool => ! str_starts_with( strtolower( $pair ), 'utm_' )
		);

		return $parts[0] . ( array() === $kept ? '' : '?' . implode( '&', $kept ) ) . $fragment;
	}
}
