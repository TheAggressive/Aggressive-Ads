<?php
/**
 * Who on the staff is responsible for a campaign.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * The one writer of a campaign's account owner.
 *
 * The account owner is the staff user responsible for the campaign's
 * commercial life: an advertiser's messages go to them, and a renewal or
 * make-good inherits them. It is not the review claim (`reviewed_by`), which
 * ends with the review.
 *
 * Assigning is staff work on the campaign (`aggr_review_campaigns` and the
 * right to edit it) and names someone who can review campaigns, because the
 * owner is who answers the advertiser. It changes nothing the advertiser
 * submitted, so it neither takes nor bumps the campaign's revision; each
 * change is audited with the owner it replaced.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Campaign_Owners {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Repository $campaigns Campaign persistence.
	 * @param Audit_Repository    $audit     Audit trail.
	 */
	public function __construct(
		private readonly Campaign_Repository $campaigns,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Sets or clears a campaign's account owner.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $owner_id    Staff user, or 0 for none.
	 * @return true|WP_Error
	 */
	public function assign( int $campaign_id, int $owner_id ): bool|WP_Error {
		if ( ! $this->campaigns->exists( $campaign_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		if ( ! Capabilities::current_user_reviews_campaign( $campaign_id ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		if ( $owner_id < 0 || ( $owner_id > 0 && ! self::can_own( $owner_id ) ) ) {
			return self::error( 'aggr_owner_not_staff', __( 'Choose someone who reviews campaigns.', 'aggressive-ads' ), 422 );
		}

		$previous = $this->campaigns->account_owner( $campaign_id );

		if ( $previous === $owner_id ) {
			return true;
		}

		$this->write( $campaign_id, $previous, $owner_id, array() );

		return true;
	}

	/**
	 * Gives a campaign a workflow created the staff member responsible for
	 * it, such as the owner of the proposal a line was converted from. Not a
	 * person's action, so nobody's permission is asked; someone who can no
	 * longer own campaigns is skipped and the queue's fallback applies.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param int                  $owner_id    Staff user.
	 * @param array<string, mixed> $context     Why, for the audit entry.
	 * @return void
	 */
	public function adopt( int $campaign_id, int $owner_id, array $context ): void {
		$previous = $this->campaigns->account_owner( $campaign_id );

		if ( $owner_id <= 0 || $previous === $owner_id || ! self::can_own( $owner_id ) ) {
			return;
		}

		$this->write( $campaign_id, $previous, $owner_id, $context );
	}

	/**
	 * Carries a campaign's owner to the campaign made from it.
	 *
	 * Called by the workflow that made the new campaign, which has already
	 * authorized that; the advertiser accepting a renewal could not assign an
	 * owner themselves, and should not need to.
	 *
	 * @param int $from_id The source campaign.
	 * @param int $to_id   The campaign made from it.
	 * @return void
	 */
	public function inherit( int $from_id, int $to_id ): void {
		$owner_id = $this->effective_owner( $from_id );
		$previous = $this->campaigns->account_owner( $to_id );

		if ( 0 === $owner_id || $previous === $owner_id ) {
			return;
		}

		$this->write( $to_id, $previous, $owner_id, array( 'carried_from' => $from_id ) );
	}

	/**
	 * Stores the owner and audits the change.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param int                  $previous    The owner it replaces, or 0.
	 * @param int                  $owner_id    The new owner, or 0.
	 * @param array<string, mixed> $context     Extra audit context.
	 * @return void
	 */
	private function write( int $campaign_id, int $previous, int $owner_id, array $context ): void {
		$this->campaigns->set_account_owner( $campaign_id, $owner_id );

		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.owner_changed',
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				message: 'Campaign account owner changed.',
				context: array(
					'from' => $previous,
					'to'   => $owner_id,
				) + $context,
				actor_user_id: get_current_user_id()
			)
		);
	}

	/**
	 * The campaign's owner if they can still act as one, otherwise 0.
	 *
	 * An owner who has since left the staff (or was deleted) owns nothing:
	 * their name would mislead and their inbox is the wrong place for an
	 * advertiser's message.
	 *
	 * @param int $campaign_id Campaign.
	 * @return int
	 */
	public function effective_owner( int $campaign_id ): int {
		$owner_id = $this->campaigns->account_owner( $campaign_id );

		return $owner_id > 0 && self::can_own( $owner_id ) ? $owner_id : 0;
	}

	/**
	 * Whether a user can be a campaign's account owner.
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function can_own( int $user_id ): bool {
		return $user_id > 0 && user_can( $user_id, Capabilities::REVIEW_CAMPAIGNS );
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
