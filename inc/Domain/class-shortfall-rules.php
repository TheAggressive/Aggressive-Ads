<?php
/**
 * When a flight counts as under-delivered.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Pure rules for P20's shortfall detection.
 *
 * Only an impressions or clicks goal can fall short: a time-based
 * sponsorship has nothing to measure against, and conversions are the
 * advertiser's to drive.
 */
final class Shortfall_Rules {

	/** The default threshold: below 90% of the goal at the end is a shortfall. */
	public const DEFAULT_THRESHOLD_PCT = 90;

	/** The lowest threshold a publisher can set. */
	public const MIN_THRESHOLD_PCT = 50;

	/** The highest: anything short of the goal. */
	public const MAX_THRESHOLD_PCT = 100;

	/** Share of the flight that must have passed before "behind" means at risk. */
	public const AT_RISK_AFTER = 0.5;

	/** Goal metrics a shortfall can be measured in. */
	public const METRICS = array( 'impressions', 'clicks' );

	/**
	 * A stored threshold, clamped to the accepted range.
	 *
	 * Clamped rather than refused so a stored value outside the range still
	 * gives a working threshold.
	 *
	 * @param mixed $value Stored or submitted value.
	 * @return int
	 */
	public static function threshold_pct( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_THRESHOLD_PCT;
		}

		return max( self::MIN_THRESHOLD_PCT, min( self::MAX_THRESHOLD_PCT, (int) $value ) );
	}

	/**
	 * Whether a goal can fall short.
	 *
	 * @param string $goal_type   Line item goal type.
	 * @param int    $goal_amount Goal.
	 * @return bool
	 */
	public static function measurable( string $goal_type, int $goal_amount ): bool {
		return $goal_amount > 0 && in_array( $goal_type, self::METRICS, true );
	}

	/**
	 * Whether a finished flight delivered less than the threshold.
	 *
	 * Integer arithmetic, so exactly the threshold is not a shortfall.
	 *
	 * @param int $goal          Goal.
	 * @param int $delivered     Delivered.
	 * @param int $threshold_pct Threshold percent.
	 * @return bool
	 */
	public static function underdelivered( int $goal, int $delivered, int $threshold_pct ): bool {
		return $goal > 0 && $delivered * 100 < $goal * $threshold_pct;
	}

	/**
	 * What a make-good flight owes: the part of the goal not delivered.
	 *
	 * @param int $goal      Goal.
	 * @param int $delivered Delivered.
	 * @return int Never negative.
	 */
	public static function owed( int $goal, int $delivered ): int {
		return max( 0, $goal - max( 0, $delivered ) );
	}

	/**
	 * A make-good credit: the undelivered share of what the flight was sold
	 * for, rounded down to a whole minor unit.
	 *
	 * Integer arithmetic throughout. A float would round 2,999 of 3,000 owed
	 * on a price of 100,000 one way on one machine and the other way on the
	 * next; money is not allowed to depend on that. The product is bounded by
	 * price × goal, both well under 2^31 for any real campaign, so it cannot
	 * overflow a 64-bit integer.
	 *
	 * @param int $price     What the flight was sold for, in minor units.
	 * @param int $goal      Goal.
	 * @param int $delivered Delivered.
	 * @return int Never negative, never more than the price.
	 */
	public static function credit_amount( int $price, int $goal, int $delivered ): int {
		if ( $price <= 0 || $goal <= 0 ) {
			return 0;
		}

		return intdiv( $price * min( $goal, self::owed( $goal, $delivered ) ), $goal );
	}

	/**
	 * Whether a running flight is at risk.
	 *
	 * @param string     $goal_state Report_Goal state.
	 * @param float|null $elapsed    Share of the flight passed.
	 * @return bool
	 */
	public static function at_risk( string $goal_state, ?float $elapsed ): bool {
		return 'behind' === $goal_state && null !== $elapsed && $elapsed >= self::AT_RISK_AFTER;
	}
}
