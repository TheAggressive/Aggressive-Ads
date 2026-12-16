<?php
/**
 * Every service the plugin lists for initialization is one it initializes.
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
 */
final class ServiceInitOrderTest extends WP_UnitTestCase {

	public function test_every_listed_service_implements_the_interface_that_initializes_it(): void {
		$order = ( new \ReflectionMethod( Plugin::class, 'service_init_order' ) )->invoke( Plugin::instance() );
		$this->assertIsArray( $order );

		$skipped = array();

		foreach ( $order as $id ) {
			if ( ! is_subclass_of( (string) $id, Service::class ) ) {
				$skipped[] = $id;
			}
		}

		$this->assertSame( array(), $skipped, 'Listed but never initialized.' );
		$this->assertSame( count( $order ), count( array_unique( $order ) ), 'A service listed twice would hook twice.' );
	}
}
