<?php
/**
 * A whole number for each day of a window, and how it is stored.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Per-day figures over a UTC window: a forecast broken down by day, or a
 * reservation's plan.
 *
 * Both are stored beside the total they break down, as one integer per day in
 * window order, and both are trusted only while they still describe that row:
 * one non-negative figure per day, adding up to the total. A stored list that
 * fails either test — a truncated write, a row edited without its breakdown —
 * reads as null, and each caller decides what an unknown breakdown means for
 * it. Nothing here guesses one.
 */
final class Daily_Figures {

	/** The longest window broken down by day, the forecast's own limit. */
	public const MAX_DAYS = Supply_Forecast::MAX_WINDOW_DAYS;

	/**
	 * Every UTC day of a window, or null when it is not one that can be
	 * broken down: reversed, unparseable, or longer than {@see self::MAX_DAYS}.
	 *
	 * @param string $from First day, `Y-m-d`.
	 * @param string $to   Last day, `Y-m-d`.
	 * @return list<string>|null
	 */
	public static function days( string $from, string $to ): ?array {
		if ( ! Utc_Day::is_window( $from, $to ) ) {
			return null;
		}

		try {
			return Supply_Forecast::days_in_window( $from, $to );
		} catch ( \InvalidArgumentException ) {
			return null;
		}
	}

	/**
	 * Whether figures are one whole, non-negative number per day, keyed by
	 * the days in order, adding up to the total.
	 *
	 * @param mixed              $figures Candidate figures.
	 * @param array<int, string> $days    The window's days.
	 * @param int                $total   What they must add up to.
	 */
	public static function describes( mixed $figures, array $days, int $total ): bool {
		return is_array( $figures )
			&& array() !== $figures
			&& array_keys( $figures ) === $days
			&& array_filter( $figures, 'is_int' ) === $figures
			&& min( $figures ) >= 0
			&& array_sum( $figures ) === $total;
	}

	/**
	 * The stored form: the figures in day order.
	 *
	 * @param array<string, int> $figures Day to figure.
	 */
	public static function encode( array $figures ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-domain list of integers; this layer cannot depend on WordPress.
		return (string) json_encode( array_values( $figures ) );
	}

	/**
	 * Stored figures, or null when they do not describe this window and total.
	 *
	 * @param string             $stored The stored form.
	 * @param array<int, string> $days   The window's days.
	 * @param int                $total  What they must add up to.
	 * @return array<string, int>|null
	 */
	public static function decode( string $stored, array $days, int $total ): ?array {
		$figures = json_decode( $stored, true );

		if ( ! is_array( $figures ) || ! array_is_list( $figures ) || count( $figures ) !== count( $days ) ) {
			return null;
		}

		$figures = array_combine( $days, $figures );

		return self::describes( $figures, $days, $total ) ? $figures : null;
	}
}
