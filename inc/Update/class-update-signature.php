<?php
/**
 * Ed25519 authenticity check for update packages.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Update;

/**
 * Who published a release, not only whether its bytes arrived intact.
 *
 * The SHA-256 sidecar travels in the same GitHub release as the ZIP, so it
 * proves the download was not corrupted and nothing more: whoever can publish
 * a release can publish a matching checksum. The signature is made in the
 * release job with a key held only in the `production` environment's secrets,
 * and verified here against the public half pinned in this file. A token that
 * can upload release assets, or a release edited by hand, cannot produce one.
 *
 * What is signed is a statement, not the ZIP: the package name, the version and
 * the ZIP's SHA-256. Binding the version means a signed older package cannot be
 * re-published under a newer tag to roll a site back to a known flaw.
 *
 * `bin/release/sign-package.mjs` writes the same statement. A shared test
 * vector in both suites keeps the two in agreement.
 *
 * Pure: no WordPress calls, so the unit suite can prove it.
 */
final class Update_Signature {

	/**
	 * Base64 Ed25519 public key that release signatures must verify against.
	 *
	 * Written by `bin/release/signing-key.mjs` when the key pair is generated;
	 * the private half is the `AGGR_UPDATE_SIGNING_KEY` secret on the
	 * `production` environment. Rotating the key means shipping a release
	 * signed with the old key that carries the new public key here.
	 */
	public const PUBLIC_KEY = 'b3GWFdg8B/0gSp2Xp/nTygxHx7dKxZKHTnfnTlsFZG0=';

	/** Domain separation for the signed statement. Changing it is a new format. */
	public const CONTEXT = 'aggressive-ads-update-v1';

	/** Release asset filename suffix for the signature. */
	public const SUFFIX = '.sig';

	/**
	 * The exact bytes the release job signs.
	 *
	 * @param string $version  Strict semantic version, without the `v`.
	 * @param string $checksum Lowercase hex SHA-256 of the ZIP.
	 */
	public static function statement( string $version, string $checksum ): string {
		return self::CONTEXT . "\naggressive-ads\n" . $version . "\n" . strtolower( $checksum ) . "\n";
	}

	/**
	 * Whether a signature asset authenticates this version and checksum.
	 *
	 * @param string $signature  Signature asset body: base64 of 64 bytes.
	 * @param string $version    Version the release claims.
	 * @param string $checksum   SHA-256 the release claims.
	 * @param string $public_key Base64 public key; the pinned key by default.
	 */
	public static function verify( string $signature, string $version, string $checksum, string $public_key = self::PUBLIC_KEY ): bool {
		if (
			1 !== preg_match( '/^\d+\.\d+\.\d+$/', $version )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/i', $checksum )
			|| ! function_exists( 'sodium_crypto_sign_verify_detached' )
		) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a published signature and a pinned public key, strictly.
		$raw_signature = base64_decode( trim( $signature ), true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See above.
		$raw_key = base64_decode( $public_key, true );

		if (
			! is_string( $raw_signature )
			|| ! is_string( $raw_key )
			|| SODIUM_CRYPTO_SIGN_BYTES !== strlen( $raw_signature )
			|| SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $raw_key )
		) {
			return false;
		}

		try {
			return sodium_crypto_sign_verify_detached( $raw_signature, self::statement( $version, $checksum ), $raw_key );
		} catch ( \SodiumException ) {
			return false;
		}
	}
}
