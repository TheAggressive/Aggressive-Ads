<?php
/**
 * The advertiser's side of a campaign's conversation.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Messages;

/**
 * Posts an advertiser's message.
 *
 * Posting goes through `Campaign_Messages`, which decides who may write what;
 * this handler only checks the nonce and sends the reader back to the thread.
 * What they read is `View_Data::message_thread()`.
 */
final class Message_Actions implements Service {

	/** Form action. */
	public const POST_ACTION = 'aggr_post_campaign_message';

	/** Query argument for an older page. */
	public const BEFORE_ARG = 'aggr_messages_before';

	/** Fragment the thread is reached by. */
	public const ANCHOR = 'aggr-messages-heading';

	/**
	 * Constructor.
	 *
	 * @param Campaign_Messages $messages The message workflow.
	 */
	public function __construct( private readonly Campaign_Messages $messages ) {
	}

	/**
	 * Attaches the form handler.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_post_' . self::POST_ACTION, array( $this, 'handle_post' ) );
	}

	/**
	 * The nonce action for one campaign's message form.
	 *
	 * @param int $campaign_id Campaign.
	 * @return string
	 */
	public static function nonce_action( int $campaign_id ): string {
		return self::POST_ACTION . '_' . max( 0, $campaign_id );
	}

	/**
	 * The older-page cursor from the current request, or zero.
	 *
	 * @return int
	 */
	public static function requested_before(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging cursor.
		return isset( $_GET[ self::BEFORE_ARG ] ) ? absint( wp_unslash( $_GET[ self::BEFORE_ARG ] ) ) : 0;
	}

	/**
	 * Posts the form, then returns to the thread.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		if ( ! is_user_logged_in() || ! current_user_can( Capabilities::ACCESS_PORTAL ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'aggressive-ads' ), '', array( 'response' => 403 ) );
		}

		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( $_POST['campaign_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce_action() uses this id immediately below.

		check_admin_referer( self::nonce_action( $campaign_id ) );

		$body   = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		$result = $this->messages->post( $campaign_id, Campaign_Message_Repository::ADVERTISER, $body );
		$args   = is_wp_error( $result )
			? array(
				'aggr_notice' => 'error',
				'aggr_error'  => sanitize_key( (string) $result->get_error_code() ),
			)
			: array( 'aggr_notice' => 'message_sent' );

		wp_safe_redirect( add_query_arg( $args, Routes::url( Request::ROUTE_CAMPAIGNS, $campaign_id ) ) . '#' . self::ANCHOR );
		exit;
	}
}
