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
 *
 * @phpstan-type Package_Offer array{id: int, placements: list<int>, price: int, currency: string, impressions: int}
 */
final class Sales_Opportunity_Rules {

	/** A finished flight that delivered less than its goal, undecided. */
	public const UNDER_DELIVERED = 'under_delivered';

	/** A running flight behind pace. */
	public const BEHIND_PACE = 'behind_pace';

	/** A running campaign about to end with nothing following it. */
	public const ENDING_SOON = 'ending_soon';

	/** A running ad whose click rate fell from one week to the next. */
	public const CLICK_RATE_FELL = 'click_rate_fell';

	/** An advertiser well served last time, with a larger package free. */
	public const LARGER_PACKAGE = 'larger_package';

	/** An advertiser whose last campaign ended and who has nothing booked. */
	public const LAPSED = 'lapsed';

	/**
	 * Every kind, most urgent first: delivery already owed, delivery that can
	 * still be saved, a sale with a deadline, an ad that can still be changed,
	 * then the sales without a deadline, the warmest first.
	 */
	public const KINDS = array( self::UNDER_DELIVERED, self::BEHIND_PACE, self::ENDING_SOON, self::CLICK_RATE_FELL, self::LARGER_PACKAGE, self::LAPSED );

	/** Kinds about the advertiser rather than one of their campaigns. */
	public const ABOUT_ORGANIZATION = array( self::LARGER_PACKAGE, self::LAPSED );

	/**
	 * Days before its end that a campaign is worth a conversation: a week more
	 * than the automatic renewal notice gives the advertiser.
	 */
	public const ENDING_WITHIN_DAYS = 14;

	/**
	 * Days without a campaign after which an advertiser has lapsed. Until then
	 * they may be offered a larger package, so nobody is in both lists.
	 */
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

	/**
	 * The next package up from one an advertiser bought, if one is free.
	 *
	 * It holds everything they bought and at least one placement more, is
	 * priced in the currency they paid in, and has room on every placement.
	 * The cheapest such package is the smallest step, so it is the one named.
	 *
	 * @param int             $bought_id Package they bought.
	 * @param array<int, int> $bought    Placements they bought.
	 * @param string          $currency  Currency they paid in.
	 * @param array           $packages  Packages on offer; `impressions` is the goal, 0 for none.
	 * @param array<int, int> $remaining Placement to impressions left to sell. One not listed is unknown, so not free.
	 * @return array|null The package.
	 *
	 * @phpstan-param list<Package_Offer> $packages
	 * @phpstan-return Package_Offer|null
	 */
	public static function larger_package( int $bought_id, array $bought, string $currency, array $packages, array $remaining ): ?array {
		$best = null;

		foreach ( $packages as $package ) {
			$larger = $package['id'] !== $bought_id
				&& array() !== $bought
				&& array() === array_diff( $bought, $package['placements'] )
				&& array() !== array_diff( $package['placements'], $bought )
				&& $package['currency'] === $currency
				&& $package['price'] > 0;

			if ( $larger && self::has_room( $package, $remaining ) && ( null === $best || $package['price'] < $best['price'] ) ) {
				$best = $package;
			}
		}

		return $best;
	}

	/**
	 * Whether every placement of a package can carry its even share of the goal.
	 *
	 * With no goal in impressions, one impression left is room: what a package
	 * without a goal delivers is whatever the placement has.
	 *
	 * @param array           $package   Package.
	 * @param array<int, int> $remaining Placement to impressions left to sell.
	 *
	 * @phpstan-param Package_Offer $package
	 */
	private static function has_room( array $package, array $remaining ): bool {
		$share = max( 1, (int) ceil( $package['impressions'] / count( $package['placements'] ) ) );

		foreach ( $package['placements'] as $placement ) {
			if ( ( $remaining[ $placement ] ?? 0 ) < $share ) {
				return false;
			}
		}

		return true;
	}
}
