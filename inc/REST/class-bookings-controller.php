<?php
/**
 * REST surface for staff booking.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Bookings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Hold a campaign's inventory, and confirm or release a booking.
 *
 * Every route needs `aggr_manage_placements`, and `Campaign_Bookings` checks
 * it again: the route is the door, the workflow is the rule.
 */
final class Bookings_Controller implements Service {

	/**
	 * Wires the workflow.
	 *
	 * @param Campaign_Bookings $bookings Staff booking.
	 */
	public function __construct( private readonly Campaign_Bookings $bookings ) {
	}

	/** Registers the routes. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** The routes. */
	public function register_routes(): void {
		Api::register_route(
			'/campaigns/(?P<id>\d+)/bookings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'plan' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array( 'id' => self::id() ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'hold' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'id'           => self::id(),
						'placement_id' => self::id(),
						'quantity'     => array(
							'type'     => 'integer',
							'minimum'  => 1,
							'required' => true,
						),
						'reason'       => array(
							'type'      => 'string',
							'maxLength' => Campaign_Bookings::REASON_MAX,
							'default'   => '',
						),
					),
				),
			)
		);

		Api::register_route(
			'/bookings/(?P<id>\d+)/(?P<action>confirm|release)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'move' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'id' => self::id() ),
			)
		);

		Api::register_route(
			'/placements/(?P<id>\d+)/bookings',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'for_placement' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'   => self::id(),
					'from' => self::day(),
					'to'   => self::day(),
				),
			)
		);
	}

	/** Only people who manage inventory book it. */
	public function permission(): bool {
		return current_user_can( Capabilities::MANAGE_PLACEMENTS );
	}

	/**
	 * The campaign's booking panel.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function plan( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::respond( $this->bookings->plan( (int) $request->get_param( 'id' ) ) );
	}

	/**
	 * Holds one placement for the campaign.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function hold( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::respond(
			$this->bookings->hold(
				(int) $request->get_param( 'id' ),
				(int) $request->get_param( 'placement_id' ),
				(int) $request->get_param( 'quantity' ),
				(string) $request->get_param( 'reason' )
			)
		);
	}

	/**
	 * Confirms or releases a booking.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function move( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (int) $request->get_param( 'id' );

		return self::respond( 'confirm' === $request->get_param( 'action' ) ? $this->bookings->confirm( $id ) : $this->bookings->release( $id ) );
	}

	/**
	 * Who holds a placement during a window.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function for_placement( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::respond(
			$this->bookings->for_placement(
				(int) $request->get_param( 'id' ),
				(string) $request->get_param( 'from' ),
				(string) $request->get_param( 'to' )
			)
		);
	}

	/**
	 * A workflow answer as a response.
	 *
	 * @param array<int|string, mixed>|WP_Error $result Result.
	 */
	private static function respond( array|WP_Error $result ): WP_REST_Response|WP_Error {
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * A positive id argument.
	 *
	 * @return array<string, mixed>
	 */
	private static function id(): array {
		return array(
			'type'              => 'integer',
			'required'          => true,
			'sanitize_callback' => 'absint',
			'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
		);
	}

	/**
	 * A required `Y-m-d` day.
	 *
	 * @return array<string, mixed>
	 */
	private static function day(): array {
		return array(
			'type'     => 'string',
			'pattern'  => '^\d{4}-\d{2}-\d{2}$',
			'required' => true,
		);
	}
}
