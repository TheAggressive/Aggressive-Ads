<?php
/**
 * Connecting a Stripe account from the Settings screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Rest;

use Aggressive\Ads\Admin\Settings_Screen;
use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Storage\Secret_Box;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The keys are checked with Stripe before they are stored, stored sealed,
 * and never handed back; Stripe is simulated, so nothing leaves the machine.
 */
final class StripeConnectionTest extends WP_UnitTestCase {

	private const ROUTE = '/aggr/v1/settings/billing/stripe';

	/** A secret key of the right shape. */
	private const KEY = 'sk_test_51AbCdEfGhIjKlMnOpQrStUvWx4242';

	/** A signing secret of the right shape. */
	private const SIGNING = 'whsec_AbCdEfGhIjKlMnOpQrStUvWx9876';

	/**
	 * Requests that reached the simulated Stripe.
	 *
	 * @var list<array{url: string, args: array<string, mixed>}>
	 */
	private array $sent = array();

	/**
	 * What the simulated Stripe answers: status and body.
	 *
	 * @var array{0: int, 1: array<string, mixed>}|null Null for a transport failure.
	 */
	private ?array $answer = array( 200, array( 'object' => 'list' ) );

	/** Roles, the routes and a simulated Stripe. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();
		delete_option( Stripe_Credentials::OPTION );
		Secret_Box::delete_recovery_file();

		add_filter( 'pre_http_request', array( $this, 'stripe' ), 10, 3 );
		do_action( 'rest_api_init', rest_get_server() );
	}

	/** No simulated Stripe, no keys, no user. */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Stripe_Credentials::OPTION );
		Secret_Box::delete_recovery_file();
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * The simulated Stripe.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Request URL.
	 * @return mixed
	 */
	public function stripe( mixed $pre, array $args, string $url ): mixed {
		if ( ! str_starts_with( $url, Stripe_Client::BASE_URL ) ) {
			return $pre;
		}

		$this->sent[] = array(
			'url'  => $url,
			'args' => $args,
		);

		if ( null === $this->answer ) {
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}

		return array(
			'headers'  => array( 'request-id' => 'req_test123' ),
			'body'     => (string) wp_json_encode( $this->answer[1] ),
			'response' => array(
				'code'    => $this->answer[0],
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Sends a request to the keys route as a user with a role.
	 *
	 * @param string               $role   Role.
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $body   Body.
	 * @return \WP_REST_Response
	 */
	private function call( string $role, string $method, array $body = array() ): \WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$request = new WP_REST_Request( $method, self::ROUTE );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}

	public function test_only_someone_who_manages_billing_may_see_or_change_the_keys(): void {
		foreach ( array( 'GET', 'POST', 'DELETE' ) as $method ) {
			$this->assertSame( 403, $this->call( Roles::REVIEWER, $method, array( 'credential' => Stripe_Credentials::SECRET_KEY ) )->get_status(), $method );
		}

		$this->assertSame( array(), $this->sent, 'A refused caller reached Stripe.' );
	}

	public function test_a_key_is_checked_with_stripe_stored_sealed_and_never_handed_back(): void {
		$saved = $this->call(
			'administrator',
			'POST',
			array(
				Stripe_Credentials::SECRET_KEY     => self::KEY,
				Stripe_Credentials::WEBHOOK_SECRET => self::SIGNING,
			)
		);

		$this->assertSame( 200, $saved->get_status() );

		// Checked with Stripe, with the key, the pinned version and a timeout.
		$this->assertCount( 1, $this->sent );
		$this->assertSame( Stripe_Client::BASE_URL . 'customers?limit=1', $this->sent[0]['url'] );
		$this->assertSame( 'Bearer ' . self::KEY, $this->sent[0]['args']['headers']['Authorization'] );
		$this->assertSame( Stripe_Client::API_VERSION, $this->sent[0]['args']['headers']['Stripe-Version'] );
		$this->assertSame( Stripe_Client::TIMEOUT, $this->sent[0]['args']['timeout'] );
		$this->assertSame( 0, $this->sent[0]['args']['redirection'] );

		// Stored sealed: the database holds neither secret.
		$stored = (string) wp_json_encode( get_option( Stripe_Credentials::OPTION ) );
		$this->assertStringNotContainsString( self::KEY, $stored );
		$this->assertStringNotContainsString( 'AbCdEfGhIjKlMnOpQrStUvWx', $stored );
		$this->assertSame( self::KEY, Plugin::instance()->container()->get( Stripe_Credentials::class )->get( Stripe_Credentials::SECRET_KEY ) );

		// Never handed back: what the route and the screen say.
		$status = $this->call( 'administrator', 'GET' )->get_data();

		$this->assertSame(
			array(
				'set'      => true,
				'source'   => 'stored',
				'readable' => true,
				'mode'     => 'test',
				'last4'    => '4242',
			),
			$status[ Stripe_Credentials::SECRET_KEY ]
		);
		$this->assertStringNotContainsString( 'AbCdEfGh', (string) wp_json_encode( $saved->get_data() ) . wp_json_encode( $status ) . $this->screen_payload() );

		// Audited without the key.
		$this->assertSame( array( 'billing.stripe_keys_saved' ), $this->plugin_events() );
		$this->assertStringNotContainsString( 'AbCdEfGh', $this->audit_dump() );
	}

	public function test_a_key_stripe_refuses_is_not_stored(): void {
		$this->answer = array(
			401,
			array(
				'error' => array(
					'type'    => 'invalid_request_error',
					'message' => 'Invalid API Key provided: ' . self::KEY,
				),
			),
		);

		$refused = $this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => self::KEY ) );

		$this->assertSame( 422, $refused->get_status() );
		$this->assertSame( 'aggr_stripe_unauthorized', $refused->get_data()['code'] );
		$this->assertStringNotContainsString( self::KEY, (string) wp_json_encode( $refused->get_data() ), 'Stripe\'s message, with the key in it, reached the browser.' );
		$this->assertFalse( get_option( Stripe_Credentials::OPTION ) );
		$this->assertSame( array(), $this->plugin_events() );

		// Unreachable is its own answer, and stores nothing either.
		$this->answer = null;
		$this->assertSame( 'aggr_stripe_unreachable', $this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => self::KEY ) )->get_data()['code'] );
		$this->assertFalse( get_option( Stripe_Credentials::OPTION ) );
	}

	public function test_a_value_that_is_not_the_credential_is_refused_before_stripe_is_asked(): void {
		foreach (
			array(
				array( Stripe_Credentials::SECRET_KEY => 'pk_test_51AbCdEfGhIjKlMnOpQrStUvWx' ),
				array( Stripe_Credentials::SECRET_KEY => self::SIGNING ),
				array( Stripe_Credentials::WEBHOOK_SECRET => self::KEY ),
			) as $given
		) {
			$this->assertSame( 'aggr_stripe_key_invalid', $this->call( 'administrator', 'POST', $given )->get_data()['code'], (string) wp_json_encode( array_keys( $given ) ) );
		}

		$this->assertSame( 400, $this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => '  ' ) )->get_status() );
		$this->assertSame( array(), $this->sent );
		$this->assertFalse( get_option( Stripe_Credentials::OPTION ) );
	}

	public function test_a_stored_key_can_be_removed_and_one_sealed_elsewhere_does_not_open(): void {
		$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );

		$this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => self::KEY ) );

		// Sealed for the other credential: does not open as this one.
		$stored = get_option( Stripe_Credentials::OPTION );
		update_option( Stripe_Credentials::OPTION, array( Stripe_Credentials::WEBHOOK_SECRET => $stored[ Stripe_Credentials::SECRET_KEY ] ), false );
		$this->assertNull( $credentials->get( Stripe_Credentials::WEBHOOK_SECRET ) );
		update_option( Stripe_Credentials::OPTION, $stored, false );

		$removed = $this->call( 'administrator', 'DELETE', array( 'credential' => Stripe_Credentials::SECRET_KEY ) );

		$this->assertFalse( $removed->get_data()[ Stripe_Credentials::SECRET_KEY ]['set'] );
		$this->assertFalse( get_option( Stripe_Credentials::OPTION ) );
		$this->assertContains( 'billing.stripe_key_removed', $this->plugin_events() );
	}

	public function test_a_change_of_the_sites_salts_costs_nothing(): void {
		$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );

		$this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => self::KEY ) );
		$this->assertTrue( $this->call( 'administrator', 'GET' )->get_data()['recoverable'] );

		// A security plugin rotates the salts: the recovery copy opens it.
		add_filter( 'salt', $rotated = static fn (): string => 'rotated salt' );
		$this->assertSame( self::KEY, $credentials->get( Stripe_Credentials::SECRET_KEY ), 'A change of salts lost the stored key.' );

		// And it is sealed again under the new salts, so losing the file later costs nothing either.
		Secret_Box::delete_recovery_file();
		$this->assertSame( self::KEY, $credentials->get( Stripe_Credentials::SECRET_KEY ), 'The key was not sealed again under the new salts.' );
		remove_filter( 'salt', $rotated );

		// Both lost at once is the one case that asks for it again, by name.
		$this->assertFalse( $credentials->status( Stripe_Credentials::SECRET_KEY )['readable'] );
		$this->assertNull( $credentials->get( Stripe_Credentials::SECRET_KEY ) );
	}

	public function test_the_database_alone_holds_no_key_that_opens_the_secrets(): void {
		$this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => self::KEY ) );

		$file = (string) file_get_contents( trailingslashit( WP_CONTENT_DIR ) . Secret_Box::RECOVERY_FILE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the test's own fixture.
		$this->assertSame( 1, preg_match( "/return '([^']+)';/", $file, $key ) );
		$this->assertStringContainsString( "defined( 'ABSPATH' ) || exit;", $file, 'The recovery file would print its key if requested over the web.' );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Looking for the key anywhere in the options table.
		$found = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_value LIKE %s', $wpdb->options, '%' . $wpdb->esc_like( $key[1] ) . '%' ) );
		$this->assertSame( 0, $found, 'The recovery key is in the database.' );

		// With neither key a copy of the database is all an attacker has: nothing opens.
		$stored = get_option( Stripe_Credentials::OPTION );
		Secret_Box::delete_recovery_file();
		add_filter( 'salt', $other = static fn (): string => 'an attacker does not have these' );
		$this->assertNull( ( new Secret_Box() )->open( $stored[ Stripe_Credentials::SECRET_KEY ], 'stripe:secret_key:site:' . get_current_blog_id() ) );
		remove_filter( 'salt', $other );
	}

	public function test_the_recovery_file_is_read_as_text_and_never_replaced(): void {
		$path = trailingslashit( WP_CONTENT_DIR ) . Secret_Box::RECOVERY_FILE;

		// Someone else's file there: never executed, never overwritten.
		file_put_contents( $path, "<?php\n\$GLOBALS['aggr_recovery_ran'] = true;\nreturn 'not a key';\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.

		$box = new Secret_Box();
		$this->assertFalse( $box->recoverable() );
		$this->assertNotNull( $box->seal( 'secret', 'purpose' ) );
		$this->assertArrayNotHasKey( 'aggr_recovery_ran', $GLOBALS, 'The recovery file was executed.' );
		$this->assertStringContainsString( 'aggr_recovery_ran', (string) file_get_contents( $path ), 'An existing file was overwritten.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture.

		// The screen says what that costs.
		Secret_Box::delete_recovery_file();
	}

	public function test_a_value_sealed_in_the_first_format_is_upgraded_as_it_is_read(): void {
		$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );
		$primary     = hash_hkdf( 'sha256', wp_salt( 'secure_auth' ), 32, 'aggressive-ads secrets v1' );
		$purpose     = 'stripe:secret_key:site:' . get_current_blog_id();
		$nonce       = random_bytes( 24 );
		$legacy      = 'aggr1:' . base64_encode( substr( hash( 'sha256', 'aggr-secret-box' . $primary, true ), 0, 8 ) . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( self::KEY, $purpose, $nonce, $primary ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Building the old format.

		update_option( Stripe_Credentials::OPTION, array( Stripe_Credentials::SECRET_KEY => $legacy ), false );

		$this->assertSame( self::KEY, $credentials->get( Stripe_Credentials::SECRET_KEY ) );
		$this->assertStringStartsWith( 'aggr2:', get_option( Stripe_Credentials::OPTION )[ Stripe_Credentials::SECRET_KEY ] );
	}

	public function test_a_key_in_the_environment_is_used_and_cannot_be_replaced_here(): void {
		putenv( 'AGGR_STRIPE_SECRET_KEY=' . self::KEY ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Standing in for the host's environment, restored below.

		try {
			$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );

			$this->assertSame( self::KEY, $credentials->get( Stripe_Credentials::SECRET_KEY ) );
			$this->assertSame( 'environment', $credentials->status( Stripe_Credentials::SECRET_KEY )['source'] );
			$this->assertSame( 'aggr_stripe_set_in_config', $this->call( 'administrator', 'POST', array( Stripe_Credentials::SECRET_KEY => self::KEY ) )->get_data()['code'] );
		} finally {
			putenv( 'AGGR_STRIPE_SECRET_KEY' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Restoring the environment.
		}
	}

	public function test_sealed_values_do_not_survive_tampering(): void {
		$box    = new Secret_Box();
		$sealed = (string) $box->seal( 'secret', 'purpose' );

		// One base64 character changed in the ciphertext's last byte.
		$flip = static function ( string $copy ): string {
			$raw = (string) base64_decode( $copy, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Tampering with a test value.

			return base64_encode( substr( $raw, 0, -1 ) . chr( ord( substr( $raw, -1 ) ) ^ 1 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Tampering with a test value.
		};

		[ $primary, $recovery ] = explode( ':', substr( $sealed, strlen( 'aggr2:' ) ), 2 );
		$this->assertNotSame( '', $recovery, 'No recovery copy was made.' );

		$this->assertSame( 'secret', $box->open( $sealed, 'purpose' ) );
		$this->assertNull( $box->open( $sealed, 'another purpose' ) );

		// Each copy is authenticated: an altered one never opens, so the
		// other answers, and with both altered nothing does.
		$this->assertSame( 'secret', $box->open( 'aggr2:' . $flip( $primary ) . ':' . $recovery, 'purpose' ) );
		$this->assertSame( 'secret', $box->open( 'aggr2:' . $primary . ':' . $flip( $recovery ), 'purpose' ) );
		$this->assertNull( $box->open( 'aggr2:' . $flip( $primary ) . ':' . $flip( $recovery ), 'purpose' ) );
		$this->assertNotSame( $sealed, $box->seal( 'secret', 'purpose' ), 'Two seals of one secret were identical: the nonce is not random.' );
	}

	/**
	 * The Settings screen's payload, as rendered.
	 */
	private function screen_payload(): string {
		ob_start();
		Plugin::instance()->container()->get( Settings_Screen::class )->render();

		return html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
	}

	/**
	 * Plugin-wide audit events, oldest first.
	 *
	 * @return array<int, string>
	 */
	private function plugin_events(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit table.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i WHERE object_type = %s ORDER BY id', ( new Audit_Repository() )->table_name(), 'plugin' ) );
	}

	/** Every audit row, as text. */
	private function audit_dump(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit table.
		return (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', ( new Audit_Repository() )->table_name() ), ARRAY_A ) );
	}
}
