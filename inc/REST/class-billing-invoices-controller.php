<?php
/**
 * The staff Billing screen's invoice list.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Billing_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /billing/invoices`: one page of invoices across organizations, for
 * `aggr_manage_billing` only. Read-only; money moves through the credit-note
 * route beside it.
 */
final class Billing_Invoices_Controller implements Service {

	/** Largest page the route serves. */
	public const MAX_PER_PAGE = 100;

	/** Longest text to look for. */
	public const MAX_SEARCH = 100;

	/**
	 * Wires the controller.
	 *
	 * @param Billing_Data $data The screen's rows.
	 */
	public function __construct( private readonly Billing_Data $data ) {
	}

	/** Registers the route. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** The route. */
	public function register_routes(): void {
		Api::register_route(
			'/billing/invoices',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'page'         => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::MAX_PER_PAGE,
						'default' => Billing_Data::DEFAULT_PER_PAGE,
					),
					'search'       => array(
						'type'              => 'string',
						'maxLength'         => self::MAX_SEARCH,
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
						// Named because a sanitizer of its own turns the schema check off.
						'validate_callback' => 'rest_validate_request_arg',
					),
					'filter_state' => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), Billing_Data::FILTERS ),
						'default' => '',
					),
				),
			)
		);
	}

	/** Only those who manage billing. */
	public function permission(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * One page of invoices.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'view' => $this->data->view(
					(int) $request->get_param( 'page' ),
					(int) $request->get_param( 'per_page' ),
					(string) $request->get_param( 'filter_state' ),
					trim( (string) $request->get_param( 'search' ) )
				),
			)
		);
	}
}
