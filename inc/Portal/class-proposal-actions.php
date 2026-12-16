<?php
/**
 * The portal's proposal forms: accept, decline, ask for changes, and ask for
 * a quote from the Inventory screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Proposal_Responses;
use WP_Error;

/**
 * Form adapter for Proposal_Responses.
 *
 * Checks the session and nonce, reads the posted fields, and hands the
 * decision to the workflow, which authorizes and records it. Nothing about
 * the answer is decided here.
 */
final class Proposal_Actions implements Service {

	public const ACCEPT_ACTION = 'aggr_proposal_accept';

	public const DECLINE_ACTION = 'aggr_proposal_decline';

	public const CHANGES_ACTION = 'aggr_proposal_changes';

	public const QUOTE_ACTION = 'aggr_request_quote';

	/**
	 * Constructor.
	 *
	 * @param Proposal_Responses $responses The advertiser's proposal workflow.
	 */
	public function __construct( private readonly Proposal_Responses $responses ) {
	}

	/** Registers the form handlers. */
	public function init(): void {
		add_action( 'admin_post_' . self::ACCEPT_ACTION, array( $this, 'handle_accept' ) );
		add_action( 'admin_post_' . self::DECLINE_ACTION, array( $this, 'handle_decline' ) );
		add_action( 'admin_post_' . self::CHANGES_ACTION, array( $this, 'handle_changes' ) );
		add_action( 'admin_post_' . self::QUOTE_ACTION, array( $this, 'handle_quote' ) );
	}

	/**
	 * The nonce action for one answer to one proposal.
	 *
	 * @param string $action      One of the *_ACTION constants.
	 * @param int    $proposal_id Proposal.
	 * @return string
	 */
	public static function nonce_action( string $action, int $proposal_id ): string {
		return $action . '_' . max( 0, $proposal_id );
	}

	/**
	 * The success or error notice carried back in the address, allowlisted.
	 *
	 * @return string
	 */
	public static function request_notice(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only post/redirect/get display state; never authorizes or mutates anything.
		$value = isset( $_GET['aggr_notice'] ) ? sanitize_key( wp_unslash( $_GET['aggr_notice'] ) ) : '';

		return in_array( $value, array( 'proposal_accepted', 'proposal_declined', 'proposal_changes_requested', 'quote_requested', 'error' ), true ) ? $value : '';
	}

	/**
	 * The refusal code carried back in the address.
	 *
	 * @return string
	 */
	public static function request_error_code(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display state; error_message() maps it to fixed text.
		return isset( $_GET['aggr_error'] ) ? sanitize_key( wp_unslash( $_GET['aggr_error'] ) ) : '';
	}

	/**
	 * What the member reads for a refusal code carried back in the address.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	public static function error_message( string $code ): string {
		return match ( $code ) {
			'aggr_proposal_expired'          => __( 'This offer has expired. Ask the publisher to send it again.', 'aggressive-ads' ),
			'aggr_proposal_closed'           => __( 'This offer is no longer open.', 'aggressive-ads' ),
			'aggr_proposal_stale'            => __( 'This offer changed since you opened it. Check it again below.', 'aggressive-ads' ),
			'aggr_proposal_message_required' => __( 'Say what you would like changed.', 'aggressive-ads' ),
			'aggr_rate_limited'              => __( 'Too many requests. Please wait a little and try again.', 'aggressive-ads' ),
			default                          => __( 'That could not be done. Please try again.', 'aggressive-ads' ),
		};
	}

	/** Accept the offer shown. */
	public function handle_accept(): void {
		$id = $this->verified( self::ACCEPT_ACTION );

		$this->finish( $id, $this->responses->accept( $id, self::posted_version(), self::posted_token() ), 'proposal_accepted' );
	}

	/** Decline the offer shown. */
	public function handle_decline(): void {
		$id = $this->verified( self::DECLINE_ACTION );

		$this->finish( $id, $this->responses->decline( $id, self::posted_version(), self::posted_token(), self::posted_note() ), 'proposal_declined' );
	}

