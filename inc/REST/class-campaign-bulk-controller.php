<?php
/**
 * The review screen's bulk actions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Bulk_Actions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST /review/campaigns/bulk`: one safe action over up to fifty campaigns.
 *
 * A thin adapter: Campaign_Bulk_Actions decides everything, including each
 * campaign's authorization through its own workflow. Assigning the owner of
 * one campaign is this route with one campaign, so there is one path for it.
 */
final class Campaign_Bulk_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Bulk_Actions $bulk The workflow.
	 */
	public function __construct( private readonly Campaign_Bulk_Actions $bulk ) {
	}

	/**
	 * Attaches the route.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/review/campaigns/bulk',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
				// Not required here: a missing or malformed field is the
				// workflow's 422 after the permission check, not a 400 before it
				// that tells an outsider the route's shape.
				'args'                => array(
					'action'    => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_key',
					),
					'campaigns' => array(
						'type'     => 'array',
						'required' => false,
						'items'    => array( 'type' => 'integer' ),
					),
					'owner'     => array(
						'type'              => 'integer',
						'required'          => false,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Staff who review campaigns; each campaign is checked again by its workflow.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::REVIEW_CAMPAIGNS );
	}

	/**
	 * Runs the action and reports each campaign's outcome.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$campaigns = $request->get_param( 'campaigns' );
		$results   = $this->bulk->run(
			(string) $request->get_param( 'action' ),
			is_array( $campaigns ) ? array_map( 'intval', $campaigns ) : array(),
			(int) $request->get_param( 'owner' )
		);

		if ( is_wp_error( $results ) ) {
			return $results;
		}

		$counts = array_count_values( array_column( $results, 'outcome' ) );

		return new WP_REST_Response(
			array(
				'results' => $results,
				'done'    => $counts[ Campaign_Bulk_Actions::DONE ] ?? 0,
				'refused' => $counts[ Campaign_Bulk_Actions::REFUSED ] ?? 0,
				'failed'  => $counts[ Campaign_Bulk_Actions::FAILED ] ?? 0,
			),
			200
		);
	}
}
