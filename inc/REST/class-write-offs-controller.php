<?php
/**
 * Writing off unpaid invoices.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Write_Offs;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST /billing/invoices/{id}/write-off`: mark an open invoice uncollectible
 * in Stripe and write it off. The capability is checked here and again in the
 * workflow, which rate-limits the caller and audits the reason.
 */
final class Write_Offs_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Write_Offs $write_offs The workflow.
	 */
	public function __construct( private readonly Write_Offs $write_offs ) {
	}

	/** Registers the route. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** The route. */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/billing/invoices/(?P<id>\d+)/write-off',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'write_off' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'     => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
					'reason' => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => Write_Offs::REASON_MAX,
						'required'  => true,
					),
				),
			)
		);
	}

	/** Whether the caller may write off invoices. */
	public function permission(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * Writes off an invoice.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function write_off( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->write_offs->mark_uncollectible(
			(int) $request->get_param( 'id' ),
			sanitize_textarea_field( (string) $request->get_param( 'reason' ) )
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}
}
