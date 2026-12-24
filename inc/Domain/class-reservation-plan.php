<?php
/**
 * How a reservation's quantity falls across the days of its window.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * A reservation's daily plan: the share of its quantity each day carries.
 *
 * **The plan is how the ad server will deliver, not a guess about it.** A
 * reservation holds a quantity across a window; what a day can promise depends
 * on how much of that quantity lands on it, and that is decided by the line
 * item's pacing, which `Pacing_Rules` enforces at serve time. So the split
 * follows the same three behaviours the server has:
 *
 * - **Spread** — even pacing against a goal. The server throttles a line item
 *   that runs ahead of the clock, so delivery is linear in time: an equal
 *   share each day.
 * - **Front** — as-soon-as-possible pacing against a goal. Nothing holds it
 *   back, so it takes each day's supply in order until the goal is met.
 * - **Follow** — no goal. There is no total to pace against, so the line item
 *   serves whenever it wins and its share of each day follows that day's
 *   supply, as a sponsorship's does.
 *
 * Supply is the placement's conservative per-day forecast
 * ({@see Supply_Forecast::by_day()}). With no forecast there is no day shape to
 * follow: follow spreads, and front puts everything on the first day, which is
 * the most an unpaced line item with nothing to stop it could take.
 *
 * **A plan always sums to the quantity**, so a reservation holds exactly what
 * it says on every reading. Daily caps are not used: they are set per line
 * item across all of a campaign's placements, and a reservation is one
 * placement's share, so dividing a cap among placements would be the invented
 * precision this class exists to avoid.
 *
 * **A reservation without a usable plan counts its whole quantity on every day
 * of its window** ({@see self::unplanned()}). Where its quantity falls is
 * unknown, and any single day could carry all of it, so this can only
 * over-state a day, never under-state one.
 */
final class Reservation_Plan {

	/** Even pacing against a goal: an equal share each day. */
	public const SPREAD = 'spread';

	/** As-soon-as-possible against a goal: each day's supply, in order. */
	public const FRONT = 'front';

	/** No goal: each day's share of the window's supply. */
	public const FOLLOW = 'follow';

	/** Every shape. */
	public const SHAPES = array( self::SPREAD, self::FRONT, self::FOLLOW );

	/**
	 * The split a line item's pacing implies.
	 *
	 * Read with the server's own accessors, so a line item is planned exactly
	 * as `Pacing_Rules::evaluate_candidate()` will deliver it. No line item —
	 * a reservation with no campaign — has no goal, so it follows supply.
	 *
	 * @param array<string, mixed>|null $line_item The campaign's default line item.
	 */
	public static function shape_for( ?array $line_item ): string {
		if ( null === $line_item || Pacing_Rules::extract_lifetime_cap( $line_item ) <= 0 ) {
			return self::FOLLOW;
		}

		return Pacing_Rules::MODE_ASAP === Pacing_Rules::extract_pacing_mode( $line_item ) ? self::FRONT : self::SPREAD;
	}

	/**
	 * Splits a quantity across the days of a window.
	 *
	 * @param int                     $quantity At least one.
	 * @param array<int, string>      $days     The window's UTC days, in order.
	 * @param string                  $shape    One of the class constants.
	 * @param array<string, int>|null $supply   Each day's conservative forecast, or null when unknown.
	 * @return array<string, int> Day to its share, summing to `$quantity`; empty for no days.
	 */
	public static function split( int $quantity, array $days, string $shape, ?array $supply ): array {
		$days = array_values( $days );

		if ( array() === $days || $quantity <= 0 ) {
			return array();
		}

		$weights = null === $supply ? null : array_map( static fn ( string $day ): int => max( 0, (int) ( $supply[ $day ] ?? 0 ) ), $days );

		if ( self::FRONT === $shape ) {
			return self::front( $quantity, $days, $weights );
		}

		if ( self::FOLLOW === $shape && null !== $weights && array_sum( $weights ) > 0 ) {
			return self::proportional( $quantity, $days, $weights );
		}

		return self::proportional( $quantity, $days, array_fill( 0, count( $days ), 1 ) );
	}

	/**
	 * Each day's share when nothing says where the quantity falls.
	 *
	 * @param int                $quantity The reservation's quantity.
	 * @param array<int, string> $days     Its window's days.
	 * @return array<string, int>
	 */
	public static function unplanned( int $quantity, array $days ): array {
		return array_fill_keys( $days, max( 0, $quantity ) );
	}

	/**
	 * As soon as possible: each day takes what it can, in order.
	 *
	 * What no day's supply covers is still promised, so it is spread over the
	 * whole window on top, rather than left off the plan.
	 *
	 * @param int                  $quantity The quantity.
	 * @param array<int, string>   $days     The days.
	 * @param array<int, int>|null $supply   Each day's supply, or null when unknown.
	 * @return array<string, int>
	 */
	private static function front( int $quantity, array $days, ?array $supply ): array {
		$plan = array_fill_keys( $days, 0 );

		if ( null === $supply ) {
			$plan[ $days[0] ] = $quantity;

			return $plan;
		}

		$left = $quantity;

		foreach ( $days as $i => $day ) {
			$take         = min( $left, $supply[ $i ] );
			$plan[ $day ] = $take;
			$left        -= $take;
		}

		if ( $left > 0 ) {
			foreach ( self::proportional( $left, $days, array_fill( 0, count( $days ), 1 ) ) as $day => $extra ) {
				$plan[ $day ] += $extra;
			}
		}

		return $plan;
	}

	/**
	 * Shares in proportion to weights, rounded by largest remainder.
	 *
	 * Each day gets the whole part of its exact share, and the units left over
	 * go to the days with the largest fractions, earlier days first on a tie.
	 * The result sums to the quantity exactly. The exact shares are computed
	 * as fractions of one, so neither factor is multiplied past an integer.
	 *
	 * @param int                $quantity The quantity.
	 * @param array<int, string> $days     The days.
	 * @param array<int, int>    $weights  Non-negative, not all zero.
	 * @return array<string, int>
	 */
	private static function proportional( int $quantity, array $days, array $weights ): array {
		$total  = array_sum( $weights );
		$plan   = array();
		$parts  = array();
		$placed = 0;

		foreach ( $days as $i => $day ) {
			$exact        = $quantity * ( $weights[ $i ] / $total );
			$whole        = min( $quantity - $placed, (int) floor( $exact ) );
			$plan[ $day ] = $whole;
			$parts[ $i ]  = $exact - $whole;
			$placed      += $whole;
		}

		$order = array_keys( $parts );

		usort(
			$order,
			static fn ( int $a, int $b ): int => array( $parts[ $b ], $a ) <=> array( $parts[ $a ], $b )
		);

		// The units left go one each down that order. Fewer are left than there are days, but the arithmetic does not depend on it.
		$left  = $quantity - $placed;
		$count = count( $order );

		foreach ( $order as $rank => $i ) {
			$plan[ $days[ $i ] ] += intdiv( $left, $count ) + ( $rank < $left % $count ? 1 : 0 );
		}

		return $plan;
	}
}
