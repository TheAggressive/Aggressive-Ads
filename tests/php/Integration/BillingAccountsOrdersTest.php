<?php
/**
 * Billing terms and the orders approvals record.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Billing_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Accounts;
use Aggressive\Ads\Workflow\Orders;
use WP_Error;
use WP_UnitTestCase;

/**
 * Terms belong to the organization; an order snapshots them with the price.
 */
final class BillingAccountsOrdersTest extends WP_UnitTestCase {

	/**
	 * Terms workflow.
	 *
	 * @var Commercial_Accounts
	 */
	private Commercial_Accounts $accounts;

	/**
	 * Order persistence.
	 *
	 * @var Order_Repository
	 */
	private Order_Repository $orders;

	/**
	 * Organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/** Services, tables, roles and one organization. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container      = Plugin::instance()->container();
		$this->accounts = $container->get( Commercial_Accounts::class );
		$this->orders   = $container->get( Order_Repository::class );

		( new Commercial_Account_Repository() )->install_table();
		$this->orders->install_table();

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);
	}

	/** Billing off again, and no user. */
	public function tear_down(): void {
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Turns the billing module on or off.
	 *
	 * @param bool $on Whether billing is on.
	 */
	private function billing( bool $on ): void {
		$settings = Settings_Schema::merge( null );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = $on;

		update_option( Settings::OPTION, $settings );
	}

	/**
	 * A campaign at a price.
	 *
	 * @param int    $amount   Minor units.
	 * @param string $currency ISO 4217 code.
	 */
	private function campaign( int $amount, string $currency = 'USD' ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::APPROVED,
			)
		);

		update_post_meta( $id, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $id, Campaign_Repository::META_BUDGET_CENTS, $amount );
		update_post_meta( $id, Campaign_Repository::META_CURRENCY, $currency );

