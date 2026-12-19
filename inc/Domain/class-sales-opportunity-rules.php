<?php
/**
 * What counts as a sales opportunity, and in what order staff see them.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * The rules behind *Advertising → Opportunities* (#284).
 *
 * Every suggestion is one of these kinds and nothing else decides one: no
 * score and no weighting, so a person can check any row against the rule it
 * names. 'Sales opportunity' throughout, because `Domain\Opportunity` is a
 * chance to show an ad.
 *
 * Pure: the repository reads the facts.
 */
final class Sales_Opportunity_Rules {

	/** A finished flight that delivered less than its goal, undecided. */
	public const UNDER_DELIVERED = 'under_delivered';

	/** A running flight behind pace. */
	public const BEHIND_PACE = 'behind_pace';

	/** A running campaign about to end with nothing following it. */
	public const ENDING_SOON = 'ending_soon';

	/** An advertiser whose last campaign ended and who has nothing booked. */
	public const LAPSED = 'lapsed';

	/**
	 * Every kind, most urgent first: delivery already owed, delivery that can
	 * still be saved, a sale with a deadline, then one without.
	 */
	public const KINDS = array( self::UNDER_DELIVERED, self::BEHIND_PACE, self::ENDING_SOON, self::LAPSED );

	/**
	 * Days before its end that a campaign is worth a conversation: a week more
	 * than the automatic renewal notice gives the advertiser.
	 */
	public const ENDING_WITHIN_DAYS = 14;

	/** Days without a campaign after which an advertiser has lapsed. */
	public const LAPSED_AFTER_DAYS = 30;

	/** Days after which a lapsed advertiser is history rather than a lead. */
	public const LAPSED_UNTIL_DAYS = 365;

	/** Longest dismissal reason kept. */
	public const MAX_REASON = 500;

	/**
	 * Whether this is a kind of opportunity.
	 *
	 * @param string $kind Candidate.
	 */
	public static function is_kind( string $kind ): bool {
		return in_array( $kind, self::KINDS, true );
	}

	/**
	 * Which rows of each kind make up one page of the whole list.
	 *
	 * The kinds run one after another in the order given, so a page is a slice
	 * of their concatenation and each kind is asked only for its own part.
	 *
	 * @param array<string, int> $totals   Rows of each kind, in display order.
	 * @param int                $page     1-based page.
	 * @param int                $per_page Rows per page.
	 * @return array<string, array{offset: int, limit: int}> Kinds on the page only.
	 */
	public static function slices( array $totals, int $page, int $per_page ): array {
		$skip   = ( max( 1, $page ) - 1 ) * $per_page;
		$room   = $per_page;
		$slices = array();

		foreach ( $totals as $kind => $total ) {
			$limit = min( $room, max( 0, $total - $skip ) );

			if ( $limit > 0 ) {
				$slices[ $kind ] = array(
					'offset' => $skip,
					'limit'  => $limit,
				);
			}

			$skip  = max( 0, $skip - $total );
			$room -= $limit;
		}

		return $slices;
	}
}
