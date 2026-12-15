<?php
/**
 * Stripe credentials for tests.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests;

/**
 * Credentials with exactly the shape the plugin validates, and nothing else.
 *
 * Assembled at run time rather than written as literals, so the source never
 * holds a string that a secret scanner, or a reader, takes for a real key.
 * GitHub's secret scanning raised an alert on the literal these replaced.
 * Every test that needs a key takes it from here.
 */
final class Fake_Stripe_Keys {

	/**
	 * The secret key's body: what must never appear once the key is stored.
	 */
	public const SECRET_KEY_BODY = 'FakeSecretKeyForTestsOnly4242';

	/**
	 * The signing secret's body.
	 */
	public const SIGNING_SECRET_BODY = 'FakeSigningSecretForTestsOnly';

	/**
	 * A secret API key on test data.
	 *
	 * @return string
	 */
	public static function secret_key(): string {
		return implode( '_', array( 'sk', 'test', self::SECRET_KEY_BODY ) );
	}

	/**
	 * A webhook signing secret.
	 *
	 * @return string
	 */
	public static function signing_secret(): string {
		return implode( '_', array( 'whsec', self::SIGNING_SECRET_BODY ) );
	}
}
