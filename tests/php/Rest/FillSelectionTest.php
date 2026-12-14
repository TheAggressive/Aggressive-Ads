<?php
/**
 * Assignment-based fill and rollup attribution.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Rest;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Assignment_Rules;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Fill_Cache;
use Aggressive\Ads\Workflow\Fill_Token;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Two live assignments on one slot compete; counts follow the filled token.
 */
final class FillSelectionTest extends WP_UnitTestCase {

	/**
	 * Settings document.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Fixture placement.
	 *
	 * @var int
	 */
	private int $placement_id;

	/**
	 * Enables native delivery and a sized slot.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();
		( new Installer( new Audit_Repository(), new Roles() ) )->install_delivery_tables();

		$this->settings     = Plugin::instance()->container()->get( Settings::class );
		$this->placement_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_name'   => 'leaderboard',
				'post_title'  => 'Leaderboard',
			)
		);

		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $this->placement_id, Placement_Repository::META_SIZE, '728x90' );

		Plugin::instance()->container()->get( Creative_Assignment_Repository::class )->install_table();

		do_action( 'rest_api_init', rest_get_server() );
	}

	/**
	 * Drops the settings option so later tests see defaults.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		remove_all_filters( 'wp_get_attachment_image_src' );
		parent::tear_down();
	}

	/**
	 * A beacon credits the campaign named on the token, not the oldest live row.
	 *
	 * @return void
	 */
	public function test_beacon_credits_the_filled_campaign_not_the_oldest(): void {
		$this->enable_native();
		$this->stub_images();

		$older = $this->live_campaign( 'https://example.com/older' );
		$newer = $this->live_campaign( 'https://example.com/newer' );

		$this->assertLessThan( $newer['campaign'], $older['campaign'] );

		$token   = ( new Fill_Token() )->mint( $this->placement_id, $newer['campaign'], $newer['creative'] )['token'];
		$request = new WP_REST_Request( 'POST', '/aggr/v1/i' );
		$request->set_body_params( array( 'token' => $token ) );

		$this->assertSame( 204, rest_get_server()->dispatch( $request )->get_status() );

		$totals = ( new Rollup_Repository() )->totals_for_campaigns( array( $older['campaign'], $newer['campaign'] ) );

		$this->assertSame( 0, $totals[ $older['campaign'] ]['impressions'] ?? 0 );
		$this->assertSame( 1, $totals[ $newer['campaign'] ]['impressions'] );
		$this->assertSame( 0, $totals[ $newer['campaign'] ]['clicks'] );
	}

	/**
	 * Fill competes among live assignments and never leaks the candidate set.
	 *
	 * @return void
	 */
	public function test_fill_selects_and_omits_the_candidate_set(): void {
		$this->enable_native();
		$this->stub_images();

		$first  = $this->live_campaign( 'https://example.com/one' );
		$second = $this->live_campaign( 'https://example.com/two' );
		$tokens = new Fill_Token();
		$seen   = array();

		Plugin::instance()->container()->get( Fill_Cache::class )->delete( $this->placement_id );

		for ( $i = 0; $i < 40; $i++ ) {
			$response = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/aggr/v1/fill/leaderboard' ) );
			$data     = $response->get_data();

			$this->assertSame( 200, $response->get_status() );
			$this->assertIsArray( $data );
			$this->assertArrayNotHasKey( 'candidates', $data );
			$this->assertIsArray( $data['creative'] );
			$this->assertNull( $data['house'] );
			$this->assertArrayNotHasKey( 'campaign', $data['creative'] );
			$this->assertArrayNotHasKey( 'creative', $data['creative'] );

			$parsed = $tokens->parse( (string) $data['creative']['token'] );
			$this->assertIsArray( $parsed );
			$seen[ $parsed['campaign_id'] ] = true;
		}

		$this->assertArrayHasKey( $first['campaign'], $seen );
		$this->assertArrayHasKey( $second['campaign'], $seen );
	}

