<?php
/**
 * What counts as an ad having been seen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * The threshold a fill tells the browser to apply, and the range it may take.
 *
 * The numbers are the IAB display standard — half the pixels for one continuous
 * second — and they are server-owned: `for_client()` sends them with each fill,
 * and `viewability.js` reports a view only once they have been held. A view is
 * client-attested either way (see the beacon controller); owning the numbers
 * keeps every slot on the site measured against the same definition.
 */
final class Viewability_Rules {

	/** Half the creative's pixels, the IAB display standard. */
	public const DEFAULT_RATIO_PERCENT = 50;

	/** One continuous second, likewise. */
	public const DEFAULT_DWELL_MS = 1000;

	/**
	 * A threshold below this cannot mean anything: a single pixel scrolling
	 * past would qualify, and the number would measure page traffic.
	 */
	public const MIN_RATIO_PERCENT = 1;
	public const MAX_RATIO_PERCENT = 100;

	/**
	 * Nothing shorter than a rendered frame, and nothing longer than a visit.
	 *
	 * Thirty seconds is already far beyond any standard; the ceiling exists so
	 * a typo cannot configure a threshold no impression will ever reach and
	 * leave viewability silently at zero.
	 */
	public const MIN_DWELL_MS = 100;
	public const MAX_DWELL_MS = 30000;

	/**
	 * Clamps a configured percentage into the range the client can honour.
	 *
	 * Clamped rather than refused because this arrives from settings that have
	 * already been saved; a stored value outside the range must still produce a
	 * working threshold rather than disabling measurement.
	 *
	 * @param mixed $value Configured percentage.
	 * @return int
	 */
	public static function ratio_percent( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_RATIO_PERCENT;
		}

		return max( self::MIN_RATIO_PERCENT, min( self::MAX_RATIO_PERCENT, (int) $value ) );
	}

	/**
	 * Clamps a configured dwell time the same way.
	 *
	 * @param mixed $value Configured milliseconds.
	 * @return int
	 */
	public static function dwell_ms( mixed $value ): int {
		if ( ! is_numeric( $value ) ) {
			return self::DEFAULT_DWELL_MS;
		}

		return max( self::MIN_DWELL_MS, min( self::MAX_DWELL_MS, (int) $value ) );
	}

	/**
	 * The threshold as the client receives it.
	 *
	 * `ratio` is the 0-1 fraction `IntersectionObserver` takes, so the browser
	 * never converts a percentage and cannot round it differently than the
	 * server would.
	 *
	 * @param mixed $ratio_setting Configured percentage.
	 * @param mixed $dwell_setting Configured milliseconds.
	 * @return array{ratio: float, dwell_ms: int}
	 */
	public static function for_client( mixed $ratio_setting, mixed $dwell_setting ): array {
		return array(
			// Cast, because `100 / 100` is an int in PHP and the client is
			// promised a float.
			'ratio'    => (float) ( self::ratio_percent( $ratio_setting ) / 100 ),
			'dwell_ms' => self::dwell_ms( $dwell_setting ),
		);
	}
}
