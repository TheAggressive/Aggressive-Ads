<?php
/**
 * When an organization pays: before its campaigns run, or on invoice.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * The two terms P19 supports, decided in its definition.
 *
 * **Prepay** is the default: an approved campaign does not go live until its
 * invoice is paid. **Invoice** terms are granted by staff to an organization
 * they trust: its campaigns go live on approval and are invoiced, due in
 * `net_days`. Pure: no WordPress.
 */
final class Billing_Terms {

	public const PREPAY  = 'prepay';
	public const INVOICE = 'invoice';

	/** Every term. */
	public const ALL = array( self::PREPAY, self::INVOICE );

	/** The longest invoice term offered. */
	public const MAX_NET_DAYS = 90;

	/**
	 * Why these terms cannot be stored, or an empty list when they can.
	 *
	 * Prepay has no net days; invoice terms have between 1 and `MAX_NET_DAYS`.
	 *
	 * @param string $terms    One of `ALL`.
	 * @param int    $net_days Days until an invoice is due.
	 * @return array<int, string>
	 */
	public static function problems( string $terms, int $net_days ): array {
		if ( ! in_array( $terms, self::ALL, true ) ) {
			return array( 'unknown_terms' );
		}

		if ( self::PREPAY === $terms && 0 !== $net_days ) {
			return array( 'prepay_has_no_net_days' );
		}

		if ( self::INVOICE === $terms && ( $net_days < 1 || $net_days > self::MAX_NET_DAYS ) ) {
			return array( 'net_days_out_of_range' );
		}

		return array();
	}
}
