<?php
/**
 * The form of a code that stands for money already paid.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Sixteen characters carrying 80 random bits, read out or typed by people.
 *
 * Crockford's alphabet: no I, L, O or U, and the letters people mistake for a
 * digit are read as that digit. Whoever holds the code holds the payment, so
 * only its hash is stored. The hash is not salted or slow because there is
 * nothing to guess: 80 random bits are not a password.
 *
 * See [codes](../../docs/platform-codes.md#prepaid-codes).
 */
final class Prepaid_Code {

	/** Random bytes a code is made from. */
	public const BYTES = 10;

	private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	private const LENGTH = 16;

	/**
	 * The code random bytes make, without separators.
	 *
	 * @param string $bytes Exactly `BYTES` random bytes.
	 * @return string
	 */
	public static function from_bytes( string $bytes ): string {
		$bits = '';

		foreach ( str_split( $bytes ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}

		return implode( '', array_map( static fn ( string $five ): string => self::ALPHABET[ (int) bindec( $five ) ], str_split( $bits, 5 ) ) );
	}

	/**
	 * The code as it is given out: four groups of four.
	 *
	 * @param string $code Code without separators.
	 * @return string
	 */
	public static function display( string $code ): string {
		return implode( '-', str_split( $code, 4 ) );
	}

	/**
	 * What staff see afterwards, which is too little to use.
	 *
	 * An asterisk can never be typed as part of a code, so this is never
	 * mistaken for one.
	 *
	 * @param string $code Code without separators.
	 * @return string
	 */
	public static function masked( string $code ): string {
		return '****-' . substr( $code, -4 );
	}

	/**
	 * A typed code without separators, or empty when it cannot be one.
	 *
	 * @param string $typed What was typed.
	 * @return string
	 */
	public static function normalize( string $typed ): string {
		$code = strtr( strtoupper( (string) preg_replace( '/[\s-]+/', '', $typed ) ), 'OIL', '011' );

		return self::LENGTH === strlen( $code ) && strspn( $code, self::ALPHABET ) === self::LENGTH ? $code : '';
	}

	/**
	 * What is stored and looked up.
	 *
	 * @param string $code Code without separators.
	 * @return string
	 */
	public static function hash( string $code ): string {
		return hash( 'sha256', $code );
	}
}
