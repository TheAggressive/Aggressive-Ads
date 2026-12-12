<?php
/**
 * The plugin's only connection to Stripe's API.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Billing;

use WP_Error;

/**
 * Sends one request to Stripe and says what came back.
 *
 * **One place calls Stripe.** Workers and staff actions use this; nothing on
 * the delivery path does. Every request has a timeout, carries the API version
 * the plugin was written against, and is never retried inside the request
 * that made it: a write that may or may not have happened is retried later
 * with the same idempotency key, which Stripe answers with the first result.
 *
 * **Errors never carry a secret.** A failure is a WP_Error with a fixed
 * message, Stripe's error type and code, its request id and the HTTP status:
 * enough to find it in Stripe's dashboard, and nothing that is a key, a
 * customer's email or a hosted link.
 */
final class Stripe_Client {

	/** Stripe's API. */
	public const BASE_URL = 'https://api.stripe.com/v1/';

	/**
	 * The API version this plugin was written against. Pinned, so a change
	 * to the account's default version cannot change what a response means.
	 */
	public const API_VERSION = '2024-06-20';

	/** Seconds to wait for Stripe before giving up on a request. */
	public const TIMEOUT = 15;

	/**
	 * Constructor.
	 *
	 * @param Stripe_Credentials $credentials Where the secret key comes from.
	 */
	public function __construct( private readonly Stripe_Credentials $credentials ) {
	}

	/**
	 * Sends one request.
	 *
	 * @param string               $method          GET, POST or DELETE.
	 * @param string               $path            Path under /v1/, e.g. `customers`.
	 * @param array<string, mixed> $params          Query (GET) or form body (POST).
	 * @param string               $idempotency_key For a POST: derived from the local record it creates.
	 * @param string|null          $secret_key      A key to use instead of the stored one, to check it before it is stored.
	 * @return array<string, mixed>|WP_Error The decoded object.
	 */
	public function request( string $method, string $path, array $params = array(), string $idempotency_key = '', ?string $secret_key = null ): array|WP_Error {
		$key = $secret_key ?? $this->credentials->get( Stripe_Credentials::SECRET_KEY );

		if ( null === $key || '' === $key ) {
			return new WP_Error( 'aggr_stripe_not_connected', __( 'Stripe is not connected. Enter a secret key under Settings → Billing.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$url     = self::BASE_URL . ltrim( $path, '/' );
		$headers = array(
			'Authorization'  => 'Bearer ' . $key,
			'Stripe-Version' => self::API_VERSION,
		);

		if ( 'POST' === $method && '' !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}

		if ( 'GET' === $method && array() !== $params ) {
			$url .= '?' . http_build_query( $params );
		}

		$response = wp_remote_request(
			$url,
			array(
				'method'      => $method,
				'headers'     => $headers,
				'body'        => 'GET' === $method ? '' : http_build_query( $params ),
				'timeout'     => self::TIMEOUT,
				'redirection' => 0,
				'sslverify'   => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'aggr_stripe_unreachable', __( 'Stripe could not be reached. Try again in a few minutes.', 'aggressive-ads' ), array( 'status' => 502 ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();

		if ( $status >= 200 && $status < 300 && array() !== $body ) {
			return $body;
		}

		$request_id = wp_remote_retrieve_header( $response, 'request-id' );

		return self::error( $status, $body, is_string( $request_id ) ? $request_id : '' );
	}

	/**
	 * A failed response as a WP_Error with nothing secret in it.
	 *
	 * @param int                  $status     HTTP status.
	 * @param array<string, mixed> $body       Decoded body.
	 * @param string               $request_id Stripe's request id.
	 */
	private static function error( int $status, array $body, string $request_id ): WP_Error {
		$error = is_array( $body['error'] ?? null ) ? $body['error'] : array();
		$data  = array(
			'status'            => 502,
			'stripe_status'     => $status,
			'stripe_type'       => is_string( $error['type'] ?? null ) ? $error['type'] : '',
			'stripe_code'       => is_string( $error['code'] ?? null ) ? $error['code'] : '',
			'stripe_request_id' => $request_id,
		);

		return match ( true ) {
			401 === $status => new WP_Error( 'aggr_stripe_unauthorized', __( 'Stripe did not accept the secret key. Check that it is current and has not been rolled.', 'aggressive-ads' ), array( 'status' => 422 ) + $data ),
			403 === $status => new WP_Error( 'aggr_stripe_forbidden', __( 'The Stripe key does not have permission for this. A restricted key needs write access to customers, invoices, invoice items and credit notes, and read access to refunds.', 'aggressive-ads' ), array( 'status' => 422 ) + $data ),
			429 === $status || $status >= 500 || 0 === $status => new WP_Error( 'aggr_stripe_unavailable', __( 'Stripe is busy or unavailable. Try again in a few minutes.', 'aggressive-ads' ), $data ),
			default => new WP_Error( 'aggr_stripe_rejected', __( 'Stripe refused the request.', 'aggressive-ads' ), $data ),
		};
	}
}
