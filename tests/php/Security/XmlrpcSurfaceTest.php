<?php
/**
 * The plugin's records over WordPress's XML-RPC editing API.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Security;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use IXR_Error;
use WP_UnitTestCase;
use wp_xmlrpc_server;

/**
 * WordPress core lets anyone who may edit a post write any registered custom
 * status to it over XML-RPC. An advertiser may edit their own campaign, so
 * without a guard their password alone would put an unreviewed one live.
 */
final class XmlrpcSurfaceTest extends WP_UnitTestCase {

	private const PASSWORD = 'correct horse battery staple';

	/**
	 * Advertiser login.
	 *
	 * @var string
	 */
	private string $login;

	/**
	 * The advertiser's own draft.
	 *
	 * @var int
	 */
	private int $campaign_id;

	/** Loads core's server, and one advertiser with one draft of their own. */
	public function set_up(): void {
		parent::set_up();

		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->login = 'bright-angle-buyer';
		$advertiser  = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_login' => $this->login,
				'user_pass'  => self::PASSWORD,
			)
		);
		$org_id      = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);

		update_post_meta( $org_id, Org_Repository::META_OWNER_USER, $advertiser );

		$this->campaign_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::DRAFT,
				'post_title'  => 'Unreviewed draft',
				'post_author' => $advertiser,
			)
		);

		update_post_meta( $this->campaign_id, Campaign_Repository::META_ORG_ID, $org_id );
		Plugin::instance()->container()->get( Ownership::class )->flush_cache();
	}

	/**
	 * The whole point: no status but the state machine's.
	 *
	 * @param string $status Status the request asks for.
	 *
	 * @dataProvider statuses
	 */
	public function test_an_advertiser_cannot_set_a_campaign_status( string $status ): void {
		$result = ( new wp_xmlrpc_server() )->wp_editPost(
			array( 1, $this->login, self::PASSWORD, $this->campaign_id, array( 'post_status' => $status ) )
		);

		$this->assertSame( Post_Statuses::DRAFT, get_post_status( $this->campaign_id ) );
		$this->assertInstanceOf( IXR_Error::class, $result );
	}

	/**
	 * Statuses that each skip a different check.
	 *
	 * @return array<string, array{string}>
	 */
	public static function statuses(): array {
		return array(
			'live without approval'     => array( Post_Statuses::LIVE ),
			'approved without a person' => array( Post_Statuses::APPROVED ),
			'submitted without checks'  => array( Post_Statuses::SUBMITTED ),
		);
	}

	/** Deleting one would take its delivery and billing history with it. */
	public function test_an_advertiser_cannot_delete_a_campaign(): void {
		$result = ( new wp_xmlrpc_server() )->wp_deletePost( array( 1, $this->login, self::PASSWORD, $this->campaign_id ) );

		$this->assertNotNull( get_post( $this->campaign_id ) );
		$this->assertSame( Post_Statuses::DRAFT, get_post_status( $this->campaign_id ) );
		$this->assertInstanceOf( IXR_Error::class, $result );
	}

	/** A new one would exist with no organization and no price. */
	public function test_an_advertiser_cannot_create_or_list_records(): void {
		$before = (int) wp_count_posts( Post_Types::CAMPAIGN )->{ Post_Statuses::LIVE };
		$made   = ( new wp_xmlrpc_server() )->wp_newPost(
			array(
				1,
				$this->login,
				self::PASSWORD,
				array(
					'post_type'   => Post_Types::CAMPAIGN,
					'post_status' => Post_Statuses::LIVE,
					'post_title'  => 'From nowhere',
				),
			)
		);

		$this->assertInstanceOf( IXR_Error::class, $made );
		$this->assertSame( $before, (int) wp_count_posts( Post_Types::CAMPAIGN )->{ Post_Statuses::LIVE } );
		$this->assertInstanceOf(
			IXR_Error::class,
			( new wp_xmlrpc_server() )->wp_getPosts( array( 1, $this->login, self::PASSWORD, array( 'post_type' => Post_Types::CAMPAIGN ) ) )
		);
		$this->assertInstanceOf(
			IXR_Error::class,
			( new wp_xmlrpc_server() )->wp_getPost( array( 1, $this->login, self::PASSWORD, $this->campaign_id ) )
		);
	}

	/** Staff go through the state machine too; XML-RPC is nobody's way round it. */
	public function test_staff_are_held_to_the_same_rule(): void {
		self::factory()->user->create(
			array(
				'role'       => 'administrator',
				'user_login' => 'ops-lead',
				'user_pass'  => self::PASSWORD,
			)
		);

		$result = ( new wp_xmlrpc_server() )->wp_editPost(
			array( 1, 'ops-lead', self::PASSWORD, $this->campaign_id, array( 'post_status' => Post_Statuses::LIVE ) )
		);

		$this->assertInstanceOf( IXR_Error::class, $result );
		$this->assertSame( Post_Statuses::DRAFT, get_post_status( $this->campaign_id ) );
	}

	/** The publisher's own posts are none of this plugin's business. */
	public function test_ordinary_posts_still_work(): void {
		self::factory()->user->create(
			array(
				'role'       => 'editor',
				'user_login' => 'news-desk',
				'user_pass'  => self::PASSWORD,
			)
		);
		$post_id = (int) self::factory()->post->create();

		$result = ( new wp_xmlrpc_server() )->wp_editPost(
			array( 1, 'news-desk', self::PASSWORD, $post_id, array( 'post_title' => 'Corrected headline' ) )
		);

		$this->assertTrue( $result );
		$this->assertSame( 'Corrected headline', get_the_title( $post_id ) );
	}
}
