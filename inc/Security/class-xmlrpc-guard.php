<?php
/**
 * Keeps the plugin's records out of WordPress's XML-RPC editing API.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Security;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Repository\Org_Repository;

defined( 'ABSPATH' ) || exit;

/**
 * XML-RPC edits posts directly, so it is a way round every workflow here.
 *
 * Core asks only whether the caller may edit the post, and writes any
 * registered custom status without asking whether they may publish. An
 * advertiser may edit their own campaign, so their password alone would move a
 * draft to live with no review, no price check and no creative promotion, or
 * delete a campaign along with its delivery history.
 *
 * The portal, REST routes and staff screens are the supported ways in, and none
 * of them uses XML-RPC. So nobody reaches these records through it, staff
 * included: a status only ever changes through the state machine.
 *
 * Other content is untouched, and a site that has switched XML-RPC off loses
 * nothing.
 */
final class Xmlrpc_Guard implements Service {

	/**
	 * Core's capabilities for one post, whatever its type.
	 *
	 * Named rather than inferred from the first argument being a post id: other
	 * capabilities carry user, term and comment ids in the same position.
	 */
	private const POST_CAPS = array(
		'edit_post',
		'read_post',
		'delete_post',
		'publish_post',
		'add_post_meta',
		'edit_post_meta',
		'delete_post_meta',
	);

	/**
	 * Builds the guard.
	 *
	 * @param Org_Repository $orgs Answers what kind of record an id is.
	 */
	public function __construct( private readonly Org_Repository $orgs ) {
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'xmlrpc_call', array( $this, 'close' ) );
	}

	/**
	 * Starts refusing, once a request is known to be XML-RPC.
	 *
	 * Core fires this in every method after signing in and before its first
	 * capability check.
	 *
	 * @return void
	 */
	public function close(): void {
		add_filter( 'map_meta_cap', array( $this, 'refuse' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Refuses any capability over one of the plugin's post types.
	 *
	 * @param array<int, string> $caps    Primitive capabilities required so far.
	 * @param string             $cap     Capability being checked.
	 * @param int                $user_id User being checked.
	 * @param array<int, mixed>  $args    Object the check is about, if any.
	 * @return array<int, string>
	 */
	public function refuse( array $caps, string $cap, int $user_id, array $args ): array {
		unset( $user_id );

		// `edit_aggr_campaigns` and its kind: creating and listing.
		if ( str_contains( $cap, '_aggr_' ) ) {
			return array( 'do_not_allow' );
		}

		if ( ! in_array( $cap, self::POST_CAPS, true ) || ! isset( $args[0] ) || ! is_numeric( $args[0] ) ) {
			return $caps;
		}

		$context = $this->orgs->ownership_context( (int) $args[0] );

		return null !== $context && in_array( $context['post_type'], Post_Types::all(), true ) ? array( 'do_not_allow' ) : $caps;
	}
}
