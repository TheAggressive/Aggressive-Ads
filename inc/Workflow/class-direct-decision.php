<?php
/**
 * Deciding a campaign nobody has claimed yet, in one step.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Domain\Transition_Table;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use WP_Error;

/**
 * A campaign is claimed before it is approved or rejected, so that two
 * reviewers cannot decide it at once and its advertiser cannot take it back
 * halfway through. Asking a lone reviewer to press "Start review", wait, and
 * then press "Approve" bought them nothing: this takes both steps for them.
 *
 * It adds no edge to the transition table. Both moves go through the state
 * machine with their own capabilities, guards and audit rows, exactly as two
 * presses would, and a decision that cannot be completed gives the campaign
 * back to the queue.
 *
 * **What was decided is what was read.** Until the claim, the advertiser can
 * withdraw, change and resubmit. Starting a review used to redraw the screen
 * with the version being held; here the caller names the revision it was
 * showing, and any other one is refused so it can be read first.
 */
final class Direct_Decision {

	/**
	 * The decisions that can be taken straight from the queue.
	 */
	public const TARGETS = array( Post_Statuses::REJECTED, Post_Statuses::APPROVED );

	/**
	 * Receives the collaborators.
	 *
	 * @param Campaign_State_Machine $machine   Applies both moves.
	 * @param Transition_Guards      $guards    Checks the decision before anything is claimed.
	 * @param Campaign_Repository    $campaigns Campaign reads.
	 * @param Rate_Limiter           $limiter   The transition limit every decision counts against.
	 */
	public function __construct(
		private readonly Campaign_State_Machine $machine,
		private readonly Transition_Guards $guards,
		private readonly Campaign_Repository $campaigns,
		private readonly Rate_Limiter $limiter
	) {
	}

	/**
	 * Whether the current user could take this decision on a claimed campaign.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $to          Target status.
	 * @return bool
	 */
	public static function allows( int $campaign_id, string $to ): bool {
		$decision = in_array( $to, self::TARGETS, true ) ? Transition_Table::find( Post_Statuses::REVIEW, $to ) : null;

		if ( null === $decision || ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return false;
		}

		foreach ( $decision->capabilities as $capability ) {
			if ( ! current_user_can( $capability, $campaign_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Claims a submitted campaign and decides it.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $to          One of TARGETS.
	 * @param int    $revision    The submission the reviewer was reading.
	 * @param string $notes       Advertiser-facing reason, required to reject.
	 * @return true|WP_Error
	 */
	public function decide( int $campaign_id, string $to, int $revision, string $notes ): bool|WP_Error {
		if ( ! self::allows( $campaign_id, $to ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$limited = $this->limiter->attempt( Rate_Limiter::ACTION_TRANSITION, get_current_user_id() );

		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		if ( ! $this->campaigns->exists( $campaign_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		if ( Post_Statuses::SUBMITTED !== $this->campaigns->status( $campaign_id ) ) {
			return self::error( 'aggr_not_waiting', __( 'This campaign is no longer waiting for review. Somebody else may have picked it up.', 'aggressive-ads' ), 409 );
		}

		if ( $revision !== $this->campaigns->revision( $campaign_id ) ) {
			return self::changed();
		}

		$context  = '' === trim( $notes ) ? array() : array( 'review_notes' => $notes );
		$decision = Transition_Table::find( Post_Statuses::REVIEW, $to );
		$ready    = $this->guards->check( null === $decision ? array() : $decision->guards, $campaign_id, $context );

		// Asked before the claim, so a campaign that is not ready is never
		// taken out of the queue and put back for the advertiser to see.
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$claimed = $this->machine->apply( $campaign_id, Post_Statuses::REVIEW );

		if ( is_wp_error( $claimed ) ) {
			return $claimed;
		}

		// Held from here on; this is the version that will be decided.
		$decided = $revision === $this->campaigns->revision( $campaign_id )
			? $this->machine->apply( $campaign_id, $to, $context )
			: self::changed();

		if ( is_wp_error( $decided ) ) {
			$this->machine->apply( $campaign_id, Post_Statuses::SUBMITTED );
		}

		return $decided;
	}

	/**
	 * The advertiser sent in another version while this one was being read.
	 *
	 * @return WP_Error
	 */
	private static function changed(): WP_Error {
		return self::error( 'aggr_campaign_changed', __( 'The advertiser changed this campaign after you opened it. This is the new version: check it, then decide.', 'aggressive-ads' ), 409 );
	}

	/**
	 * A refusal with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
