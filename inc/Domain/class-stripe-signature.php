<?php
/**
 * Stripe's webhook signature, as a pure rule.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Whether a webhook request was signed by Stripe with this endpoint's secret.
 *
 * Stripe signs `{timestamp}.{raw body}` with HMAC-SHA256 and sends
 * `Stripe-Signature: t=…,v1=…[,v1=…]` — more than one `v1` while a secret is
 * being rolled. A request is genuine when any `v1` matches, compared in
 * constant time, and its timestamp is within the tolerance of now, so a
 * captured request cannot be replayed later. Anything else, including a
 * header that does not parse, is not genuine.
 */
final class Stripe_Signature {

	/** Seconds either side of now a signature's timestamp may be. */
	public const TOLERANCE = 300;

	/**
	 * Whether the request is genuine.
	 *
	 * @param string $header  The Stripe-Signature header.
	 * @param string $payload The raw request body, exactly as received.
	 * @param string $secret  The endpoint's signing secret (whsec_…).
	 * @param int    $now     Unix seconds.
	 */
	public static function verify( string $header, string $payload, string $secret, int $now ): bool {
		if ( '' === $secret || '' === $header ) {
			return false;
		}

		$timestamp  = 0;
		$signatures = array();

		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );

			if ( 2 !== count( $pair ) ) {
				continue;
			}

			if ( 't' === $pair[0] && 1 === preg_match( '/^\d{1,12}$/', $pair[1] ) ) {
				$timestamp = (int) $pair[1];
			} elseif ( 'v1' === $pair[0] && 1 === preg_match( '/^[0-9a-f]{64}$/', $pair[1] ) ) {
				$signatures[] = $pair[1];
			}
		}

		if ( 0 === $timestamp || array() === $signatures || abs( $now - $timestamp ) > self::TOLERANCE ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );

		foreach ( $signatures as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The header Stripe would send for a payload, for tests and fixtures.
	 *
	 * @param string $payload Raw body.
	 * @param string $secret  Signing secret.
	 * @param int    $time    Unix seconds.
	 */
	public static function header( string $payload, string $secret, int $time ): string {
		return 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $payload, $secret );
	}
}
