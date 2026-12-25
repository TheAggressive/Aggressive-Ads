<?php
/**
 * Which key the secret box uses.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Storage;

use Aggressive\Ads\Storage\Secret_Box;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * A configured key is used as given, and a bad one is never replaced.
 *
 * Each test defines `AGGR_SECRETS_KEY`, which cannot be undefined, so each
 * runs in its own process. WordPress is not loaded here, so any fallback to
 * the site's salts fails the test loudly rather than quietly working.
 */
final class SecretBoxKeyTest extends TestCase {

	/**
	 * A malformed key refuses to seal.
	 *
	 * Falling back to the salts would seal Stripe keys under a key the operator
	 * did not choose and thinks is not in use: rotating the configured key
	 * would then change nothing, and fixing the typo later would make every
	 * stored secret unreadable.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_malformed_configured_key_seals_nothing_and_says_so(): void {
		define( Secret_Box::KEY_CONSTANT, 'not-a-key' );

		$box = new Secret_Box();

		$this->assertSame( 'invalid', Secret_Box::key_source() );
		$this->assertNull( $box->seal( 'sk_test_value', 'purpose' ) );
		$this->assertNull( $box->open( 'aggr1:' . base64_encode( str_repeat( "\0", 64 ) ), 'purpose' ) );
	}

	/**
	 * A well-formed key is used, and only that key opens what it sealed.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_configured_key_seals_and_opens(): void {
		define( Secret_Box::KEY_CONSTANT, str_repeat( 'ab', 32 ) );

		$box    = new Secret_Box();
		$sealed = (string) $box->seal( 'sk_test_value', 'purpose' );

		$this->assertSame( 'constant', Secret_Box::key_source() );
		$this->assertSame( 'sk_test_value', $box->open( $sealed, 'purpose' ) );
		$this->assertNull( $box->open( $sealed, 'another purpose' ) );
	}
}
