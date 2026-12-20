<?php
/**
 * Reading placements.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Placement_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Placement_Manager;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The placements an advertiser can buy, and the catalogue staff maintain.
 *
 * Shared catalogue. Advertisers (portal) and editors (block inserter) may
 * read it. The response is width, height, name, and slug — never orphan
 * mapping meta, never a provider id.
 *
 * Reading and writing are separated by capability rather than by class: any
 * advertiser may see what is on offer, only `aggr_manage_placements` may decide
 * what is. The write half is what the Placements screen posts to.
 */
final class Placements_Controller implements Service {

	/**
	 * Constructor.
	 *
	 * @param Placement_Repository           $placements Placement persistence.
	 * @param Placement_Manager              $manager    Staff catalogue writes.
	 * @param Placement_Data                 $data       Catalogue view for the staff screen.
	 * @param Creative_Assignment_Repository $assignments Live candidates, for the rotation hint.
	 */
	public function __construct(
		private readonly Placement_Repository $placements,
		private readonly Placement_Manager $manager,
		private readonly Placement_Data $data,
		private readonly Creative_Assignment_Repository $assignments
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
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		Api::register_route(
			'/placements',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(),
			)
		);

		/*
		 * Not POST /placements. That path is the advertiser-readable catalogue,
		 * and hanging a staff write off the same route means one permission
		 * callback deciding two different questions the first time somebody
		 * adds a method to it.
		 */
		Api::register_route(
			'/placements/catalogue',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'write_permission' ),
				'args'                => array(),
			)
		);

		Api::register_route(
			'/placements/(?P<id>\d+)',
			array(
				'methods'             => 'PATCH',
				'callback'            => array( $this, 'update' ),
				'permission_callback' => array( $this, 'write_permission' ),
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
	 * Whether the caller may use the portal at all.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		return current_user_can( Capabilities::ACCESS_PORTAL )
			|| current_user_can( 'edit_posts' )
			|| current_user_can( 'edit_theme_options' );
	}

	/**
	 * Whether the caller may change the catalogue.
	 *
	 * A different capability from reading it. Every advertiser sees the
	 * placements on offer; only staff decide what is offered, because a slot
	 * slug is what a published page renders an ad into.
	 *
	 * @return bool
	 */
	public function write_permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::MANAGE_PLACEMENTS );
	}

	/**
	 * Creates one placement.
	 *
	 * Thin over Placement_Manager, which owns validation, the capability check
	 * it repeats for its own audit trail, and the stable error codes. There is
	 * no second rule set here and there must not be one: the manager is what
	 * the integration tests exercise, so anything decided here would be
	 * untested by construction.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->manager->create( self::fields( $request ) );

		if ( is_wp_error( $result ) ) {
			return self::as_response_error( $result );
		}

		return new WP_REST_Response(
			array(
				'id'   => $result,
				'view' => $this->data->view(),
			),
			201
		);
	}

	/**
	 * Updates one placement.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$result = $this->manager->update( (int) $request->get_param( 'id' ), self::fields( $request ) );

		if ( is_wp_error( $result ) ) {
			return self::as_response_error( $result );
		}

		return new WP_REST_Response( array( 'view' => $this->data->view() ), 200 );
	}

	/**
	 * Gives a workflow error an HTTP status without rewording it.
	 *
	 * The manager's messages are already translated and already written for the
	 * person reading the screen, so they travel to the client unchanged. Only
	 * the status is decided here, because the workflow has no opinion about HTTP.
	 *
	 * @param WP_Error $error Workflow error.
	 * @return WP_Error
	 */
	private static function as_response_error( WP_Error $error ): WP_Error {
		$status = match ( $error->get_error_code() ) {
			'aggr_forbidden'           => 403,
			'aggr_placement_not_found' => 404,
			default                    => 400,
		};

		return new WP_Error(
			$error->get_error_code(),
			$error->get_error_message(),
			array( 'status' => $status )
		);
	}

	/**
	 * The catalogue fields, allowlisted by name.
	 *
	 * Reading a fixed list rather than whatever arrived is what stops an extra
	 * key in the body from reaching the workflow. Values are shaped only to
	 * their type here; whether they are allowed is the manager's decision.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function fields( WP_REST_Request $request ): array {
		$body = $request->get_json_params();
		$body = is_array( $body ) ? $body : array();

		$string = static fn ( mixed $value ): string => is_string( $value ) ? $value : '';
		$number = static fn ( mixed $value ): int => is_numeric( $value ) ? (int) $value : 0;
		$switch = static fn ( mixed $value ): bool => ! empty( $value );
		$list   = static fn ( mixed $value ): array => is_array( $value ) ? $value : array();

		$types = array(
			'name'                 => $string,
			'slug'                 => $string,
			'size_preset'          => $string,
			'size_width'           => $number,
			'size_height'          => $number,
			'sort_order'           => $number,
			'is_active'            => $switch,
			'house_attachment_id'  => $number,
			'house_click_url'      => $string,
			'house_alt'            => $string,
			'house_same_tab'       => $switch,
			'refresh_enabled'      => $switch,
			'refresh_seconds'      => $number,
			'refresh_max_per_view' => $number,
			'max_bytes'            => $number,
			'breakpoints'          => $list,
			'groups'               => $list,
		);

		/*
		 * Only the keys the client named. An absent one means "unchanged",
		 * never "cleared": forced to zero, a `refresh_seconds` nobody
		 * mentioned becomes the one-second floor, a missing limit resets one a
		 * publisher had loosened, missing breakpoints make a responsive
		 * placement fixed, and missing groups unfile it, none of it visible on
		 * the screen that sent the change. `Placement_Manager::update()` keeps
		 * what is stored for each.
		 */
		$fields = array();

		foreach ( $types as $key => $cast ) {
			if ( array_key_exists( $key, $body ) ) {
				$fields[ $key ] = $cast( $body[ $key ] );
			}
		}

		return $fields;
	}

	/**
	 * Whether this placement permits a slot to rotate at all.
	 *
	 * Both halves of the policy, not just the flag: a placement with refresh
	 * enabled and a zero per-view cap rotates nothing, and reporting it as
	 * rotating would send the editor's reassurance in the wrong direction.
	 *
	 * @param int $placement_id Placement post id.
	 * @return bool
	 */
	private function rotation_allowed( int $placement_id ): bool {
		$policy = $this->placements->refresh_policy( $placement_id );

		return $policy->enabled && $policy->max_per_view > 0;
	}

	/**
	 * Every placement currently on offer.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$placements = array();

		// How many rivals are live in each slot is the publisher's business.
		// Only the block editor asks, so an advertiser is not told.
		$publisher = current_user_can( 'edit_posts' ) || current_user_can( 'edit_theme_options' );

		foreach ( $this->placements->active_ids() as $placement_id ) {
			$size   = $this->placements->size( $placement_id );
			$parsed = Campaign_Rules::parse_size( $size );

			$row = array(
				'id'        => $placement_id,
				'name'      => $this->placements->name( $placement_id ),
				'slug'      => $this->placements->slug( $placement_id ),
				'size'      => $size,
				'width'     => null === $parsed ? 0 : $parsed[0],
				'height'    => null === $parsed ? 0 : $parsed[1],

				// Everything an upload form needs to tell somebody what to
				// prepare *before* they try, rather than after a rejection.
				'accepts'   => Upload_Rules::ALLOWED_MIME,
				'max_bytes' => $this->placements->max_bytes( $placement_id ),

				/*
				 * The publisher's refresh policy, because the block's own rotate
				 * toggle is ANDed with it — `Domain\Slot_Options` resolves
				 * `rotate && $policy->enabled && $policy->max_per_view > 0`. An
				 * editor that cannot read this shows a switch that silently does
				 * nothing on every placement that has not opted in, which is the
				 * default.
				 */
				'rotates'   => $this->rotation_allowed( $placement_id ),
			);

			/*
			 * How many creatives could be chosen for this placement right now.
			 *
			 * Rotation needs two. `view.js` stops at `servable < 2`, because
			 * re-drawing the only creative there is would mint an impression
			 * of an unchanged advertisement every interval — and nothing said
			 * so anywhere, so a publisher with one creative saw a rotation
			 * setting that was on and a slot that never changed.
			 *
			 * A count for right now, not a promise: eligibility is decided per
			 * request, and a campaign can start or a cap can bite between this
			 * and the next fill.
			 */
			if ( $publisher ) {
				$row['candidates'] = count( $this->assignments->candidates_for_placement( $placement_id, time() ) );
			}

			$placements[] = $row;
		}

		return new WP_REST_Response( array( 'placements' => $placements ), 200 );
	}
}
