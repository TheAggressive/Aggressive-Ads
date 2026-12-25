<?php
/**
 * Private creative storage keeps to its own directory and denies the web.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Security;

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Storage\Private_Storage;
use WP_UnitTestCase;

/**
 * The deny files are written, and a restore cannot place a file elsewhere.
 */
final class PrivateStorageContainmentTest extends WP_UnitTestCase {

	/**
	 * Subject.
	 *
	 * @var Private_Storage
	 */
	private Private_Storage $storage;

	/**
	 * Where an escaping restore would land, removed after each test.
	 *
	 * @var string
	 */
	private string $outside = '';

	/**
	 * Resolves the storage service.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->storage = Plugin::instance()->container()->get( Private_Storage::class );
	}

	/**
	 * Removes anything a failing assertion left outside the root.
	 */
	public function tear_down(): void {
		if ( '' !== $this->outside && is_file( $this->outside ) ) {
			wp_delete_file( $this->outside );
		}

		parent::tear_down();
	}

	/**
	 * Apache and IIS refuse direct requests because these files say so.
	 *
	 * They are only written when missing, so each is removed first: otherwise a
	 * copy left by an earlier test would pass this with the writer gone.
	 */
	public function test_the_private_root_carries_its_deny_files(): void {
		$root = $this->storage->root();

		foreach ( array( '.htaccess', 'web.config', 'index.php' ) as $name ) {
			if ( is_file( $root . '/' . $name ) ) {
				wp_delete_file( $root . '/' . $name );
			}
		}

		$this->assertTrue( $this->storage->ensure() );

		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $root . '/.htaccess' ) );
		$this->assertStringContainsString( '<deny users="*" />', (string) file_get_contents( $root . '/web.config' ) );
		$this->assertFileExists( $root . '/index.php' );
	}

	/**
	 * Restoring a quarantined file names its original path, which comes from
	 * the database. A path that climbs out of the root is refused, and the file
	 * stays quarantined where the next attempt can find it.
	 */
	public function test_a_restore_never_writes_outside_the_root(): void {
		$stored = $this->storage->store_bytes( 'quarantined artwork', 'bin' );
		$this->assertIsArray( $stored );

		$quarantined = (string) $this->storage->quarantine( $stored['path'] );
		$this->assertNotSame( '', $quarantined );

		$this->outside = dirname( $this->storage->root() ) . '/aggr-escaped-' . wp_generate_uuid4() . '.bin';

		$this->assertFalse( $this->storage->restore( $quarantined, '../' . basename( $this->outside ) ) );
		$this->assertFileDoesNotExist( $this->outside );
		$this->assertNotNull( $this->storage->resolve( $quarantined ), 'A refused restore moved the file anyway.' );

		$this->assertTrue( $this->storage->restore( $quarantined, $stored['path'] ) );
		$this->assertNotNull( $this->storage->resolve( $stored['path'] ) );
		$this->assertTrue( $this->storage->delete( $stored['path'] ) );
	}
}
