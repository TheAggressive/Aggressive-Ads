<?php
/**
 * Finding a campaign in the staff review queue.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Admin\Review_Screen;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Query_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Security\Roles;
use WP_UnitTestCase;

/**
 * What the queue's search and its All tab cover, and in what order.
 */
final class ReviewSearchTest extends WP_UnitTestCase {

	/**
	 * Review data presenter under test.
	 *
	 * @var Review_Data
	 */
	private Review_Data $data;

	/**
	 * Review screen under test.
	 *
	 * @var Review_Screen
	 */
	private Review_Screen $screen;

	/**
	 * Reviewer user id.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * Organization most campaigns belong to.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Installs roles and one organization.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->data     = Plugin::instance()->container()->get( Review_Data::class );
		$this->screen   = Plugin::instance()->container()->get( Review_Screen::class );
		$this->reviewer = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->org_id   = $this->organization( 'Bright Angle Media' );
	}

	/**
	 * One organization.
	 *
	 * @param string $name Title as it is stored.
	 * @return int
	 */
	private function organization( string $name ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);
	}

	/**
	 * One campaign of the fixture organization.
	 *
	 * @param string $status Campaign status.
	 * @param string $title  Campaign title.
	 * @return int
	 */
	private function campaign( string $status, string $title ): int {
		$campaign_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => $title,
			)
		);

		update_post_meta( $campaign_id, Campaign_Repository::META_ORG_ID, $this->org_id );

		return $campaign_id;
	}

	/**
	 * A campaign is found by its title or its advertiser, in the tab shown.
	 *
	 * @return void
	 */
	public function test_the_queue_is_searched_by_campaign_or_advertiser(): void {
		$other_org = $this->organization( 'Harbour &amp; Pier 100%' );
		$theirs    = $this->campaign( Post_Statuses::SUBMITTED, 'Autumn catalogue' );
		$running   = $this->campaign( Post_Statuses::LIVE, 'Winter catalogue' );
		$titled    = $this->campaign( Post_Statuses::SUBMITTED, 'Harbour festival' );
		$unrelated = $this->campaign( Post_Statuses::SUBMITTED, 'Something else' );

		update_post_meta( $theirs, Campaign_Repository::META_ORG_ID, $other_org );
		update_post_meta( $running, Campaign_Repository::META_ORG_ID, $other_org );
		// The same number under another key is not the campaign's advertiser.
		update_post_meta( $unrelated, '_not_the_org', $other_org );

		wp_set_current_user( $this->reviewer );

		$found = function ( string $filter, string $search ): array {
			$ids = array_column( $this->data->queue( $filter, 1, $search )['rows'], 'id' );
			sort( $ids );

			return $ids;
		};

		$this->assertSame( array( $theirs, $titled ), $found( 'pending', 'harbour' ) );
		$this->assertSame( array( $theirs ), $found( 'pending', 'Harbour & Pier' ), 'A name is found as it is read, however it is stored.' );
		$this->assertSame( array( $theirs ), $found( 'pending', 'pier 100%' ) );
		$this->assertSame( array(), $found( 'pending', 'pier%100' ), 'A percent sign is a character, not a wildcard.' );
		$this->assertSame( array( $theirs, $running ), $found( 'all', 'Harbour & Pier' ) );
		$this->assertSame( array( $running ), $found( 'running', 'Harbour & Pier' ) );
		$this->assertFalse( has_filter( 'posts_search' ), 'The wider search must end with the query it was for.' );
	}

	/**
	 * **An advertiser's own search is not widened by the staff one.**
	 *
	 * @return void
	 */
	public function test_an_advertisers_search_still_matches_names_only(): void {
		$this->campaign( Post_Statuses::SUBMITTED, 'Autumn catalogue' );
		$name      = get_post( $this->org_id )->post_title;
		$campaigns = Plugin::instance()->container()->get( Campaign_Repository::class );

		$this->assertSame( 1, Plugin::instance()->container()->get( Campaign_Query_Repository::class )->for_review( array( Post_Statuses::SUBMITTED ), 1, false, false, $name )['total'] );
		$this->assertSame( 0, $campaigns->for_org( $this->org_id, 1, array(), $name )['total'] );
	}

	/**
	 * The last tab is every campaign, the one changed last first.
	 *
	 * @return void
	 */
	public function test_the_all_tab_covers_every_status_newest_first(): void {
		global $wpdb;

		$ids = array();

		foreach ( Post_Statuses::all() as $at => $status ) {
			$ids[] = $this->campaign( $status, 'Campaign ' . $status );
			$wpdb->update( $wpdb->posts, array( 'post_modified' => sprintf( '2026-01-%02d 00:00:00', $at + 1 ) ), array( 'ID' => $ids[ $at ] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the order under test.
			clean_post_cache( $ids[ $at ] );
		}

		wp_set_current_user( $this->reviewer );

		$this->assertSame( array( $ids[1], $ids[2] ), array_column( $this->data->queue( 'pending' )['rows'], 'id' ), 'The campaign waiting longest is worked first.' );

		$tabs = $this->data->tabs();
		$last = end( $tabs );

		$this->assertSame( 'all', $last['key'] );
		$this->assertSame( count( $ids ), $last['count'] );
		$this->assertSame( array_reverse( $ids ), array_column( $this->data->queue( 'all' )['rows'], 'id' ) );
	}

	/**
	 * The address carries the search, so a link and a reload both keep it.
	 *
	 * @return void
	 */
	public function test_the_screen_opens_searched_from_its_address(): void {
		$wanted = $this->campaign( Post_Statuses::LIVE, 'Harbour festival' );
		$this->campaign( Post_Statuses::LIVE, 'Something else' );

		wp_set_current_user( $this->reviewer );

		$open = function ( mixed $search ): array {
			$_GET['filter'] = 'all';
			$_GET['search'] = $search;

			ob_start();
			$this->screen->render();
			$html = (string) ob_get_clean();

			unset( $_GET['filter'], $_GET['search'] );

			$this->assertSame( 1, preg_match( '/data-aggr-review="([^"]*)"/', $html, $matches ) );

			return json_decode( html_entity_decode( $matches[1], ENT_QUOTES ), true );
		};

		$payload = $open( 'harbour<b>' );

		$this->assertSame( 'harbour', $payload['search'] );
		$this->assertSame( array( $wanted ), array_column( $payload['queue']['rows'], 'id' ) );
		$this->assertSame( Review_Data::MAX_SEARCH, strlen( $open( str_repeat( 'a', 500 ) )['search'] ) );
		$this->assertSame( '', $open( array( 'harbour' ) )['search'] );
	}
}
