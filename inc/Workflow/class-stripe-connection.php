<?php
/**
 * Connecting the site to a Stripe account.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Storage\Secret_Box;
use WP_Error;

/**
 * Saves and removes the Stripe keys, for those allowed to.
 *
 * **A key is checked with Stripe before it is stored**, by listing one
 * customer: a mistyped, rolled or under-permissioned key is refused at the
 * screen rather than discovered when the first invoice fails. A signing
 * secret has nothing to check it against until an event arrives, so only its
 * shape is checked.
 *
 * **On a multisite network only a super admin may change them.** A site
 * administrator holds `aggr_manage_billing` for their site; that does not make
 * them trusted with whichever Stripe account the network's owner pays into.
 *
 * Audited without the key: which credential changed and its mode.
 */
final class Stripe_Connection {

	/**
	 * Constructor.
	 *
	 * @param Stripe_Credentials $credentials The stored keys.
	 * @param Stripe_Client      $client      Stripe's API.
	 * @param Audit_Repository   $audit       Audit persistence.
	 * @param Secret_Box         $box         Whether stored keys survive a change of salts.
	 */
	public function __construct(
		private readonly Stripe_Credentials $credentials,
		private readonly Stripe_Client $client,
		private readonly Audit_Repository $audit,
		private readonly Secret_Box $box
	) {
	}

	/** Whether the current user may change the keys. */
	public static function may_change(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING ) && ( ! is_multisite() || current_user_can( 'manage_network_options' ) );
	}

	/**
	 * What the screen may show: per credential whether it is set, where from,
	 * its mode and last four characters; never the key.
	 *
	 * @return array{secret_key: array{set: bool, source: string, readable: bool, mode: string, last4: string}, webhook_secret: array{set: bool, source: string, readable: bool, mode: string, last4: string}, encryption: string, recoverable: bool, may_change: bool}
	 */
	public function status(): array {
		return array(
			Stripe_Credentials::SECRET_KEY     => $this->credentials->status( Stripe_Credentials::SECRET_KEY ),
			Stripe_Credentials::WEBHOOK_SECRET => $this->credentials->status( Stripe_Credentials::WEBHOOK_SECRET ),
			'encryption'                       => Secret_Box::key_source(),
			// Whether a change of the site's salts would cost nothing.
			'recoverable'                      => $this->box->recoverable(),
			'may_change'                       => self::may_change(),
		);
	}

	/**
	 * Stores the credentials given; one left empty is kept as it is.
	 *
	 * @param array<string, string> $given Plaintext by credential name.
	 * @return array<string, mixed>|WP_Error The new status.
	 */
	public function save( array $given ): array|WP_Error {
		if ( ! self::may_change() ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to change the Stripe keys.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$given = array_filter(
			array_map( 'trim', array_intersect_key( $given, Stripe_Credentials::CONSTANTS ) ),
			static fn ( string $value ): bool => '' !== $value
		);

		if ( array() === $given ) {
			return new WP_Error( 'aggr_stripe_nothing_given', __( 'Enter a secret key, a signing secret, or both.', 'aggressive-ads' ), array( 'status' => 400 ) );
		}

		foreach ( $given as $which => $value ) {
			if ( Stripe_Credentials::is_configured( $which ) ) {
				return new WP_Error( 'aggr_stripe_set_in_config', __( 'This key is set in the server configuration, so it is changed there, not here.', 'aggressive-ads' ), array( 'status' => 409 ) );
			}

			$problem = Stripe_Credentials::problem( $which, $value );

			if ( null !== $problem ) {
				return new WP_Error( 'aggr_stripe_key_invalid', self::problem_message( $problem ), array( 'status' => 422 ) );
			}
		}

		if ( 'invalid' === Secret_Box::key_source() ) {
			return new WP_Error( 'aggr_secrets_key_invalid', __( 'AGGR_SECRETS_KEY in wp-config.php is not a 32-byte key, so nothing can be stored securely. Fix or remove it, then try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
		}

		if ( isset( $given[ Stripe_Credentials::SECRET_KEY ] ) ) {
			$checked = $this->client->request( 'GET', 'customers', array( 'limit' => 1 ), '', $given[ Stripe_Credentials::SECRET_KEY ] );

			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}

		foreach ( $given as $which => $value ) {
			if ( ! $this->credentials->store( $which, $value ) ) {
				return new WP_Error( 'aggr_stripe_not_saved', __( 'The Stripe keys could not be saved. Try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
			}
		}

		$this->record(
			'billing.stripe_keys_saved',
			'Stripe credentials were saved.',
			array(
				'credentials' => array_keys( $given ),
				'mode'        => Stripe_Credentials::mode( $given[ Stripe_Credentials::SECRET_KEY ] ?? '' ),
			)
		);

		return $this->status();
	}

	/**
	 * Removes a stored credential.
	 *
	 * @param string $which SECRET_KEY or WEBHOOK_SECRET.
	 * @return array<string, mixed>|WP_Error The new status.
	 */
	public function remove( string $which ): array|WP_Error {
		if ( ! self::may_change() ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to change the Stripe keys.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		if ( ! isset( Stripe_Credentials::CONSTANTS[ $which ] ) ) {
			return new WP_Error( 'aggr_stripe_key_invalid', self::problem_message( 'unknown_credential' ), array( 'status' => 400 ) );
		}

		if ( Stripe_Credentials::is_configured( $which ) ) {
			return new WP_Error( 'aggr_stripe_set_in_config', __( 'This key is set in the server configuration, so it is changed there, not here.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$this->credentials->forget( $which );
		$this->record( 'billing.stripe_key_removed', 'A Stripe credential was removed.', array( 'credentials' => array( $which ) ) );

		return $this->status();
	}

	/**
	 * A problem code as a sentence.
	 *
	 * @param string $problem Stripe_Credentials::problem() code.
	 */
	private static function problem_message( string $problem ): string {
		return match ( $problem ) {
			'publishable_key'      => __( 'That is a publishable key (pk_…). Enter the secret key (sk_…) or a restricted key (rk_…).', 'aggressive-ads' ),
			'not_a_secret_key'     => __( 'That is not a Stripe secret key. It starts with sk_test_, sk_live_, rk_test_ or rk_live_.', 'aggressive-ads' ),
			'not_a_webhook_secret' => __( 'That is not a webhook signing secret. It starts with whsec_.', 'aggressive-ads' ),
			default                => __( 'Unknown Stripe credential.', 'aggressive-ads' ),
		};
	}

	/**
	 * Audits a change, without the key.
	 *
	 * @param string               $event   Event name.
	 * @param string               $message Fixed summary.
	 * @param array<string, mixed> $context Which credentials, and the mode.
	 */
	private function record( string $event, string $message, array $context ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				object_type: 'plugin',
				message: $message,
				context: $context,
				actor_user_id: get_current_user_id()
			)
		);
	}
}