	/**
	 * **Both fill routes tell the browser how much there was to choose from.**
	 *
	 * `view.js` refuses to start a rotation at `servable < 2`, so this one
	 * integer decides whether a slot rotates at all. The per-slot route set it
	 * in `paid_creative()` and the page batch never set it — and the page batch
	 * is the route a real page takes, because `firstFill()` asks the batch
	 * first and only falls back per slot. The result was a placement with two
	 * live creatives, refresh enabled and the block's toggle on, that never
	 * changed its advertisement.
	 *
	 * Asserted on both routes in one test on purpose. Each route tested alone
	 * passes while the other is silently missing the field, which is exactly
	 * how this shipped.
	 *
	 * @return void
	 */
	public function test_both_fill_routes_report_how_many_creatives_could_have_won(): void {
		$this->enable_native();
		$this->stub_images();

		$this->live_campaign( 'https://example.com/one' );
		$this->live_campaign( 'https://example.com/two' );

		Plugin::instance()->container()->get( Fill_Cache::class )->delete( $this->placement_id );

		$single = rest_get_server()->dispatch(
			new WP_REST_Request( 'GET', '/aggr/v1/fill/leaderboard' )
		)->get_data();

		$batch = new WP_REST_Request( 'POST', '/aggr/v1/decisions' );
		$batch->set_body_params( array( 'slots' => array( 'leaderboard' ) ) );
		$batched = rest_get_server()->dispatch( $batch )->get_data();

		$this->assertIsArray( $single['creative'] );
		$this->assertSame( 2, $single['creative']['servable'] );

		$slot = $batched['decisions']['leaderboard'] ?? null;
		$this->assertIsArray( $slot, 'The batch route answered nothing for the slot.' );
		$this->assertIsArray( $slot['creative'] );
		$this->assertArrayHasKey(
			'servable',
			$slot['creative'],
			'The page batch omitted servable, so every slot it answers refuses to rotate.'
		);
		$this->assertSame( 2, $slot['creative']['servable'] );
	}

	/**
	 * A house advertisement has nothing to rotate to, on either route.
	 *
	 * The negative half: `servable` must not become "some number the browser
	 * will accept". A house fill is one unsold slot's fallback and rotating it
	 * would re-draw the same image on a timer, so both routes must leave the
	 * browser with zero.
	 *
	 * @return void
	 */
	public function test_a_house_fill_offers_nothing_to_rotate_to(): void {
		$this->enable_native();
		$this->stub_images();

		Plugin::instance()->container()->get( Fill_Cache::class )->delete( $this->placement_id );

		$batch = new WP_REST_Request( 'POST', '/aggr/v1/decisions' );
		$batch->set_body_params( array( 'slots' => array( 'leaderboard' ) ) );
		$slot = rest_get_server()->dispatch( $batch )->get_data()['decisions']['leaderboard'] ?? null;

		$this->assertIsArray( $slot );
		$this->assertNull( $slot['creative'] );
		$this->assertArrayNotHasKey( 'servable', (array) ( $slot['house'] ?? array() ) );
	}

