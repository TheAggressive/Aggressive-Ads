<?php
/**
 * Suspending and reactivating organizations.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Organization_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Advertiser_Creation;
use Aggressive\Ads\Workflow\Commercial_Accounts;
use Aggressive\Ads\Workflow\Organization_Membership;
use Aggressive\Ads\Workflow\Organization_State_Manager;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The write half of the Organizations screen.
 *
 * One route, because there is one decision: an organization is active or it is
 * suspended. Modelling that as a state transition rather than as two verbs
 * means the screen cannot invent a third, and the allowlist below is the only
 * place the vocabulary lives.
 *
 * Suspension is the highest-consequence action on this screen — it stops every
 * campaign an organization is running — so the capability is checked here and
 * again inside Organization_State_Manager, which owns the audit trail.
 */
final class Organizations_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Organization_State_Manager $manager Suspension workflow.
	 * @param Organization_Data          $data       List view for the staff screen.
	 * @param Organization_Membership    $membership Roster workflow.
	 * @param Advertiser_Creation        $creation   Staff-created advertisers.
	 * @param Commercial_Accounts        $accounts   Billing terms.
	 */
	public function __construct(
		private readonly Organization_State_Manager $manager,
		private readonly Organization_Data $data,
		private readonly Organization_Membership $membership,
		private readonly Advertiser_Creation $creation,
		private readonly Commercial_Accounts $accounts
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
	 * Registers the state route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\d+)/state',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'set_state' ),
				'permission_callback' => array( $this, 'permission' ),

				/*
				 * Route arguments on the left. PHP's `+` keeps the LEFT operand
				 * for a duplicate key, and `paging_args()` also declares
				 * `state` — optional, defaulting to ''. Merging it first
				 * silently replaced this route's *required* state argument, so
				 * every suspend and reactivate arrived with an empty state and
				 * was rejected by the workflow.
				 */
				'args'                => array(
					'id'    => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
					'state' => array(
						'type'              => 'string',
						'required'          => true,
						'enum'              => array(
							Org_Repository::STATE_ACTIVE,
							Org_Repository::STATE_SUSPENDED,
						),
						'sanitize_callback' => 'sanitize_key',
					),
				) + self::paging_args(),
			)
		);

		Creative_File_Controller::register_route(
			'/organizations',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => self::paging_args(),
			)
		);

		Creative_File_Controller::register_route(
			'/organizations',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'name'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email' => array(
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);

		$org = array(
			'id' => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
				'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
			),
		);

		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\\d+)/terms',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'terms' ),
					'permission_callback' => array( $this, 'billing_permission' ),
					'args'                => $org,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'set_terms' ),
					'permission_callback' => array( $this, 'billing_permission' ),
					'args'                => $org + self::paging_args() + array(
						'terms'    => array(
							'type'     => 'string',
							'enum'     => Billing_Terms::ALL,
							'required' => true,
						),
						'net_days' => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'maximum'  => Billing_Terms::MAX_NET_DAYS,
							'required' => true,
						),
						'revision' => array(
							'type'     => 'integer',
							'minimum'  => 0,
							'required' => true,
						),
					),
				),
			)
		);

		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\\d+)/detail',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'detail' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $org,
			)
		);

		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\\d+)',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'rename' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $org + self::paging_args() + array(
					'name' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\\d+)/owner',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'transfer' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $org + self::paging_args() + array(
					'user_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\\d+)/members',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'invite' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $org + self::paging_args() + array(
					'email' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_email',
					),
				),
			)
		);

		Creative_File_Controller::register_route(
			'/organizations/(?P<id>\\d+)/members/(?P<user_id>\\d+)',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'remove_member' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $org + self::paging_args() + array(
					'user_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Query arguments shared by the list read and every write.
	 *
	 * Writes take them too, so the response can carry the page the client is
	 * actually looking at. Returning page one after a rename performed on page
	 * four would silently move the user.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function paging_args(): array {
		return array(
			'page'         => array(
				'type'              => 'integer',
				'required'          => false,
				'default'           => 1,
				'sanitize_callback' => 'absint',
			),
			'per_page'     => array(
				'type'              => 'integer',
				'required'          => false,
				'default'           => Organization_Data::DEFAULT_PER_PAGE,
				'sanitize_callback' => 'absint',
			),
			'search'       => array(
				'type'              => 'string',
				'required'          => false,
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),

			/*
			 * Named `filter_state`, not `state`, and that is not cosmetic.
			 *
			 * `POST /organizations/{id}/state` carries the state being *written*
			 * in its body, and a body parameter outranks the query string. When
			 * both were called `state`, suspending an organization from an
			 * unfiltered list made the response page filter itself to suspended
			 * rows — with a suspended-only total — and the client adopted it,
			 * so the table appeared to collapse to a single row.
			 */
			'filter_state' => array(
				'type'              => 'string',
				'required'          => false,
				'default'           => '',
				'enum'              => array(
					'',
					Org_Repository::STATE_ACTIVE,
					Org_Repository::STATE_SUSPENDED,
				),
				'sanitize_callback' => 'sanitize_key',
			),

			/*
			 * Only the name is sortable, so this is a direction rather than a
			 * column. Without it the server always answered ascending while the
			 * table drew a descending arrow.
			 */
			'order'        => array(
				'type'              => 'string',
				'required'          => false,
				'default'           => 'asc',
				'enum'              => array( 'asc', 'desc' ),
				'sanitize_callback' => 'sanitize_key',
			),
		);
	}

	/**
	 * One page of organizations.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'view' => $this->page_for( $request ) ), 200 );
	}

	/**
	 * One organization and its roster.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function detail( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$organization = $this->data->organization( (int) $request->get_param( 'id' ) );

		if ( null === $organization ) {
			return new WP_Error(
				'aggr_org_not_found',
				__( 'That organization no longer exists.', 'aggressive-ads' ),
				array( 'status' => 404 )
			);
		}

		return new WP_REST_Response( array( 'organization' => $organization ), 200 );
	}

	/**
	 * The page the request asked for.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function page_for( WP_REST_Request $request ): array {
		return $this->data->view(
			max( 1, (int) $request->get_param( 'page' ) ),
			(int) $request->get_param( 'per_page' ) > 0
				? (int) $request->get_param( 'per_page' )
				: Organization_Data::DEFAULT_PER_PAGE,
			(string) $request->get_param( 'search' ),
			(string) $request->get_param( 'filter_state' ),
			'desc' === (string) $request->get_param( 'order' ) ? 'DESC' : 'ASC'
		);
	}

	/**
	 * Whether the caller may administer organizations.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::MANAGE_ORGS );
	}

	/** Whether the caller may set billing terms. */
	public function billing_permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * An organization's billing terms, with the revision a change must name.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function terms( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$org_id = (int) $request->get_param( 'id' );

		if ( null === $this->data->organization( $org_id ) ) {
			return new WP_Error( 'aggr_org_not_found', __( 'That organization no longer exists.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( $this->accounts->terms_for( $org_id ), 200 );
	}

	/**
	 * Changes an organization's billing terms.
	 *
	 * The workflow's errors already carry their status (403, 404, 409 for a
	 * stale revision, 422), so they are returned as they are.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function set_terms( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->accounts->set_terms(
			(int) $request->get_param( 'id' ),
			(string) $request->get_param( 'terms' ),
			(int) $request->get_param( 'net_days' ),
			(int) $request->get_param( 'revision' )
		);

		return is_wp_error( $result ) ? $result : $this->refreshed( $request );
	}

	/**
	 * Moves one organization between active and suspended.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function set_state( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$org_id = (int) $request->get_param( 'id' );
		$state  = (string) $request->get_param( 'state' );

		$result = $this->manager->set_state( $org_id, $state );

		if ( is_wp_error( $result ) ) {
			return new WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				array(
					'status' => match ( $result->get_error_code() ) {
						'aggr_forbidden'              => 403,
						'aggr_org_not_found' => 404,
						default                       => 400,
					},
				)
			);
		}

		return $this->refreshed( $request );
	}

	/**
	 * Renames one organization.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function rename( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->settle(
			$this->membership->rename(
				(int) $request->get_param( 'id' ),
				(string) $request->get_param( 'name' ),
				get_current_user_id()
			),
			$request
		);
	}

	/**
	 * Moves ownership to another member.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function transfer( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->settle(
			$this->membership->transfer(
				(int) $request->get_param( 'id' ),
				(int) $request->get_param( 'user_id' ),
				get_current_user_id()
			),
			$request
		);
	}

	/**
	 * Invites one person into the organization.
	 *
	 * Staff invite rather than add. A membership that the person never agreed to
	 * would put another organization's unpublished work in front of them without
	 * their knowledge, and the invitation is also what creates the account when
	 * there is not one yet.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function invite( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->settle(
			$this->membership->invite(
				(int) $request->get_param( 'id' ),
				(string) $request->get_param( 'email' ),
				get_current_user_id()
			),
			$request
		);
	}

	/**
	 * Creates an advertiser that has not signed up, inviting its contact when given.
	 *
	 * 201 even when the invitation failed: the advertiser exists either way,
	 * and `invite_error` says what did not happen.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->creation->create( (string) $request->get_param( 'name' ), (string) $request->get_param( 'email' ) );

		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
	}

	/**
	 * Removes one member.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function remove_member( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->settle(
			$this->membership->remove(
				(int) $request->get_param( 'id' ),
				(int) $request->get_param( 'user_id' ),
				get_current_user_id()
			),
			$request
		);
	}

	/**
	 * Turns a workflow result into a response, or an error with a status.
	 *
	 * @param true|WP_Error   $result  Workflow outcome.
	 * @param WP_REST_Request $request The request, for the page to return.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|WP_Error
	 */
	private function settle( bool|WP_Error $result, WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return is_wp_error( $result ) ? self::as_response_error( $result ) : $this->refreshed( $request );
	}

	/**
	 * The roster as the server now holds it.
	 *
	 * @param WP_REST_Request $request The request, for the page to return.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function refreshed( WP_REST_Request $request ): WP_REST_Response {
		$org_id = (int) $request->get_param( 'id' );

		/*
		 * Both halves, because a write moves both.
		 *
		 * `view` is the page the client is on, rebuilt — a rename reorders the
		 * list, a suspension can move a row out of an active filter. The
		 * affected organization is sent whole, roster included, because the
		 * members modal is open on it and would otherwise be showing the
		 * roster from before the change it just made.
		 */
		return new WP_REST_Response(
			array(
				'view'         => $this->page_for( $request ),
				'organization' => $org_id > 0 ? $this->data->organization( $org_id ) : null,
			),
			200
		);
	}

	/**
	 * Gives a workflow error an HTTP status without rewording it.
	 *
	 * The workflow's messages are written for the person reading the screen, so
	 * they travel unchanged. Only the status is decided here.
	 *
	 * @param WP_Error $error Workflow error.
	 * @return WP_Error
	 */
	private static function as_response_error( WP_Error $error ): WP_Error {
		$code = $error->get_error_code();

		$status = match ( $code ) {
			'aggr_forbidden', 'aggr_org_access_denied' => 403,
			'aggr_org_not_found' => 404,
			default => 400,
		};

		$message = $error->get_error_message();

		return new WP_Error(
			$code,
			'' !== $message ? $message : __( 'That change could not be made.', 'aggressive-ads' ),
			array( 'status' => $status )
		);
	}
}
