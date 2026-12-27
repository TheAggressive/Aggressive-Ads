<?php
/**
 * The services the plugin registers and the ones it starts are the same set.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Plugin;
use WP_UnitTestCase;

/**
 * `init_services()` calls `init()` only on a `Service`, so a listed class
 * that forgot the interface is skipped without a word: its hooks never
 * attach, and the feature looks wired while doing nothing.
 *
 * The other direction fails the same way and shipped twice: a registered
 * `Service` missing from the list is built and injected, answers every call,
 * and never hooks. `Decision_Metrics` buffered every fill request and wrote
 * none of them, while its own tests called `init()` and `flush()` themselves.
 */
final class ServiceInitOrderTest extends WP_UnitTestCase {

	public function test_every_listed_service_implements_the_interface_that_initializes_it(): void {
		$order   = $this->init_order();
		$skipped = array();

		foreach ( $order as $id ) {
			if ( ! is_subclass_of( (string) $id, Service::class ) ) {
				$skipped[] = $id;
			}
		}

		$this->assertSame( array(), $skipped, 'Listed but never initialized.' );
		$this->assertSame( count( $order ), count( array_unique( $order ) ), 'A service listed twice would hook twice.' );
	}

	public function test_every_registered_service_is_started(): void {
		$registered = array_filter(
			Plugin::instance()->container()->ids(),
			static fn ( string $id ): bool => is_subclass_of( $id, Service::class )
		);

		$this->assertNotEmpty( $registered, 'Nothing was registered, so nothing was checked.' );
		$this->assertSame(
			array(),
			array_values( array_diff( $registered, $this->init_order() ) ),
			'Registered but never started, so its hooks never attach. Add it to Plugin::service_init_order().'
		);
	}

	/**
	 * The list `Plugin::init_services()` walks.
	 *
	 * @return array<int, string>
	 */
	private function init_order(): array {
		$order = ( new \ReflectionMethod( Plugin::class, 'service_init_order' ) )->invoke( Plugin::instance() );
		$this->assertIsArray( $order );

		return $order;
	}
}
