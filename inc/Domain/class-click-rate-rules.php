<?php
/**
 * When a fall in an ad's click rate is worth telling staff about.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

use DateTimeImmutable;

/**
 * The bounds of the click-rate warning, and the weeks it compares (#284).
 *
 * Whole Monday-to-Sunday UTC weeks, not "the last seven days": a window that
 * moved every day would be a new fact every day, so a warning set aside on
 * Tuesday would be back on Wednesday.
 *
 * Pure. The comparison itself is one SQL condition in
 * `Sales_Opportunity_Repository`, so the count and the rows cannot disagree.
 */
final class Click_Rate_Rules {

	/** Impressions needed in each week when staff have not chosen. */
	public const DEFAULT_MIN_IMPRESSIONS = 1000;

	/** The least evidence staff may ask for. */
	public const LOWEST_MIN_IMPRESSIONS = 100;

	/** The most. */
	public const HIGHEST_MIN_IMPRESSIONS = 1000000;

	/** Percent fall that raises a warning when staff have not chosen. */
	public const DEFAULT_FALL_PCT = 30;

	/** The smallest fall staff may ask about. */
	public const LOWEST_FALL_PCT = 10;

	/** The largest. */
	public const HIGHEST_FALL_PCT = 90;

	/**
	 * How far apart two rates must be before chance stops explaining it, times
	 * 10,000: 1.6449 squared, so a fall this big turns up less than one time in
	 * twenty when nothing changed.
	 *
	 * Needed beside the impressions, which do not measure evidence on their
	 * own: at a click rate of 0.3%, a thousand impressions is three clicks, and
	 * two the next week is a 33% "fall".
	 */
	public const CHANCE_Z_SQUARED = 27055;

	/**
	 * A stored minimum, clamped to the accepted range.
	 *
	 * @param mixed $value Stored or submitted value.
	 */
	public static function min_impressions( mixed $value ): int {
		return is_numeric( $value )
			? max( self::LOWEST_MIN_IMPRESSIONS, min( self::HIGHEST_MIN_IMPRESSIONS, (int) $value ) )
			: self::DEFAULT_MIN_IMPRESSIONS;
	}

	/**
	 * A stored fall, clamped to the accepted range.
	 *
	 * @param mixed $value Stored or submitted value.
	 */
	public static function fall_pct( mixed $value ): int {
		return is_numeric( $value )
			? max( self::LOWEST_FALL_PCT, min( self::HIGHEST_FALL_PCT, (int) $value ) )
			: self::DEFAULT_FALL_PCT;
	}

	/**
	 * How far a click rate fell, in whole percent rounded down.
	 *
	 * In integers, so a fall of exactly the staff's limit never reads as one
	 * percent less than the limit it was found on.
	 *
	 * @param int $before_clicks Clicks in the first week.
	 * @param int $before_shown  Impressions in the first week.
	 * @param int $after_clicks  Clicks in the second week.
	 * @param int $after_shown   Impressions in the second week.
	 */
	public static function fallen_by( int $before_clicks, int $before_shown, int $after_clicks, int $after_shown ): int {
		$before = $before_clicks * $after_shown;

		return $before > 0 ? max( 0, intdiv( 100 * ( $before - ( $after_clicks * $before_shown ) ), $before ) ) : 0;
	}

	/**
	 * The last two whole weeks whose counts are final.
	 *
	 * @param string $through Last reconciled UTC day, `Y-m-d`; '' when there is none.
	 * @return array{0: string, 1: string, 2: string}|null The first Monday, the second, and the Monday after both weeks.
	 */
	public static function weeks( string $through ): ?array {
		$day = Utc_Day::parse( $through );

		if ( ! $day instanceof DateTimeImmutable ) {
			return null;
		}

		// The Monday on or before the first day that is not final yet.
		$end = $day->modify( '+1 day' )->modify( 'monday this week' );

		return array(
			$end->modify( '-14 days' )->format( 'Y-m-d' ),
			$end->modify( '-7 days' )->format( 'Y-m-d' ),
			$end->format( 'Y-m-d' ),
		);
	}
}
