<?php
/**
 * Emails for proposals: an offer sent, answered, or asked for.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Notification;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Capabilities;

/**
 * Tells the other side that a proposal needs them.
 *
 * Each email is a link, never the terms: the price and lines are read behind
 * the portal's or the staff screen's own checks. One wp_mail() per person
 * keeps addresses private. Each event happens once, because the state change
 * behind it is conditional, so there is nothing to de-duplicate; a failure is
 * audited and never changes the proposal.
 */
final class Proposal_Mailer implements Service {

	/** Staff screen a proposal opens in. */
	public const STAFF_PAGE = 'aggr-proposals';

	/**
	 * Wires the mailer.
	 *
	 * @param Proposal_Repository   $proposals Proposal rows.
	 * @param Org_Repository        $orgs      Members and names.
	 * @param User_Repository       $users     Staff lookups.
	 * @param Notification_Delivery $delivery  Recipient locale.
	 * @param Audit_Repository      $audit     Audit log.
	 */
	public function __construct(
		private readonly Proposal_Repository $proposals,
		private readonly Org_Repository $orgs,
		private readonly User_Repository $users,
		private readonly Notification_Delivery $delivery,
		private readonly Audit_Repository $audit
	) {
	}

	/** Listens for the three proposal events. */
	public function init(): void {
		add_action( 'aggr_proposal_sent', array( $this, 'sent' ) );
		add_action( 'aggr_proposal_answered', array( $this, 'answered' ), 10, 2 );
		add_action( 'aggr_proposal_requested', array( $this, 'requested' ) );
	}

