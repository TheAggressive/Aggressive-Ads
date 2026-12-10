<?php
/**
 * The Stripe secret key and webhook signing secret, stored sealed.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Billing;

use Aggressive\Ads\Storage\Secret_Box;

/**
 * Where the plugin's Stripe secrets come from, and what may be said about them.
 *
 * **Entered on the Settings screen, stored sealed.** An administrator pastes
 * them into Settings → Billing; they are sealed with Secret_Box, whose key is
 * not in the database, and kept in one option that is not autoloaded, so they
 * are in no request's object cache that does not ask for them.
 *
 * **Never read back.** Nothing returns a stored secret to a browser, a log or
 * the audit trail. What may be said about one is whether it is set, whether it
 * can still be opened, its mode and its last four characters.
 *
 * **A constant wins.** `AGGR_STRIPE_SECRET_KEY` and `AGGR_STRIPE_WEBHOOK_SECRET`
 * in `wp-config.php` replace the stored values, for hosts that keep secrets in
 * the environment; the screen then says where they come from and cannot
 * change them.
 *
 * Per site, like every billing record. Each value is sealed for its own
 * purpose on its own site, so one copied to another option or site does not
 * open.
 */
final class Stripe_Credentials {

	/** The option holding the sealed values. */
	public const OPTION = 'aggr_stripe_credentials';

	/** The secret (or restricted) API key. */
	public const SECRET_KEY = 'secret_key';

	/** The webhook endpoint's signing secret. */
	public const WEBHOOK_SECRET = 'webhook_secret';

	/** Constants that replace the stored values, by credential. */
	public const CONSTANTS = array(
		self::SECRET_KEY     => 'AGGR_STRIPE_SECRET_KEY',
		self::WEBHOOK_SECRET => 'AGGR_STRIPE_WEBHOOK_SECRET',
	);

	/**
	 * Constructor.
	 *
	 * @param Secret_Box $box Seals and opens the stored values.
	 */
	public function __construct( private readonly Secret_Box $box ) {
	}

	/**
	 * A credential's value, for the one request that sends it to Stripe.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 * @return string|null Null when it is not set or cannot be opened.
	 */
	public function get( string $which ): ?string {
		$constant = self::CONSTANTS[ $which ] ?? '';

		if ( '' !== $constant && defined( $constant ) ) {
			$value = trim( (string) constant( $constant ) );

			return '' === $value ? null : $value;
		}

		$sealed = $this->stored()[ $which ] ?? '';

		return '' === $sealed ? null : $this->box->open( $sealed, $this->purpose( $which ) );
	}

	/**
	 * What may be said about a credential.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 * @return array{set: bool, source: string, readable: bool, mode: string, last4: string}
	 */
	public function status( string $which ): array {
		$constant = self::CONSTANTS[ $which ] ?? '';
		$source   = '' !== $constant && defined( $constant ) ? 'constant' : '';
		$source   = '' === $source && '' !== ( $this->stored()[ $which ] ?? '' ) ? 'stored' : $source;
		$value    = '' === $source ? null : $this->get( $which );

		return array(
			'set'      => '' !== $source,
			'source'   => $source,
			'readable' => null !== $value,
			'mode'     => null === $value ? '' : self::mode( $value ),
			'last4'    => null === $value ? '' : substr( $value, -4 ),
		);
	}

	/**
	 * Stores a credential, sealed.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 * @param string $value The plaintext, already checked by problem().
	 * @return bool Whether it was stored.
	 */
	public function store( string $which, string $value ): bool {
		$sealed = $this->box->seal( $value, $this->purpose( $which ) );

		if ( null === $sealed ) {
			return false;
		}

		$stored           = $this->stored();
		$stored[ $which ] = $sealed;

		update_option( self::OPTION, $stored, false );

		return ( $this->stored()[ $which ] ?? '' ) === $sealed;
	}

	/**
	 * Removes a stored credential. A constant is untouched.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 */
	public function forget( string $which ): void {
		$stored = $this->stored();

		unset( $stored[ $which ] );

		if ( array() === $stored ) {
			delete_option( self::OPTION );

			return;
		}

		update_option( self::OPTION, $stored, false );
	}

	/**
	 * What is wrong with a value offered for a credential, if anything.
	 *
	 * Checked before anything is sent or stored, so a publishable key or a
	 * key pasted into the wrong field is named, not discovered at the first
	 * invoice.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 * @param string $value The value offered.
	 * @return string|null Problem code, or null when the value has the shape of
	 *                     that credential.
	 */
	public static function problem( string $which, string $value ): ?string {
		if ( self::SECRET_KEY === $which ) {
			if ( str_starts_with( $value, 'pk_' ) ) {
				return 'publishable_key';
			}

			return 1 === preg_match( '/^(sk|rk)_(test|live)_[A-Za-z0-9]{16,247}$/', $value ) ? null : 'not_a_secret_key';
		}

		if ( self::WEBHOOK_SECRET === $which ) {
			return 1 === preg_match( '/^whsec_[A-Za-z0-9+\/=]{16,250}$/', $value ) ? null : 'not_a_webhook_secret';
		}

		return 'unknown_credential';
	}

	/**
	 * Whether a key works on test or live data, from its prefix.
	 *
	 * @param string $key An API key or signing secret.
	 * @return string `test`, `live`, or '' when the value does not say.
	 */
	public static function mode( string $key ): string {
		return match ( 1 ) {
			preg_match( '/^(sk|rk)_test_/', $key ) => 'test',
			preg_match( '/^(sk|rk)_live_/', $key ) => 'live',
			default => '',
		};
	}

	/**
	 * The sealed values as stored.
	 *
	 * @return array<string, string>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? array_filter( $stored, 'is_string' ) : array();
	}

	/**
	 * What a credential is sealed for: which one, on which site.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 */
	private function purpose( string $which ): string {
		return 'stripe:' . $which . ':site:' . get_current_blog_id();
	}
}
