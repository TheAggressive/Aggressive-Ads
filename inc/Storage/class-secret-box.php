<?php
/**
 * Authenticated encryption for small secrets kept in the database.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Storage;

/**
 * Seals a short secret, such as a payment provider's API key, for storage in
 * an option, and opens it again.
 *
 * **The key is not in the database.** A read of the database alone — a leaked
 * dump, a SQL injection, a support copy — must not carry what decrypts the
 * secrets in it. The key is `AGGR_SECRETS_KEY` from `wp-config.php` when that
 * is defined (32 bytes, base64 or hex), and otherwise derived from the site's
 * own `SECURE_AUTH` key and salt, which live in `wp-config.php` too.
 *
 * **Rotating the salts makes stored secrets unreadable**, and that is
 * accepted here where Creative_Cipher refuses it: a secret can be entered
 * again, and an unreadable one is reported by name rather than failing as
 * something else. Defining `AGGR_SECRETS_KEY` removes the dependency.
 *
 * Each sealed value is bound to its purpose (the associated data), so a
 * ciphertext copied from one option to another does not open.
 *
 * Format: `aggr1:` · 8-byte key fingerprint · 24-byte nonce · ciphertext,
 * base64 after the prefix.
 */
final class Secret_Box {

	/** Optional wp-config.php constant holding the key. */
	public const KEY_CONSTANT = 'AGGR_SECRETS_KEY';

	/** Prefix of every sealed value; versioned, so a second format can coexist. */
	private const PREFIX = 'aggr1:';

	/** Bytes of the key digest kept as its fingerprint. */
	private const FINGERPRINT_BYTES = 8;

	/**
	 * Seals a secret for one purpose.
	 *
	 * @param string $plaintext The secret.
	 * @param string $purpose   What it is for; the same must be given to open it.
	 * @return string|null Null when AGGR_SECRETS_KEY is defined but is not a key.
	 */
	public function seal( string $plaintext, string $purpose ): ?string {
		$key = $this->key();

		if ( null === $key ) {
			return null;
		}

		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );

		$sealed = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $plaintext, $purpose, $nonce, $key );

		return self::PREFIX . base64_encode( self::fingerprint( $key ) . $nonce . $sealed ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary ciphertext stored as text.
	}

	/**
	 * Opens a sealed secret.
	 *
	 * @param string $sealed  What seal() returned.
	 * @param string $purpose The purpose it was sealed for.
	 * @return string|null The secret, or null when it was sealed with another
	 *                     key, for another purpose, or has been altered.
	 */
	public function open( string $sealed, string $purpose ): ?string {
		if ( ! str_starts_with( $sealed, self::PREFIX ) ) {
			return null;
		}

		$raw    = base64_decode( substr( $sealed, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Binary ciphertext stored as text.
		$header = self::FINGERPRINT_BYTES + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		$key    = $this->key();

		if ( null === $key || false === $raw || strlen( $raw ) <= $header || ! hash_equals( self::fingerprint( $key ), substr( $raw, 0, self::FINGERPRINT_BYTES ) ) ) {
			return null;
		}

		$nonce  = substr( $raw, self::FINGERPRINT_BYTES, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$opened = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $raw, $header ), $purpose, $nonce, $key );

		return false === $opened ? null : $opened;
	}

	/**
	 * Where the key comes from.
	 *
	 * @return string `constant`, `salts`, or `invalid` when AGGR_SECRETS_KEY is
	 *                defined but is not a 32-byte key. Never falls back to the
	 *                salts then: an operator who set the constant believes the
	 *                database and the salts no longer matter.
	 */
	public static function key_source(): string {
		if ( ! defined( self::KEY_CONSTANT ) ) {
			return 'salts';
		}

		return null === self::decode( (string) constant( self::KEY_CONSTANT ) ) ? 'invalid' : 'constant';
	}

	/** The 32-byte key, or null when the constant is defined but unusable. */
	private function key(): ?string {
		if ( defined( self::KEY_CONSTANT ) ) {
			return self::decode( (string) constant( self::KEY_CONSTANT ) );
		}

		return hash_hkdf( 'sha256', wp_salt( 'secure_auth' ), SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 'aggressive-ads secrets v1' );
	}

	/**
	 * A short digest naming the key, so a value sealed under another key is
	 * recognised as such.
	 *
	 * @param string $key Raw key.
	 */
	private static function fingerprint( string $key ): string {
		return substr( hash( 'sha256', 'aggr-secret-box' . $key, true ), 0, self::FINGERPRINT_BYTES );
	}

	/**
	 * A constant's key bytes, from base64 or hex.
	 *
	 * @param string $value The constant.
	 * @return string|null 32 raw bytes, or null when it is not a key.
	 */
	private static function decode( string $value ): ?string {
		$value = trim( $value );

		if ( 1 === preg_match( '/^[0-9a-f]{64}$/i', $value ) ) {
			return (string) hex2bin( $value );
		}

		$decoded = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding a configured key.

		return false !== $decoded && SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES === strlen( $decoded ) ? $decoded : null;
	}
}
