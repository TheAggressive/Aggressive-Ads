<?php
/**
 * Stripe's webhook endpoint.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Workflow\Stripe_Events;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Public by design: Stripe has no WordPress session. Authenticity is the
 * signature, verified in Stripe_Events before anything is stored.
 *
 * Not rate-limited by address. An unsigned request costs one HMAC and stores
 * nothing, and Stripe delivers from a small set of addresses, so a per-address
 * bucket would throttle the real deliveries first — the same reason the
 * server-to-server conversion route counts per credential.
 */
final class Stripe_Events_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Stripe_Events $events The workflow.
	 */
	public function __construct( private readonly Stripe_Events $events ) {
	}

	/** Attaches the route. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Registers the route. */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/billing/stripe/events',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(),
			)
		);
	}

	/**
	 * Open while a signing secret is set; there is nothing to verify against
	 * otherwise, so the endpoint does not exist.
	 *
	 * @return true|WP_Error
	 */
	public function permission(): true|WP_Error {
		if ( ! $this->events->accepting() ) {
			return new WP_Error( 'aggr_stripe_webhook_off', __( 'Stripe events are not accepted on this site.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		return true;
	}

	/**
	 * Verifies and stores one delivery, and answers before processing it.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function receive( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->events->receive( (string) $request->get_header( 'stripe_signature' ), $request->get_body() );

		if ( 200 !== $result['status'] ) {
			return new WP_Error( $result['code'], __( 'The Stripe event was not accepted.', 'aggressive-ads' ), array( 'status' => $result['status'] ) );
		}

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}
}
