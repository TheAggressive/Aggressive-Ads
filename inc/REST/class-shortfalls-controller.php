<?php
/**
 * Under-delivery: the staff list and its decisions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Shortfall_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Shortfalls;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /delivery/shortfalls` and `POST /delivery/shortfalls/{id}/waive` (P20).
 *
 * The list needs `aggr_review_campaigns`; each decision is authorized by its
 * workflow, so this adapter adds no rule of its own.
 */
final class Shortfalls_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Data $data       The list.
	 * @param Shortfalls     $shortfalls The decisions.
	 */
	public function __construct(
		private readonly Shortfall_Data $data,
		private readonly Shortfalls $shortfalls
	) {
	}

	/**
	 * Hooks route registration.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/delivery/shortfalls',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'page'  => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'state' => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), Shortfall_Repository::STATES ),
						'default' => '',
					),
				),
			)
		);

		Creative_File_Controller::register_route(
			'/delivery/shortfalls/(?P<id>\d+)/waive',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'waive' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'     => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'reason' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => Shortfalls::MAX_REASON,
					),
				),
			)
		);
	}

	/**
	 * Staff who review campaigns see under-delivery.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return current_user_can( Capabilities::REVIEW_CAMPAIGNS );
	}

	/**
	 * The list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( $this->data->view( (string) $request->get_param( 'state' ), (int) $request->get_param( 'page' ) ) );
	}

	/**
	 * Waives one shortfall.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function waive( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->shortfalls->waive( (int) $request->get_param( 'id' ), (string) $request->get_param( 'reason' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'state' => Shortfall_Repository::WAIVED ) );
	}
}
