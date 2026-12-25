<?php
/**
 * The sales dashboard counts what billing, codes, renewals and delivery wrote.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Menu;
use Aggressive\Ads\Admin\Sales_Data;
use Aggressive\Ads\Admin\Sales_Screen;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Ledger_Postings;
use Aggressive\Ads\Domain\Ledger_Transaction;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Code_Manager;
use Aggressive\Ads\Workflow\Campaign_Codes;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Ledger;
use Aggressive\Ads\Workflow\Orders;
use WP_Error;
use WP_UnitTestCase;

/**
 * Every figure is checked against the writer that made its rows: orders from
 * `Orders`, ledger entries from `Ledger::post()`, a prepaid use from the code
 * workflow, renewals and shortfalls from their repositories' own writers.
 * Rows are moved into earlier months by changing their stored time only.
 * See docs/platform-sales-dashboard.md. The fixture package costs USD 450.00.
 */
final class SalesDashboardTest extends WP_UnitTestCase {

	use RunningCampaignFixtures;

	/** Every optional part shown. */
	private const ALL = array(
		'renewals'   => true,
		'shortfalls' => true,
		'inventory'  => true,
	);

	/**
	 * The dashboard.
	 *
	 * @var Sales_Data
	 */
	private Sales_Data $data;

	/**
	 * Someone who manages billing.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_running_campaign();

		$container = Plugin::instance()->container();

		$container->get( Renewal_Repository::class )->install_table();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
		$container->get( Ledger_Repository::class )->install_tables();
		$container->get( Shortfall_Repository::class )->install_table();

		update_option( 'timezone_string', 'UTC' );

		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );

		$this->data  = $container->get( Sales_Data::class );
		$this->admin = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
	}

	public function tear_down(): void {
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_each_figure_is_what_its_writer_recorded(): void {
		$sold = $this->sale( $this->priced( 'Spring flight' ) );

		$this->post( Ledger_Postings::invoice_finalised( $this->org_id, 'USD', 45000, 'in_1' ) );
		$this->post( Ledger_Postings::payment( $this->org_id, 'USD', 30000, 'ch_1' ) );
		$this->post( Ledger_Postings::credit_note( $this->org_id, 'USD', 2000, 'cn_1' ) );
		$this->post( Ledger_Postings::refund( $this->org_id, 'USD', 1000, 're_1' ) );
		$this->post( Ledger_Postings::write_off( $this->org_id, 'USD', 500, 'in_1' ) );

		$this->assertGreaterThan( 0, $sold );

		$view = $this->view();
		$now  = $this->current( $view, 'USD' );

		$this->assertSame( 45000, $now['sold'] );
		$this->assertSame( 0, $now['paid_directly'] );
		$this->assertSame( 45000, $now['invoiced'] );
		$this->assertSame( 29000, $now['collected'], 'Payments less refunds.' );
		$this->assertSame( 1000, $now['refunded'] );
		$this->assertSame( 2000, $now['credited'] );
		$this->assertSame( 500, $now['written_off'] );
		$this->assertSame( array( 'USD' => 12500 ), $view['owed'], 'Invoiced, less paid, credited and written off.' );
		$this->assertCount( 12, $view['months'], 'One currency, every month of the year.' );
	}

	public function test_a_prepaid_campaign_is_sold_and_paid_directly_and_never_invoiced(): void {
		wp_set_current_user( $this->admin );
		$made = Plugin::instance()->container()->get( Campaign_Code_Manager::class )->create_prepaid(
			array(
				'package_id'   => $this->package_id,
				'amount_minor' => 40000,
				'currency'     => '',
				'org_id'       => 0,
				'payment_ref'  => 'Check 1042',
				'paid_at'      => time() - HOUR_IN_SECONDS,
				'ends_at'      => time() + DAY_IN_SECONDS,
				'note'         => '',
			)
		);
		$this->assertIsArray( $made );

		// Two codes for one payment, as when a lost one is made again: only a
		// code that was used is a sale.
		$this->assertIsArray(
			Plugin::instance()->container()->get( Campaign_Code_Manager::class )->create_prepaid(
				array(
					'package_id'   => $this->package_id,
					'amount_minor' => 40000,
					'currency'     => '',
					'org_id'       => 0,
					'payment_ref'  => 'Check 1042',
					'paid_at'      => time() - HOUR_IN_SECONDS,
					'ends_at'      => time() + DAY_IN_SECONDS,
					'note'         => '',
				)
			)
		);

		wp_set_current_user( $this->advertiser );
		$campaign = $this->complete_campaign( 'Paid by check' );
		$codes    = Plugin::instance()->container()->get( Campaign_Codes::class );
		$this->assertIsInt( $codes->enter( $campaign, $made['code'], Plugin::instance()->container()->get( Campaign_Repository::class )->autosave_revision( $campaign ) ) );
		$this->assertTrue( Plugin::instance()->container()->get( Campaign_State_Machine::class )->apply( $campaign, Post_Statuses::SUBMITTED ) );
		wp_set_current_user( $this->admin );

		$this->assertSame( 0, $this->sale( $campaign ), 'Billing records no order for it.' );

		$view = $this->view();
		$now  = $this->current( $view, 'USD' );

		$this->assertSame( array( 40000, 40000, 0 ), array( $now['sold'], $now['paid_directly'], $now['invoiced'] ) );
		$this->assertSame( array( 40000 ), array_column( $view['advertisers'], 'sold' ) );
		$this->assertSame( array( 40000 ), array_column( $view['packages'], 'sold' ) );
	}

	public function test_a_prepaid_code_on_a_draft_is_not_yet_a_sale(): void {
		wp_set_current_user( $this->admin );
		$made = Plugin::instance()->container()->get( Campaign_Code_Manager::class )->create_prepaid(
			array(
				'package_id'   => $this->package_id,
				'amount_minor' => 40000,
				'currency'     => '',
				'org_id'       => 0,
				'payment_ref'  => 'Transfer 77',
				'paid_at'      => time() - HOUR_IN_SECONDS,
				'ends_at'      => time() + DAY_IN_SECONDS,
				'note'         => '',
			)
		);
		$this->assertIsArray( $made );

		wp_set_current_user( $this->advertiser );
		$campaign = $this->complete_campaign( 'Not sent yet' );
		$this->assertIsInt( Plugin::instance()->container()->get( Campaign_Codes::class )->enter( $campaign, $made['code'], Plugin::instance()->container()->get( Campaign_Repository::class )->autosave_revision( $campaign ) ) );
		wp_set_current_user( $this->admin );

		$view = $this->view();

		$this->assertSame( array(), $view['months'], 'Entered on a draft, the code has not been used.' );
		$this->assertSame( array(), $view['advertisers'] );
	}

	public function test_a_void_order_is_not_sold_and_a_downgrade_is_taken_off(): void {
		$orders = Plugin::instance()->container()->get( Order_Repository::class );
		$void   = $this->sale( $this->priced( 'Withdrawn' ) );
		$kept   = $this->sale( $this->priced( 'Kept' ) );

		$this->assertTrue( $orders->void_open( $void ) );
		$this->assertGreaterThan(
			0,
			$orders->create_change(
				array(
					'kind'         => Order_Repository::KIND_CREDIT,
					'parent_id'    => $kept,
					'org_id'       => $this->org_id,
					'campaign_id'  => (int) $orders->find( $kept )['campaign_id'],
					'currency'     => 'USD',
					'amount_minor' => 15000,
					'terms'        => 'prepay',
					'net_days'     => 0,
					'created_by'   => $this->admin,
				)
			)
		);

		$view = $this->view();

		$this->assertSame( 30000, $this->current( $view, 'USD' )['sold'] );
		$this->assertSame( array( 30000 ), array_column( $view['advertisers'], 'sold' ) );
		$this->assertSame( array( 1 ), array_column( $view['advertisers'], 'campaigns' ), 'The void sale is not a campaign sold.' );
	}

	public function test_a_figure_belongs_to_the_sites_month_it_was_recorded_in(): void {
		update_option( 'timezone_string', 'America/New_York' );

		$order = $this->sale( $this->priced( 'Last month' ) );
		$this->post( Ledger_Postings::payment( $this->org_id, 'USD', 45000, 'ch_old' ) );

		// 23:30 on the last day of the previous New York month: already the
		// first of this month in UTC.
		$zone  = wp_timezone();
		$first = ( new \DateTimeImmutable( 'first day of this month 00:00', $zone ) )->getTimestamp();
		$at    = gmdate( 'Y-m-d H:i:s', $first - ( 30 * MINUTE_IN_SECONDS ) );
		$this->backdate( $order, $at );

		$view = $this->view();
		$rows = array_column( $view['months'], null, 'key' );
		$last = ( new \DateTimeImmutable( '@' . ( $first - 1 ) ) )->setTimezone( $zone )->format( 'Y-m' );

		$this->assertSame( 45000, $rows[ $last ]['sold'] );
		$this->assertSame( 45000, $rows[ $last ]['collected'] );
		$this->assertSame( 0, $this->current( $view, 'USD' )['sold'] );
		$this->assertSame( $view['current'], gmdate( 'Y-m', $first + DAY_IN_SECONDS ) );
	}

	public function test_currencies_are_kept_apart(): void {
		$this->sale( $this->priced( 'Dollars' ) );
		$yen = $this->priced( 'Yen' );
		update_post_meta( $yen, Campaign_Repository::META_CURRENCY, 'JPY' );
		update_post_meta( $yen, Campaign_Repository::META_BUDGET_CENTS, 50000 );
		$this->sale( $yen );

		$view = $this->view();

		$this->assertSame( 45000, $this->current( $view, 'USD' )['sold'] );
		$this->assertSame( 50000, $this->current( $view, 'JPY' )['sold'] );
		$this->assertSame( array( 'JPY', 'USD' ), array_column( $view['advertisers'], 'currency' ) );
	}

	public function test_top_advertisers_rank_by_what_they_bought_with_what_they_paid_and_owe(): void {
		$small = $this->org( 'Small Shop' );
		$this->sale( $this->priced( 'Big one' ) );
		$this->sale( $this->priced( 'Big two' ) );
		$this->sale( $this->priced( 'Small', $small ) );

		$this->post( Ledger_Postings::invoice_finalised( $this->org_id, 'USD', 90000, 'in_big' ) );
		$this->post( Ledger_Postings::payment( $this->org_id, 'USD', 45000, 'ch_big' ) );
		// Credit held by one advertiser does not pay another's invoice.
		$this->post( Ledger_Postings::credit_note( $small, 'USD', 5000, 'cn_small' ) );

		$view = $this->view();

		$this->assertSame( array( 'Bright Angle Media', 'Small Shop' ), array_column( $view['advertisers'], 'name' ) );
		$this->assertSame( array( 90000, 45000 ), array_column( $view['advertisers'], 'sold' ) );
		$this->assertSame( array( 2, 1 ), array_column( $view['advertisers'], 'campaigns' ) );
		$this->assertSame( array( 45000, 0 ), array_column( $view['advertisers'], 'collected' ) );
		$this->assertSame( array( 45000, 0 ), array_column( $view['advertisers'], 'owed' ) );
		$this->assertSame( array( 'USD' => 45000 ), $view['owed'] );
		$this->assertStringContainsString( 'search=Bright%20Angle%20Media', $view['advertisers'][0]['url'] );
	}

	public function test_top_packages_follow_the_campaigns_package_and_name_one_without(): void {
		$this->sale( $this->priced( 'Packaged' ) );
		$bare = $this->priced( 'Proposal price' );
		delete_post_meta( $bare, Campaign_Repository::META_PACKAGE_ID );
		update_post_meta( $bare, Campaign_Repository::META_BUDGET_CENTS, 99000 );
		$this->sale( $bare );

		$view = $this->view();

		$this->assertSame( array( 'No package', 'Launch package' ), array_column( $view['packages'], 'name' ) );
		$this->assertSame( array( 99000, 45000 ), array_column( $view['packages'], 'sold' ) );
		$this->assertSame( '', $view['packages'][0]['url'] );
		$this->assertNotSame( '', $view['packages'][1]['url'], 'An administrator may open Packages.' );
	}

	public function test_the_pipeline_groups_campaigns_ending_soon_by_their_renewal(): void {
		$renewals = Plugin::instance()->container()->get( Renewal_Repository::class );

		$offered  = $this->ending( 5 );
		$declined = $this->ending( 6 );
		$none     = $this->ending( 7 );
		$later    = $this->ending( 40 );
		$good     = $this->ending( 8 );
		add_post_meta( $good, Make_Good_Repository::META_SOURCE, $none );

		// A discount code's use repeats the price its order invoices: it is
		// not a second sale.
		$codes    = Plugin::instance()->container()->get( Campaign_Code_Repository::class );
		$discount = $codes->create(
			array(
				'code'         => 'SPRING20',
				'percent'      => 20,
				'amount_minor' => 0,
				'currency'     => '',
				'package_ids'  => array(),
				'first_only'   => false,
				'starts_at'    => 0,
				'ends_at'      => time() + DAY_IN_SECONDS,
				'max_uses'     => 0,
				'max_per_org'  => 0,
				'note'         => '',
			),
			$this->admin,
			time()
		);
		$this->assertTrue( $codes->enter( $offered, $discount, $this->org_id, $this->package_id, 45000, 36000, 'USD', time() ) );
		$this->assertTrue( $codes->move( $offered, array( Campaign_Code_Rules::ENTERED ), Campaign_Code_Rules::USED, time() ) );

		$this->assertGreaterThan( 0, $this->sale( $offered ) );
		$this->sale( $none );

		$this->assertTrue( $renewals->offer( $offered, $this->org_id, time() + ( 20 * DAY_IN_SECONDS ), time() ) );
		$this->assertTrue( $renewals->offer( $declined, $this->org_id, time() + ( 20 * DAY_IN_SECONDS ), time() ) );
		$this->assertTrue( $renewals->decline( $declined, $this->advertiser, time() ) );
		$this->assertGreaterThan( 0, $later );

		$groups = $this->view()['renewals'];

		$this->assertSame(
			array(
				'renewed'  => 0,
				'offered'  => 1,
				'declined' => 1,
				'none'     => 1,
			),
			array_map( static fn ( array $group ): int => $group['campaigns'], $groups ),
			'Ending after 30 days, and a make-good, are not in the pipeline.'
		);
		$this->assertSame( array( 'USD' => 45000 ), $groups['offered']['sold'], 'What its order sold, once.' );
		$this->assertSame( array(), $groups['declined']['sold'], 'A campaign billing never sold has no amount.' );
	}

	public function test_under_delivery_offers_at_most_what_the_credit_would(): void {
		$invoiced = $this->priced( 'Short and invoiced' );
		$order    = $this->sale( $invoiced );
		$invoices = Plugin::instance()->container()->get( Invoice_Repository::class );
		// Approval queued it; Stripe finalising it is what makes it creditable.
		$invoice = (int) $invoices->for_order( $order )['id'];
		$this->assertTrue(
			$invoices->record_issued(
				$invoice,
				array(
					'number'     => 'A-1',
					'hosted_url' => 'https://invoice.example/a1',
					'total'      => 45000,
					'amount_due' => 45000,
					'due_at'     => time() - DAY_IN_SECONDS,
					'updated_at' => time(),
				)
			)
		);

		$this->shortfall( $invoiced, Shortfall_Repository::UNDERDELIVERED, 1000, 400 );
		// Sold, but its invoice is still being created: nothing to credit yet.
		$pending = $this->priced( 'Short, invoice not issued' );
		$this->assertGreaterThan( 0, $this->sale( $pending ) );
		$this->shortfall( $pending, Shortfall_Repository::UNDERDELIVERED, 1000, 100 );
		$this->shortfall( $this->priced( 'Behind' ), Shortfall_Repository::AT_RISK, 1000, 100 );

		$view = $this->view();

		$this->assertSame(
			array(
				'behind'     => 1,
				'short'      => 2,
				'uninvoiced' => 1,
				'credit'     => array( 'USD' => Shortfall_Rules::credit_amount( 45000, 1000, 400 ) ),
			),
			$view['shortfalls']
		);
		$this->assertSame( 27000, $view['shortfalls']['credit']['USD'] );
		$this->assertSame( 1, $view['overdue'], 'The open invoice is past its due date.' );
	}

	public function test_parts_a_reader_may_not_open_are_not_assembled(): void {
		$view = $this->data->view(
			time(),
			array(
				'renewals'   => false,
				'shortfalls' => false,
				'inventory'  => false,
			)
		);

		$this->assertIsArray( $view );
		$this->assertNull( $view['renewals'] );
		$this->assertNull( $view['shortfalls'] );
		$this->assertNull( $view['inventory'] );
		$this->assertIsArray( $this->view()['inventory']['totals'] );
	}

	public function test_each_part_needs_the_capability_of_the_screen_it_summarises(): void {
		$this->assertSame(
			array(
				'renewals'   => true,
				'shortfalls' => true,
				'inventory'  => true,
			),
			Sales_Screen::sections()
		);

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		wp_get_current_user()->add_cap( Capabilities::MANAGE_BILLING );

		$this->assertSame(
			array(
				'renewals'   => false,
				'shortfalls' => false,
				'inventory'  => false,
			),
			Sales_Screen::sections(),
			'Billing alone sees the money and nothing of review or inventory.'
		);

		wp_get_current_user()->add_cap( Capabilities::MANAGE_PLACEMENTS );

		$this->assertSame(
			array(
				'renewals'   => false,
				'shortfalls' => false,
				'inventory'  => true,
			),
			Sales_Screen::sections()
		);
	}

	public function test_a_failed_read_is_an_error_and_never_a_quiet_month(): void {
		global $wpdb;

		$this->sale( $this->priced( 'Sold' ) );

		foreach ( array( Ledger_Repository::ENTRIES, Order_Repository::TABLE, Shortfall_Repository::TABLE, Renewal_Repository::TABLE ) as $table ) {
			$name  = $wpdb->prefix . $table;
			$break = static fn ( string $query ): string => str_contains( $query, $name ) ? 'SELECT broken FROM nowhere_at_all' : $query;
			$quiet = $wpdb->suppress_errors( true );
			add_filter( 'query', $break );

			$view = $this->data->view( time(), self::ALL );

			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );

			$this->assertInstanceOf( WP_Error::class, $view, "A failed read of {$table}." );
			$this->assertSame( 'aggr_sales_unavailable', $view->get_error_code() );
		}
	}

	public function test_the_cost_does_not_grow_with_advertisers_or_sales(): void {
		$this->sale( $this->priced( 'One' ) );
		$few = $this->queries();

		for ( $i = 0; $i < 15; $i++ ) {
			$org = $this->org( 'Buyer ' . $i );
			$this->sale( $this->priced( 'Flight ' . $i, $org ) );
			$this->post( Ledger_Postings::payment( $org, 'USD', 100, 'ch_' . $i ) );
		}

		$this->assertSame( $few, $this->queries() );
	}

	public function test_the_screen_is_for_billing_staff_while_billing_has_records(): void {
		global $menu, $submenu;

		$screen = Plugin::instance()->container()->get( Sales_Screen::class );

		// An earlier test's top-level menu makes WordPress repeat the parent
		// as a first submenu item: only this screen's own entry is asserted.
		$menu    = array();
		$submenu = array();
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$screen->register_menu();
		$this->assertArrayNotHasKey( Menu::PARENT_SLUG, $submenu, 'A reviewer does not manage billing.' );

		wp_set_current_user( $this->admin );
		delete_option( Settings::OPTION );
		$screen->register_menu();
		$this->assertArrayNotHasKey( Menu::PARENT_SLUG, $submenu, 'Billing never on and no invoices: nothing to count.' );

		$this->set_up_billing_again();
		$screen->register_menu();
		$this->assertSame( array( Sales_Screen::MENU_SLUG ), array_column( $submenu[ Menu::PARENT_SLUG ] ?? array(), 2 ) );
	}

	/**
	 * A priced campaign on the fixture package, running from yesterday.
	 *
	 * @param string $title Title.
	 * @param int    $org   Organization; the fixture's when 0.
	 */
	private function priced( string $title, int $org = 0 ): int {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::LIVE,
				'post_title'  => $title,
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, 0 === $org ? $this->org_id : $org );
		update_post_meta( $campaign, Campaign_Repository::META_PACKAGE_ID, $this->package_id );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
		update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - DAY_IN_SECONDS );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, time() + ( 60 * DAY_IN_SECONDS ) );
		add_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $this->placement_id );

		return $campaign;
	}

	/**
	 * A running campaign whose flight ends in some days, with its line item.
	 *
	 * @param int $days Days from now.
	 */
	private function ending( int $days ): int {
		$campaign = $this->priced( 'Ends in ' . $days );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, time() + ( $days * DAY_IN_SECONDS ) );
		$this->assertIsArray( Plugin::instance()->container()->get( Line_Item_Repository::class )->ensure_default( $campaign ) );

		return $campaign;
	}

	/**
	 * Records the sale as approval does.
	 *
	 * @param int $campaign Campaign.
	 * @return int Order id, or 0 when nothing was sold.
	 */
	private function sale( int $campaign ): int {
		return Plugin::instance()->container()->get( Orders::class )->record_sale( $campaign );
	}

	/**
	 * Posts a ledger transaction through the only writer.
	 *
	 * @param Ledger_Transaction $transaction Transaction.
	 */
	private function post( Ledger_Transaction $transaction ): void {
		$this->assertIsInt( Plugin::instance()->container()->get( Ledger::class )->post( $transaction ) );
	}

	/**
	 * Moves an order and every ledger entry to an earlier time.
	 *
	 * @param int    $order Order.
	 * @param string $at    UTC `Y-m-d H:i:s`.
	 */
	private function backdate( int $order, string $at ): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE id = %d', $wpdb->prefix . Order_Repository::TABLE, $at, $order ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s', $wpdb->prefix . Ledger_Repository::ENTRIES, $at ) );
	}

	/**
	 * A measured flight in one shortfall state.
	 *
	 * @param int    $campaign  Campaign.
	 * @param string $state     State.
	 * @param int    $goal      Goal.
	 * @param int    $delivered Delivered.
	 */
	private function shortfall( int $campaign, string $state, int $goal, int $delivered ): void {
		$item   = Plugin::instance()->container()->get( Line_Item_Repository::class )->ensure_default( $campaign );
		$rows   = Plugin::instance()->container()->get( Shortfall_Repository::class );
		$flight = array(
			'campaign_id'   => $campaign,
			'line_item_id'  => (int) ( $item['id'] ?? 0 ),
			'org_id'        => $this->org_id,
			'metric'        => 'impressions',
			'goal'          => $goal,
			'delivered'     => $delivered,
			'threshold_pct' => 90,
		);

		$this->assertTrue( Shortfall_Repository::AT_RISK === $state ? $rows->mark_at_risk( $flight, time() ) : $rows->record_final( $flight, $state, time() ) );
	}

	/**
	 * An organization.
	 *
	 * @param string $name Name.
	 */
	private function org( string $name ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);
	}

	/**
	 * The whole dashboard, every part shown.
	 *
	 * @return array<string, mixed>
	 */
	private function view(): array {
		$view = $this->data->view( time(), self::ALL );
		$this->assertIsArray( $view );

		return $view;
	}

	/**
	 * This month's row in one currency.
	 *
	 * @param array<string, mixed> $view     Dashboard.
	 * @param string               $currency Currency.
	 * @return array<string, int|string>
	 */
	private function current( array $view, string $currency ): array {
		foreach ( $view['months'] as $row ) {
			if ( $row['key'] === $view['current'] && $row['currency'] === $currency ) {
				return $row;
			}
		}

		$this->fail( "No {$currency} row for this month." );
	}

	/** Queries one assembly of the dashboard costs. */
	private function queries(): int {
		global $wpdb;

		wp_cache_flush();
		$before = $wpdb->num_queries;
		$this->view();

		return $wpdb->num_queries - $before;
	}

	/** Turns billing back on. */
	private function set_up_billing_again(): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );
	}
}
