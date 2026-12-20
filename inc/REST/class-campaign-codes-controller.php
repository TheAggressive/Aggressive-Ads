<?php
/**
 * Codes over REST, for staff.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Campaign_Code_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Portal\Date_Input;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Code_Manager;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `GET` and `POST /codes`, and `POST /codes/{id}/end`.
 *
 * All need `aggr_manage_billing`; the workflow checks the writes again. An
 * advertiser enters a code on the campaign screen, never here.
 */
final class Campaign_Codes_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Code_Data    $data    The list.
	 * @param Campaign_Code_Manager $manager Making and ending codes.
	 */
	public function __construct(
		private readonly Campaign_Code_Data $data,
		private readonly Campaign_Code_Manager $manager
	) {
	}

	/** Hooks route registration. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Registers the routes. */
	public function register_routes(): void {
		$whole = array(
			'type'    => 'integer',
			'minimum' => 0,
			'default' => 0,
		);
		$text  = array(
			'type'    => 'string',
			'default' => '',
		);

		Api::register_route(
			'/codes',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'page'   => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'search' => array(
							'type'              => 'string',
							'maxLength'         => Billing_Invoices_Controller::MAX_SEARCH,
							'default'           => '',
							'sanitize_callback' => 'sanitize_text_field',
							// Named because a sanitizer of its own turns the schema check off.
							'validate_callback' => 'rest_validate_request_arg',
						),
					),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'permission' ),
					'args'                => array(
						'code'         => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 2 * Campaign_Code_Rules::MAX_LENGTH,
						),
						'percent'      => $whole,
						'amount_minor' => $whole,
						'currency'     => $text,
						'start_date'   => $text,
						'end_date'     => array(
							'type'     => 'string',
							'required' => true,
						),
						'max_uses'     => $whole,
						'max_per_org'  => $whole,
						'first_only'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'package_ids'  => array(
							'type'     => 'array',
							'items'    => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
							'maxItems' => Campaign_Code_Rules::MAX_PACKAGES,
							'default'  => array(),
						),
						'note'         => array(
							'type'      => 'string',
							'maxLength' => Campaign_Code_Rules::MAX_NOTE,
							'default'   => '',
						),
					),
				),
			)
		);

		Api::register_route(
			'/codes/prepaid',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_prepaid' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'package_id'   => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'amount_minor' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
					'org_id'       => $whole,
					'payment_ref'  => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => Campaign_Code_Rules::MAX_REFERENCE,
					),
					'paid_on'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'end_date'     => array(
						'type'     => 'string',
						'required' => true,
					),
					'note'         => array(
						'type'      => 'string',
						'maxLength' => Campaign_Code_Rules::MAX_NOTE,
						'default'   => '',
					),
				),
			)
		);

		Api::register_route(
			'/codes/(?P<id>\d+)/end',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'end' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id' => array(
						'type'     => 'integer',
						'minimum'  => 1,
						'required' => true,
					),
				),
			)
		);
	}

	/** Staff who manage billing manage codes. */
	public function permission(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * The list.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$view = $this->data->view( (int) $request->get_param( 'page' ), trim( (string) $request->get_param( 'search' ) ) );

		return is_wp_error( $view ) ? $view : new WP_REST_Response( $view );
	}

	/**
	 * Makes a code.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		// Days in the site's timezone, as every date staff type is.
		$starts = Date_Input::parse( (string) $request->get_param( 'start_date' ), false );
		$ends   = Date_Input::parse( (string) $request->get_param( 'end_date' ), true );

		if ( is_wp_error( $starts ) || is_wp_error( $ends ) ) {
			return is_wp_error( $starts ) ? $starts : $ends;
		}

		$code_id = $this->manager->create(
			array(
				'code'         => (string) $request->get_param( 'code' ),
				'percent'      => (int) $request->get_param( 'percent' ),
				'amount_minor' => (int) $request->get_param( 'amount_minor' ),
				'currency'     => (string) $request->get_param( 'currency' ),
				'package_ids'  => array_values( array_map( 'absint', (array) $request->get_param( 'package_ids' ) ) ),
				'first_only'   => (bool) $request->get_param( 'first_only' ),
				'starts_at'    => $starts,
				'ends_at'      => $ends,
				'max_uses'     => (int) $request->get_param( 'max_uses' ),
				'max_per_org'  => (int) $request->get_param( 'max_per_org' ),
				'note'         => (string) $request->get_param( 'note' ),
			)
		);

		return is_wp_error( $code_id ) ? $code_id : new WP_REST_Response( array( 'id' => $code_id ), 201 );
	}

	/**
	 * Makes a prepaid code. The answer is the only time the code is shown.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_prepaid( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$paid = Date_Input::parse( (string) $request->get_param( 'paid_on' ), false );
		$ends = Date_Input::parse( (string) $request->get_param( 'end_date' ), true );

		if ( is_wp_error( $paid ) || is_wp_error( $ends ) ) {
			return is_wp_error( $paid ) ? $paid : $ends;
		}

		$made = $this->manager->create_prepaid(
			array(
				'package_id'   => (int) $request->get_param( 'package_id' ),
				'amount_minor' => (int) $request->get_param( 'amount_minor' ),
				// The manager reads it from the package.
				'currency'     => '',
				'org_id'       => (int) $request->get_param( 'org_id' ),
				'payment_ref'  => (string) $request->get_param( 'payment_ref' ),
				'paid_at'      => $paid,
				'ends_at'      => $ends,
				'note'         => (string) $request->get_param( 'note' ),
			)
		);

		return is_wp_error( $made ) ? $made : new WP_REST_Response( $made, 201 );
	}

	/**
	 * Ends a code.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function end( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->manager->end( (int) $request->get_param( 'id' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'ended' => true ) );
	}
}
