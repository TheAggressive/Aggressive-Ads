<?php
/**
 * Site Health: assignment serving readiness.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Install\Decision_Health;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use WP_UnitTestCase;

/**
 * Serving readiness is visible before a publisher notices empty paid slots.
 */
final class DecisionHealthTest extends WP_UnitTestCase {

	/**
	 * Health service under test.
	 *
	 * @var Decision_Health
	 */
	private Decision_Health $health;

	public function set_up(): void {
		parent::set_up();

		$this->health = Plugin::instance()->container()->get( Decision_Health::class );
	}

	public function test_decision_health_is_registered(): void {
		$this->assertNotFalse( has_filter( 'site_status_tests', array( $this->health, 'register_test' ) ) );

		$tests  = array( 'direct' => array( 'core_test' => array( 'test' => '__return_true' ) ) );
		$result = $this->health->register_test( $tests );

		$this->assertArrayHasKey( 'core_test', $result['direct'] );
		$this->assertArrayHasKey( 'aggr_decision_serving_path', $result['direct'] );
	}

	public function test_serving_ready_is_good(): void {
		Plugin::instance()->container()->get( Creative_Assignment_Repository::class )->install_table();

		$result = $this->health->run_test();

		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( 'creative assignments', $result['label'] );
	}

	public function test_a_missing_table_is_critical(): void {
		// A real DROP here only drops a temporary copy, so the probe is answered instead.
		$missing = static fn ( string $query ): string => str_starts_with( $query, 'SHOW TABLES LIKE' ) && str_contains( $query, 'creative' ) && str_contains( $query, 'assignments' ) ? 'SELECT NULL' : $query;
		add_filter( 'query', $missing );

		try {
			$result = ( new Decision_Health( new Creative_Assignment_Repository() ) )->run_test();
		} finally {
			remove_filter( 'query', $missing );
		}

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'not ready', $result['label'] );
	}
}
