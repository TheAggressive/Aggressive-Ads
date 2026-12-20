<?php
/**
 * The staff catalogue write routes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Rest;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\REST\Packages_Controller;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Post_Title;
use Aggressive\Ads\Security\Roles;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * What replaced the catalogue's admin-post handlers.
 *
 * The screen moved to React and its forms went with it, so these routes are now
 * the only way to change what advertisers can buy. The assertions that matter
 * are therefore the ones the deleted handlers used to carry: who is refused,
 * and that the workflow's own rules still decide, rather than the controller.
 */
final class PackagesWriteTest extends WP_UnitTestCase {

	private const CREATE = '/aggr/v1/packages/catalogue';

	/**
	 * An administrator.
	 *
	 * @var int
	 */
	private int $administrator;

	/**
	 * A reviewer, who may not manage packages.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * An advertiser.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * An active placement with a usable size.
	 *
	 * @var int
	 */
	private int $placement_id;

	/**
	 * Installs roles, one placement, and the routes.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->reviewer      = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->advertiser    = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );

		$this->placement_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_title'  => 'Homepage leaderboard',
			)
		);

		update_post_meta( $this->placement_id, Placement_Repository::META_SIZE, '728x90' );
		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 1 );

		do_action( 'rest_api_init', rest_get_server() );
	}

	/**
	 * A package the workflow accepts.
	 *
	 * @return array<string, mixed>
	 */
	private function valid_package(): array {
		return array(
			'name'            => 'Leaderboard month',
			'placement_ids'   => array( $this->placement_id ),
			'duration_days'   => 30,
			'custom_duration' => false,
			'price_cents'     => 25000,
			'currency'        => 'USD',
			'is_active'       => true,
			'is_default'      => false,
		);
	}

	/**
	 * Dispatches one write.
	 *
	 * @param string               $route  Route path.
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $body   Request body.
	 * @return WP_REST_Response
	 */
	private function write( string $route, string $method, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Both routes are registered.
	 *
	 * @return void
	 */
	public function test_the_write_routes_exist(): void {
		$routes = rest_get_server()->get_routes();

		$this->assertArrayHasKey( self::CREATE, $routes );
		$this->assertArrayHasKey( '/aggr/v1/packages/(?P<id>\d+)', $routes );
	}

	/**
	 * An administrator can create a package, and it lands in the catalogue.
	 *
	 * @return void
	 */
	public function test_an_administrator_can_create_a_package(): void {
		wp_set_current_user( $this->administrator );

		$response = $this->write( self::CREATE, 'POST', $this->valid_package() );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertIsArray( $data );
		$this->assertGreaterThan( 0, $data['id'] );

		$packages = Plugin::instance()->container()->get( Package_Repository::class );

		$this->assertSame( 'Leaderboard month', $packages->name( (int) $data['id'] ) );
		$this->assertSame( 25000, $packages->price_cents( (int) $data['id'] ) );
	}

	/**
	 * The response carries the catalogue the server now holds.
	 *
	 * The screen renders from this rather than from a local guess, because a
	 * write can move more than it sent: promoting one package to default demotes
	 * whichever held it, and only the server knows which.
	 *
	 * @return void
	 */
	public function test_the_response_returns_the_refreshed_catalogue(): void {
		wp_set_current_user( $this->administrator );

		$first = $this->write( self::CREATE, 'POST', $this->valid_package() )->get_data();

		$second_input               = $this->valid_package();
		$second_input['name']       = 'Second';
		$second_input['is_default'] = true;

		$response = $this->write( self::CREATE, 'POST', $second_input );
		$data     = $response->get_data();

		$this->assertSame( 201, $response->get_status() );
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'view', $data );

		$defaults = array();

		foreach ( $data['view']['rows'] as $row ) {
			if ( $row['is_default'] ) {
				$defaults[] = $row['id'];
			}
		}

		$this->assertSame( array( (int) $data['id'] ), $defaults, 'Exactly one package may be the default.' );
		$this->assertNotSame( (int) $first['id'], $defaults[0] );
	}

	/**
	 * A reviewer is refused, and nothing is written.
	 *
	 * @return void
	 */
	public function test_a_reviewer_cannot_create_a_package(): void {
		wp_set_current_user( $this->reviewer );

		$this->assertSame( 403, $this->write( self::CREATE, 'POST', $this->valid_package() )->get_status() );
		$this->assertSame(
			array(),
			Plugin::instance()->container()->get( Package_Repository::class )->all_ids()
		);
	}

