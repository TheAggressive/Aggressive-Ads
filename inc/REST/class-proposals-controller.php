<?php
/**
 * Staff REST routes for proposals.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Admin\Proposal_Data;
use Aggressive\Ads\Admin\Review_Screen;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Portal\Date_Input;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Proposal_Conversion;
use Aggressive\Ads\Workflow\Proposals;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `/proposals`: list, create, read, save the draft, approve a discount, send
 * and withdraw. Every action goes through `Workflow\Proposals`, which repeats
 * the permission check; these permission callbacks only keep anonymous and
 * advertiser requests out early.
 *
 * Dates arrive as site-local `YYYY-MM-DD` and are converted here with the same
 * `Date_Input` the campaign routes use, so a browser in another timezone
 * cannot shift a flight.
 *
 * @phpstan-import-type Version from Proposal_Repository
 */
final class Proposals_Controller implements Service {

	/** Longest text to look for. */
	private const MAX_SEARCH = 100;


	/**
	 * Wires the routes to the workflow.
	 *
	 * @param Proposals           $proposals  Workflow.
	 * @param Proposal_Conversion $conversion Turns accepted lines into campaigns.
	 * @param Proposal_Data       $data       The list as the staff screen shows it.
	 */
	public function __construct(
		private readonly Proposals $proposals,
		private readonly Proposal_Conversion $conversion,
		private readonly Proposal_Data $data
	) {
	}

