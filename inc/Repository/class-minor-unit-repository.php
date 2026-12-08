<?php
/**
 * Stored amounts in zero-decimal currencies, and their one-time correction.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Post_Types;

/**
 * Finds and corrects amounts stored at a hundred times their value.
 *
 * Until `Currency` existed every amount was treated as cents, so a ¥50,000
 * package was entered as "50000.00" and stored as 5,000,000. In a zero-decimal
 * currency the minor unit is the whole unit, so the right stored value is the
 * old one divided by 100.
 *
 * **Correcting twice must be impossible.** The original is kept beside the
 * amount before it is changed, and the corrected value is always computed from
 * that original, so a run interrupted between writes and run again arrives at
 * the same number instead of dividing a second time.
 *
 * **An inexact amount is not rounded.** A stored value that is not a whole
 * number of hundreds (¥12.34, which no yen price means) is marked blocked and
 * left as it is for a person to decide.
 */
final class Minor_Unit_Repository {

	/** Marks an object whose amount is in minor units. */
	public const META_DONE = '_aggr_minor_units';

	/** The amount as stored before correction. */
	public const META_LEGACY = '_aggr_minor_units_legacy';

	/** The amount that could not be corrected exactly. */
	public const META_BLOCKED = '_aggr_minor_units_blocked';

	/**
	 * Objects of one type in a zero-decimal currency still to visit.
	 *
	 * @param string $post_type    Post type.
	 * @param string $currency_key The type's currency meta key.
	 * @param int    $limit        Batch size.
	 * @return array<int, int>
	 */
	public function pending( string $post_type, string $currency_key, int $limit ): array {
		$codes = array_merge( Currency::ZERO_DECIMAL, array_map( 'strtolower', Currency::ZERO_DECIMAL ) );

		$ids = get_posts(
			array(
				'post_type'              => $post_type,
				'post_status'            => array_keys( get_post_stati() ),
				'posts_per_page'         => max( 1, $limit ),
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- One-time bounded migration over the few objects priced in yen or won.
					'relation' => 'AND',
					array(
						'key'     => $currency_key,
						'value'   => $codes,
						'compare' => 'IN',
					),
					array(
						'key'     => self::META_DONE,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => self::META_BLOCKED,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Corrects one object's amount, from its original.
	 *
	 * @param int    $post_id    Package or campaign id.
	 * @param string $amount_key The type's amount meta key.
	 * @return array{fixed: bool, from: int, to: int}
	 */
	public function correct( int $post_id, string $amount_key ): array {
		$kept     = get_post_meta( $post_id, self::META_LEGACY, true );
		$original = is_numeric( $kept ) ? (int) $kept : (int) get_post_meta( $post_id, $amount_key, true );

		if ( 0 !== $original % 100 ) {
			update_post_meta( $post_id, self::META_BLOCKED, $original );

			return array(
				'fixed' => false,
				'from'  => $original,
				'to'    => $original,
			);
		}

		if ( ! is_numeric( $kept ) ) {
			add_post_meta( $post_id, self::META_LEGACY, $original, true );
		}

		$corrected = intdiv( $original, 100 );

		update_post_meta( $post_id, $amount_key, $corrected );
		update_post_meta( $post_id, self::META_DONE, 1 );

		return array(
			'fixed' => true,
			'from'  => $original,
			'to'    => $corrected,
		);
	}

	/**
	 * Whether any object could not be corrected exactly.
	 *
	 * Billing reads this before it can be turned on.
	 */
	public function has_blocked(): bool {
		$ids = get_posts(
			array(
				// Named, not 'any': 'any' skips types excluded from search,
				// which this plugin's are.
				'post_type'      => array( Post_Types::PACKAGE, Post_Types::CAMPAIGN ),
				'post_status'    => array_keys( get_post_stati() ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::META_BLOCKED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Existence check, one row.
			)
		);

		return array() !== $ids;
	}
}
