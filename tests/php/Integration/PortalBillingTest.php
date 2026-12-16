<?php
/**
 * The advertiser's billing page in the portal.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Migration_Map;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Acting_As;
use Aggressive\Ads\Portal\Billing_View_Data;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Roles;
use WP_UnitTestCase;

/**
 * An organization's members see its issued invoices and nothing else's; an
 * open one links to Stripe's page and an overdue one says so; staff acting
 * for it see them only if they manage billing; and the invoices table gains
 * the organization key the page reads by.
 */
final class PortalBillingTest extends WP_UnitTestCase {

	/**
	 * The organization whose page this is.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Its owner.
	 *
	 * @var int
	 */
	private int $member;

	/**
	 * Orders written so far, so each invoice has its own.
	 *
	 * @var int
	 */
	private int $orders = 0;

	/** The invoices table, an organization with an owner. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();
		$this->invoices()->install_table();

		$this->org_id = $this->organization( 'Apex Analytics' );
		$this->member = (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->member );
	}

	/** Signed out, no acting session. */
	public function tear_down(): void {
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/** The invoice repository. */
	private function invoices(): Invoice_Repository {
		return Plugin::instance()->container()->get( Invoice_Repository::class );
	}

	/**
	 * An organization.
	 *
	 * @param string $name Its name.
	 */
	private function organization( string $name ): int {
		return (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);
	}

	/**
	 * An invoice written the way the issuing worker and webhook write it.
	 *
	 * @param int    $org_id Organization.
	 * @param string $state  `pending` (queued only), `open` or `paid`.
	 * @param int    $due_at Due date.
	 * @param string $number Invoice number.
	 * @param string $url    Stripe's page.
	 * @return int Local invoice id.
	 */
	private function invoice( int $org_id, string $state, int $due_at = 0, string $number = 'INV-1', string $url = 'https://invoice.stripe.com/i/abc' ): int {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::APPROVED,
				'post_title'  => 'Campaign ' . $number,
			)
		);
		$order    = ++$this->orders;
		$invoices = $this->invoices();

		$this->assertTrue( $invoices->queue( $order, $org_id, $campaign, 'USD', 45000 ) );

		$id = (int) $invoices->for_order( $order )['id'];

		if ( Invoice_Repository::PENDING !== $state ) {
			$this->assertTrue(
				$invoices->record_issued(
					$id,
					array(
						'number'     => $number,
						'hosted_url' => $url,
						'total'      => 45000,
						'amount_due' => 45000,
						'due_at'     => 0 === $due_at ? time() + WEEK_IN_SECONDS : $due_at,
						'updated_at' => time(),
					)
				)
			);
		}

		if ( Invoice_Repository::PAID === $state ) {
			$this->assertTrue( $invoices->record_paid( $id, 45000 ) );
		}