	/** Registers the routes when the REST server starts. */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/** Declares the routes and their argument schemas. */
	public function register_routes(): void {
		$id   = array(
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		);
		$read = array(
			'version'    => array(
				'type'     => 'integer',
				'minimum'  => 1,
				'required' => true,
			),
			'terms_hash' => array(
				'type'     => 'string',
				'pattern'  => '^[0-9a-f]{64}$',
				'required' => true,
			),
		);

		Api::register_route(
			'/proposals',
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
						'state'  => array(
							'type'    => 'string',
							'enum'    => array_merge( array( '' ), Proposal_Rules::STATES ),
							'default' => '',
						),
						'search' => array(
							'type'              => 'string',
							'maxLength'         => self::MAX_SEARCH,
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
						'org_id'   => $id,
						'owner_id' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					),
				),
			)
		);

		Api::register_route(
			'/proposals/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'read' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'id' => $id ),
			)
		);

		Api::register_route(
			'/proposals/(?P<id>\d+)/draft',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'save' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $read + array(
					'id'    => $id,
					'note'  => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => Proposal_Rules::MAX_NOTE,
					),
					'lines' => array(
						'type'     => 'array',
						'maxItems' => Proposal_Rules::MAX_LINES,
						'default'  => array(),
						'items'    => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'package_id'  => array(
									'type'     => 'integer',
									'minimum'  => 1,
									'required' => true,
								),
								'start_date'  => array(
									'type'     => 'string',
									'format'   => 'date',
									'required' => true,
								),
								'end_date'    => array(
									'type'    => 'string',
									'default' => '',
								),
								'price_minor' => array(
									'type'     => 'integer',
									'minimum'  => 0,
									'required' => true,
								),
								'goal_type'   => array(
									'type'    => 'string',
									'enum'    => array_merge( array( '' ), Proposal_Rules::GOAL_TYPES ),
									'default' => '',
								),
								'goal_amount' => array(
									'type'    => 'integer',
									'minimum' => 0,
									'default' => 0,
								),
							),
						),
					),
				),
			)
		);

		Api::register_route(
			'/proposals/(?P<id>\d+)/discount-approval',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'approve_discount' ),
				'permission_callback' => array( $this, 'billing_permission' ),
				'args'                => $read + array(
					'id'     => $id,
					'reason' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => Proposal_Rules::MAX_REASON,
					),
				),
			)
		);

		Api::register_route(
			'/proposals/(?P<id>\d+)/send',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'send' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $read + array(
					'id'           => $id,
					'expires_days' => array(
						'type'     => 'integer',
						'minimum'  => Proposal_Rules::MIN_EXPIRY_DAYS,
						'maximum'  => Proposal_Rules::MAX_EXPIRY_DAYS,
						'required' => true,
					),
				),
			)
		);

		Api::register_route(
			'/proposals/(?P<id>\d+)/withdraw',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'withdraw' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'id' => $id ),
			)
		);

		Api::register_route(
			'/proposals/(?P<id>\d+)/convert',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'convert' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array( 'id' => $id ),
			)
		);
	}

	/** Staff who review campaigns manage proposals. */
	public function permission(): bool {
		return current_user_can( Capabilities::REVIEW_CAMPAIGNS );
	}

	/** Only billing managers approve discounts. */
	public function billing_permission(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING );
	}

	/**
	 * One page of proposals.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$view = $this->data->view( (string) $request->get_param( 'state' ), (int) $request->get_param( 'page' ), (string) $request->get_param( 'search' ) );

		return is_wp_error( $view ) ? $view : new WP_REST_Response( $view );
	}

	/**
	 * Starts a proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = $this->proposals->create( (int) $request->get_param( 'org_id' ), (int) $request->get_param( 'owner_id' ) );

		return is_wp_error( $id ) ? $id : $this->respond( $id, 201 );
	}

	/**
	 * One proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->respond( (int) $request->get_param( 'id' ) );
	}

	/**
	 * Saves the draft, converting site-local dates first.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$lines = array();

		foreach ( (array) $request->get_param( 'lines' ) as $line ) {
			$start = Date_Input::parse( (string) ( $line['start_date'] ?? '' ), false );
			$end   = Date_Input::parse( (string) ( $line['end_date'] ?? '' ), true );

			if ( is_wp_error( $start ) ) {
				return $start;
			}

			if ( is_wp_error( $end ) ) {
				return $end;
			}

			$lines[] = array(
				'package_id'  => (int) ( $line['package_id'] ?? 0 ),
				'start_ts'    => $start,
				'end_ts'      => $end,
				'price_minor' => (int) ( $line['price_minor'] ?? 0 ),
				'goal_type'   => (string) ( $line['goal_type'] ?? '' ),
				'goal_amount' => (int) ( $line['goal_amount'] ?? 0 ),
			);
		}

		$id    = (int) $request->get_param( 'id' );
		$saved = $this->proposals->save( $id, (int) $request->get_param( 'version' ), (string) $request->get_param( 'terms_hash' ), $lines, (string) $request->get_param( 'note' ) );

		return is_wp_error( $saved ) ? $saved : $this->respond( $id );
	}

	/**
	 * Approves a discount for the terms read.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function approve_discount( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->proposals->approve_discount( $id, (int) $request->get_param( 'version' ), (string) $request->get_param( 'terms_hash' ), (string) $request->get_param( 'reason' ) );

		return is_wp_error( $result ) ? $result : $this->respond( $id );
	}

	/**
	 * Sends the draft.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function send( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->proposals->send( $id, (int) $request->get_param( 'version' ), (string) $request->get_param( 'terms_hash' ), (int) $request->get_param( 'expires_days' ) );

		return is_wp_error( $result ) ? $result : $this->respond( $id );
	}

	/**
	 * Withdraws the proposal.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function withdraw( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->proposals->withdraw( $id );

		return is_wp_error( $result ) ? $result : $this->respond( $id );
	}

	/**
	 * Retries the lines of an accepted proposal that did not convert.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function convert( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (int) $request->get_param( 'id' );
		$result = $this->conversion->retry( $id );

		return is_wp_error( $result ) ? $result : $this->respond( $id );
	}

	/**
	 * The proposal as staff see it.
	 *
	 * @param int $id     Proposal.
	 * @param int $status HTTP status.
	 * @return WP_REST_Response|WP_Error
	 */
	private function respond( int $id, int $status = 200 ): WP_REST_Response|WP_Error {
		$view = $this->proposals->view( $id );

		if ( is_wp_error( $view ) ) {
			return $view;
		}

		$timezone = wp_timezone();
		$version  = $view['version'];
		$lines    = array_map(
			static fn ( array $line ): array => $line + array(
				'start_date'   => wp_date( 'Y-m-d', $line['start_ts'], $timezone ),
				'end_date'     => wp_date( 'Y-m-d', $line['end_ts'], $timezone ),
				'campaign_url' => $line['campaign_id'] > 0 ? Review_Screen::campaign_url( $line['campaign_id'] ) : '',
			),
			$version['lines']
		);

		return new WP_REST_Response(
			array(
				'proposal'              => $view['proposal'],
				'version'               => array(
					'version'         => $version['version'],
					'currency'        => $version['currency'],
					'total_minor'     => $version['total_minor'],
					'terms_hash'      => $version['terms_hash'],
					'note'            => $version['note'],
					'lines'           => $lines,
					'discount_reason' => $version['discount_reason'],
					'expires_at_ts'   => $version['expires_at_ts'],
					'sent_at_ts'      => $version['sent_at_ts'],
					'decision'        => $version['decision'],
				),
				'needsDiscountApproval' => $view['needs_discount_approval'],
				'discountApproved'      => $view['discount_approved'],
			),
			$status
		);
	}
}
