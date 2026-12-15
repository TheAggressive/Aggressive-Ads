<?php
/**
 * The portal's Renew and Decline buttons.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use Aggressive\Ads\Workflow\Campaign_Renewals;

/**
 * Form adapter for renewals.
 *
 * Checks the nonce and the request limit, then hands the decision to
 * Campaign_Renewals, which authorizes, checks the price the advertiser saw,
 * and makes the campaign. Nothing about the renewal is decided here.
 */
final class Renewal_Actions implements Service {

	public const ACCEPT_ACTION = 'aggr_accept_renewal';

	public const DECLINE_ACTION = 'aggr_decline_renewal';

	/** The renewal panel's heading, which the email links to. */
	public const ANCHOR = 'aggr-renewal-heading';

	/**
	 * Constructor.
	 *
	 * @param Campaign_Renewals   $renewals  The renewal workflow.
	 * @param Campaign_Repository $campaigns Reads where the renewal landed.
	 * @param Rate_Limiter        $limiter   Per-user request limit.
	 */
	public function __construct(
		private readonly Campaign_Renewals $renewals,
		private readonly Campaign_Repository $campaigns,
		private readonly Rate_Limiter $limiter
	) {
	}

	/** Registers the form handlers. */
	public function init(): void {
		add_action( 'admin_post_' . self::ACCEPT_ACTION, array( $this, 'handle_accept' ) );
		add_action( 'admin_post_' . self::DECLINE_ACTION, array( $this, 'handle_decline' ) );
	}

	/**
	 * The nonce action for one button on one campaign.
	 *
	 * @param string $action      ACCEPT_ACTION or DECLINE_ACTION.
	 * @param int    $campaign_id Campaign.
	 * @return string
	 */
	public static function nonce_action( string $action, int $campaign_id ): string {
		return $action . '_' . max( 0, $campaign_id );
	}

	/** Renew: makes the renewal campaign and opens it. */
	public function handle_accept(): void {
		$campaign_id = $this->verified_campaign( self::ACCEPT_ACTION );

		// A missing price can never match one, so the workflow refuses it.
		$price = isset( $_POST['price_minor'] ) ? absint( $_POST['price_minor'] ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verified_campaign().

		$allowed = $this->limiter->attempt( Rate_Limiter::ACTION_COPY, get_current_user_id() );
		$result  = is_wp_error( $allowed ) ? $allowed : $this->renewals->accept( $campaign_id, $price );

		if ( is_wp_error( $result ) ) {
			$this->back( $campaign_id, $this->error_args( (string) $result->get_error_code() ) );
		}

		// An unchanged renewal approved itself; anything else is in review.
		$notice = Post_Statuses::SUBMITTED === $this->campaigns->status( (int) $result ) ? 'renewal_submitted' : 'renewal_approved';

		wp_safe_redirect( add_query_arg( array( 'aggr_notice' => $notice ), Routes::url( Request::ROUTE_CAMPAIGNS, (int) $result ) ) );
		exit;
	}

	/** Decline: closes the offer. */
	public function handle_decline(): void {
		$campaign_id = $this->verified_campaign( self::DECLINE_ACTION );
		$result      = $this->renewals->decline( $campaign_id );

		$this->back(
			$campaign_id,
			is_wp_error( $result ) ? $this->error_args( (string) $result->get_error_code() ) : array( 'aggr_notice' => 'renewal_declined' )
		);
	}

	/**
	 * The posted campaign, after the portal and nonce checks.
	 *
	 * @param string $action Which button.
	 * @return int
	 */
	private function verified_campaign( string $action ): int {
		if ( ! is_user_logged_in() || ! current_user_can( Capabilities::ACCESS_PORTAL ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aggressive-ads' ), '', array( 'response' => 403 ) );
		}

		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce_action() uses this id immediately below.

		check_admin_referer( self::nonce_action( $action, $campaign_id ) );

		return $campaign_id;
	}

	/**
	 * Redirect arguments for a refusal.
	 *
	 * @param string $code Error code.
	 * @return array<string, string>
	 */
	private function error_args( string $code ): array {
		return array(
			'aggr_notice' => 'error',
			'aggr_error'  => sanitize_key( $code ),
		);
	}

	/**
	 * Back to the source campaign's renewal panel.
	 *
	 * @param int                   $campaign_id Source campaign.
	 * @param array<string, string> $args        Notice arguments.
	 * @return never
	 */
	private function back( int $campaign_id, array $args ): never {
		wp_safe_redirect( add_query_arg( $args, Routes::url( Request::ROUTE_CAMPAIGNS, $campaign_id ) ) . '#' . self::ANCHOR );
		exit;
	}
}