		return $id;
	}

	public function test_a_member_sees_the_organizations_issued_invoices_and_pays_an_open_one(): void {
		$this->invoice( $this->org_id, Invoice_Repository::PAID, 0, 'INV-1' );
		$this->invoice( $this->org_id, Invoice_Repository::PENDING, 0, 'INV-2' );
		$this->invoice( $this->org_id, Invoice_Repository::OPEN, time() + DAY_IN_SECONDS, 'INV-3' );
		$this->invoice( $this->organization( 'Someone else' ), Invoice_Repository::OPEN, 0, 'OTHER-1' );

		wp_set_current_user( $this->member );

		$page = Plugin::instance()->container()->get( Billing_View_Data::class )->page();

		$this->assertNotNull( $page );
		$this->assertSame( 'Apex Analytics', $page['org_name'] );
		$this->assertSame( array( 'INV-3', 'INV-1' ), array_column( $page['rows'], 'number' ), 'Newest first; one still being created is not shown; another organization\'s never.' );
		$this->assertSame( 1, $page['open_total'] );

		$open = $page['rows'][0];
		$this->assertSame( 'open', $open['state'] );
		$this->assertFalse( $open['overdue'] );
		$this->assertSame( 'https://invoice.stripe.com/i/abc', $open['pay_url'] );
		$this->assertSame( 'USD 450.00', $open['amount'] );

		$paid = $page['rows'][1];
		$this->assertSame( 'paid', $paid['state'] );
		$this->assertSame( '', $paid['pay_url'], 'A paid invoice offers nothing to pay.' );

		$this->assertSame( array( 'number', 'campaign', 'amount', 'paid', 'due', 'state', 'overdue', 'pay_url' ), array_keys( $open ), 'Nothing Stripe-internal reaches the page.' );
	}

	public function test_the_page_costs_the_same_queries_however_many_invoices_it_lists(): void {
		global $wpdb;

		$this->invoice( $this->org_id, Invoice_Repository::OPEN, 0, 'INV-1' );
		$this->invoice( $this->org_id, Invoice_Repository::OPEN, 0, 'INV-2' );

		wp_set_current_user( $this->member );
		$data  = Plugin::instance()->container()->get( Billing_View_Data::class );
		$count = static function () use ( $wpdb, $data ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$data->page();

			return $wpdb->num_queries - $before;
		};

		$count();
		$two = $count();

		foreach ( array( 'INV-3', 'INV-4', 'INV-5', 'INV-6' ) as $number ) {
			$this->invoice( $this->org_id, Invoice_Repository::OPEN, 0, $number );
		}

		$this->assertCount( 6, $data->page()['rows'] ?? array() );
		$this->assertSame( $two, $count(), 'Each row must not look up its campaign on its own.' );
	}

	public function test_an_overdue_invoice_says_so_and_a_page_off_stripe_is_not_linked(): void {
		$this->invoice( $this->org_id, Invoice_Repository::OPEN, time() - DAY_IN_SECONDS, 'LATE-1', 'https://evil.example/pay' );

		wp_set_current_user( $this->member );

		$row = Plugin::instance()->container()->get( Billing_View_Data::class )->page()['rows'][0];

		$this->assertSame( 'overdue', $row['state'] );
		$this->assertTrue( $row['overdue'] );
		$this->assertSame( '', $row['pay_url'], 'Only an https Stripe page is linked.' );
	}

	public function test_staff_acting_for_the_organization_see_its_invoices_only_if_they_manage_billing(): void {
		$this->invoice( $this->org_id, Invoice_Repository::OPEN );

		$reviewer = (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		wp_set_current_user( $reviewer );
		$this->assertTrue( Plugin::instance()->container()->get( Acting_As::class )->enter( $this->org_id ) );

		$page = Plugin::instance()->container()->get( Billing_View_Data::class )->page();
		$this->assertNotNull( $page, 'Acting for it, the page is about this organization.' );
		$this->assertSame( array(), $page['rows'], 'A reviewer does not manage billing, so acting for an organization shows none of its invoices.' );

		$admin = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->assertTrue( Plugin::instance()->container()->get( Acting_As::class )->enter( $this->org_id ) );

		$this->assertCount( 1, Plugin::instance()->container()->get( Billing_View_Data::class )->page()['rows'] );
	}

	public function test_someone_in_no_organization_is_told_so(): void {
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );

		$this->assertNull( Plugin::instance()->container()->get( Billing_View_Data::class )->page() );
	}

	public function test_billing_is_a_portal_route_with_a_template(): void {
		$this->assertContains( Request::ROUTE_BILLING, Request::routes() );
		$this->assertFileExists( AGGR_PLUGIN_DIR . 'templates/portal/billing.php' );
		$this->assertFileExists( AGGR_PLUGIN_DIR . 'templates/portal/screens/billing.php' );
	}

	public function test_migration_45_gives_an_existing_invoices_table_its_organization_key(): void {
		global $wpdb;

		$table   = $this->invoices()->table_name();
		$indexes = static fn (): array => array_values( array_unique( (array) $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema introspection of this plugin's own table.

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Recreating a schema 44 table, which had no organization key.
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX org" );
		$this->assertNotContains( 'org', $indexes(), 'The fixture failed to recreate the schema 44 table.' );

		$steps = Migration_Map::steps( Plugin::instance()->container() );
		$steps[45]();

		$this->assertContains( 'org', $indexes() );
	}
}
