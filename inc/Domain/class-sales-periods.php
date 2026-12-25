<?php
/**
 * The months the sales dashboard reports, in the site's own calendar.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Calendar months as Unix ranges, newest first.
 *
 * A publisher closes their books by their own month, so a month starts at
 * local midnight on the first, not at UTC midnight: a payment at 23:30 on the
 * 31st in New York belongs to that month, though UTC already calls it the 1st.
 *
 * Each month ends where the next begins, so the ranges tile with no gap and no
 * overlap, whatever the offset does in between. Where the clocks change at
 * midnight on the first and that midnight does not exist, PHP moves it to the
 * first hour that does, and both months agree on that instant.
 *
 * @phpstan-type Period array{key: string, from: int, to: int}
 */
final class Sales_Periods {

	/** Months shown when nobody has chosen. */
	public const MONTHS = 12;

	/**
	 * The current month and the ones before it.
	 *
	 * The current month runs to the start of the next, so it holds everything
	 * recorded in it so far.
	 *
	 * @param int          $now    Unix time.
	 * @param DateTimeZone $zone   The site's timezone.
	 * @param int          $months How many, at least one.
	 * @return list<Period> Newest first. `key` is `Y-m` in the site's calendar;
	 *                      `from` is inclusive and `to` exclusive.
	 */
	public static function months( int $now, DateTimeZone $zone, int $months = self::MONTHS ): array {
		$start = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone );
		$start = $start->setDate( (int) $start->format( 'Y' ), (int) $start->format( 'n' ), 1 )->setTime( 0, 0 );
		$next  = self::first_of_next( $start );

		$periods = array();
		$count   = max( 1, $months );

		for ( $i = 0; $i < $count; $i++ ) {
			$periods[] = array(
				'key'  => $start->format( 'Y-m' ),
				'from' => $start->getTimestamp(),
				'to'   => $next->getTimestamp(),
			);

			$next  = $start;
			$start = self::first_of_previous( $start );
		}

		return $periods;
	}

	/**
	 * The whole span the periods cover.
	 *
	 * @param array<int, mixed> $periods Newest first, as `months()` gives them.
	 * @phpstan-param list<Period> $periods
	 * @return array{from: int, to: int}
	 */
	public static function span( array $periods ): array {
		$last = $periods[ count( $periods ) - 1 ];

		return array(
			'from' => $last['from'],
			'to'   => $periods[0]['to'],
		);
	}

	/**
	 * Local midnight on the first of the following month.
	 *
	 * @param DateTimeImmutable $first Midnight on a first, in the site's zone.
	 */
	private static function first_of_next( DateTimeImmutable $first ): DateTimeImmutable {
		$year  = (int) $first->format( 'Y' );
		$month = (int) $first->format( 'n' );

		return 12 === $month
			? $first->setDate( $year + 1, 1, 1 )->setTime( 0, 0 )
			: $first->setDate( $year, $month + 1, 1 )->setTime( 0, 0 );
	}

	/**
	 * Local midnight on the first of the month before.
	 *
	 * @param DateTimeImmutable $first Midnight on a first, in the site's zone.
	 */
	private static function first_of_previous( DateTimeImmutable $first ): DateTimeImmutable {
		$year  = (int) $first->format( 'Y' );
		$month = (int) $first->format( 'n' );

		return 1 === $month
			? $first->setDate( $year - 1, 12, 1 )->setTime( 0, 0 )
			: $first->setDate( $year, $month - 1, 1 )->setTime( 0, 0 );
	}
}
