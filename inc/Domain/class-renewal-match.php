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
 * Pure: the caller reads the facts.
 */
final class Renewal_Match {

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
