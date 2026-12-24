<?php
/**
 * A reservation claim spread evenly over its window, for tests that think in totals.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests;

use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Reservation_Plan;

/**
 * `Reservation_Repository::claim()` takes a plan and a ceiling for each day.
 * Most tests care about a window's total, so this splits both the quantity
 * and the window's capacity evenly, the same way: a claim that fits the total
 * fits every day, and one that does not misses on some day.
 */
final class Even_Claim {

	/**
	 * The claim with `daily` and per-day `capacity` in place of a total.
	 *
	 * @param array<string, mixed> $claim A claim whose `capacity` is the window's total.
	 * @return array<string, mixed>
	 */
	public static function of( array $claim ): array {
		$days     = Daily_Figures::days( (string) $claim['from'], (string) $claim['to'] ) ?? array();
		$capacity = (int) $claim['capacity'];

		return array_merge(
			$claim,
			array(
				'daily'    => Reservation_Plan::split( (int) $claim['quantity'], $days, Reservation_Plan::SPREAD, null ),
				'capacity' => $capacity > 0 ? Reservation_Plan::split( $capacity, $days, Reservation_Plan::SPREAD, null ) : array_fill_keys( $days, 0 ),
			)
		);
	}
}
