<?php
/**
 * Under-delivery: the staff list and its decisions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Review_Screen;
use Aggressive\Ads\Admin\Shortfall_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Make_Goods;
use Aggressive\Ads\Workflow\Shortfall_Credits;
use Aggressive\Ads\Workflow\Shortfalls;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET /delivery/shortfalls` and `POST /delivery/shortfalls/{id}/waive`,
 * `/make-good` and `/credit` (P20).
 *
 * The list needs `aggr_review_campaigns`. Each decision is authorized by its
 * workflow; the route checks the same capability first only so a request
 * nobody may make is refused before its arguments are read. A credit moves
 * money, so it needs `aggr_manage_billing`, which reviewers do not hold.
 */
final class Shortfalls_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Data    $data       The list.
	 * @param Shortfalls        $shortfalls Waivers.
	 * @param Make_Goods        $make_goods Make-good flights.
	 * @param Shortfall_Credits $credits    Make-good credits.
	 */
	public function __construct(
		private readonly Shortfall_Data $data,
		private readonly Shortfalls $shortfalls,
		private readonly Make_Goods $make_goods,
		private readonly Shortfall_Credits $credits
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
		Api::register_route(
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

		Api::register_route(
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

		Api::register_route(
			'/delivery/shortfalls/(?P<id>\d+)/make-good',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'make_good' ),
				'permission_callback' => array( $this, 'make_good_permission' ),
				'args'                => array(
					'id'     => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'reason' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => Shortfalls::MAX_REASON,
					),
				),
			)
		);

		Api::register_route(
			'/delivery/shortfalls/(?P<id>\d+)/credit',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'quote' ),
				'permission_callback' => array( $this, 'credit_permission' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);

		Api::register_route(
			'/delivery/shortfalls/(?P<id>\d+)/credit',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'credit' ),
				'permission_callback' => array( $this, 'credit_permission' ),
				'args'                => array(
					'id'     => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'reason' => array(
						'type'      => 'string',
						'default'   => '',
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
	 * Who may make a make-good flight.
	 *
	 * @return bool
	 */
	public function make_good_permission(): bool {
		return current_user_can( Capabilities::REVIEW_CAMPAIGNS ) && current_user_can( Capabilities::PUBLISH );
	}

	/**
	 * Who may credit under-delivery.
	 *
	 * @return bool
	 */
	public function credit_permission(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * Resolves a shortfall with a make-good flight.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function make_good( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$campaign_id = $this->make_goods->create( (int) $request->get_param( 'id' ), (string) $request->get_param( 'reason' ) );

		return is_wp_error( $campaign_id )
			? $campaign_id
			: new WP_REST_Response(
				array(
					'state'                 => Shortfall_Repository::MADE_GOOD,
					'make_good_campaign_id' => $campaign_id,
					'make_good_url'         => Review_Screen::campaign_url( $campaign_id ),
				),
				201
			);
	}

	/**
	 * What a credit would give, before anything is sent.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function quote( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$quote = $this->credits->quote( (int) $request->get_param( 'id' ) );

		return is_wp_error( $quote ) ? $quote : new WP_REST_Response( $quote );
	}

	/**
	 * Resolves a shortfall with a credit.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function credit( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$credited = $this->credits->credit( (int) $request->get_param( 'id' ), (string) $request->get_param( 'reason' ) );

		return is_wp_error( $credited )
			? $credited
			: new WP_REST_Response(
				array(
					'state'    => Shortfall_Repository::CREDITED,
					'amount'   => $credited['amount'],
					'currency' => $credited['currency'],
				)
			);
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
