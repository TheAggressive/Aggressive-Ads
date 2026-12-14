<?php
/**
 * Emails a new campaign message to the other side of the conversation.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Notification;

use Aggressive\Ads\Admin\Review_Screen;
use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Owners;
use RuntimeException;

/**
 * An advertiser's message goes to the review team; a staff message the
 * advertiser can see goes to the organization's members.
 *
 * **An internal message is never emailed, to anyone.** Staff read it where
 * they wrote it, and an email is a copy that leaves the site: the safest
 * internal note in an inbox is the one that was never sent. That is checked
 * before a recipient is resolved, so no recipient list can widen it.
 *
 * Each recipient is delivered once per message through the shared receipt,
 * and a failure is retried with P5's bounded schedule.
 */
final class Message_Mailer implements Service {

	/** Retry hook. */
	public const RETRY_HOOK = 'aggr_retry_message_notifications';

	/** Receipt and audit type. */
	private const TYPE = 'campaign_message';

	/**
	 * Constructor.
	 *
	 * @param Campaign_Message_Repository $messages  Messages.
	 * @param Campaign_Repository         $campaigns Campaigns.
	 * @param Org_Repository              $orgs      Organization members.
	 * @param User_Repository             $users     Staff recipients.
	 * @param Audit_Repository            $audit     Audit trail.
	 * @param Notification_Delivery       $delivery  Receipts, locale and retries.
	 * @param Campaign_Owners             $owners    Who answers the advertiser.
	 */
	public function __construct(
		private readonly Campaign_Message_Repository $messages,
		private readonly Campaign_Repository $campaigns,
		private readonly Org_Repository $orgs,
		private readonly User_Repository $users,
		private readonly Audit_Repository $audit,
		private readonly Notification_Delivery $delivery,
		private readonly Campaign_Owners $owners
	) {
	}

	/**
	 * Attaches the listeners.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'aggr_campaign_message_posted', array( $this, 'posted' ), 10, 1 );
		add_action( self::RETRY_HOOK, array( $this, 'retry' ), 10, 2 );
	}

	/**
	 * Sends a new message.
	 *
	 * @param int $message_id Message.
	 * @return void
	 * @throws RuntimeException When a recipient could not be queued; a retry is scheduled first.
	 */
	public function posted( int $message_id ): void {
		try {
			$this->queue( $message_id );
		} catch ( RuntimeException $exception ) {
			$this->schedule_retry( $message_id, 1 );

			throw $exception;
		}
	}

	/**
	 * Retries a message whose recipients were not all queued.
	 *
	 * @param int $message_id Message.
	 * @param int $attempt    Attempt number.
	 * @return void
	 */
	public function retry( int $message_id, int $attempt ): void {
		if ( $attempt < 1 || $attempt > Notification_Delivery::MAX_RETRIES ) {
			return;
		}

		try {
			$this->queue( $message_id );
		} catch ( RuntimeException ) {
			$exhausted = Notification_Delivery::MAX_RETRIES === $attempt;
			$message   = $this->messages->find( $message_id );
			$campaign  = null === $message ? 0 : $message['campaign_id'];

			$this->audit->insert(
				new Audit_Event(
					event: $exhausted ? 'campaign.notification_retry_exhausted' : 'campaign.notification_retry_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'campaign',
					object_id: $campaign,
					org_id: null === $message ? 0 : $message['org_id'],
					message: $exhausted ? 'Campaign message notification retries exhausted.' : 'Campaign message notification retry failed.',
					context: array(
						'notification' => self::TYPE,
						'message_id'   => $message_id,
						'attempt'      => $attempt,
					)
				)
			);

			if ( ! $exhausted ) {
				$this->schedule_retry( $message_id, $attempt + 1 );
			}
		}
	}

