<?php
/**
 * Staff creating an advertiser that has not signed up.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Security;

use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Advertiser_Creation;
use Aggressive\Ads\Workflow\Advertiser_Registration;
use Aggressive\Ads\Workflow\Campaign_Editor;
use WP_REST_Request;
use WP_UnitTestCase;
use WP_User;

/**
 * Staff create an advertiser by name; whoever first joins it becomes its owner.
 *
 * The tenant boundary is what these protect: only organization managers may
 * create one, one business never becomes two organizations, and an
 * organization created without an owner gets exactly one — the first person
 * granted access, not a later one.
 */
final class AdvertiserCreationTest extends WP_UnitTestCase {

	/**
	 * Organization persistence.
	 *
	 * @var Org_Repository
	 */
	private Org_Repository $organizations;

	/**
	 * Workflow under test.
	 *
	 * @var Advertiser_Creation
	 */
	private Advertiser_Creation $creation;

	/**
	 * Administrator, who manages organizations.
	 *
	 * @var int
	 */
	private int $administrator;

	/**
	 * Captured transactional messages.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mail = array();

	/** Roles, staff, and a mail capture. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container           = Plugin::instance()->container();
		$this->organizations = $container->get( Org_Repository::class );
		$this->creation      = $container->get( Advertiser_Creation::class );
		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->mail          = array();

		update_option( 'users_can_register', 1 );
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	/** Restores global hooks and policy. */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		delete_option( 'users_can_register' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Captures one message without an external transport.
	 *
	 * @param null|bool            $short_circuit Earlier short-circuit value.
	 * @param array<string, mixed> $mail          Mail arguments.
	 */
	public function capture_mail( null|bool $short_circuit, array $mail ): bool {
		$this->mail[] = $mail;

		return true;
	}

	/**
	 * Registers through an invitation link, as the invited person would.
	 *
	 * @param string $email   Invited address.
	 * @param string $message The invitation email body.
	 */
	private function accept( string $email, string $message ): WP_User {
		preg_match( '/[?&]invite=([A-Za-z0-9_-]{43})/', $message, $matches );

		$this->assertArrayHasKey( 1, $matches, 'The invitation carried no token.' );

		$registered = Plugin::instance()->container()->get( Advertiser_Registration::class )->register(
			array(
				'first_name'        => 'Dana',
				'last_name'         => 'Goldrich',
				'organization_name' => '',
				'email'             => $email,
				'invite_token'      => $matches[1],
			)
		);

		$this->assertTrue( $registered );

		$user = get_user_by( 'email', $email );
		$this->assertInstanceOf( WP_User::class, $user );

		return $user;
	}

	public function test_staff_create_an_active_advertiser_with_no_owner(): void {
		wp_set_current_user( $this->administrator );

		$result = $this->creation->create( 'The Goldrich Gallery' );

		$this->assertIsArray( $result );
		$this->assertSame( 'THE GOLDRICH GALLERY', $result['name'] );
		$this->assertFalse( $result['invited'] );
		$this->assertTrue( $this->organizations->is_active( $result['id'] ) );
		$this->assertSame( 0, $this->organizations->owner_user_id( $result['id'] ) );
		$this->assertSame( array(), $this->organizations->user_ids_for_org( $result['id'] ) );
		$this->assertSame( array(), $this->mail, 'An advertiser created without an email emailed somebody.' );

		$listed = array_column( Plugin::instance()->container()->get( Review_Data::class )->advertisers(), 'id' );
		$this->assertContains( $result['id'], $listed, 'The new advertiser is not offered for a campaign.' );
	}

	public function test_a_campaign_can_be_created_for_it_straight_away(): void {
		wp_set_current_user( $this->administrator );

		$org = $this->creation->create( 'Desert Bloom Florist' );
		$this->assertIsArray( $org );

		$campaign = Plugin::instance()->container()->get( Campaign_Editor::class )->create_for_org( $org['id'], 'December' );

		$this->assertIsInt( $campaign );
	}

	public function test_only_organization_managers_may_create_one(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		$result = $this->creation->create( 'Reviewer Made Co' );

		$this->assertWPError( $result );
		$this->assertSame( 'aggr_forbidden', $result->get_error_code() );
		$this->assertSame( 0, $this->organizations->matching_org_id( 'Reviewer Made Co' ), 'A refused request created an organization.' );
	}

	public function test_one_business_never_becomes_two_organizations(): void {
		wp_set_current_user( $this->administrator );

		$first = $this->creation->create( 'Goldrich Gallery, Inc.' );
		$this->assertIsArray( $first );

		foreach ( array( 'goldrich gallery inc', 'Goldrich Galery Inc' ) as $variant ) {
			$again = $this->creation->create( $variant );

			$this->assertWPError( $again, "{$variant} created a second organization." );
			$this->assertSame( 'aggr_org_exists', $again->get_error_code() );
			$this->assertSame( $first['id'], $again->get_error_data()['org_id'] ?? null, 'The refusal did not name the advertiser to choose instead.' );
		}
	}

	public function test_a_name_with_nothing_in_it_is_refused(): void {
		wp_set_current_user( $this->administrator );

		$result = $this->creation->create( ' ,.- ' );

		$this->assertWPError( $result );
		$this->assertSame( 'aggr_invalid_org_name', $result->get_error_code() );
	}

	public function test_the_first_person_to_accept_becomes_the_owner_and_only_the_first(): void {
		wp_set_current_user( $this->administrator );

		$org = $this->creation->create( 'Copper Canyon Coffee', 'dana@example.test' );

		$this->assertIsArray( $org );
		$this->assertTrue( $org['invited'] );
		$this->assertCount( 1, $this->mail );

		$this->assertTrue( Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Organization_Membership::class )->invite( $org['id'], 'sam@example.test', $this->administrator ) );

		wp_set_current_user( 0 );
		$dana = $this->accept( 'dana@example.test', (string) $this->mail[0]['message'] );

		$this->assertSame( $dana->ID, $this->organizations->owner_user_id( $org['id'] ) );
		$this->assertTrue( $this->organizations->is_owner( $org['id'], $dana->ID ) );
		$this->assertSame( array( $dana->ID ), $this->organizations->user_ids_for_org( $org['id'] ) );
		$this->assertSame(
			array(),
			array_map( 'intval', get_post_meta( $org['id'], Org_Repository::META_MEMBER_USER, false ) ),
			'The owner is also stored as a member; owner and member lists must never share a user.'
		);

		wp_set_current_user( 0 );
		$sam = $this->accept( 'sam@example.test', (string) $this->mail[1]['message'] );

		$this->assertSame( $dana->ID, $this->organizations->owner_user_id( $org['id'] ), 'A later member took ownership.' );
		$this->assertContains( $sam->ID, $this->organizations->user_ids_for_org( $org['id'] ) );
	}

