<?php
/**
 * The billing switch on the Settings screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Rest;

use Aggressive\Ads\Admin\Settings_Screen;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Billing_Switch;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Turning billing on and off, through the real router.
 *
 * The switch decides whether approved campaigns wait for payment, so what
 * matters is who may flip it, that switching on grandfathers what was already
 * sold, and that a switch that did not take says so.
 */
final class BillingSwitchTest extends WP_UnitTestCase {

	private const ROUTE = '/aggr/v1/settings/billing';

	/**
	 * The eligibility projection.
	 *
	 * @var Commercial_Eligibility_Repository
	 */
	private Commercial_Eligibility_Repository $rows;

	/** Roles, the projection and the routes. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->rows = Plugin::instance()->container()->get( Commercial_Eligibility_Repository::class );
		$this->rows->install_table();

		delete_option( Settings::OPTION );

		do_action( 'rest_api_init', rest_get_server() );
	}

	/** Billing off again, and no user. */
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Asks the route to turn billing on or off as a user with a role.
	 *
	 * @param string $role Role.
	 * @param bool   $on   Whether billing should be on.
	 * @return \WP_REST_Response
	 */
	private function switch_as( string $role, bool $on ): \WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_body_params( array( 'enabled' => $on ) );

		return rest_do_request( $request );
	}

	/** Whether billing is on now. */
	private function billing_on(): bool {
		return Plugin::instance()->container()->get( Settings::class )->module_enabled( Settings_Schema::MODULE_BILLING );
	}

	/**
	 * Plugin-wide audit events, oldest first.
	 *
	 * @return array<int, string>
	 */
	private function plugin_events(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit table.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i WHERE object_type = %s ORDER BY id', ( new Audit_Repository() )->table_name(), 'plugin' ) );
	}

	public function test_only_someone_who_manages_billing_may_switch_it(): void {
		$this->assertSame( 403, $this->switch_as( Roles::REVIEWER, true )->get_status() );
		$this->assertSame( 403, $this->switch_as( Roles::ADVERTISER, true )->get_status() );
		$this->assertFalse( $this->billing_on() );

		// The workflow refuses on its own, whatever adapter calls it.
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$this->assertSame( 'aggr_forbidden', Plugin::instance()->container()->get( Billing_Switch::class )->set( true )->get_error_code() );
	}

	public function test_switching_on_grandfathers_what_was_sold_and_off_keeps_it(): void {
		$sold = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::LIVE,
			)
		);

		$on = $this->switch_as( 'administrator', true );

		$this->assertSame( 200, $on->get_status() );
		$this->assertSame( array( 'enabled' => true ), $on->get_data() );
		$this->assertTrue( $this->billing_on() );
		$this->assertSame( Commercial_Standing::BASIS_GRANDFATHERED, $this->rows->find( $sold )['basis'] ?? '' );

		$off = $this->switch_as( 'administrator', false );

		$this->assertSame( array( 'enabled' => false ), $off->get_data() );
		$this->assertFalse( $this->billing_on() );
		$this->assertSame( Commercial_Standing::BASIS_GRANDFATHERED, $this->rows->find( $sold )['basis'] ?? '', 'Turning billing off forgot what was grandfathered.' );

		$this->assertSame( array( 'billing.grandfathered', 'billing.switched_on', 'billing.switched_off' ), $this->plugin_events() );
	}

	public function test_asking_for_the_state_it_is_in_changes_and_records_nothing(): void {
		$this->assertSame( array( 'enabled' => false ), $this->switch_as( 'administrator', false )->get_data() );
		$this->assertSame( array(), $this->plugin_events() );
	}

	public function test_a_switch_that_did_not_take_says_so(): void {
		global $wpdb;

		self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::LIVE,
			)
		);

		// The grandfathering insert fails, as on a lock timeout.
		$table = $this->rows->table_name();
		$fail  = static fn ( string $query ): string => str_starts_with( $query, "INSERT IGNORE INTO `{$table}`" ) ? 'SELECT * FROM aggr_no_such_table' : $query;

		add_filter( 'query', $fail );
		$suppressed = $wpdb->suppress_errors( true );
		$response   = $this->switch_as( 'administrator', true );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'aggr_billing_not_switched', $response->get_data()['code'] );
		$this->assertFalse( $this->billing_on() );
		$this->assertNotContains( 'billing.switched_on', $this->plugin_events() );
	}

	public function test_the_screen_offers_the_switch_only_to_those_who_may_use_it(): void {
		$screen = Plugin::instance()->container()->get( Settings_Screen::class );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'enabled' => false ), $this->payload( $screen )['billing'] );

		// Settings without billing: someone given the settings capability alone.
		$manager = self::factory()->user->create( array( 'role' => 'editor' ) );
		get_userdata( $manager )->add_cap( \Aggressive\Ads\Security\Capabilities::MANAGE_SETTINGS );
		wp_set_current_user( $manager );
		$this->assertNull( $this->payload( $screen )['billing'] );
	}

	/**
	 * The data the screen renders for the current user.
	 *
	 * @param Settings_Screen $screen The screen.
	 * @return array<string, mixed>
	 */
	private function payload( Settings_Screen $screen ): array {
		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '/data-aggr-settings="([^"]*)"/', $html, $found ), 'No payload rendered: is dist/ built?' );

		$payload = json_decode( html_entity_decode( $found[1], ENT_QUOTES ), true );
		$this->assertIsArray( $payload );

		return $payload;
	}
}