		return $id;
	}

	/**
	 * Fires the approval exactly as the state machine does.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function approve( int $campaign_id ): void {
		do_action( 'aggr_campaign_transitioned', $campaign_id, Post_Statuses::REVIEW, Post_Statuses::APPROVED, array() );
	}

	public function test_the_tables_have_their_definition(): void {
		global $wpdb;

		foreach (
			array(
				array( ( new Commercial_Account_Repository() )->table_name(), Billing_Schema::accounts_columns(), Billing_Schema::accounts_index_names() ),
				array( $this->orders->table_name(), Billing_Schema::orders_columns(), Billing_Schema::orders_index_names() ),
			) as [ $table, $columns, $indexes ]
		) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
			$live = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );

			sort( $live );
			sort( $columns );

			$this->assertSame( $columns, $live );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion; the unique keys are the concurrency guards.
			$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );

			$this->assertSame( $indexes, array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );
		}
	}

	public function test_only_administrators_hold_the_billing_capability(): void {
		$admin    = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$reviewer = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );

		$this->assertTrue( user_can( $admin, Capabilities::MANAGE_BILLING ) );
		$this->assertFalse( user_can( $reviewer, Capabilities::MANAGE_BILLING ), 'Approving campaigns must not entitle anyone to move money.' );
		$this->assertGreaterThanOrEqual( 5, Roles::VERSION );
	}

	public function test_an_organization_prepays_until_given_invoice_terms(): void {
		$this->assertSame( Billing_Terms::PREPAY, $this->accounts->terms_for( $this->org_id )['terms'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$refused = $this->accounts->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'aggr_forbidden', $refused->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$saved = $this->accounts->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 );

		$this->assertIsArray( $saved );
		$this->assertSame( 1, $saved['revision'] );
		$this->assertSame(
			array(
				'terms'    => Billing_Terms::INVOICE,
				'net_days' => 30,
				'revision' => 1,
			),
			$this->accounts->terms_for( $this->org_id )
		);

		$events = array_column( ( new Audit_Repository() )->for_object( 'organization', $this->org_id, $this->org_id ), 'event' );
		$this->assertContains( 'billing.terms_changed', $events );
	}

	public function test_invalid_terms_and_a_stale_revision_are_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( 'aggr_billing_terms_invalid', $this->accounts->set_terms( $this->org_id, Billing_Terms::INVOICE, 365, 0 )->get_error_code() );
		$this->assertSame( 'aggr_org_not_found', $this->accounts->set_terms( 999999, Billing_Terms::PREPAY, 0, 0 )->get_error_code() );

		$this->assertIsArray( $this->accounts->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 ) );

		// A second editor still holding revision 0.
		$stale = $this->accounts->set_terms( $this->org_id, Billing_Terms::PREPAY, 0, 0 );
		$this->assertInstanceOf( WP_Error::class, $stale );
		$this->assertSame( 'aggr_billing_terms_conflict', $stale->get_error_code() );
		$this->assertSame( Billing_Terms::INVOICE, $this->accounts->terms_for( $this->org_id )['terms'] );
	}

	public function test_a_failed_write_is_not_reported_as_someone_else_s_change(): void {
		global $wpdb;

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// The write fails, as on a deadlock.
		$table = ( new Commercial_Account_Repository() )->table_name();
		$fail  = static fn ( string $query ): string => str_starts_with( $query, "INSERT IGNORE INTO `{$table}`" ) ? 'SELECT * FROM aggr_no_such_table' : $query;

		add_filter( 'query', $fail );
		$suppressed = $wpdb->suppress_errors( true );
		$result     = $this->accounts->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_billing_terms_not_saved', $result->get_error_code() );
		$this->assertSame( 500, $result->get_error_data()['status'] );
	}

	public function test_approval_records_nothing_while_billing_is_off(): void {
		$campaign = $this->campaign( 45000 );

		$this->approve( $campaign );

		$this->assertNull( $this->orders->open_for_campaign( $campaign ) );
	}

	public function test_approval_records_the_campaign_s_own_price_and_the_organization_s_terms(): void {
		$this->billing( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->accounts->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 );

		$campaign = $this->campaign( 50000, 'JPY' );

		$this->approve( $campaign );

		$order = $this->orders->open_for_campaign( $campaign );

		$this->assertIsArray( $order );
		$this->assertSame( $this->org_id, $order['org_id'] );
		$this->assertSame( 50000, $order['amount_minor'] );
		$this->assertSame( 'JPY', $order['currency'] );
		$this->assertSame( Billing_Terms::INVOICE, $order['terms'] );
		$this->assertSame( 30, $order['net_days'] );
		$this->assertSame( Order_Repository::OPEN, $order['state'] );

		// Later terms do not reach an order already sold.
		$this->accounts->set_terms( $this->org_id, Billing_Terms::PREPAY, 0, 1 );
		$this->assertSame( Billing_Terms::INVOICE, $this->orders->open_for_campaign( $campaign )['terms'] );
	}

	/**
	 * With billing off, approval sells nothing: no order, so no invoice.
	 */
	public function test_nothing_is_sold_while_billing_is_off(): void {
		$this->billing( false );
		$campaign = $this->campaign( 45000 );

		$this->assertSame( 0, Plugin::instance()->container()->get( Orders::class )->record_sale( $campaign ) );
		$this->assertNull( $this->orders->open_for_campaign( $campaign ) );
	}

	public function test_approving_again_keeps_an_unchanged_sale_and_replaces_a_changed_one(): void {
		$this->billing( true );
		$campaign = $this->campaign( 45000 );
		$orders   = Plugin::instance()->container()->get( Orders::class );

		$first = $orders->record_sale( $campaign );
		$this->assertSame( $first, $orders->record_sale( $campaign ), 'Approving the same sale again recorded a second order.' );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 60000 );
		$second = $orders->record_sale( $campaign );

		$this->assertNotSame( $first, $second );
		$this->assertSame( 60000, $this->orders->open_for_campaign( $campaign )['amount_minor'] );
	}

	public function test_an_invoiced_order_is_never_replaced_by_approval(): void {
		global $wpdb;

		$this->billing( true );
		$campaign = $this->campaign( 45000 );
		$orders   = Plugin::instance()->container()->get( Orders::class );
		$first    = $orders->record_sale( $campaign );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The invoice slice writes this state; standing in for it.
		$wpdb->update( $this->orders->table_name(), array( 'state' => Order_Repository::INVOICED ), array( 'id' => $first ) );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 60000 );

		$this->assertSame( $first, $orders->record_sale( $campaign ) );
		$this->assertSame( 45000, $this->orders->open_for_campaign( $campaign )['amount_minor'], 'What was billed was rewritten.' );
	}

	public function test_a_free_campaign_is_not_billed_and_one_campaign_never_has_two_open_orders(): void {
		$this->billing( true );
		$orders = Plugin::instance()->container()->get( Orders::class );

		$this->assertSame( 0, $orders->record_sale( $this->campaign( 0 ) ) );

		$campaign = $this->campaign( 45000 );
		$row      = array(
			'org_id'       => $this->org_id,
			'campaign_id'  => $campaign,
			'currency'     => 'USD',
			'amount_minor' => 45000,
			'terms'        => Billing_Terms::PREPAY,
			'net_days'     => 0,
			'created_by'   => 0,
		);

		$this->assertGreaterThan( 0, $this->orders->create( $row ) );
		$this->assertSame( 0, $this->orders->create( $row ), 'The database allowed a second open order.' );
	}
}
