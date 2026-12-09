<?php
/**
 * Releasing a campaign held for payment.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Commercial_Overrides;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Thin over Commercial_Overrides, which owns the capability, the limits and
 * the audit. This adapter only parses the date.
 */
final class Commercial_Overrides_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Commercial_Overrides $overrides The workflow.
	 */
	public function __construct( private readonly Commercial_Overrides $overrides ) {
	}

	/** Attaches the route. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Registers the route. */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/campaigns/(?P<id>\d+)/commercial-override',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'grant' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id'     => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
					'until'  => array(
						'description' => __( 'When the release ends, as an ISO 8601 date and time.', 'aggressive-ads' ),
						'type'        => 'string',
						'format'      => 'date-time',
						'required'    => true,
					),
					'reason' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);
	}

	/** Whether the caller may release held campaigns at all. */
	public function permission(): bool {
		return current_user_can( Capabilities::OVERRIDE_COMMERCIAL_HOLD );
	}

	/**
	 * Grants the override.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function grant( WP_REST_Request $request ) {
		$until = rest_parse_date( (string) $request->get_param( 'until' ) );

		$granted = $this->overrides->grant(
			(int) $request->get_param( 'id' ),
			false === $until ? 0 : $until,
			(string) $request->get_param( 'reason' )
		);

		if ( is_wp_error( $granted ) ) {
			return $granted;
		}

		return new WP_REST_Response( $granted, 200 );
	}
}
