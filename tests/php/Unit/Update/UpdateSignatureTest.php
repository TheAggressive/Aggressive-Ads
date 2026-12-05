<?php
/**
 * Update package signature verification.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Update;

use Aggressive\Ads\Update\Update_Signature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only the pinned key, over this version and this checksum, authenticates a release.
 */
final class UpdateSignatureTest extends TestCase {

	/**
	 * Shared with bin/release/update-signature.test.mjs: the release job's
	 * signer must produce exactly what this verifier accepts.
	 */
	private const VECTOR_KEY       = 'A6EHv/POEL4dcN0Y50vAmWfk1jCbpQ1fHdyGZBJVMbg=';
	private const VECTOR_SIGNATURE = 't/bGJ9oSCrXjvvB1DP/zQTxqeiebvEn++bBkHeiRVhRrxeEgL1KUMH7HW+zfTs5qcl1/YSaC3e4MQ9fsNiUjAA==';

	/**
	 * The release job's signature verifies here.
	 */
	public function test_the_release_signers_vector_verifies(): void {
		$this->assertTrue( Update_Signature::verify( self::VECTOR_SIGNATURE . "\n", '1.4.0', str_repeat( 'A', 64 ), self::VECTOR_KEY ) );
	}

	/**
	 * The vector's key is the one derived from its seed, so the vector is not
	 * merely self-consistent.
	 */
	public function test_the_vector_key_derives_from_its_seed(): void {
		$pair = sodium_crypto_sign_seed_keypair( implode( '', array_map( 'chr', range( 0, 31 ) ) ) );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Comparing a test key.
		$this->assertSame( self::VECTOR_KEY, base64_encode( sodium_crypto_sign_publickey( $pair ) ) );
	}

	/**
	 * A signed older package cannot be re-published as a newer version, and a
	 * signature over one checksum does not vouch for other bytes.
	 */
	public function test_a_signature_is_bound_to_its_version_and_checksum(): void {
		$this->assertFalse( Update_Signature::verify( self::VECTOR_SIGNATURE, '1.4.1', str_repeat( 'a', 64 ), self::VECTOR_KEY ) );
		$this->assertFalse( Update_Signature::verify( self::VECTOR_SIGNATURE, '1.4.0', str_repeat( 'b', 64 ), self::VECTOR_KEY ) );
	}

	/**
	 * Only the pinned key counts, and malformed input is a refusal, not an error.
	 *
	 * @param string $signature  Signature body.
	 * @param string $version    Version.
	 * @param string $public_key Key.
	 */
	#[DataProvider( 'data_refused' )]
	public function test_refuses( string $signature, string $version, string $public_key ): void {
		$this->assertFalse( Update_Signature::verify( $signature, $version, str_repeat( 'a', 64 ), $public_key ) );
	}

	/**
	 * Refused inputs.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function data_refused(): array {
		$other = sodium_crypto_sign_keypair();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Building a test key.
		$other_key = base64_encode( sodium_crypto_sign_publickey( $other ) );

		return array(
			'another key'         => array( self::VECTOR_SIGNATURE, '1.4.0', $other_key ),
			'no key pinned'       => array( self::VECTOR_SIGNATURE, '1.4.0', '' ),
			'truncated signature' => array( substr( self::VECTOR_SIGNATURE, 0, 40 ), '1.4.0', self::VECTOR_KEY ),
			'not base64'          => array( '!!!', '1.4.0', self::VECTOR_KEY ),
			'tagged version'      => array( self::VECTOR_SIGNATURE, 'v1.4.0', self::VECTOR_KEY ),
		);
	}

	/**
	 * The shipped plugin pins a usable key. An empty or malformed constant
	 * would make every future update invisible.
	 */
	public function test_the_shipped_key_is_a_usable_ed25519_key(): void {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Inspecting the pinned key.
		$raw = base64_decode( Update_Signature::PUBLIC_KEY, true );

		$this->assertIsString( $raw );
		$this->assertSame( SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen( $raw ) );
	}
}