	public function test_a_failed_invitation_still_leaves_a_usable_advertiser(): void {
		wp_set_current_user( $this->administrator );

		$result = $this->creation->create( 'Saguaro Bike Shop', 'not-an-email' );

		$this->assertIsArray( $result );
		$this->assertFalse( $result['invited'] );
		$this->assertNotSame( '', $result['invite_error'] );
		$this->assertTrue( $this->organizations->is_active( $result['id'] ) );
	}

	/**
	 * A mistyped address is refused by name, never dropped or tidied into
	 * another one: each of these is something `sanitize_email()` would empty or
	 * alter, and the route used to run it before anything could object.
	 */
	public function test_the_routes_never_drop_or_alter_a_mistyped_address(): void {
		wp_set_current_user( $this->administrator );

		foreach ( array(
			'Saguaro Bike Shop' => 'not-an-email',
			'Harbor Florist'    => 'ana ruiz@example.test',
			'Mistral Gallery'   => 'ana@',
		) as $name => $typed ) {
			$request = new WP_REST_Request( 'POST', '/aggr/v1/organizations' );
			$request->set_param( 'name', $name );
			$request->set_param( 'email', $typed );

			$created = rest_do_request( $request )->get_data();

			$this->assertFalse( $created['invited'], $typed );
			$this->assertNotSame( '', $created['invite_error'], $typed . ' was dropped without a word.' );

			$request = new WP_REST_Request( 'POST', '/aggr/v1/organizations/' . $created['id'] . '/members' );
			$request->set_param( 'email', $typed );

			$this->assertSame( 400, rest_do_request( $request )->get_status(), $typed );
		}

		$this->assertSame( array(), $this->mail, 'Somebody was emailed at an address nobody typed.' );

		$request->set_param( 'email', ' Ana.Ruiz@example.test ' );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 'ana.ruiz@example.test', $this->mail[0]['to'] );
	}

	public function test_the_route_creates_for_a_manager_and_refuses_a_reviewer(): void {
		wp_set_current_user( $this->administrator );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/organizations' );
		$request->set_param( 'name', 'Route Made Gallery' );

		$response = rest_do_request( $request );

		$this->assertSame( 201, $response->get_status() );
		$this->assertGreaterThan( 0, $response->get_data()['id'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/organizations' );
		$request->set_param( 'name', 'Reviewer Route Gallery' );

		$this->assertSame( 403, rest_do_request( $request )->get_status() );
	}
}
