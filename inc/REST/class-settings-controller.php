<?php
/**
 * Autosaving the settings document.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Core\Settings_Input;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Billing_Switch;
use Aggressive\Ads\Workflow\Reviewer_Access;
use Aggressive\Ads\Workflow\Stripe_Connection;
use Aggressive\Ads\Billing\Stripe_Credentials;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The write half of the Settings screen, for the path that cannot navigate.
 *
 * The screen saves as you change it, and a form POST reloads the page — so the
 * autosave needs an endpoint. This is that endpoint and nothing more: it shapes
 * the body with `Settings_Input` and hands it to `Settings::save()`, which is
 * the same pair of calls `Settings_Screen::handle_save()` makes. There is no
 * second validator here, and there must never be one; the WCAG contrast gate
 * lives in `Settings_Schema::validate()` and both paths reach it through
 * `Settings::save()`.
 *
 * The document is replaced whole on every call rather than patched field by
 * field. A partial update would need a merge, a merge needs to know which
 * absent key means "unchanged" and which means "off", and getting that wrong on
 * a screen of kill-switches turns a debounced keystroke into a disabled module.
 */
final class Settings_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Settings                               $settings Settings document.
	 * @param Reviewer_Access                        $access   Per-user review access.
	 * @param Billing_Switch                         $billing  The billing switch.
	 * @param Stripe_Connection                      $stripe   The Stripe keys.
	 * @param \Aggressive\Ads\Workflow\Stripe_Events $events Stripe's events.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Reviewer_Access $access,
		private readonly Billing_Switch $billing,
		private readonly Stripe_Connection $stripe,
		private readonly \Aggressive\Ads\Workflow\Stripe_Events $events
	) {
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
	 * Registers the save route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/settings',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(),
			)
		);

		Creative_File_Controller::register_route(
			'/settings/reviewers',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'grant' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'user' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		/*
		 * Billing, like the roster, is kept off the autosaved document: it
		 * decides whether approved campaigns wait for payment, so it changes
		 * on one deliberate request from someone who may change it.
		 */
		Creative_File_Controller::register_route(
			'/settings/billing',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'switch_billing' ),
				'permission_callback' => array( $this, 'billing_permission' ),
				'args'                => array(
					'enabled' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);

		/*
		 * The Stripe keys. Write-only: no route returns a key, only whether
		 * one is set, its mode and its last four characters.
		 */
		Creative_File_Controller::register_route(
			'/settings/billing/stripe',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'stripe_status' ),
					'permission_callback' => array( $this, 'billing_permission' ),
					'args'                => array(),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_stripe' ),
					'permission_callback' => array( $this, 'billing_permission' ),
					'args'                => array(
						Stripe_Credentials::SECRET_KEY     => array(
							'type'      => 'string',
							'maxLength' => 256,
						),
						Stripe_Credentials::WEBHOOK_SECRET => array(
							'type'      => 'string',
							'maxLength' => 256,
						),
					),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'remove_stripe' ),
					'permission_callback' => array( $this, 'billing_permission' ),
					'args'                => array(
						'credential' => array(
							'type'     => 'string',
							'enum'     => array_keys( Stripe_Credentials::CONSTANTS ),
							'required' => true,
						),
					),
				),
			)
		);

		Creative_File_Controller::register_route(
			'/settings/billing/stripe/events/retry',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'retry_events' ),
				'permission_callback' => array( $this, 'billing_permission' ),
				'args'                => array(),
			)
		);

		Creative_File_Controller::register_route(
			'/settings/reviewers/(?P<id>\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'revoke' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
				),
			)
		);
	}

	/**
	 * Whether the caller may administer advertising settings.
	 *
	 * The same capability that gates the screen, checked again here. A screen
	 * gate is a rendering decision; this is the one that stops a request.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::MANAGE_SETTINGS );
	}

	/**
	 * Whether the caller may turn billing on or off.
	 *
	 * Billing_Switch checks the same capability; this stops the request first.
	 */
	public function billing_permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * Turns billing on or off.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function switch_billing( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->billing->set( (bool) $request->get_param( 'enabled' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

	/**
	 * What may be said about the Stripe keys.
	 *
	 * @return WP_REST_Response
	 */
	public function stripe_status(): WP_REST_Response {
		return new WP_REST_Response( $this->stripe->status(), 200 );
	}

	/**
	 * Checks and stores Stripe keys.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function save_stripe( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$given = array();

		foreach ( array_keys( Stripe_Credentials::CONSTANTS ) as $which ) {
			$given[ $which ] = (string) $request->get_param( $which );
		}

		$result = $this->stripe->save( $given );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * Puts failed Stripe events back to be processed.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function retry_events(): WP_REST_Response|WP_Error {
		$result = $this->events->retry_failed();

		return is_wp_error( $result ) ? $result : new WP_REST_Response( array( 'retried' => $result ), 200 );
	}

	/**
	 * Removes a stored Stripe key.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function remove_stripe( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->stripe->remove( (string) $request->get_param( 'credential' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}

	/**
	 * Validates and stores the whole document.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function save( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = $request->get_json_params();

		if ( ! is_array( $body ) ) {
			return new WP_Error(
				'aggr_settings_body',
				__( 'The settings could not be read.', 'aggressive-ads' ),
				array( 'status' => 400 )
			);
		}

		$result = $this->settings->save( Settings_Input::shape( $body ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'saved' => true ), 200 );
	}

	/**
	 * Adds one user to the review roster.
	 *
	 * Kept off the settings document deliberately. The roster is not a setting:
	 * folding it into the autosaved payload would mean a screen left open in
	 * another tab could reinstate an access list somebody had already changed,
	 * and it would put granting staff access one debounce behind a keystroke.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function grant( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user_id = $this->access->find( (string) $request->get_param( 'user' ) );

		if ( 0 === $user_id ) {
			return new WP_Error(
				'aggr_user_not_found',
				__( 'No user was found with that name or email address.', 'aggressive-ads' ),
				array( 'status' => 404 )
			);
		}

		$result = $this->access->grant( $user_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'roster' => $this->access->roster() ), 200 );
	}

	/**
	 * Removes one user from the review roster.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function revoke( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->access->revoke( (int) $request->get_param( 'id' ) );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( array( 'roster' => $this->access->roster() ), 200 );
	}
}