	/**
	 * Queues the message to every recipient that has not had it.
	 *
	 * @param int $message_id Message.
	 * @return void
	 * @throws RuntimeException When a recipient could not be queued.
	 */
	private function queue( int $message_id ): void {
		$message = $this->messages->find( $message_id );

		// Nothing to send: gone, internal, or redacted before a retry ran.
		if ( null === $message || Campaign_Message_Repository::ADVERTISER !== $message['visibility'] || $message['redacted'] ) {
			return;
		}

		$campaign_id = $message['campaign_id'];
		$to_staff    = Campaign_Message_Repository::AUTHOR_ADVERTISER === $message['author_kind'];
		$recipients  = $to_staff ? $this->staff_for( $campaign_id ) : $this->members( $message['org_id'] );

		// Never the author's own copy.
		unset( $recipients[ $message['author_id'] ] );

		$queued = 0;
		$failed = 0;

		foreach ( $recipients as $user_id => $email ) {
			if ( ! is_email( $email ) ) {
				++$failed;

				continue;
			}

			$result = $this->delivery->deliver(
				$campaign_id,
				self::TYPE . ':' . $message_id . ':' . $user_id,
				fn (): bool => $this->send( $email, $user_id, $message, $to_staff )
			);

			if ( Notification_Delivery::RESULT_FAILED === $result ) {
				++$failed;
			} elseif ( Notification_Delivery::RESULT_SKIPPED !== $result ) {
				++$queued;
			}
		}

		if ( $queued > 0 ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'campaign.notification_queued',
					object_type: 'campaign',
					object_id: $campaign_id,
					org_id: $message['org_id'],
					message: 'Campaign message notification queued.',
					context: array(
						'notification'    => self::TYPE,
						'message_id'      => $message_id,
						'recipient_count' => $queued,
					)
				)
			);
		}

		if ( $failed > 0 ) {
			throw new RuntimeException( sprintf( '%d campaign message recipient(s) could not be queued.', $failed ) );
		}
	}

	/**
	 * Who reads an advertiser's message, by user id.
	 *
	 * The campaign's account owner when it has one who can still act as one;
	 * otherwise every reviewer, so a message is never sent to nobody.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array<int, string>
	 */
	private function staff_for( int $campaign_id ): array {
		$owner_id = $this->owners->effective_owner( $campaign_id );
		$owner    = $owner_id > 0 ? $this->users->by_id( $owner_id ) : null;

		if ( null !== $owner && is_email( $owner->user_email ) ) {
			return array( $owner_id => trim( (string) $owner->user_email ) );
		}

		$recipients = array();

		foreach ( $this->users->with_capability( Capabilities::REVIEW_CAMPAIGNS ) as $recipient ) {
			$recipients[ (int) $recipient['id'] ] = trim( (string) $recipient['email'] );
		}

		return $recipients;
	}

	/**
	 * The organization's members, by user id.
	 *
	 * @param int $org_id Organization.
	 * @return array<int, string>
	 */
	private function members( int $org_id ): array {
		$recipients = array();

		foreach ( $this->orgs->user_ids_for_org( $org_id ) as $user_id ) {
			$user = get_userdata( $user_id );

			$recipients[ (int) $user_id ] = false === $user ? '' : trim( (string) $user->user_email );
		}

		return $recipients;
	}

	/**
	 * Sends one localized plain-text email.
	 *
	 * @param string               $email    Recipient.
	 * @param int                  $user_id  Recipient user.
	 * @param array<string, mixed> $message  The message.
	 * @param bool                 $to_staff Whether the recipient is staff.
	 * @return bool
	 */
	private function send( string $email, int $user_id, array $message, bool $to_staff ): bool {
		$result = $this->delivery->with_user_locale(
			$user_id,
			function () use ( $email, $message, $to_staff ): bool {
				$campaign_id = (int) $message['campaign_id'];
				$title       = sanitize_text_field( $this->campaigns->title( $campaign_id ) );
				$site_name   = sanitize_text_field( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );

				$body = array(
					$to_staff
						? sprintf(
							/* translators: %s: organization name. */
							__( '%s sent a message about a campaign.', 'aggressive-ads' ),
							sanitize_text_field( $this->orgs->name( (int) $message['org_id'] ) )
						)
						: __( 'The review team sent you a message about your campaign.', 'aggressive-ads' ),
					'',
					/* translators: %s: campaign title. */
					sprintf( __( 'Campaign: %s', 'aggressive-ads' ), $title ),
					'',
					sanitize_textarea_field( (string) $message['body'] ),
					'',
					$to_staff ? __( 'Reply on the campaign:', 'aggressive-ads' ) : __( 'Reply on your campaign:', 'aggressive-ads' ),
					$to_staff ? Review_Screen::campaign_url( $campaign_id ) : Routes::url( Request::ROUTE_CAMPAIGNS, $campaign_id ) . '#aggr-messages-heading',
				);

				$subject = sanitize_text_field(
					sprintf(
						/* translators: 1: site name. 2: campaign title. */
						__( '[%1$s] New message: %2$s', 'aggressive-ads' ),
						$site_name,
						$title
					)
				);

				// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- Transactional message to individually authorized recipients, not bulk or marketing email.
				return wp_mail( $email, $subject, implode( "\n", $body ), Notification_Delivery::sender_headers() );
			}
		);

		return true === $result;
	}

	/**
	 * Schedules the next bounded retry.
	 *
	 * @param int $message_id Message.
	 * @param int $attempt    Attempt number.
	 * @return void
	 */
	private function schedule_retry( int $message_id, int $attempt ): void {
		$message = $this->messages->find( $message_id );

		$this->delivery->schedule_retry(
			self::RETRY_HOOK,
			array( $message_id, $attempt ),
			$attempt,
			null === $message ? 0 : $message['campaign_id'],
			array(
				'notification' => self::TYPE,
				'message_id'   => $message_id,
				'attempt'      => $attempt,
			)
		);
	}
}
