<?php
/**
 * The conversation on a campaign between staff and its advertiser.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use Throwable;
use WP_Error;
use WP_Post;

/**
 * The one writer of campaign messages.
 *
 * Staff (`aggr_review_campaigns`) write internal or advertiser-visible
 * messages and may redact any message. A member of the campaign's
 * organization writes advertiser-visible messages only. The REST route, the
 * portal form and the transitions that leave feedback all come here, so the
 * authorization, the limits and the notification are decided once.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Campaign_Messages implements Service {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Message_Repository $messages  Message persistence.
	 * @param Campaign_Repository         $campaigns Campaign persistence.
	 * @param Org_Repository              $orgs      Organization membership.
	 * @param Rate_Limiter                $limiter   Per-user write limit.
	 * @param Audit_Repository            $audit     Audit trail.
	 */
	public function __construct(
		private readonly Campaign_Message_Repository $messages,
		private readonly Campaign_Repository $campaigns,
		private readonly Org_Repository $orgs,
		private readonly Rate_Limiter $limiter,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * A deleted campaign takes its conversation with it.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'before_delete_post', array( $this, 'delete_campaign' ), 10, 2 );
	}

	/**
	 * Removes a deleted campaign's messages.
	 *
	 * @param int          $post_id Post being deleted.
	 * @param WP_Post|null $post    The post.
	 * @return void
	 */
	public function delete_campaign( int $post_id, ?WP_Post $post = null ): void {
		if ( null !== $post && Post_Types::CAMPAIGN === $post->post_type ) {
			$this->messages->delete_for_campaign( $post_id );
		}
	}

	/**
	 * Posts one message as the current user.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $visibility  `internal` or `advertiser`; an advertiser may only use `advertiser`.
	 * @param string $body        Plain text.
	 * @return int|WP_Error The message id.
	 */
	public function post( int $campaign_id, string $visibility, string $body ): int|WP_Error {
		$author = $this->author( $campaign_id );

		if ( is_wp_error( $author ) ) {
			return $author;
		}

		if ( ! in_array( $visibility, array( Campaign_Message_Repository::INTERNAL, Campaign_Message_Repository::ADVERTISER ), true ) ) {
			return self::error( 'aggr_message_visibility_invalid', __( 'Choose who can see this message.', 'aggressive-ads' ), 422 );
		}

		if ( Campaign_Message_Repository::AUTHOR_ADVERTISER === $author && Campaign_Message_Repository::INTERNAL === $visibility ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$body = trim( $body );

		if ( '' === $body ) {
			return self::error( 'aggr_message_required', __( 'Write a message first.', 'aggressive-ads' ), 422 );
		}

		if ( mb_strlen( $body ) > Campaign_Message_Repository::MAX_BODY ) {
			return self::error( 'aggr_message_long', __( 'That message is too long.', 'aggressive-ads' ), 422 );
		}

		$limited = $this->limiter->attempt( Rate_Limiter::ACTION_MESSAGE, get_current_user_id() );

		if ( is_wp_error( $limited ) ) {
			return $limited;
		}

		$id = $this->messages->insert(
			array(
				'campaign_id' => $campaign_id,
				'org_id'      => $this->campaigns->org_id( $campaign_id ),
				'visibility'  => $visibility,
				'author_id'   => get_current_user_id(),
				'author_kind' => $author,
				'body'        => $body,
			)
		);

		if ( $id <= 0 ) {
			return self::error( 'aggr_message_not_saved', __( 'The message could not be saved. Please try again.', 'aggressive-ads' ), 500 );
		}

		$this->notify( $id, $campaign_id );

		return $id;
	}

	/**
	 * Blanks one message, keeping the row and recording who and why.
	 *
	 * @param int    $campaign_id Campaign the message must belong to.
	 * @param int    $message_id  Message.
	 * @param string $reason      Why.
	 * @return true|WP_Error
	 */
	public function redact( int $campaign_id, int $message_id, string $reason ): bool|WP_Error {
		if ( ! $this->is_staff_for( $campaign_id ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$reason = trim( $reason );

		if ( '' === $reason ) {
			return self::error( 'aggr_redaction_reason_required', __( 'Say why this message is being removed.', 'aggressive-ads' ), 422 );
		}

		if ( mb_strlen( $reason ) > Campaign_Message_Repository::MAX_REASON ) {
			return self::error( 'aggr_redaction_reason_long', __( 'That reason is too long.', 'aggressive-ads' ), 422 );
		}

		$message = $this->messages->find( $message_id );

		if ( null === $message || $message['campaign_id'] !== $campaign_id ) {
			return self::error( 'aggr_message_not_found', __( 'That message could not be found.', 'aggressive-ads' ), 404 );
		}

		if ( ! $this->messages->redact( $message_id, $campaign_id, get_current_user_id(), $reason ) ) {
			return self::error( 'aggr_message_already_redacted', __( 'That message has already been removed.', 'aggressive-ads' ), 409 );
		}

		// The body is deliberately not in the audit row: removing it from one
		// table only to copy it into another would remove nothing.
		$this->audit->insert(
			new Audit_Event(
				event: 'message.redacted',
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				message: 'Campaign message redacted.',
				context: array(
					'message_id' => $message_id,
					'visibility' => $message['visibility'],
					'reason'     => $reason,
				),
				actor_user_id: get_current_user_id()
			)
		);

		return true;
	}

	/**
	 * Records the review team's reason for a decision the advertiser must read.
	 *
	 * Called by the workflow that made the decision, which has already
	 * authorized it; its own notification carries the text, so this sends
	 * nothing.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $body        The feedback.
	 * @return void
	 */
	public function record_feedback( int $campaign_id, string $body ): void {
		$body = trim( $body );

		if ( '' === $body ) {
			return;
		}

		$this->messages->insert(
			array(
				'campaign_id' => $campaign_id,
				'org_id'      => $this->campaigns->org_id( $campaign_id ),
				'visibility'  => Campaign_Message_Repository::ADVERTISER,
				'kind'        => Campaign_Message_Repository::KIND_FEEDBACK,
				'author_id'   => get_current_user_id(),
				'author_kind' => get_current_user_id() > 0 ? Campaign_Message_Repository::AUTHOR_STAFF : Campaign_Message_Repository::AUTHOR_SYSTEM,
				'body'        => $body,
			)
		);
	}

	/**
	 * Who the current user writes as on this campaign, or why they cannot.
	 *
	 * @param int $campaign_id Campaign.
	 * @return string|WP_Error
	 */
	private function author( int $campaign_id ): string|WP_Error {
		if ( ! $this->campaigns->exists( $campaign_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		if ( $this->is_staff_for( $campaign_id ) ) {
			return Campaign_Message_Repository::AUTHOR_STAFF;
		}

		$user_id = get_current_user_id();
		$org_id  = $this->campaigns->org_id( $campaign_id );

		if (
			$user_id > 0
			&& $org_id > 0
			&& current_user_can( Capabilities::ACCESS_PORTAL )
			&& in_array( $org_id, $this->orgs->org_ids_for_user( $user_id ), true )
		) {
			return Campaign_Message_Repository::AUTHOR_ADVERTISER;
		}

		return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
	}

	/**
	 * Whether the current user is staff who may act on this campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return bool
	 */
	private function is_staff_for( int $campaign_id ): bool {
		return current_user_can( Capabilities::REVIEW_CAMPAIGNS ) && current_user_can( 'edit_aggr_campaign', $campaign_id );
	}

	/**
	 * Hands a new message to the mailer without letting a mail failure undo it.
	 *
	 * @param int $message_id  Message.
	 * @param int $campaign_id Campaign.
	 * @return void
	 */
	private function notify( int $message_id, int $campaign_id ): void {
		try {
			do_action( 'aggr_campaign_message_posted', $message_id );
		} catch ( Throwable $exception ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'campaign.notification_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'campaign',
					object_id: $campaign_id,
					org_id: $this->campaigns->org_id( $campaign_id ),
					message: $exception->getMessage(),
					context: array( 'message_id' => $message_id )
				)
			);
		}
	}

	/**
	 * A workflow error with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message Translated message.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
