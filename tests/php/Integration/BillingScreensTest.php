<?php
/**
 * What staff and advertisers see and do once billing is on.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The billing-terms modal, the review screen's payment panel and its release
 * control, and the advertiser's status note, through their real readers and
 * routes.
 */
final class BillingScreensTest extends WP_UnitTestCase {

	/**
	 * The advertiser who owns the organization.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * Organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/** Roles, tables, routes, and one organization with its owner. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container = Plugin::instance()->container();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();

		$this->advertiser = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->org_id     = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );
		$container->get( Ownership::class )->flush_cache();

		do_action( 'rest_api_init', rest_get_server() );
	}

	/** Billing off again, and no user. */
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/** Turns billing on through the option, as any writer does. */
	private function billing_on(): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;

		update_option( Settings::OPTION, $settings );
	}

	/**
	 * A priced campaign approved with billing on: its sale recorded and, on
	 * prepay terms, held.
	 *
	 * @param string $status Status it is left in.
	 */
	private function approved_campaign( string $status = Post_Statuses::SCHEDULED ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
			)
		);

		update_post_meta( $id, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $id, Campaign_Repository::META_BUDGET_CENTS, 45000 );
		update_post_meta( $id, Campaign_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $id, Campaign_Repository::META_START_TS, time() + WEEK_IN_SECONDS );
		update_post_meta( $id, Campaign_Repository::META_END_TS, time() + 2 * WEEK_IN_SECONDS );

		Plugin::instance()->container()->get( Commercial_Eligibility::class )->on_transition( $id, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

		return $id;
	}

	/**
	 * A request to a plugin route as a user with a role.
	 *
	 * @param string               $role   Role.
	 * @param string               $method HTTP method.
	 * @param string               $route  Route under the namespace.
	 * @param array<string, mixed> $body   Body.
	 * @return \WP_REST_Response
	 */
	private function call( string $role, string $method, string $route, array $body = array() ): \WP_REST_Response {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$request = new WP_REST_Request( $method, '/aggr/v1' . $route );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}

	public function test_billing_terms_are_read_and_changed_under_a_revision(): void {
		$route = '/organizations/' . $this->org_id . '/terms';

		$this->assertSame( 403, $this->call( Roles::REVIEWER, 'GET', $route )->get_status() );

		$read = $this->call( 'administrator', 'GET', $route );
		$this->assertSame(
			array(
				'terms'    => Billing_Terms::PREPAY,
				'net_days' => 0,
				'revision' => 0,
			),
			$read->get_data()
		);

		$invoice = array(
			'terms'    => Billing_Terms::INVOICE,
			'net_days' => 30,
			'revision' => 0,
		);

		$saved = $this->call( 'administrator', 'POST', $route, $invoice );
		$this->assertSame( 200, $saved->get_status() );
		$this->assertArrayHasKey( 'view', $saved->get_data(), 'The screen refreshes from the response.' );
		$this->assertSame( 30, $this->call( 'administrator', 'GET', $route )->get_data()['net_days'] );

		// Somebody else saved first: the old revision is refused, not overwritten.
		$stale = $this->call( 'administrator', 'POST', $route, $invoice );
		$this->assertSame( 409, $stale->get_status() );
		$this->assertSame( 400, $this->call( 'administrator', 'POST', $route, array( 'net_days' => 365 ) + $invoice )->get_status() );
		$this->assertSame( 403, $this->call( Roles::REVIEWER, 'POST', $route, $invoice )->get_status() );
	}

	public function test_the_review_screen_shows_a_hold_and_releases_it(): void {
		$this->billing_on();
		$campaign = $this->approved_campaign();
		$data     = Plugin::instance()->container()->get( Review_Data::class );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$payment = $data->campaign( $campaign )['payment'];

		$this->assertTrue( $payment['held'] );
		$this->assertTrue( $payment['can_release'] );
		$this->assertSame( array( 1, 3, 7, 14, 30 ), array_column( $payment['durations'], 'value' ) );

		// A reviewer sees why, without the control.
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$this->assertFalse( $data->campaign( $campaign )['payment']['can_release'] );
		$this->assertSame( array(), $data->campaign( $campaign )['payment']['durations'] );

		// Released for a number of days, counted on the server's clock.
		$released = $this->call(
			'administrator',
			'POST',
			'/campaigns/' . $campaign . '/commercial-override',
			array(
				'days'   => 7,
				'reason' => 'Paid by bank transfer.',
			)
		);
		$this->assertSame( 200, $released->get_status() );

		$payment = $data->campaign( $campaign )['payment'];
		$this->assertFalse( $payment['held'] );
		$this->assertSame( 'Paid by bank transfer.', $payment['reason'] );
		$this->assertNotSame( '', $payment['until'] );

		$until = Plugin::instance()->container()->get( Commercial_Eligibility_Repository::class )->find( $campaign )['override_until'];
		$this->assertEqualsWithDelta( time() + 7 * DAY_IN_SECONDS, $until, 5 );
	}

	public function test_a_release_names_its_end_once(): void {
		$this->billing_on();
		$campaign = $this->approved_campaign();
		$route    = '/campaigns/' . $campaign . '/commercial-override';
		$reason   = array( 'reason' => 'Paid.' );

		$both = $this->call(
			'administrator',
			'POST',
			$route,
			$reason + array(
				'days'  => 7,
				'until' => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ),
			)
		);
		$this->assertSame( 422, $both->get_status() );
		$this->assertSame( 422, $this->call( 'administrator', 'POST', $route, $reason )->get_status() );
		$this->assertSame( 400, $this->call( 'administrator', 'POST', $route, $reason + array( 'days' => 31 ) )->get_status() );
	}

	public function test_nothing_is_shown_when_billing_holds_nothing(): void {
		$campaign = $this->approved_campaign();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNull( Plugin::instance()->container()->get( Review_Data::class )->campaign( $campaign )['payment'] );

		wp_set_current_user( $this->advertiser );
		$this->assertFalse( Plugin::instance()->container()->get( View_Data::class )->campaign( $campaign )['awaiting_payment'] );
	}

	public function test_the_advertiser_sees_that_it_waits_for_payment(): void {
		$this->billing_on();
		$campaign = $this->approved_campaign();

		wp_set_current_user( $this->advertiser );
		$row = Plugin::instance()->container()->get( View_Data::class )->campaign( $campaign );

		$this->assertTrue( $row['awaiting_payment'] );
		$this->assertArrayNotHasKey( 'payment', $row, 'The advertiser was sent the staff panel.' );
	}
}
