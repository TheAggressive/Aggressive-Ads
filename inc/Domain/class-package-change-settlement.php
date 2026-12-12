<?php
/**
 * What a package change on a running campaign costs or gives back.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * The value of the new package still to run, less the value of the old one
 * not yet used, each measured on its own flight.
 *
 * A fixed-length package sets the flight's end from its start, so a change of
 * package can also change the end date: the old price is prorated on the old
 * flight and the new price on the new one. Both prices are the ones the
 * advertiser was shown when the change was proposed. A flight not yet begun,
 * or with no end, counts in full; one already ended counts for nothing.
 * Integer arithmetic throughout, each part rounded half up to the minor unit,
 * so the same inputs always give the same amount.
 */
final class Package_Change_Settlement {

	/** An upgrade: the difference is invoiced. */
	public const CHARGE = 'charge';

	/** A downgrade: the difference is given back as account credit. */
	public const CREDIT = 'credit';

	/**
	 * The settlement, or null when there is nothing to settle.
	 *
	 * @param int $from     The price the campaign was sold at, minor units.
	 * @param int $to       The new package's price, minor units.
	 * @param int $start    Flight start, Unix seconds (0 when open). A package
	 *                      change never moves it.
	 * @param int $from_end The flight's end before the change (0 when open).
	 * @param int $to_end   Its end after the change (0 when open).
	 * @param int $now      When the change is approved.
	 * @return array{kind: string, amount: int, difference: int}|null `amount`
	 *         is what is charged or credited; `difference` the full price gap.
	 */
	public static function of( int $from, int $to, int $start, int $from_end, int $to_end, int $now ): ?array {
		if ( $from < 0 || $to < 0 || $from === $to ) {
			return null;
		}

		$net = self::unused( $to, $start, $to_end, $now ) - self::unused( $from, $start, $from_end, $now );

		if ( 0 === $net ) {
			return null;
		}

		return array(
			'kind'       => $net > 0 ? self::CHARGE : self::CREDIT,
			'amount'     => abs( $net ),
			'difference' => abs( $to - $from ),
		);
	}

	/**
	 * What of a price is still to run at `$now`, rounded half up.
	 *
	 * @param int $price Minor units.
	 * @param int $start Flight start (0 when open).
	 * @param int $end   Flight end (0 when open).
	 * @param int $now   When.
	 */
	private static function unused( int $price, int $start, int $end, int $now ): int {
		// Not begun, or no known window: all of it.
		if ( $start <= 0 || $end <= $start || $now <= $start ) {
			return $price;
		}

		if ( $now >= $end ) {
			return 0;
		}

		$total = $end - $start;

		return intdiv( $price * ( $end - $now ) + intdiv( $total, 2 ), $total );
	}
}
