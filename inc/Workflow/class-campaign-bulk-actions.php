<?php
/**
 * One staff action applied to many campaigns.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use Throwable;
use WP_Error;

/**
 * Runs a safe action over up to fifty campaigns, one at a time.
 *
 * Each campaign goes through the same workflow as the single action — the
 * state machine for claim, release, pause and resume, Campaign_Owners for the
 * owner — so authorization, guards and audit are decided per campaign there,
 * not here. A campaign the action does not apply to (claiming one that is not
 * waiting, pausing one that is not running) is refused before the workflow
 * is asked, so a bulk request can only ever make the move its name says.
 * Nothing is rolled back because another campaign was refused or failed;
 * the result says what happened to each.
 *
 * Approving and rejecting are deliberately not here: each needs its own look.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Campaign_Bulk_Actions {

	/** Campaigns one request may carry. */
	public const MAX_ITEMS = 50;

	public const ACTION_ASSIGN_OWNER  = 'assign_owner';
	public const ACTION_CLAIM         = 'claim';
	public const ACTION_RELEASE       = 'release';
	public const ACTION_PAUSE         = 'pause';
	public const ACTION_RESUME        = 'resume';
	public const ACTION_OFFER_RENEWAL = 'offer_renewal';

	public const DONE    = 'done';
	public const REFUSED = 'refused';
	public const FAILED  = 'failed';

	/**
	 * Each transition action: the statuses it starts from and where it goes.
	 */
	private const MOVES = array(
		self::ACTION_CLAIM   => array(
			'from' => array( Post_Statuses::SUBMITTED ),
			'to'   => Post_Statuses::REVIEW,
		),
		self::ACTION_RELEASE => array(
			'from' => array( Post_Statuses::REVIEW ),
			'to'   => Post_Statuses::SUBMITTED,
		),
		self::ACTION_PAUSE   => array(
			'from' => array( Post_Statuses::SCHEDULED, Post_Statuses::LIVE ),
			'to'   => Post_Statuses::PAUSED,
		),
		self::ACTION_RESUME  => array(
			'from' => array( Post_Statuses::PAUSED ),
			'to'   => Post_Statuses::SCHEDULED,
		),
	);

	/**
	 * Constructor.
	 *
	 * @param Campaign_State_Machine $machine   Status transitions.
	 * @param Campaign_Owners        $owners    Account owners.
	 * @param Campaign_Renewals      $renewals  Renewal offers.
	 * @param Campaign_Repository    $campaigns Campaign persistence.
	 * @param Rate_Limiter           $limiter   Per-user request limit.
	 * @param Audit_Repository       $audit     Audit trail.
	 */
	public function __construct(
		private readonly Campaign_State_Machine $machine,
		private readonly Campaign_Owners $owners,
		private readonly Campaign_Renewals $renewals,
		private readonly Campaign_Repository $campaigns,
		private readonly Rate_Limiter $limiter,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Every action a bulk request may name.
	 *
	 * @return list<string>
	 */
	public static function actions(): array {
		return array( self::ACTION_ASSIGN_OWNER, self::ACTION_CLAIM, self::ACTION_RELEASE, self::ACTION_PAUSE, self::ACTION_RESUME, self::ACTION_OFFER_RENEWAL );
	}

	/**
	 * Applies one action to each campaign.
	 *
	 * @param string     $action       One of actions().
	 * @param array<int> $campaign_ids Campaigns; duplicates are applied once.
	 * @param int        $owner_id     For assign_owner: the owner, or 0 to clear.
	 * @return list<array{id: int, outcome: string, code: string, message: string}>|WP_Error
	 */
	public function run( string $action, array $campaign_ids, int $owner_id = 0 ): array|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		if ( ! in_array( $action, self::actions(), true ) ) {
			return self::error( 'aggr_bulk_action_unknown', __( 'That action cannot be applied to several campaigns.', 'aggressive-ads' ), 422 );
		}

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $campaign_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return self::error( 'aggr_bulk_empty', __( 'Select at least one campaign.', 'aggressive-ads' ), 422 );
		}

		if ( count( $ids ) > self::MAX_ITEMS ) {
			return self::error(
				'aggr_bulk_too_many',
				/* translators: %d: the most campaigns one action may cover. */
				sprintf( __( 'Select at most %d campaigns at a time.', 'aggressive-ads' ), self::MAX_ITEMS ),
				422
			);
		}

		$allowed = $this->limiter->attempt( Rate_Limiter::ACTION_BULK, get_current_user_id() );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$results = array();

		foreach ( $ids as $campaign_id ) {
			$results[] = $this->one( $action, $campaign_id, $owner_id );
		}

		return $results;
	}

	/**
	 * Applies the action to one campaign and says what happened.
	 *
	 * @param string $action      Action.
	 * @param int    $campaign_id Campaign.
	 * @param int    $owner_id    Owner, for assign_owner.
	 * @return array{id: int, outcome: string, code: string, message: string}
	 */
	private function one( string $action, int $campaign_id, int $owner_id ): array {
		try {
			$result = $this->apply( $action, $campaign_id, $owner_id );
		} catch ( Throwable $error ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'campaign.bulk_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'campaign',
					object_id: $campaign_id,
					org_id: $this->campaigns->org_id( $campaign_id ),
					message: 'Bulk campaign action failed.',
					context: array(
						'action' => $action,
						'error'  => $error::class,
					),
					actor_user_id: get_current_user_id()
				)
			);

			return self::result( $campaign_id, self::FAILED, 'aggr_bulk_failed', __( 'Something went wrong. Nothing else was changed for this campaign.', 'aggressive-ads' ) );
		}

		if ( is_wp_error( $result ) ) {
			return self::result( $campaign_id, self::REFUSED, (string) $result->get_error_code(), $result->get_error_message() );
		}

		return self::result( $campaign_id, self::DONE, '', '' );
	}

	/**
	 * The single-campaign workflow behind each action.
	 *
	 * @param string $action      Action.
	 * @param int    $campaign_id Campaign.
	 * @param int    $owner_id    Owner, for assign_owner.
	 * @return true|WP_Error
	 */
	private function apply( string $action, int $campaign_id, int $owner_id ): bool|WP_Error {
		if ( self::ACTION_ASSIGN_OWNER === $action ) {
			return $this->owners->assign( $campaign_id, $owner_id );
		}

		if ( self::ACTION_OFFER_RENEWAL === $action ) {
			return $this->renewals->offer( $campaign_id );
		}

		if ( ! $this->campaigns->exists( $campaign_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		$move = self::MOVES[ $action ];

		if ( ! in_array( $this->campaigns->status( $campaign_id ), $move['from'], true ) ) {
			return self::error( 'aggr_bulk_not_applicable', self::not_applicable( $action ), 409 );
		}

		return $this->machine->apply( $campaign_id, $move['to'] );
	}

	/**
	 * Why the action does not apply to a campaign in its current status.
	 *
	 * @param string $action Action.
	 * @return string
	 */
	private static function not_applicable( string $action ): string {
		return match ( $action ) {
			self::ACTION_CLAIM   => __( 'It is not waiting for review.', 'aggressive-ads' ),
			self::ACTION_RELEASE => __( 'It is not in review.', 'aggressive-ads' ),
			self::ACTION_PAUSE   => __( 'It is not scheduled or running.', 'aggressive-ads' ),
			default              => __( 'It is not paused.', 'aggressive-ads' ),
		};
	}

	/**
	 * One campaign's result.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $outcome     done, refused or failed.
	 * @param string $code        Error code, or empty.
	 * @param string $message     Why, or empty.
	 * @return array{id: int, outcome: string, code: string, message: string}
	 */
	private static function result( int $campaign_id, string $outcome, string $code, string $message ): array {
		return array(
			'id'      => $campaign_id,
			'outcome' => $outcome,
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * A refusal with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message What the person reads.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
