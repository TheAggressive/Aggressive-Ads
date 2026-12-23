<?php
/**
 * An update package that needs a newer WordPress or PHP is refused before install.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Update\Plugin_Updates;
use WP_Error;
use WP_UnitTestCase;

/**
 * Automatic updates go through `Plugin_Upgrader::upgrade()`, which never reads
 * the package header, and the offer can only carry the installed copy's floors.
 * Without this check a release that raises a floor installs on an older site
 * and the bootstrap guard then refuses to load it: no ads until somebody
 * notices.
 */
final class UpdatePackageRequirementsTest extends WP_UnitTestCase {

	/**
	 * Unpacked package directories made by the test.
	 *
	 * @var list<string>
	 */
	private array $packages = array();

	/**
	 * The real service.
	 *
	 * @var Plugin_Updates
	 */
	private Plugin_Updates $updates;

	public function set_up(): void {
		parent::set_up();
		$this->updates = Plugin::instance()->container()->get( Plugin_Updates::class );
	}

	public function tear_down(): void {
		foreach ( $this->packages as $dir ) {
			foreach ( $this->files_in_dir( $dir ) as $file ) {
				$this->unlink( $file );
			}
			$this->delete_folders( $dir );
		}

		remove_all_filters( 'aggr_enable_plugin_updates' );
		remove_all_filters( 'upgrader_source_selection' );
		parent::tear_down();
	}

	public function test_a_package_this_site_can_run_installs(): void {
		$source = $this->package( AGGR_MIN_WP, AGGR_MIN_PHP );

		$this->assertSame( $source, $this->select( $source ) );
	}

	public function test_a_package_needing_a_newer_wordpress_is_refused_and_says_why(): void {
		$result = $this->select( $this->package( '99.0', AGGR_MIN_PHP ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_package_requires_wordpress', $result->get_error_code() );
		$this->assertStringContainsString( 'Aggressive Ads 9.9.9 requires WordPress 99.0', $result->get_error_message() );
		$this->assertStringContainsString( 'running WordPress ' . wp_get_wp_version(), $result->get_error_message() );
	}

	public function test_a_package_needing_a_newer_php_is_refused_and_says_why(): void {
		$result = $this->select( $this->package( AGGR_MIN_WP, '99.0' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_package_requires_php', $result->get_error_code() );
		$this->assertStringContainsString( 'requires PHP 99.0', $result->get_error_message() );
	}

	public function test_header_text_reaches_the_message_escaped(): void {
		$result = $this->select( $this->package( '99.0<img src=x onerror=alert(1)>', AGGR_MIN_PHP ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringNotContainsString( '<img', $result->get_error_message() );
		$this->assertStringContainsString( '&lt;img', $result->get_error_message() );
	}

	public function test_a_package_without_the_plugin_is_refused(): void {
		$source = $this->package( AGGR_MIN_WP, AGGR_MIN_PHP );
		unlink( $source . '/aggressive-ads.php' );

		$result = $this->select( $source );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_package_without_plugin', $result->get_error_code() );
	}

	public function test_another_plugins_update_is_left_alone(): void {
		$source = $this->package( '99.0', '99.0' );

		$this->assertSame( $source, $this->select( $source, 'akismet/akismet.php' ) );
	}

	/**
	 * Builds an unpacked package whose header states the given floors.
	 *
	 * @param string $requires_wp  Requires at least.
	 * @param string $requires_php Requires PHP.
	 * @return string Package directory, without a trailing slash.
	 */
	private function package( string $requires_wp, string $requires_php ): string {
		$dir = untrailingslashit( get_temp_dir() ) . '/aggr-package-' . wp_generate_password( 8, false );
		wp_mkdir_p( $dir );
		$this->packages[] = $dir;

		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture in a temporary directory.
			$dir . '/aggressive-ads.php',
			"<?php\n/**\n * Plugin Name: Aggressive Ads\n * Version: 9.9.9\n * Requires at least: {$requires_wp}\n * Requires PHP: {$requires_php}\n */\n"
		);

		return $dir;
	}

	/**
	 * Runs the source-selection filter the way the upgrader does, with the
	 * updater wired by `init()` rather than calling the method directly.
	 *
	 * @param string $source Package directory.
	 * @param string $plugin Plugin being updated.
	 * @return string|WP_Error
	 */
	private function select( string $source, string $plugin = '' ) {
		add_filter( 'aggr_enable_plugin_updates', '__return_true' );
		$this->updates->init();

		return apply_filters(
			'upgrader_source_selection',
			$source,
			$source,
			null,
			array(
				'plugin' => '' === $plugin ? plugin_basename( AGGR_PLUGIN_FILE ) : $plugin,
				'type'   => 'plugin',
				'action' => 'update',
			)
		);
	}
}
