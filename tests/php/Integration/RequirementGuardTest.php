<?php
/**
 * The runtime guard that refuses to load on an unsupported WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use WP_UnitTestCase;

use function Aggressive\Ads\aggr_unmet_requirement;

/**
 * The plugin header stops activation on an old site, but not a site that was
 * downgraded afterwards or deployed by copying files. This guard is what holds
 * then, so it is tested against the floor itself rather than a fixed number.
 */
final class RequirementGuardTest extends WP_UnitTestCase {

	/**
	 * The running version, restored after each test.
	 *
	 * @var string
	 */
	private string $real_version;

	protected function setUp(): void {
		parent::setUp();
		$this->real_version = $GLOBALS['wp_version'];
	}

	protected function tearDown(): void {
		$GLOBALS['wp_version'] = $this->real_version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the value the test replaced.
		parent::tearDown();
	}

	/**
	 * Pretends the site runs the given WordPress.
	 *
	 * @param string $version Version to report.
	 */
	private function run_wordpress( string $version ): void {
		$GLOBALS['wp_version'] = $version; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- get_bloginfo( 'version' ) reads this global and nothing else.
	}

	public function test_the_floor_itself_is_supported(): void {
		$this->run_wordpress( AGGR_MIN_WP );

		$this->assertSame( '', aggr_unmet_requirement() );
	}

	public function test_the_release_just_below_the_floor_is_refused_and_named(): void {
		[ $major, $minor ] = array_map( 'intval', explode( '.', AGGR_MIN_WP ) );
		$below             = $minor > 0 ? $major . '.' . ( $minor - 1 ) . '.9' : ( $major - 1 ) . '.9.9';
		$this->run_wordpress( $below );

		$reason = aggr_unmet_requirement();

		$this->assertStringContainsString( 'requires WordPress ' . AGGR_MIN_WP, $reason );
		$this->assertStringContainsString( 'running WordPress ' . $below, $reason );
	}

	public function test_the_suites_run_on_a_supported_wordpress(): void {
		$this->assertSame( '', aggr_unmet_requirement(), 'The suites must not run on a version the plugin refuses.' );
	}
}