	/** Return the offer to the publisher with what should change. */
	public function handle_changes(): void {
		$id = $this->verified( self::CHANGES_ACTION );

		$this->finish( $id, $this->responses->request_changes( $id, self::posted_version(), self::posted_token(), self::posted_note() ), 'proposal_changes_requested' );
	}

	/** Ask for a quote on the package and dates checked on Inventory. */
	public function handle_quote(): void {
		$this->require_portal();
		check_admin_referer( self::QUOTE_ACTION );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Inventory_Input allowlists and validates each field.
		$selection = Inventory_Input::read( $_POST );
		$result    = is_wp_error( $selection )
			? $selection
			: $this->responses->request_quote( $selection['package_id'], $selection['start_ts'], $selection['end_ts'], self::posted_note() );

		if ( is_wp_error( $result ) ) {
			self::refuse_if_forbidden( $result );

			wp_safe_redirect( add_query_arg( array( 'inventory_error' => '1' ), Routes::url( Request::ROUTE_INVENTORY ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( array( 'aggr_notice' => 'quote_requested' ), Routes::url( Request::ROUTE_PROPOSALS, (int) $result ) ) );
		exit;
	}

	/**
	 * The posted proposal, after the session and nonce checks.
	 *
	 * @param string $action Which form.
	 * @return int
	 */
	private function verified( string $action ): int {
		$this->require_portal();

		$id = isset( $_POST['proposal_id'] ) ? absint( $_POST['proposal_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce_action() uses this id immediately below.

		check_admin_referer( self::nonce_action( $action, $id ) );

		return $id;
	}

	/** Refuses anyone without a portal session. */
	private function require_portal(): void {
		if ( ! is_user_logged_in() || ! current_user_can( Capabilities::ACCESS_PORTAL ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aggressive-ads' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Back to the proposal with the outcome.
	 *
	 * @param int           $id      Proposal.
	 * @param bool|WP_Error $result  The workflow's answer.
	 * @param string        $success Notice on success.
	 * @return never
	 */
	private function finish( int $id, bool|WP_Error $result, string $success ): never {
		if ( is_wp_error( $result ) ) {
			self::refuse_if_forbidden( $result );

			// Not found sends nothing back that names the proposal.
			if ( 404 === self::status( $result ) ) {
				wp_safe_redirect( Routes::url( Request::ROUTE_PROPOSALS ) );
				exit;
			}

			$args = array(
				'aggr_notice' => 'error',
				'aggr_error'  => sanitize_key( (string) $result->get_error_code() ),
			);
		} else {
			$args = array( 'aggr_notice' => $success );
		}

		wp_safe_redirect( add_query_arg( $args, Routes::url( Request::ROUTE_PROPOSALS, $id ) ) );
		exit;
	}

	/**
	 * Stops with a 403 page for a permission refusal.
	 *
	 * @param WP_Error $error Refusal.
	 * @return void
	 */
	private static function refuse_if_forbidden( WP_Error $error ): void {
		if ( 403 === self::status( $error ) ) {
			wp_die( esc_html( $error->get_error_message() ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * A refusal's HTTP status.
	 *
	 * @param WP_Error $error Refusal.
	 * @return int
	 */
	private static function status( WP_Error $error ): int {
		$data = $error->get_error_data();

		return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
	}

	/** The version number the member was shown. */
	private static function posted_version(): int {
		return isset( $_POST['version'] ) ? absint( $_POST['version'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verified().
	}

	/** The terms token the member was shown; anything but 64 hex characters matches nothing. */
	private static function posted_token(): string {
		$token = isset( $_POST['terms_token'] ) && is_string( $_POST['terms_token'] ) ? sanitize_text_field( wp_unslash( $_POST['terms_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in verified().

		return 1 === preg_match( '/^[a-f0-9]{64}$/', $token ) ? $token : '';
	}

	/** The member's message, as entered. */
	private static function posted_note(): string {
		return isset( $_POST['note'] ) && is_string( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the caller.
	}
}
