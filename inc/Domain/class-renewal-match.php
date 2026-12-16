<?php
/**
 * Whether a renewal is what was approved before.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Compares what a reviewer would look at on two campaigns.
 *
 * A renewal may skip review only when a reviewer would see nothing new: the
 * same package, placements and links, and every ad byte-for-byte the one
 * already approved, in the same slot with the same link and text. Order does
 * not matter; anything added, removed or changed does. The title and the
 * advertiser's notes are not compared: neither reaches a reader.
 *
 * It also owns what a renewal's flight is, so the renewal workflow and the
 * approval guard cannot disagree: it starts no earlier than the day after
 * the source's last day, and runs the package's length (or, for a package
 * whose length the advertiser chooses, the source's length).
 *
 * Pure: the caller reads the facts.
 */
final class Renewal_Match {

	/**
	 * The first moment a renewal may start: midnight after the source's last
	 * day, whatever time of day its end was stored at.
	 *
	 * @param int    $source_end Source end, inclusive.
	 * @param string $zone       Site timezone.
	 * @return int
	 */
	public static function first_start( int $source_end, string $zone ): int {
		return Campaign_Rules::fixed_end_ts( Campaign_Rules::day_start_ts( $source_end, $zone ), 1, $zone ) + 1;
	}

	/**
	 * How many days a renewal runs.
	 *
	 * @param int $package_days Package length, or 0 when the advertiser chooses it.
	 * @param int $source_start Source start.
	 * @param int $source_end   Source end, inclusive.
	 * @return int
	 */
	public static function days( int $package_days, int $source_start, int $source_end ): int {
		$days = $package_days > 0 ? $package_days : (int) round( ( $source_end + 1 - $source_start ) / 86400 );

		return max( 1, $days );
	}

	/**
	 * Whether a renewal's flight is the one renewing gives it, at the price it
	 * was accepted at: no earlier, no longer, no larger.
	 *
	 * @param array{start: int, end: int, budget: int} $source       The approved campaign, with the accepted price as its budget.
	 * @param array{start: int, end: int, budget: int} $renewal      The renewal.
	 * @param int                                      $package_days Package length, or 0 when the advertiser chooses it.
	 * @param string                                   $zone         Site timezone.
	 * @return bool
	 */
	public static function same_flight( array $source, array $renewal, int $package_days, string $zone ): bool {
		return $renewal['start'] >= self::first_start( $source['end'], $zone )
			&& Campaign_Rules::fixed_end_ts( $renewal['start'], self::days( $package_days, $source['start'], $source['end'] ), $zone ) === $renewal['end']
			&& $renewal['budget'] === $source['budget'];
	}

	/**
	 * Whether the renewal shows a reader exactly what the source did.
	 *
	 * @param array{package_id: int, placement_ids: array<int, int>, default_click_url: string, click_tracker: string, creatives: array<int, array<string, mixed>>} $source  The approved campaign.
	 * @param array{package_id: int, placement_ids: array<int, int>, default_click_url: string, click_tracker: string, creatives: array<int, array<string, mixed>>} $renewal The renewal.
	 * @return bool
	 */
	public static function unchanged( array $source, array $renewal ): bool {
		$source_ads = self::ads( $source['creatives'] );

		// A source with no stored ad has nothing to compare against.
		if ( array() === $source_ads || in_array( '', array_column( $source['creatives'], 'sha256' ), true ) ) {
			return false;
		}

		return $source['package_id'] > 0
			&& $source['package_id'] === $renewal['package_id']
			&& self::ids( $source['placement_ids'] ) === self::ids( $renewal['placement_ids'] )
			&& $source['default_click_url'] === $renewal['default_click_url']
			&& $source['click_tracker'] === $renewal['click_tracker']
			&& self::ads( $renewal['creatives'] ) === $source_ads;
	}

	/**
	 * Placement ids, sorted.
	 *
	 * @param array<int, int> $ids Ids.
	 * @return list<int>
	 */
	private static function ids( array $ids ): array {
		$ids = array_map( 'intval', $ids );
		sort( $ids );

		return $ids;
	}

	/**
	 * Each ad as a comparable line, sorted.
	 *
	 * @param array<int, array<string, mixed>> $creatives Ads.
	 * @return list<string>
	 */
	private static function ads( array $creatives ): array {
		$lines = array();

		foreach ( $creatives as $creative ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-domain canonical JSON; this layer cannot depend on WordPress.
			$lines[] = (string) json_encode(
				array(
					(int) ( $creative['placement_id'] ?? 0 ),
					(string) ( $creative['size'] ?? '' ),
					(string) ( $creative['kind'] ?? '' ),
					(string) ( $creative['sha256'] ?? '' ),
					(string) ( $creative['click_url'] ?? '' ),
					(string) ( $creative['alt_text'] ?? '' ),
				),
				JSON_UNESCAPED_SLASHES
			);
		}

		sort( $lines );

		return $lines;
	}
}
