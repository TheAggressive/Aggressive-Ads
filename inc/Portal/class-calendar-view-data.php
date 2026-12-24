<?php
/**
 * The days the advertiser's calendar marks sold out or limited.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Admin\Forecast_Data;
use Aggressive\Ads\Domain\Calendar_Marks;
use Aggressive\Ads\Domain\Daily_Figures;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;

/**
 * Per-package day marks for the schedule calendar.
 *
 * **Only marks leave here.** The advertiser sees that a day is sold out or
 * limited, never the forecast or the bookings behind it, as on the storefront
 * (`docs/platform-inventory-commerce-contract.md`).
 *
 * The figures are the scheduler's daily snapshot of the Outlook window, the
 * same per-day forecast staff book against, and every other campaign's
 * reservation plan on those days. Before today's snapshot has run, yesterday's
 * is used, as `Workflow\Package_Upgrades` does; one older than that is not a
 * basis for anything. The campaign being edited is left out of the bookings,
 * so the days it already holds do not read as taken from it.
 *
 * Anything that cannot be read marks nothing. A failed read is not a sold-out
 * day, and a placement without a per-day forecast is unknown, not full.
 */
final class Calendar_View_Data {

	/** The oldest snapshot used: yesterday's run, at worst a moment short of two days old. */
	private const FRESH = 2 * DAY_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Forecast_Repository    $forecasts    Stored per-day forecasts.
	 * @param Reservation_Repository $reservations Stored reservation plans.
	 * @param Forecast_Data          $outlook      The window the scheduler snapshots.
	 */
	public function __construct(
		private readonly Forecast_Repository $forecasts,
		private readonly Reservation_Repository $reservations,
		private readonly Forecast_Data $outlook
	) {
	}

	/**
	 * Each package's marked days.
	 *
	 * @param array<int|string, array<int, int>> $packages Key to the package's placements; the key comes back unchanged.
	 * @param int                                $campaign The campaign being scheduled, whose own bookings are left out, or zero.
	 * @return array<int|string, array<string, string>> Key to local day to `Domain\Calendar_Marks` mark; unmarked days absent.
	 */
	public function marks( array $packages, int $campaign ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', array_merge( array(), ...array_values( $packages ) ) ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$capacity = $this->capacity( $ids, time() );
		$days     = array_merge( array(), ...array_map( 'array_keys', array_values( $capacity ) ) );

		if ( array() === $days ) {
			return array();
		}

		$from      = min( $days );
		$to        = max( $days );
		$committed = $this->reservations->committed_days_by_placement( array_keys( $capacity ), Opportunity::PAGE, $from, $to, true, $campaign );

		if ( null === $committed ) {
			return array();
		}

		$zone  = wp_timezone();
		$local = self::local_days( $from, $to, $zone );
		$out   = array();

		foreach ( $packages as $key => $placements ) {
			$out[ $key ] = Calendar_Marks::for_package( array_map( 'intval', $placements ), $capacity, $committed, $local, $zone );
		}

		return $out;
	}

	/**
	 * Each placement's per-day forecast from the newest usable snapshot.
	 *
	 * @param array<int, int> $ids Placements.
	 * @param int             $now Unix time.
	 * @return array<int, array<string, int>> Placement to UTC day to forecast; placements without one absent.
	 */
	private function capacity( array $ids, int $now ): array {
		$window    = $this->outlook->default_window();
		$snapshots = $this->forecasts->latest_by_placement( $ids, Opportunity::PAGE, $window['from'], $window['to'] );
		$missing   = array_values( array_diff( $ids, array_keys( $snapshots ) ) );

		if ( array() !== $missing ) {
			$before     = array_map( static fn ( string $day ): string => gmdate( 'Y-m-d', (int) strtotime( $day . ' 00:00:00 UTC' ) - DAY_IN_SECONDS ), $window );
			$snapshots += $this->forecasts->latest_by_placement( $missing, Opportunity::PAGE, $before['from'], $before['to'] );
		}

		$out = array();

		foreach ( $snapshots as $placement => $snapshot ) {
			$made = strtotime( $snapshot['made_at'] . ' UTC' );

			if ( is_array( $snapshot['daily'] ) && false !== $made && $made <= $now && $made > $now - self::FRESH ) {
				$out[ (int) $placement ] = $snapshot['daily'];
			}
		}

		return $out;
	}

	/**
	 * The local days that touch a UTC window, so every one of them can be judged.
	 *
	 * @param string        $from First UTC day.
	 * @param string        $to   Last UTC day.
	 * @param \DateTimeZone $zone The site's zone.
	 * @return array<int, string>
	 */
	private static function local_days( string $from, string $to, \DateTimeZone $zone ): array {
		$first = ( new \DateTimeImmutable( $from . ' 00:00:00', new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$last  = ( new \DateTimeImmutable( $to . ' 23:59:59', new \DateTimeZone( 'UTC' ) ) )->setTimezone( $zone )->format( 'Y-m-d' );

		return Daily_Figures::days( $first, $last ) ?? array();
	}
}
