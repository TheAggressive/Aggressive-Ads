<?php
/**
 * Which days of the advertiser's calendar a package is short on.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Sold out and limited days for a package, from per-day forecasts and
 * reservation plans.
 *
 * **A mark is a fact about stored figures, never an estimate of one.** A
 * placement is full on a day when that day's stored forecast has no room left
 * after the plans already booked against it. A placement or day with no
 * forecast is unknown, and unknown marks nothing: a made-up "sold out" day is
 * worse than an unmarked one.
 *
 * - **Sold out** — every placement in the package is full. Nothing it sells
 *   can run that day.
 * - **Limited** — some placements are full and the rest are not known to be.
 *   Part of what it sells cannot run that day.
 *
 * **Days are the site's, figures are UTC's.** The calendar shows local days,
 * and a campaign that starts or ends on one books every UTC day that local day
 * touches, so a local day is judged on all of them: full if any of them is,
 * known only if every one of them is. A local day spans one UTC day or two,
 * and on a daylight-saving change it is 23 or 25 hours long, which
 * {@see self::utc_days()} reads from the zone rather than assuming 24 — even
 * where the change happens at midnight and the day starts at 01:00.
 */
final class Calendar_Marks {

	/** Some of the package's placements are full. */
	public const LIMITED = 'limited';

	/** All of them are. */
	public const SOLD = 'sold';

	/**
	 * The UTC days a site-local day touches, in order.
	 *
	 * @param string        $local_day `Y-m-d` in the site's zone.
	 * @param \DateTimeZone $zone      The site's zone.
	 * @return array<int, string> One or two days; empty when `$local_day` is not a date.
	 */
	public static function utc_days( string $local_day, \DateTimeZone $zone ): array {
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $local_day, $zone );

		if ( false === $start || $start->format( 'Y-m-d' ) !== $local_day ) {
			return array();
		}

		/*
		 * The next local midnight, built from its date rather than by adding a
		 * day: where the clocks change at midnight, this day's midnight does
		 * not exist, the start lands at 01:00, and a day added to that would
		 * run an hour into tomorrow.
		 */
		$next = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start->modify( '+1 day' )->format( 'Y-m-d' ), $zone );

		if ( false === $next ) {
			return array();
		}

		$first = gmdate( 'Y-m-d', $start->getTimestamp() );
		$last  = gmdate( 'Y-m-d', $next->getTimestamp() - 1 );

		return $first === $last ? array( $first ) : array( $first, $last );
	}

	/**
	 * Whether one placement is full on a local day.
	 *
	 * @param array<int, string> $utc_days  The UTC days the local day touches.
	 * @param array<string, int> $capacity  UTC day to its stored forecast; a day absent is unforecast.
	 * @param array<string, int> $committed UTC day to what other bookings plan for it.
	 * @return bool|null Null when it is not full on any day and some day is unforecast.
	 */
	public static function full( array $utc_days, array $capacity, array $committed ): ?bool {
		$known = array() !== $utc_days;

		foreach ( $utc_days as $day ) {
			if ( ! isset( $capacity[ $day ] ) ) {
				$known = false;
				continue;
			}

			if ( ! Availability::bookable( Availability::decide( $capacity[ $day ], (int) ( $committed[ $day ] ?? 0 ), 1 )['verdict'] ) ) {
				return true;
			}
		}

		return $known ? false : null;
	}

	/**
	 * A package's mark from each of its placements' answers.
	 *
	 * @param array<int, bool|null> $full One answer per placement, from {@see self::full()}.
	 * @return string|null A class constant, or null for no mark.
	 */
	public static function mark( array $full ): ?string {
		$count = count( array_filter( $full, static fn ( ?bool $answer ): bool => true === $answer ) );

		if ( 0 === $count ) {
			return null;
		}

		return count( $full ) === $count ? self::SOLD : self::LIMITED;
	}

	/**
	 * Every marked local day for one package.
	 *
	 * @param array<int, int>                $placements The package's placements.
	 * @param array<int, array<string, int>> $capacity   Placement to UTC day to forecast; a placement absent is unforecast.
	 * @param array<int, array<string, int>> $committed  Placement to UTC day to what other bookings plan.
	 * @param array<int, string>             $local_days The local days to judge.
	 * @param \DateTimeZone                  $zone       The site's zone.
	 * @return array<string, string> Local day to its mark; unmarked days are absent.
	 */
	public static function for_package( array $placements, array $capacity, array $committed, array $local_days, \DateTimeZone $zone ): array {
		$marks = array();

		if ( array() === $placements ) {
			return $marks;
		}

		foreach ( $local_days as $local_day ) {
			$days    = self::utc_days( $local_day, $zone );
			$answers = array();

			foreach ( $placements as $placement ) {
				$answers[] = self::full( $days, $capacity[ $placement ] ?? array(), $committed[ $placement ] ?? array() );
			}

			$mark = self::mark( $answers );

			if ( null !== $mark ) {
				$marks[ $local_day ] = $mark;
			}
		}

		return $marks;
	}
}