	/**
	 * An advertiser is refused too.
	 *
	 * @return void
	 */
	public function test_an_advertiser_cannot_create_a_package(): void {
		wp_set_current_user( $this->advertiser );

		$this->assertSame( 403, $this->write( self::CREATE, 'POST', $this->valid_package() )->get_status() );
	}

	/**
	 * Logged out is refused before the body is read.
	 *
	 * @return void
	 */
	public function test_an_anonymous_caller_cannot_create_a_package(): void {
		wp_set_current_user( 0 );

		$this->assertSame( 401, $this->write( self::CREATE, 'POST', $this->valid_package() )->get_status() );
	}

	/**
	 * The workflow's rules still decide, and their wording reaches the client.
	 *
	 * An active package with no placement is rejected by Package_Manager, not by
	 * anything in the controller. If this ever passes, the route has grown a
	 * rule set of its own and the integration tests no longer cover what ships.
	 *
	 * @return void
	 */
	public function test_an_active_package_without_a_placement_is_rejected(): void {
		wp_set_current_user( $this->administrator );

		$input                  = $this->valid_package();
		$input['placement_ids'] = array();

		$response = $this->write( self::CREATE, 'POST', $input );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'aggr_invalid_package_placements', $response->get_data()['code'] );
		$this->assertSame(
			array(),
			Plugin::instance()->container()->get( Package_Repository::class )->all_ids()
		);
	}

	/**
	 * A bad currency is rejected with the workflow's own code.
	 *
	 * @return void
	 */
	public function test_a_malformed_currency_is_rejected(): void {
		wp_set_current_user( $this->administrator );

		$input             = $this->valid_package();
		$input['currency'] = 'dollars';

		$response = $this->write( self::CREATE, 'POST', $input );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'aggr_invalid_package_currency', $response->get_data()['code'] );
	}

	/**
	 * **A name with markup characters is kept, on create and on update.**
	 *
	 * Same defect as placements: the unslashed write stripped a backslash, and
	 * the update's read-back then reported failure for a package that had
	 * saved. Expected against `Post_Title::as_stored()` for the same reason.
	 *
	 * @return void
	 */
	public function test_a_name_with_markup_characters_is_kept(): void {
		wp_set_current_user( $this->administrator );

		$packages = Plugin::instance()->container()->get( Package_Repository::class );
		$typed    = 'Arts & Culture\'s "Big" Month \\ one';

		$input         = $this->valid_package();
		$input['name'] = $typed;

		$created = $this->write( self::CREATE, 'POST', $input );

		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );

		$id = (int) $created->get_data()['id'];

		$this->assertSame( Post_Title::as_stored( $typed ), $packages->name( $id ) );
		$this->assertStringContainsString( '\\', $packages->name( $id ) );

		$renamed       = 'Back \\ Slash month';
		$input['name'] = $renamed;
		$updated       = $this->write( '/aggr/v1/packages/' . $id, 'PATCH', $input );

		$this->assertSame( 200, $updated->get_status(), (string) wp_json_encode( $updated->get_data() ) );
		$this->assertSame( Post_Title::as_stored( $renamed ), $packages->name( $id ) );
	}

	/**
	 * Update changes an existing package and refuses an id that is not one.
	 *
	 * @return void
	 */
	public function test_update_saves_and_reports_a_missing_package(): void {
		wp_set_current_user( $this->administrator );

		$created = $this->write( self::CREATE, 'POST', $this->valid_package() )->get_data();
		$id      = (int) $created['id'];

		$input         = $this->valid_package();
		$input['name'] = 'Renamed';

		$this->assertSame( 200, $this->write( '/aggr/v1/packages/' . $id, 'PATCH', $input )->get_status() );
		$this->assertSame(
			'Renamed',
			Plugin::instance()->container()->get( Package_Repository::class )->name( $id )
		);

		/*
		 * 403, not 404, and that is the workflow's existing answer rather than
		 * this route's. Package_Manager checks `edit_aggr_package` against the
		 * id before asking whether the id exists, and a capability check on a
		 * post that is not there is false. The deleted admin-post handler
		 * behaved identically; asserting the real answer keeps the test honest
		 * about which layer decided.
		 */
		$missing = $this->write( '/aggr/v1/packages/' . ( $id + 4242 ), 'PATCH', $input );

		$this->assertSame( 403, $missing->get_status() );
	}

	/**
	 * Delivery terms travel through the route, and only when sent.
	 *
	 * A PATCH from a screen that does not edit terms must not clear them, and
	 * terms a line item would refuse come back as a 400 with nothing written.
	 *
	 * @return void
	 */
	public function test_delivery_terms_are_written_when_sent_and_kept_when_not(): void {
		wp_set_current_user( $this->administrator );

		$input                    = $this->valid_package();
		$input['line_item_terms'] = array( 'pacing_mode' => 'asap' );

		$created  = $this->write( self::CREATE, 'POST', $input );
		$id       = (int) $created->get_data()['id'];
		$packages = Plugin::instance()->container()->get( Package_Repository::class );

		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( array( 'pacing_mode' => 'asap' ), $packages->line_item_terms( $id ) );

		$this->assertSame( 200, $this->write( '/aggr/v1/packages/' . $id, 'PATCH', $this->valid_package() )->get_status() );
		$this->assertSame( array( 'pacing_mode' => 'asap' ), $packages->line_item_terms( $id ), 'A PATCH without terms cleared them.' );

		$input['line_item_terms'] = array( 'budget_cents' => 1 );
		$refused                  = $this->write( '/aggr/v1/packages/' . $id, 'PATCH', $input );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'aggr_invalid_package_terms', $refused->get_data()['code'] );
		$this->assertSame( 1, $packages->terms_version( $id ) );
	}

	/**
	 * A change to one setting keeps every other field as it is stored.
	 *
	 * The card's buttons send only their own setting. The price here moves after
	 * the page was opened, and switching the package off must not put it back.
	 *
	 * @return void
	 */
	public function test_an_update_changes_only_what_was_sent(): void {
		wp_set_current_user( $this->administrator );

		$input                    = $this->valid_package();
		$input['line_item_terms'] = array( 'pacing_mode' => 'asap' );

		$id       = (int) $this->write( self::CREATE, 'POST', $input )->get_data()['id'];
		$packages = Plugin::instance()->container()->get( Package_Repository::class );
		$route    = '/aggr/v1/packages/' . $id;

		$this->assertSame( 200, $this->write( $route, 'PATCH', array( 'price_cents' => 31000 ) )->get_status() );

		$response = $this->write(
			$route,
			'PATCH',
			array(
				'is_active'  => false,
				'is_default' => false,
			)
		);
		$expected = array_merge(
			$this->valid_package(),
			array(
				'id'          => $id,
				'price_cents' => 31000,
				'is_active'   => false,
			)
		);

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$row = $response->get_data()['view']['rows'][0];

		$this->assertSame( array( 'pacing_mode' => 'asap' ), (array) $row['line_item_terms'] );
		unset( $row['line_item_terms'] );
		ksort( $expected );
		ksort( $row );
		$this->assertSame( $expected, $row );

		$this->assertSame( 200, $this->write( $route, 'PATCH', array( 'is_active' => true ) )->get_status() );
		$this->assertSame( 200, $this->write( $route, 'PATCH', array( 'is_default' => true ) )->get_status() );
		$this->assertTrue( $packages->is_active( $id ) );
		$this->assertSame( $id, $packages->default_id() );

		// Kept as well: an advertiser-scheduled package does not gain a length.
		$this->assertSame( 200, $this->write( $route, 'PATCH', array( 'custom_duration' => true ) )->get_status() );
		$this->assertSame( 200, $this->write( $route, 'PATCH', array( 'name' => 'Renamed' ) )->get_status() );
		$this->assertTrue( $packages->has_custom_duration( $id ) );
		$this->assertSame( $id, $packages->default_id(), 'Renaming the default took its place away.' );
	}

	/**
	 * One setting is held to the same rules as the whole package.
	 *
	 * @return void
	 */
	public function test_a_single_setting_is_still_validated(): void {
		wp_set_current_user( $this->administrator );

		$input               = $this->valid_package();
		$input['is_default'] = true;
		$id                  = (int) $this->write( self::CREATE, 'POST', $input )->get_data()['id'];
		$packages            = Plugin::instance()->container()->get( Package_Repository::class );
		$route               = '/aggr/v1/packages/' . $id;

		// The default cannot be taken off sale without giving up its place.
		$refused = $this->write( $route, 'PATCH', array( 'is_active' => false ) );

		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'aggr_invalid_package_default', $refused->get_data()['code'] );
		$this->assertTrue( $packages->is_active( $id ) );

		// A value of the wrong type is refused, not taken as one not sent.
		foreach (
			array(
				'name'          => array( 'aggr_invalid_package_name', array( 'x' ) ),
				'price_cents'   => array( 'aggr_invalid_package_price', 'free' ),
				'currency'      => array( 'aggr_invalid_package_currency', null ),
				'placement_ids' => array( 'aggr_invalid_package_placements', 'all' ),
				'duration_days' => array( 'aggr_invalid_package_duration', null ),
			) as $field => list( $code, $value )
		) {
			$response = $this->write( $route, 'PATCH', array( $field => $value ) );

			$this->assertSame( 400, $response->get_status(), $field );
			$this->assertSame( $code, $response->get_data()['code'], $field );
		}

		// A placement that went off since keeps the package from going back on.
		$this->assertSame(
			200,
			$this->write(
				$route,
				'PATCH',
				array(
					'is_active'  => false,
					'is_default' => false,
				)
			)->get_status()
		);
		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 0 );

		$refused = $this->write( $route, 'PATCH', array( 'is_active' => true ) );

		$this->assertSame( 'aggr_invalid_package_placements', $refused->get_data()['code'] );
		$this->assertFalse( $packages->is_active( $id ) );
	}

	/**
	 * A new package is refused for a field it is missing, never given one.
	 *
	 * @return void
	 */
	public function test_a_new_package_needs_every_field(): void {
		wp_set_current_user( $this->administrator );

		foreach ( array( 'name', 'duration_days', 'price_cents', 'currency' ) as $field ) {
			$input = $this->valid_package();
			unset( $input[ $field ] );

			$this->assertSame( 400, $this->write( self::CREATE, 'POST', $input )->get_status(), $field );
		}
	}

	/**
	 * One setting sent by somebody without the capability changes nothing.
	 *
	 * @return void
	 */
	public function test_a_reviewer_cannot_switch_a_package_off(): void {
		wp_set_current_user( $this->administrator );

		$id = (int) $this->write( self::CREATE, 'POST', $this->valid_package() )->get_data()['id'];

		wp_set_current_user( $this->reviewer );

		$response = $this->write(
			'/aggr/v1/packages/' . $id,
			'PATCH',
			array(
				'is_active'  => false,
				'is_default' => false,
			)
		);

		$this->assertSame( 403, $response->get_status() );
		$this->assertTrue( Plugin::instance()->container()->get( Package_Repository::class )->is_active( $id ) );
	}

	/**
	 * The route's own gate refuses, independently of the workflow behind it.
	 *
	 * This is asserted directly rather than through a dispatch because the two
	 * checks mask each other. Package_Manager repeats the capability check for
	 * its own audit trail, so deleting the permission_callback entirely still
	 * produces 403 for a reviewer — the request simply gets further in before
	 * being refused. Calling the callback is the only way to see it work.
	 *
	 * @return void
	 */
	public function test_the_write_gate_refuses_without_the_capability(): void {
		$controller = Plugin::instance()->container()->get( Packages_Controller::class );

		wp_set_current_user( 0 );
		$this->assertFalse( $controller->write_permission() );

		wp_set_current_user( $this->advertiser );
		$this->assertFalse( $controller->write_permission() );

		wp_set_current_user( $this->reviewer );
		$this->assertFalse( $controller->write_permission() );

		wp_set_current_user( $this->administrator );
		$this->assertTrue( $controller->write_permission() );
	}

	/**
	 * Reading the catalogue is a different gate from changing it.
	 *
	 * @return void
	 */
	public function test_reading_and_writing_are_separate_gates(): void {
		$controller = Plugin::instance()->container()->get( Packages_Controller::class );

		wp_set_current_user( $this->advertiser );

		$this->assertTrue( $controller->permission(), 'Advertisers select from the catalogue.' );
		$this->assertFalse( $controller->write_permission(), 'Advertisers do not price it.' );
	}
}
