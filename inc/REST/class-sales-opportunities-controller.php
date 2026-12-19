<?php
/**
 * Sales opportunities over REST.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Sales_Opportunity_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Sales_Opportunities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /sales/opportunities` and `POST /sales/opportunities/dismiss` (#284).
 *
 * Both need `aggr_review_campaigns`; the workflow checks it again. No route
 * here acts on a suggestion.
 */
final class Sales_Opportunities_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Sales_Opportunity_Data $data          The list.
	 * @param Sales_Opportunities    $opportunities Dismissals.
	 */
	public function __construct(
		private readonly Sales_Opportunity_Data $data,
		private readonly Sales_Opportunities $opportunities
	) {
	}

	/** Hooks route registration. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Registers the routes. */
	public function register_routes(): void {
		Api::register_route(
			'/sales/opportunities',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'list' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'kind' => array(
						'type'    => 'string',
						'enum'    => array_merge( array( '' ), Sales_Opportunity_Rules::KINDS ),
						'default' => '',
					),
				),
			)
		);

		Api::register_route(
			'/sales/opportunities/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'kind'       => array(
						'type'     => 'string',
						'enum'     => Sales_Opportunity_Rules::KINDS,
						'required' => true,
					),
					'subject_id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'fact'       => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'reason'     => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => Sales_Opportunity_Rules::MAX_REASON,
					),
				),
			)
		);
	}

	/** Staff who review campaigns see opportunities. */
	public function permission(): bool {
		return current_user_can( Capabilities::REVIEW_CAMPAIGNS );
	}

	/**
	 * The list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$view = $this->data->view( (string) $request->get_param( 'kind' ), (int) $request->get_param( 'page' ) );

		return is_wp_error( $view ) ? $view : new WP_REST_Response( $view );
	}

	/**
	 * Sets one opportunity aside.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function dismiss( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->opportunities->dismiss(
			(string) $request->get_param( 'kind' ),
			(int) $request->get_param( 'subject_id' ),
			(int) $request->get_param( 'fact' ),
			(string) $request->get_param( 'reason' )
		);

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'dismissed' => true ) );
	}
}