	/**
	 * The staff address of a proposal.
	 *
	 * @param int $id Proposal.
	 * @return string
	 */
	public static function staff_url( int $id ): string {
		return add_query_arg(
			array(
				'page'     => self::STAFF_PAGE,
				'proposal' => $id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * An offer was sent: tell the organization's members who can answer it.
	 *
	 * @param int $id Proposal.
	 * @return void
	 */
	public function sent( int $id ): void {
		$proposal = $this->proposals->find( $id );

		if ( null === $proposal ) {
			return;
		}

		$recipients = array();

		foreach ( $this->orgs->user_ids_for_org( $proposal['org_id'] ) as $user_id ) {
			$user = $this->users->by_id( (int) $user_id );

			if ( null !== $user && user_can( $user, Capabilities::SUBMIT_CAMPAIGN ) ) {
				$recipients[ (int) $user_id ] = trim( (string) $user->user_email );
			}
		}

		$this->mail(
			$proposal['id'],
			$proposal['org_id'],
			'sent',
			$recipients,
			static fn (): array => array(
				/* translators: 1: site name. */
				sprintf( __( '[%1$s] You have a new proposal', 'aggressive-ads' ), self::site_name() ),
				array(
					/* translators: %s: site name. */
					sprintf( __( '%s sent you a proposal. Open it to see the terms and accept, decline or ask for changes.', 'aggressive-ads' ), self::site_name() ),
					'',
					Routes::url( Request::ROUTE_PROPOSALS, $id ),
				),
			)
		);
	}

	/**
	 * A member answered: tell the proposal's owner, or every reviewer when it
	 * has none who still reviews.
	 *
	 * @param int    $id    Proposal.
	 * @param string $state The answer.
	 * @return void
	 */
	public function answered( int $id, string $state ): void {
		$proposal = $this->proposals->find( $id );

		if ( null === $proposal ) {
			return;
		}

		$org = sanitize_text_field( $this->orgs->name( $proposal['org_id'] ) );

		$this->mail(
			$proposal['id'],
			$proposal['org_id'],
			'answered',
			$this->staff( $proposal['owner_id'] ),
			static fn (): array => array(
				match ( $state ) {
					/* translators: 1: site name. 2: organization name. 3: proposal number. */
					Proposal_Rules::ACCEPTED => sprintf( __( '[%1$s] %2$s accepted proposal #%3$d', 'aggressive-ads' ), self::site_name(), $org, $id ),
					/* translators: 1: site name. 2: organization name. 3: proposal number. */
					Proposal_Rules::DECLINED => sprintf( __( '[%1$s] %2$s declined proposal #%3$d', 'aggressive-ads' ), self::site_name(), $org, $id ),
					/* translators: 1: site name. 2: organization name. 3: proposal number. */
					default                  => sprintf( __( '[%1$s] %2$s asked for changes to proposal #%3$d', 'aggressive-ads' ), self::site_name(), $org, $id ),
				},
				array(
					__( 'Open the proposal to see the answer and any message with it:', 'aggressive-ads' ),
					self::staff_url( $id ),
				),
			)
		);
	}

	/**
	 * A member asked for a quote: tell every reviewer.
	 *
	 * @param int $id Proposal.
	 * @return void
	 */
	public function requested( int $id ): void {
		$proposal = $this->proposals->find( $id );

		if ( null === $proposal ) {
			return;
		}

		$org = sanitize_text_field( $this->orgs->name( $proposal['org_id'] ) );

		$this->mail(
			$proposal['id'],
			$proposal['org_id'],
			'requested',
			$this->staff( 0 ),
			static fn (): array => array(
				/* translators: 1: site name. 2: organization name. */
				sprintf( __( '[%1$s] %2$s asked for a quote', 'aggressive-ads' ), self::site_name(), $org ),
				array(
					__( 'Open the request to price it and send a proposal:', 'aggressive-ads' ),
					self::staff_url( $id ),
				),
			)
		);
	}

	/**
	 * The owner, if they still review campaigns, otherwise every reviewer.
	 *
	 * @param int $owner_id Proposal owner, or 0.
	 * @return array<int, string>
	 */
	private function staff( int $owner_id ): array {
		$owner = $owner_id > 0 ? $this->users->by_id( $owner_id ) : null;

		if ( null !== $owner && user_can( $owner, Capabilities::REVIEW_CAMPAIGNS ) ) {
			return array( $owner_id => trim( (string) $owner->user_email ) );
		}

		$recipients = array();

		foreach ( $this->users->with_capability( Capabilities::REVIEW_CAMPAIGNS ) as $reviewer ) {
			$recipients[ (int) $reviewer['id'] ] = trim( (string) $reviewer['email'] );
		}

		return $recipients;
	}

	/**
	 * Sends one email per recipient in their language, and audits failures.
	 *
	 * @param int                $id         Proposal.
	 * @param int                $org_id     Organization.
	 * @param string             $kind       Which email, for the audit.
	 * @param array<int, string> $recipients Addresses by user id.
	 * @param callable           $compose    Returns [subject, body lines], called in the recipient's locale.
	 * @return void
	 */
	private function mail( int $id, int $org_id, string $kind, array $recipients, callable $compose ): void {
		unset( $recipients[ get_current_user_id() ] );

		$failed = 0;

		foreach ( $recipients as $user_id => $email ) {
			$sent = is_email( $email ) && true === $this->delivery->with_user_locale(
				$user_id,
				static function () use ( $email, $compose ): bool {
					[ $subject, $body ] = $compose();

					// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_mail_wp_mail -- Transactional message to individually authorized recipients, not bulk or marketing email.
					return wp_mail( $email, sanitize_text_field( $subject ), implode( "\n", $body ), Notification_Delivery::sender_headers() );
				}
			);

			if ( ! $sent ) {
				++$failed;
			}
		}

		if ( $failed > 0 ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'proposal.notification_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'proposal',
					object_id: $id,
					org_id: $org_id,
					message: 'A proposal email could not be sent.',
					context: array(
						'notification' => $kind,
						'failed'       => $failed,
					)
				)
			);
		}
	}

	/** The site's name, as plain text. */
	private static function site_name(): string {
		return sanitize_text_field( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
	}
}