	/**
	 * Turns native delivery on for this request.
	 */
	/**
	 * **Serving never asks billing or Stripe anything (P19 exit criterion 5).**
	 *
	 * Payment decides whether a campaign may go live, through the lifecycle
	 * guard; it is never re-checked per request. So with billing on and the
	 * campaign's standing recorded, both fill routes answer without one query
	 * on a billing table and without any outbound HTTP request, warm cache or
	 * cold.
	 *
	 * @return void
	 */
	public function test_a_fill_with_billing_on_asks_no_billing_table_and_calls_no_provider(): void {
		global $wpdb;

		$this->enable_native();
		$this->stub_images();

		$document = $this->settings->get();
		$document['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $document );
		$this->assertTrue( $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) );

		$eligibility = new Commercial_Eligibility_Repository();
		$eligibility->install_table();

		$served = $this->live_campaign( 'https://example.com/paid' );
		$this->assertTrue( $eligibility->save_standing( $served['campaign'], Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_PAID ) );

		$billing_tables = array( 'aggr_commercial_accounts', 'aggr_orders', 'aggr_invoices', 'aggr_money_movements', 'aggr_ledger_', 'aggr_provider_events', 'aggr_commercial_eligibility' );
		$asked          = array();
		$http           = array();
		$record_query   = static function ( string $query ) use ( &$asked, $billing_tables, $wpdb ): string {
			foreach ( $billing_tables as $table ) {
				if ( str_contains( $query, $wpdb->prefix . $table ) ) {
					$asked[] = $query;
				}
			}
			return $query;
		};
		$record_http    = static function ( $pre, array $args, string $url ) use ( &$http ) {
			$http[] = $url;
			return new \WP_Error( 'aggr_test_no_http', 'No request may leave a fill.' );
		};

		add_filter( 'query', $record_query );
		add_filter( 'pre_http_request', $record_http, 10, 3 );

		foreach ( array( 'cold', 'warm' ) as $pass ) {
			if ( 'cold' === $pass ) {
				Plugin::instance()->container()->get( Fill_Cache::class )->delete( $this->placement_id );
			}

			$single = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/aggr/v1/fill/leaderboard' ) );
			$batch  = new WP_REST_Request( 'POST', '/aggr/v1/decisions' );
			$batch->set_body_params( array( 'slots' => array( 'leaderboard' ) ) );
			$batched = rest_get_server()->dispatch( $batch );

			$this->assertSame( 200, $single->get_status(), $pass );
			$this->assertSame( 200, $batched->get_status(), $pass );
			$this->assertIsArray( $single->get_data()['creative'], "The paid campaign was not served ($pass)." );
		}

		remove_filter( 'query', $record_query );
		remove_filter( 'pre_http_request', $record_http, 10 );

		$this->assertSame( array(), $asked, 'A fill queried a billing table.' );
		$this->assertSame( array(), $http, 'A fill made an outbound request.' );
	}

	private function enable_native(): void {
		$document = $this->settings->get();
		$document['modules'][ Settings_Schema::MODULE_NATIVE_DELIVERY ] = true;

		$this->assertTrue( $this->settings->save( $document ) );
	}

	/**
	 * Public image URLs for every attachment in this test.
	 */
	private function stub_images(): void {
		add_filter(
			'wp_get_attachment_image_src',
			static function () {
				return array( 'https://example.org/creative.png', 728, 90, false );
			}
		);
	}

	/**
	 * One live campaign with an active creative on the fixture placement.
	 *
	 * @param string $click Destination.
	 * @return array{campaign: int, creative: int}
	 */
	private function live_campaign( string $click ): array {
		global $wpdb;

		$campaign_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::LIVE,
				'post_title'  => 'Live ' . $click,
			)
		);
		add_post_meta( $campaign_id, Campaign_Repository::META_PLACEMENT_ID, $this->placement_id );
		$default = Plugin::instance()->container()->get( \Aggressive\Ads\Repository\Line_Item_Repository::class )->ensure_default( $campaign_id );
		$this->assertIsArray( $default );

		$attachment_id = (int) self::factory()->attachment->create_object(
			array(
				'file'           => 'creative.png',
				'post_mime_type' => 'image/png',
			)
		);

		$creative_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CREATIVE,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $creative_id, Creative_Repository::META_CAMPAIGN_ID, $campaign_id );
		update_post_meta( $creative_id, Creative_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $creative_id, Creative_Repository::META_CLICK_URL, $click );
		update_post_meta( $creative_id, Creative_Repository::META_ALT_TEXT, 'Paid' );
		update_post_meta( $creative_id, Creative_Repository::META_ATTACHMENT_ID, $attachment_id );

		$assignments = Plugin::instance()->container()->get( Creative_Assignment_Repository::class );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture for this plugin's own table.
		$wpdb->insert(
			$assignments->table_name(),
			array(
				'line_item_id'  => (int) $default['id'],
				'campaign_id'   => $campaign_id,
				'placement_id'  => $this->placement_id,
				'revision_id'   => $creative_id,
				'status'        => Assignment_Rules::LIVE,
				'weight'        => 100,
				'click_url'     => $click,
				'attachment_id' => $attachment_id,
				'alt_text'      => 'Paid',
				'width'         => 728,
				'height'        => 90,
				'revision'      => 1,
			)
		);

		return array(
			'campaign' => $campaign_id,
			'creative' => $creative_id,
		);
	}
}
