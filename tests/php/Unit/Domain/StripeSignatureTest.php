<?php
/**
 * Stripe's webhook signature.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Stripe_Signature;
use PHPUnit\Framework\TestCase;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;

/**
 * Genuine, wrong secret, stale, edited after signing, malformed, rolled.
 */
final class StripeSignatureTest extends TestCase {


	private const PAYLOAD = '{"id":"evt_1","type":"invoice.paid"}';

	private const NOW = 1765000000;

	public function test_a_request_signed_now_with_this_secret_is_genuine(): void {
		$this->assertTrue( Stripe_Signature::verify( Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ), self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ) );
	}

	public function test_another_secret_is_not(): void {
		$this->assertFalse( Stripe_Signature::verify( Stripe_Signature::header( self::PAYLOAD, 'whsec_other', self::NOW ), self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ) );
	}

	public function test_a_body_edited_after_signing_is_not(): void {
		$header = Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW );

		$this->assertFalse( Stripe_Signature::verify( $header, str_replace( 'invoice.paid', 'invoice.voided', self::PAYLOAD ), Fake_Stripe_Keys::signing_secret(), self::NOW ) );
	}

	public function test_a_signature_outside_the_tolerance_is_not(): void {
		$old = Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW - Stripe_Signature::TOLERANCE - 1 );

		$this->assertFalse( Stripe_Signature::verify( $old, self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ), 'A replayed request was accepted.' );
		$this->assertTrue( Stripe_Signature::verify( Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW - Stripe_Signature::TOLERANCE ), self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ) );
		$this->assertFalse( Stripe_Signature::verify( Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW + Stripe_Signature::TOLERANCE + 1 ), self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ) );
	}

	public function test_while_a_secret_is_rolled_either_signature_is_enough(): void {
		$current = Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW );
		$rolled  = 't=' . self::NOW . ',v1=' . hash_hmac( 'sha256', self::NOW . '.' . self::PAYLOAD, 'whsec_old' ) . ',' . substr( $current, strpos( $current, 'v1=' ) );

		$this->assertTrue( Stripe_Signature::verify( $rolled, self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ) );
	}

	public function test_a_header_that_does_not_parse_is_not_genuine(): void {
		foreach ( array( '', 'garbage', 't=,v1=', 'v1=' . str_repeat( 'a', 64 ), 't=' . self::NOW, 't=' . self::NOW . ',v0=' . hash_hmac( 'sha256', self::NOW . '.' . self::PAYLOAD, Fake_Stripe_Keys::signing_secret() ) ) as $header ) {
			$this->assertFalse( Stripe_Signature::verify( $header, self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ), $header );
		}

		$this->assertFalse( Stripe_Signature::verify( Stripe_Signature::header( self::PAYLOAD, Fake_Stripe_Keys::signing_secret(), self::NOW ), self::PAYLOAD, '', self::NOW ), 'An empty secret verified a signature.' );
	}

	/**
	 * With no secret, nobody can sign. Anyone can compute an HMAC under the
	 * empty key, so a site whose secret read back empty must refuse every
	 * request rather than accept one signed with nothing.
	 */
	public function test_a_request_signed_with_an_empty_secret_is_refused_when_the_secret_is_empty(): void {
		$this->assertFalse( Stripe_Signature::verify( Stripe_Signature::header( self::PAYLOAD, '', self::NOW ), self::PAYLOAD, '', self::NOW ) );
	}
}
