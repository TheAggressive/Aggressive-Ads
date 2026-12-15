<?php
/**
 * Who may change the Stripe keys on a multisite network.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Multisite;

use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Stripe_Connection;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;

/**
 * A site administrator manages billing on their site but is not trusted with
 * the payment account; a super admin is. The keys are sealed per site.
 */
final class StripeKeysNetworkTest extends WP_UnitTestCase {

	/** Roles. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();
		delete_option( Stripe_Credentials::OPTION );
	}

	/** No keys, no user. */
	public function tear_down(): void {
		delete_option( Stripe_Credentials::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_only_a_super_admin_may_change_the_keys_on_a_network(): void {
		$this->assertTrue( is_multisite() );

		$connection = Plugin::instance()->container()->get( Stripe_Connection::class );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse( Stripe_Connection::may_change() );
		$this->assertFalse( $connection->status()['may_change'] );
		$this->assertSame( 'aggr_forbidden', $connection->save( array( Stripe_Credentials::SECRET_KEY => Fake_Stripe_Keys::secret_key() ) )->get_error_code() );
		$this->assertSame( 'aggr_forbidden', $connection->remove( Stripe_Credentials::SECRET_KEY )->get_error_code() );

		$super = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		wp_set_current_user( $super );
		$this->assertTrue( Stripe_Connection::may_change() );
	}

	public function test_a_key_sealed_on_one_site_does_not_open_on_another(): void {
		$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );

		$this->assertTrue( $credentials->store( Stripe_Credentials::SECRET_KEY, Fake_Stripe_Keys::secret_key() ) );
		$sealed = get_option( Stripe_Credentials::OPTION );

		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		update_option( Stripe_Credentials::OPTION, $sealed, false );
		$this->assertNull( $credentials->get( Stripe_Credentials::SECRET_KEY ), 'A key copied from another site opened.' );
		restore_current_blog();

		$this->assertSame( Fake_Stripe_Keys::secret_key(), $credentials->get( Stripe_Credentials::SECRET_KEY ) );
	}
}
