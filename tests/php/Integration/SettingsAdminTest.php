<?php
/**
 * Staff settings against real WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Menu;
use Aggressive\Ads\Admin\Placement_Screen;
use Aggressive\Ads\Admin\Settings_Screen;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Core\Settings_Input;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use WP_Error;
use WP_UnitTestCase;

/**
 * Proves the control plane writes through the schema, and that reviewers
 * cannot see Settings while still reaching the Advertising shell.
 */
final class SettingsAdminTest extends WP_UnitTestCase {

	/**
	 * Settings document under test.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Settings screen controller.
	 *
	 * @var Settings_Screen
	 */
	private Settings_Screen $screen;

	/**
	 * Placements screen. Always registered.
	 *
	 * @var Placement_Screen
	 */
	private Placement_Screen $inventory;

	/**
	 * Administrator user id.
	 *
	 * @var int
	 */
	private int $administrator;

	/**
	 * Reviewer user id.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * Advertiser user id.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * Installs roles and resolves the control-plane services.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container           = Plugin::instance()->container();
		$this->settings      = $container->get( Settings::class );
		$this->screen        = $container->get( Settings_Screen::class );
		$this->inventory     = $container->get( Placement_Screen::class );
		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->reviewer      = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->advertiser    = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
	}

	/**
	 * Drops the option so later tests see schema defaults.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		$_GET  = array();
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Menu and assets are attached.
	 *
	 * There is deliberately no admin-post assertion left here. The screen's
	 * writes moved to REST\Settings_Controller when the server-rendered template
	 * was deleted, and leaving an admin_post handler registered with no form
	 * pointing at it would be an unreferenced write path to the settings option.
	 * SettingsAutosaveTest covers what replaced it.
	 *
	 * @return void
	 */
	public function test_settings_surface_is_wired(): void {
		$this->assertNotFalse( has_action( 'admin_menu', array( $this->screen, 'register_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( $this->screen, 'enqueue' ) ) );
		$this->assertFalse( has_action( 'admin_post_aggr_save_settings' ) );
		$this->assertFalse( has_action( 'admin_post_aggr_grant_reviewer' ) );
		$this->assertFalse( has_action( 'admin_post_aggr_revoke_reviewer' ) );
	}

	/**
	 * A valid document persists and is what get() returns next.
	 *
	 * @return void
	 */
	public function test_authorized_save_persists_the_document(): void {
		$document                          = $this->settings->get();
		$document['brand']['product_name'] = 'Museum Ads';

		$this->assertTrue( $this->settings->save( $document ) );
		$this->assertSame( 'Museum Ads', $this->settings->product_name() );

		$stored = get_option( Settings::OPTION );

		$this->assertIsArray( $stored );
		$this->assertSame( 'Museum Ads', $stored['brand']['product_name'] );
	}

	/**
	 * Contrast failure rejects the whole payload. Nothing is written.
	 *
	 * @return void
	 */
	/**
	 * The form's text reaches the store as numbers, and a request without a
	 * field leaves its default standing rather than saving a zero.
	 */
	public function test_the_click_rate_limits_are_saved_from_the_form(): void {
		$raw             = $this->settings->get();
		$raw['delivery'] = array_merge(
			$raw['delivery'],
			array(
				'click_rate_min_impressions' => '2500',
				'click_rate_fall_pct'        => '45',
			)
		);

		$this->assertTrue( $this->settings->save( Settings_Input::shape( $raw ) ) );
		$this->assertSame( 2500, $this->settings->click_rate_min_impressions() );
		$this->assertSame( 45, $this->settings->click_rate_fall_pct() );

		unset( $raw['delivery']['click_rate_min_impressions'], $raw['delivery']['click_rate_fall_pct'] );
		$shaped = Settings_Input::shape( $raw );
		$this->assertArrayNotHasKey( 'click_rate_min_impressions', $shaped['delivery'] );
		$this->assertTrue( $this->settings->save( $shaped ) );
		$this->assertSame( 1000, $this->settings->click_rate_min_impressions() );
	}

	public function test_low_contrast_save_is_rejected_and_storage_is_unchanged(): void {
		$document                           = $this->settings->get();
		$document['brand']['accent_strong'] = '#ffffff';

		$result = $this->settings->save( $document );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_settings_invalid', $result->get_error_code() );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	/**
	 * Reviewers reach the shell, not Settings. Administrators reach both.
	 *
	 * @return void
	 */
	public function test_reviewer_cannot_manage_settings_but_can_see_the_shell(): void {
		wp_set_current_user( $this->reviewer );

		$this->assertTrue( current_user_can( Capabilities::REVIEW_CAMPAIGNS ) );
		$this->assertTrue( current_user_can( Capabilities::ACCESS_STAFF ) );
		$this->assertFalse( current_user_can( Capabilities::MANAGE_SETTINGS ) );

		wp_set_current_user( $this->administrator );

		$this->assertTrue( current_user_can( Capabilities::MANAGE_SETTINGS ) );
		$this->assertTrue( current_user_can( Capabilities::ACCESS_STAFF ) );

		wp_set_current_user( $this->advertiser );

		$this->assertFalse( current_user_can( Capabilities::ACCESS_STAFF ) );
	}

	/**
	 * Placements is registered. Native delivery is not a kill-switch for it.
	 *
	 * @return void
	 */
	public function test_inventory_is_always_registered(): void {
		global $submenu;

		wp_set_current_user( $this->administrator );

		$submenu = array();
		Plugin::instance()->container()->get( Menu::class )->register_parent();
		$this->inventory->register_menu();

		$this->assertTrue( $this->submenu_has( Placement_Screen::MENU_SLUG ) );
	}

	/**
	 * A Settings save cannot turn native delivery off.
	 *
	 * @return void
	 */
	public function test_save_cannot_disable_native_delivery(): void {
		$document = $this->settings->get();
		$document['modules'][ Settings_Schema::MODULE_NATIVE_DELIVERY ] = false;

		$this->assertTrue( $this->settings->save( $document ) );
		$this->assertTrue( $this->settings->module_enabled( Settings_Schema::MODULE_NATIVE_DELIVERY ) );
	}

	/**
	 * Whether a submenu slug was registered under Advertising.
	 *
	 * @param string $slug Submenu slug.
	 * @return bool
	 */
	/**
	 * **No switch for a module that does not exist.**
	 *
	 * Settings offered "Billing UI" and nothing anywhere read it; P19 has not
	 * built billing. The key stays in the schema for P19, but the screen does
	 * not present it. Read from the rendered payload, which is what the
	 * screen draws its switches from.
	 *
	 * @return void
	 */
	public function test_the_modules_offered_are_ones_that_do_something(): void {
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		ob_start();
		$this->screen->render();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '/data-aggr-settings="([^"]*)"/', $html, $found ), 'No payload rendered: is dist/ built?' );

		$payload = json_decode( html_entity_decode( $found[1], ENT_QUOTES ), true );
		$this->assertIsArray( $payload );

		$offered = array_column( (array) $payload['modules'], 'key' );

		$this->assertNotContains( Settings_Schema::MODULE_BILLING, $offered );
		$this->assertSame( array( Settings_Schema::MODULE_PUBLIC_SIGNUP, Settings_Schema::MODULE_REPORTING ), $offered );
	}

	/**
	 * The media library is loaded for somebody it will let upload, and the
	 * screen is told, so it never offers a button that does nothing.
	 *
	 * @return void
	 */
	public function test_the_logo_picker_is_offered_only_with_the_media_library(): void {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );

		foreach ( array( true, false ) as $may_upload ) {
			$admin->add_cap( 'upload_files', $may_upload );
			wp_set_current_user( 0 );
			wp_set_current_user( (int) $admin->ID );
			$GLOBALS['wp_actions']['wp_enqueue_media'] = 0;

			$this->screen->register_menu();
			$this->screen->enqueue( (string) get_plugin_page_hookname( Settings_Screen::MENU_SLUG, Menu::PARENT_SLUG ) );

			ob_start();
			$this->screen->render();
			$html = (string) ob_get_clean();

			$this->assertTrue( wp_script_is( 'aggr-settings' ), 'The screen did not load, so this proves nothing.' );
			$this->assertSame( $may_upload ? 1 : 0, did_action( 'wp_enqueue_media' ) );
			$this->assertStringContainsString( sprintf( '&quot;canUpload&quot;:%s', $may_upload ? 'true' : 'false' ), $html );
		}
	}

	/**
	 * Placements links to the fill report only while there is one to read.
	 *
	 * @return void
	 */
	public function test_placements_offers_the_report_only_where_it_opens(): void {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		$link  = function (): string {
			ob_start();
			$this->inventory->render();

			$this->assertSame( 1, preg_match( '/data-aggr-inventory="([^"]*)"/', (string) ob_get_clean(), $found ) );

			return (string) json_decode( html_entity_decode( $found[1], ENT_QUOTES ), true )['reportsUrl'];
		};

		wp_set_current_user( (int) $admin->ID );

		foreach ( array( false, true ) as $on ) {
			$document = $this->settings->get();
			$document['modules'][ Settings_Schema::MODULE_REPORTING ] = $on;
			$this->assertTrue( $this->settings->save( $document ) );
			$this->assertSame( $on ? admin_url( 'admin.php?page=aggr-reports' ) : '', $link() );
		}

		$admin->add_cap( Capabilities::VIEW_REPORTS, false );
		wp_set_current_user( 0 );
		wp_set_current_user( (int) $admin->ID );
		$this->assertSame( '', $link(), 'Offered to somebody the report refuses.' );
	}

	private function submenu_has( string $slug ): bool {
		global $submenu;

		$items = $submenu[ Menu::PARENT_SLUG ] ?? array();

		foreach ( $items as $item ) {
			if ( isset( $item[2] ) && $slug === $item[2] ) {
				return true;
			}
		}

		return false;
	}
}
