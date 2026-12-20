<?php
/**
 * The staff Billing screen: its list route, rows and place in the sidebar.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Billing_Data;
use Aggressive\Ads\Admin\Billing_Screen;
use Aggressive\Ads\Admin\Menu;
use Aggressive\Ads\Admin\Review_Screen;
use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use WP_REST_Request;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;

/**
 * Only those who manage billing read the list; it pages and filters on the
 * server; each row carries what credit notes took off it and an estimate of
 * what is left; nothing Stripe-internal leaves the server; and the screen is
 * in the sidebar while billing is on or invoices remain.
 */
final class BillingScreenTest extends WP_UnitTestCase {

	use \Aggressive\Ads\Tests\Simulated_Stripe;

	/**
	 * Organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/** Tables, billing on, Stripe connected, an organization, an administrator. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container = Plugin::instance()->container();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
		$container->get( Money_Movement_Repository::class )->install_table();
		$container->get( Provider_Event_Repository::class )->install_table();
		$container->get( Ledger_Repository::class )->install_tables();

		$this->billing( true );
		$container->get( Stripe_Credentials::class )->store( Stripe_Credentials::SECRET_KEY, Fake_Stripe_Keys::secret_key() );

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Apex Analytics',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );

		add_filter( 'pre_http_request', array( $this, 'stripe' ), 10, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		do_action( 'rest_api_init', rest_get_server() );
	}

	/** Stripe and billing gone. */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Settings::OPTION );
		delete_option( Stripe_Credentials::OPTION );
		wp_clear_scheduled_hook( Invoices::HOOK );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Turns billing on or off.
	 *
	 * @param bool $on Whether billing is on.
	 */
	private function billing( bool $on ): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = $on;
		update_option( Settings::OPTION, $settings );
	}

	/**
	 * A campaign approved and invoiced in Stripe.
	 *
	 * @param string $title Campaign title.
	 * @param int    $price Minor units.
	 * @return int The local invoice id.
	 */
	private function invoiced( string $title, int $price = 45000 ): int {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::APPROVED,
				'post_title'  => $title,
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, $price );
		update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );

		$container = Plugin::instance()->container();
		$container->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );
		$container->get( Invoices::class )->run();

		$order = $container->get( Order_Repository::class )->open_for_campaign( $campaign );

		return (int) $container->get( Invoice_Repository::class )->for_order( $order['id'] )['id'];
	}

	/**
	 * The list as the screen asks for it.
	 *
	 * @param array<string, mixed> $query Query args.
	 */
	private function list( array $query = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/aggr/v1/billing/invoices' );
		$request->set_query_params( $query );

		return rest_do_request( $request );
	}

	public function test_only_those_who_manage_billing_read_the_list(): void {
		$this->invoiced( 'Spring sale' );

		$this->assertSame( 200, $this->list()->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$this->assertSame( 403, $this->list()->get_status(), 'A reviewer approves ads; they do not see the money.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
		$this->assertSame( 403, $this->list()->get_status() );

		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->list()->get_status() );
	}

	public function test_a_row_says_what_was_paid_credited_refunded_and_is_left(): void {
		$id        = $this->invoiced( 'Spring sale' );
		$container = Plugin::instance()->container();

		$container->get( Invoice_Repository::class )->record_paid( $id, 45000 );

		$movements = $container->get( Money_Movement_Repository::class );
		foreach ( array( array( Money_Movement_Repository::CREDIT, 'cn_a', 5000, Money_Movement_Repository::SUCCEEDED ), array( Money_Movement_Repository::REFUND, 're_a', 10000, Money_Movement_Repository::SUCCEEDED ), array( Money_Movement_Repository::REFUND, 're_b', 7000, Money_Movement_Repository::PENDING ) ) as $movement ) {
			$movements->project(
				array(
					'kind'          => $movement[0],
					'org_id'        => $this->org_id,
					'invoice_id'    => $id,
					'provider_ref'  => $movement[1],
					'provider_note' => 'cn_a',
					'currency'      => 'USD',
					'amount'        => $movement[2],
					'state'         => $movement[3],
					'occurred_at'   => time(),
				)
			);
		}

		$row = $this->list()->get_data()['view']['rows'][0];

		$this->assertSame( 'Apex Analytics', $row['org_name'] );
		$this->assertSame( 'Spring sale', $row['campaign_title'] );
		$this->assertSame( Invoice_Repository::PAID, $row['state'] );
		$this->assertSame( 45000, $row['total'] );
		$this->assertSame( 45000, $row['paid'] );
		$this->assertSame( 5000, $row['credited'] );
		$this->assertSame( 10000, $row['refunded'], 'A refund still settling is not counted as given.' );
		$this->assertSame( 30000, $row['creditable'] );
		$this->assertFalse( $row['package_change'] );
		$this->assertStringStartsWith( 'https://invoice.stripe.com/', $row['url'] );
	}

	public function test_nothing_stripe_internal_or_unsafe_leaves_the_server(): void {
		global $wpdb;

		$id = $this->invoiced( 'Spring sale' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A link column holding something other than Stripe's page.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET hosted_url = %s WHERE id = %d', Plugin::instance()->container()->get( Invoice_Repository::class )->table_name(), 'javascript:alert(1)', $id ) );

		$json = (string) wp_json_encode( $this->list()->get_data() );

		$this->assertStringNotContainsString( 'javascript:', $json );
		$this->assertDoesNotMatchRegularExpression( '/"(in|cus|ii)_[A-Za-z0-9]/', $json, 'A Stripe object id reached the browser.' );
		$this->assertStringNotContainsString( 'provider_invoice', $json );
		$this->assertSame( '', $this->list()->get_data()['view']['rows'][0]['url'] );
	}

	public function test_the_list_pages_and_filters_on_the_server(): void {
		$first  = $this->invoiced( 'First' );
		$second = $this->invoiced( 'Second' );
		$third  = $this->invoiced( 'Third' );

		Plugin::instance()->container()->get( Invoice_Repository::class )->record_paid( $second, 45000 );

		$page = $this->list(
			array(
				'per_page' => 2,
				'page'     => 1,
			)
		)->get_data()['view'];
		$this->assertSame( 3, $page['total'] );
		$this->assertSame( array( $third, $second ), array_column( $page['rows'], 'id' ), 'Newest first.' );
		$this->assertSame(
			array( $first ),
			array_column(
				$this->list(
					array(
						'per_page' => 2,
						'page'     => 2,
					)
				)->get_data()['view']['rows'],
				'id'
			)
		);

		$paid = $this->list( array( 'filter_state' => 'paid' ) )->get_data()['view'];
		$this->assertSame( 1, $paid['total'] );
		$this->assertSame( array( $second ), array_column( $paid['rows'], 'id' ) );

		$this->assertSame( 400, $this->list( array( 'filter_state' => 'everything' ) )->get_status() );
		$this->assertSame( 400, $this->list( array( 'per_page' => 1000 ) )->get_status() );
	}

	public function test_invoices_are_found_by_number_organization_or_campaign(): void {
		$spring = $this->invoiced( 'Spring & Summer 50% off' );
		$autumn = $this->invoiced( 'Autumn_launch' );
		$found  = fn ( string $search, array $more = array() ): array => array_column( $this->list( array( 'search' => $search ) + $more )->get_data()['view']['rows'], 'id' );
		$number = Plugin::instance()->container()->get( Invoice_Repository::class )->find( $autumn )['number'];

		$this->assertSame( array( $autumn, $spring ), $found( 'apex' ), 'Both belong to Apex Analytics.' );
		$this->assertSame( array( $spring ), $found( 'spring' ) );
		$this->assertSame( array( $spring ), $found( 'Spring & Summer' ) );
		$this->assertNotSame( '', $number );
		$this->assertContains( $autumn, $found( $number ) );
		$this->assertSame( array(), $found( 'nobody' ) );

		// A percent sign and an underscore are themselves, not wildcards.
		$this->assertSame( array( $spring ), $found( '%' ) );
		$this->assertSame( array(), $found( 's_ring' ) );

		// Saved by an advertiser, whose ampersand WordPress stores encoded.
		$administrator = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
		wp_update_post(
			array(
				'ID'         => $this->org_id,
				'post_title' => 'Apex & Sons',
			)
		);
		wp_set_current_user( $administrator );
		$this->assertStringContainsString( '&amp;', get_post_field( 'post_title', $this->org_id, 'raw' ) );
		$this->assertSame( array( $autumn, $spring ), $found( 'apex & s' ) );

		// Counted as found, and narrowed by the state as well.
		Plugin::instance()->container()->get( Invoice_Repository::class )->record_paid( $spring, 45000 );
		$this->assertSame( 1, $this->list( array( 'search' => 'spring' ) )->get_data()['view']['total'] );
		$this->assertSame( array( $spring ), $found( 'apex', array( 'filter_state' => 'paid' ) ) );
		$this->assertSame( array( $autumn ), $found( 'apex', array( 'filter_state' => 'open' ) ) );
		$this->assertSame( array(), $found( 'spring', array( 'filter_state' => 'open' ) ) );
		$this->assertSame(
			array( $spring ),
			$found(
				'apex',
				array(
					'per_page' => 1,
					'page'     => 2,
				)
			)
		);

		$this->assertSame( 400, $this->list( array( 'search' => str_repeat( 'a', 101 ) ) )->get_status() );
	}

	public function test_a_row_links_to_its_campaign_for_those_who_can_open_it(): void {
		global $wpdb;

		$id       = $this->invoiced( 'Spring sale' );
		$campaign = Plugin::instance()->container()->get( Invoice_Repository::class )->find( $id )['campaign_id'];
		$link     = fn (): string => $this->list()->get_data()['view']['rows'][0]['campaign_url'];

		$this->assertSame( Review_Screen::campaign_url( $campaign ), $link() );

		// Somebody who keeps the books and does not review has nowhere to go.
		$bookkeeper = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$bookkeeper->add_cap( Capabilities::MANAGE_BILLING );
		$administrator = get_current_user_id();
		wp_set_current_user( $bookkeeper->ID );
		$this->assertSame( '', $link() );

		wp_set_current_user( $administrator );
		$wpdb->delete( $wpdb->posts, array( 'ID' => $campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A campaign gone from under its invoice.
		clean_post_cache( $campaign );
		$this->assertSame( '', $link() );
	}

	public function test_overdue_lists_open_invoices_past_their_due_date_and_marks_them(): void {
		global $wpdb;

		$late     = $this->invoiced( 'Late' );
		$not_due  = $this->invoiced( 'Not due' );
		$paid     = $this->invoiced( 'Paid late' );
		$invoices = Plugin::instance()->container()->get( Invoice_Repository::class );

		foreach ( array(
			$late    => time() - DAY_IN_SECONDS,
			$not_due => time() + DAY_IN_SECONDS,
			$paid    => time() - DAY_IN_SECONDS,
		) as $id => $due ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixture: a due date Stripe would have set.
			$wpdb->update( $invoices->table_name(), array( 'due_at' => gmdate( 'Y-m-d H:i:s', $due ) ), array( 'id' => $id ) );
		}
		$invoices->record_paid( $paid, 45000 );

		$overdue = $this->list( array( 'filter_state' => Billing_Data::OVERDUE ) )->get_data()['view'];
		$this->assertSame( 1, $overdue['total'] );
		$this->assertSame( array( $late ), array_column( $overdue['rows'], 'id' ), 'Only an open invoice past its due date is overdue.' );

		$searched = fn ( string $search ): int => $this->list(
			array(
				'filter_state' => Billing_Data::OVERDUE,
				'search'       => $search,
			)
		)->get_data()['view']['total'];
		$this->assertSame( 1, $searched( 'late' ) );
		$this->assertSame( 0, $searched( 'not due' ) );
		$this->assertSame( 0, $searched( 'paid' ) );

		$marked = array_column( $this->list()->get_data()['view']['rows'], 'overdue', 'id' );
		$this->assertSame(
			array(
				$paid    => false,
				$not_due => false,
				$late    => true,
			),
			$marked
		);
	}

	public function test_a_package_change_charge_is_marked(): void {
		$id        = $this->invoiced( 'Spring sale' );
		$container = Plugin::instance()->container();
		$sale      = $container->get( Invoice_Repository::class )->find( $id );
		$charge    = $container->get( Order_Repository::class )->create_change(
			array(
				'kind'         => Order_Repository::KIND_CHARGE,
				'parent_id'    => $sale['order_id'],
				'org_id'       => $this->org_id,
				'campaign_id'  => $sale['campaign_id'],
				'currency'     => 'USD',
				'amount_minor' => 20000,
				'terms'        => 'prepay',
				'net_days'     => 0,
				'created_by'   => get_current_user_id(),
			)
		);

		$container->get( Invoices::class )->queue( $charge );
		$container->get( Invoices::class )->run();

		$rows = $this->list()->get_data()['view']['rows'];
		$this->assertTrue( $rows[0]['package_change'] );
		$this->assertFalse( $rows[1]['package_change'] );
	}

	public function test_the_screen_is_listed_while_billing_is_on_or_invoices_remain(): void {
		$listed = function (): bool {
			global $submenu;

			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh sidebar per check.
			Plugin::instance()->container()->get( Billing_Screen::class )->register_menu();

			return in_array( Billing_Screen::MENU_SLUG, array_column( (array) ( $submenu[ Menu::PARENT_SLUG ] ?? array() ), 2 ), true );
		};

		$this->assertTrue( $listed(), 'Billing on.' );

		$this->billing( false );
		$this->assertFalse( $listed(), 'Billing never used: nothing to show.' );

		$this->billing( true );
		$this->invoiced( 'Spring sale' );
		$this->billing( false );
		$this->assertTrue( $listed(), 'Billing off with invoices left: refunds must stay reachable.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$this->assertFalse( $listed() );
	}

	public function test_a_page_costs_the_same_queries_however_many_invoices_it_lists(): void {
		global $wpdb;

		$data = Plugin::instance()->container()->get( Billing_Data::class );

		$this->invoiced( 'First' );
		$this->invoiced( 'Second' );

		$count = static function () use ( $wpdb, $data ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$data->view();

			return $wpdb->num_queries - $before;
		};

		$count();
		$two = $count();

		foreach ( array( 'Third', 'Fourth', 'Fifth', 'Sixth' ) as $title ) {
			$this->invoiced( $title );
		}

		$this->assertSame( 6, $data->view()['total'] );
		$this->assertSame( $two, $count(), 'Each row must not look up its organization and campaign on its own.' );
	}

	public function test_a_link_can_open_the_list_already_searched(): void {
		$this->invoiced( 'Spring sale' );
		$this->invoiced( 'Autumn fair' );

		$payload = function ( mixed $search ): array {
			$_GET['search'] = $search;

			ob_start();
			Plugin::instance()->container()->get( Billing_Screen::class )->render();
			$html = (string) ob_get_clean();

			unset( $_GET['search'] );
			$this->assertSame( 1, preg_match( '/data-aggr-billing="([^"]*)"/', $html, $found ) );

			return (array) json_decode( html_entity_decode( $found[1], ENT_QUOTES, 'UTF-8' ), true );
		};

		$searched = $payload( 'autumn' );
		$this->assertSame( 'autumn', $searched['search'] );
		$this->assertSame( 1, $searched['view']['total'] );

		// Anything else in the address is the whole list, never an error page.
		$this->assertSame( '', $payload( array( 'autumn' ) )['search'] );
		$this->assertSame( 2, $payload( '' )['view']['total'] );

		// No longer than the list's own route accepts.
		$this->assertSame( 100, mb_strlen( $payload( str_repeat( 'é', 150 ) )['search'] ) );
	}

	public function test_the_first_page_arrives_with_the_screen(): void {
		$this->invoiced( 'Spring sale' );

		$data = Plugin::instance()->container()->get( Billing_Data::class )->view();

		$this->assertSame( 1, $data['total'] );
		$this->assertSame( Billing_Data::DEFAULT_PER_PAGE, $data['perPage'] );
	}
}
