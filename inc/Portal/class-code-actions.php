<?php
/**
 * The portal's Apply and Remove buttons for a discount code.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Codes;
use WP_Error;

/**
 * Form adapter for codes.
 *
 * Checks the nonce, then hands the decision to Campaign_Codes, which
 * authorizes, limits attempts and sets the price. No amount is read from the
 * request.
 */
final class Code_Actions implements Service {

	public const ENTER_ACTION = 'aggr_enter_code';

	public const REMOVE_ACTION = 'aggr_remove_code';

	/** The code field, which a refusal returns to. */
	public const FIELD = 'aggr-code';

	/**
	 * Constructor.
	 *
	 * @param Campaign_Codes $codes The workflow.
	 */
	public function __construct( private readonly Campaign_Codes $codes ) {
	}

	/** Registers the form handlers. */
	public function init(): void {
		add_action( 'admin_post_' . self::ENTER_ACTION, array( $this, 'handle_enter' ) );
		add_action( 'admin_post_' . self::REMOVE_ACTION, array( $this, 'handle_remove' ) );
	}

	/**
	 * The nonce action for one button on one campaign.
	 *
	 * @param string $action      ENTER_ACTION or REMOVE_ACTION.
	 * @param int    $campaign_id Campaign.
	 * @return string
	 */
	public static function nonce_action( string $action, int $campaign_id ): string {
		return $action . '_' . max( 0, $campaign_id );
	}

	/** Apply: prices the campaign with the code. */
	public function handle_enter(): void {
		$campaign_id = $this->verified_campaign( self::ENTER_ACTION );
		$code        = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verified_campaign().

		$this->back( $campaign_id, $this->codes->enter( $campaign_id, $code, $this->revision() ), 'code_applied' );
	}

	/** Remove: restores the package's price. */
	public function handle_remove(): void {
		$campaign_id = $this->verified_campaign( self::REMOVE_ACTION );

		$this->back( $campaign_id, $this->codes->remove( $campaign_id, $this->revision() ), 'code_removed' );
	}

	/** The revision the page showed; a missing one never matches. */
	private function revision(): int {
		return isset( $_POST['autosave_rev'] ) ? absint( $_POST['autosave_rev'] ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verified_campaign().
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
	 * Back to the review step, saying what happened. The code is never put in
	 * the address, where it would be logged and shared.
	 *
	 * @param int          $campaign_id Campaign.
	 * @param int|WP_Error $result      The workflow's answer.
	 * @param string       $notice      What to say when it worked.
	 * @return never
	 */
	private function back( int $campaign_id, int|WP_Error $result, string $notice ): never {
		$args = array(
			'step'        => 'review',
			'aggr_notice' => is_wp_error( $result ) ? 'error' : $notice,
		);

		if ( is_wp_error( $result ) ) {
			$args['aggr_error'] = sanitize_key( (string) $result->get_error_code() );
		}

		wp_safe_redirect( add_query_arg( $args, Routes::url( Request::ROUTE_CAMPAIGNS, $campaign_id ) ) );
		exit;
	}
}
