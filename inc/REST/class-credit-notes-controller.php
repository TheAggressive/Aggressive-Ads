<?php
/**
 * Credits and refunds on paid invoices.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Credit_Notes;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST /billing/invoices/{id}/credit-notes`: credit or refund part or all of
 * what was paid. The capability is checked here and again in the workflow,
 * which bounds the amount by Stripe's own figures, rate-limits the caller and
 * audits the request.
 */
final class Credit_Notes_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Credit_Notes $credits Credits and refunds.
	 */
	public function __construct( private readonly Credit_Notes $credits ) {
	}

	/** Registers the route. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** The route. */
	public function register_routes(): void {
		Api::register_route(
			'/billing/invoices/(?P<id>\d+)/credit-notes',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'issue' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'           => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
					'kind'         => array(
						'type'     => 'string',
						'enum'     => array( Credit_Notes::CREDIT, Credit_Notes::REFUND ),
						'required' => true,
					),
					'amount'       => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'operation_id' => array(
						'type'     => 'string',
						'pattern'  => '^[a-f0-9-]{32,36}$',
						'required' => true,
					),
					'reason'       => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => Credit_Notes::REASON_MAX,
						'required'  => true,
					),
				),
			)
		);
	}

	/** Whether the caller may move money on invoices. */
	public function permission(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * Credits or refunds an invoice.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function issue( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->credits->issue(
			(int) $request->get_param( 'id' ),
			(string) $request->get_param( 'kind' ),
			(int) $request->get_param( 'amount' ),
			sanitize_textarea_field( (string) $request->get_param( 'reason' ) ),
			(string) $request->get_param( 'operation_id' )
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
	}
}
