<?php
/**
 * Settling an approved package change through billing.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Ledger_Account;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Domain\Stripe_Signature;
use Aggressive\Ads\Install\Billing_Schema;
use Aggressive\Ads\Install\Migration_Map;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Change_Manager;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Orders;
use Aggressive\Ads\Workflow\Package_Change_Billing;
use Aggressive\Ads\Workflow\Stripe_Events;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * An approved upgrade is invoiced for the difference; a downgrade is credited
 * against the sale's invoice, once, whenever that becomes possible; approval
 * is refused when the package price moved after the advertiser was shown it;
 * a campaign that never ran voids what its changes had not settled; and the
 * ledger balances throughout.
 */
final class PackageChangeBillingTest extends WP_UnitTestCase {

	use RunningCampaignFixtures;
	use \Aggressive\Ads\Tests\Simulated_Stripe;

	private const DAY = DAY_IN_SECONDS;

	private const SIGNING = 'whsec_AbCdEfGhIjKlMnOpQrStUvWx9876';

	/**
	 * Events delivered so far, to number the next.
	 *
	 * @var int
	 */
	private int $delivered = 0;

	/** Fixtures, billing tables, billing on, Stripe connected. */
	public function set_up(): void {
		parent::set_up();
		$this->set_up_running_campaign();

		$container = Plugin::instance()->container();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
		$container->get( Money_Movement_Repository::class )->install_table();
		$container->get( Provider_Event_Repository::class )->install_table();
		$container->get( Ledger_Repository::class )->install_tables();

		$this->allow( Settings_Schema::structural_edit_keys() );
		$this->billing( true );

		$credentials = $container->get( Stripe_Credentials::class );
		$credentials->store( Stripe_Credentials::SECRET_KEY, 'sk_test_51AbCdEfGhIjKlMnOpQrStUvWx4242' );
		$credentials->store( Stripe_Credentials::WEBHOOK_SECRET, self::SIGNING );

		add_filter( 'pre_http_request', array( $this, 'stripe' ), 10, 3 );
		do_action( 'rest_api_init', rest_get_server() );
	}

	/** Stripe, billing and keys gone. */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Settings::OPTION );
		delete_option( Stripe_Credentials::OPTION );
		wp_clear_scheduled_hook( Invoices::HOOK );
		wp_clear_scheduled_hook( Stripe_Events::HOOK );
		wp_clear_scheduled_hook( Package_Change_Billing::HOOK );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Turns the billing module on or off, keeping the rest of the settings.
	 *
	 * @param bool $on Whether billing is on.
	 */
	private function billing( bool $on ): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = $on;
		update_option( Settings::OPTION, $settings );
	}

	/**
	 * A second package on the fixture placement, 30 days like the first.
	 *
	 * @param int $price_cents Its price.
	 */
	private function other_package( int $price_cents ): int {
		$package = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Other package',
			)
		);

		add_post_meta( $package, Package_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $package, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $package, Package_Repository::META_PRICE_CENTS, $price_cents );
		update_post_meta( $package, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $package, Package_Repository::META_IS_ACTIVE, 1 );

		return $package;
	}

	/**
	 * A campaign on the fixture package, created as its advertiser.
	 *
	 * @param string $status Post status.
	 * @param int    $start  Start.
	 * @param int    $end    End.
	 */
	private function campaign( string $status = Post_Statuses::LIVE, int $start = 0, int $end = 0 ): int {
		wp_set_current_user( $this->advertiser );

		return $this->running_campaign( $status, $start, $end );
	}

	/**
	 * A campaign on the fixture package (450.00) with its sale recorded,
	 * scheduled to start tomorrow so a change settles the whole difference.
	 *
	 * @param bool $invoiced Whether the sale's invoice is issued.
	 * @param bool $paid     Whether it is paid.
	 * @return array{campaign: int, sale: int, invoice: string, invoice_id: int}
	 */
	private function sold( bool $invoiced = true, bool $paid = false ): array {
		$campaign  = $this->campaign( Post_Statuses::SCHEDULED, time() + self::DAY, time() + 31 * self::DAY );
		$container = Plugin::instance()->container();

		$container->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

		$sale = $container->get( Order_Repository::class )->open_for_campaign( $campaign );
		$this->assertNotNull( $sale, 'The fixture campaign recorded no sale.' );

		if ( ! $invoiced ) {
			return array(
				'campaign'   => $campaign,
				'sale'       => $sale['id'],
				'invoice'    => '',
				'invoice_id' => 0,
			);
		}

		$container->get( Invoices::class )->run();
		$invoice = $container->get( Invoice_Repository::class )->for_order( $sale['id'] );

		$this->assertNotNull( $invoice, 'The sale queued no invoice.' );
		$this->assertNotSame( '', $invoice['provider_invoice'], 'The sale\'s invoice was not issued: state ' . $invoice['state'] . ', error "' . $invoice['last_error_code'] . '", next attempt ' . gmdate( 'H:i:s', $invoice['next_attempt_at'] ) . ' at ' . gmdate( 'H:i:s' ) . '.' );

		if ( $paid ) {
			$this->set(
				(string) $invoice['provider_invoice'],
				array(
					'status'           => 'paid',
					'amount_paid'      => 45000,
					'amount_remaining' => 0,
					'charge'           => 'ch_' . $invoice['id'],
				)
			);
			$this->deliver( 'invoice.paid', (string) $invoice['provider_invoice'] );
			$container->get( Stripe_Events::class )->run();
		}

		return array(
			'campaign'   => $campaign,
			'sale'       => $sale['id'],
			'invoice'    => (string) $invoice['provider_invoice'],
			'invoice_id' => (int) $invoice['id'],
		);
	}

	/**
	 * Proposes a move to a package as the advertiser, then approves it as a
	 * reviewer.
	 *
	 * @param int  $campaign Campaign.
	 * @param int  $package  Package to move to.
	 * @param bool $approve  Whether to approve as well.
	 * @return true|\WP_Error What approval returned.
	 */
	private function change( int $campaign, int $package, bool $approve = true ): bool|\WP_Error {
		wp_set_current_user( $this->advertiser );
		$this->assertIsArray( $this->changes->stage( $campaign, array( 'package_id' => $package ) ) );
		$this->assertTrue( $this->changes->submit( $campaign ) );

		if ( ! $approve ) {
			return true;
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		return $this->changes->approve( $campaign );
	}

	/**
	 * Delivers an event to the endpoint as Stripe would.
	 *
	 * @param string $type Event type.
	 * @param string $ref  The object's id.
	 */
	private function deliver( string $type, string $ref ): void {
		$payload = (string) wp_json_encode(
			array(
				'id'   => 'evt_pc' . ( ++$this->delivered ),
				'type' => $type,
				'data' => array( 'object' => array( 'id' => $ref ) ),
			)
		);
		$user    = get_current_user_id();

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/billing/stripe/events' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'stripe-signature', Stripe_Signature::header( $payload, self::SIGNING, time() ) );
		$request->set_body( $payload );

		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		wp_set_current_user( $user );
	}

	/**
	 * The campaign's package-change orders.
	 *
	 * @param int $campaign Campaign.
	 * @return list<array{id: int, kind: string, parent_id: int, amount_minor: int, state: string}>
	 */
	private function changes_of( int $campaign ): array {
		$orders = Plugin::instance()->container()->get( Order_Repository::class );

		return array_map(
			static function ( array $change ) use ( $orders ): array {
				$order = $orders->find( $change['id'] );

				return array(
					'id'           => $order['id'],
					'kind'         => $order['kind'],
					'parent_id'    => $order['parent_id'],
					'amount_minor' => $order['amount_minor'],
					'state'        => $order['state'],
				);
			},
			$orders->changes_for( $campaign )
		);
	}

	/**
	 * Whether an audit event was recorded on a campaign.
	 *
	 * @param int    $campaign Campaign.
	 * @param string $event    Event.
	 */
	private function audited( int $campaign, string $event ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE object_type = %s AND object_id = %d AND event = %s', ( new Audit_Repository() )->table_name(), 'campaign', $campaign, $event ) );
	}

	/**
	 * A ledger balance in USD.
	 *
	 * @param string $account Ledger account.
	 */
	private function balance( string $account ): int {
		return Plugin::instance()->container()->get( Ledger_Repository::class )->balance( $this->org_id, 'USD', $account );
	}

	/** Every ledger transaction still balances. */
	private function assertLedgerBalances(): void {
		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced(), 'A ledger transaction does not balance.' );
	}

	public function test_the_order_columns_have_their_definition_and_a_migration(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Plugin::instance()->container()->get( Order_Repository::class )->table_name() ) );
		$columns = Billing_Schema::orders_columns();

		sort( $live );
		sort( $columns );
		$this->assertSame( $columns, $live );
		$this->assertContains( 'kind', $live );
		$this->assertContains( 'parent_id', $live );
		$this->assertArrayHasKey( 44, Migration_Map::steps( Plugin::instance()->container() ) );
	}

	public function test_an_upgrade_is_invoiced_for_the_difference_as_an_order_of_its_own(): void {
		$sold    = $this->sold();
		$premium = $this->other_package( 90000 );

		$this->assertTrue( $this->change( $sold['campaign'], $premium ) );

		$changes = $this->changes_of( $sold['campaign'] );
		$this->assertCount( 1, $changes );
		$this->assertSame( Order_Repository::KIND_CHARGE, $changes[0]['kind'] );
		$this->assertSame( $sold['sale'], $changes[0]['parent_id'] );
		$this->assertSame( 45000, $changes[0]['amount_minor'], 'Not started: the whole difference.' );
		$this->assertTrue( $this->audited( $sold['campaign'], 'order.change_charged' ) );

		// The sale is untouched and still the campaign's one open order.
		$sale = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $sold['campaign'] );
		$this->assertSame( $sold['sale'], $sale['id'] );
		$this->assertSame( 45000, $sale['amount_minor'] );

		$this->sent = array();
		Plugin::instance()->container()->get( Invoices::class )->run();

		$created = $this->sent_to( 'POST', 'invoices' );
		$this->assertCount( 1, $created );
		$this->assertSame( 'Package change: Running flight', $created[0]['body']['description'] );
		$this->assertSame( '45000', (string) $this->sent_to( 'POST', 'invoiceitems' )[0]['body']['amount'] );
		$this->assertSame( Order_Repository::INVOICED, $this->changes_of( $sold['campaign'] )[0]['state'] );
		$this->assertSame( 90000, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertLedgerBalances();
	}

	public function test_a_running_flight_settles_only_what_is_still_to_run(): void {
		$campaign = $this->campaign( Post_Statuses::LIVE, time() - 10 * self::DAY, time() + 20 * self::DAY );
		Plugin::instance()->container()->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

		$campaigns = new Campaign_Repository();
		$start     = $campaigns->start_ts( $campaign );
		$old_end   = $campaigns->end_ts( $campaign );

		$this->assertTrue( $this->change( $campaign, $this->other_package( 90000 ) ) );

		// The package's own 30 days set the new end; each price is prorated on
		// its own flight. About two thirds of the difference is left.
		$new_end  = $campaigns->end_ts( $campaign );
		$expected = \Aggressive\Ads\Domain\Package_Change_Settlement::of( 45000, 90000, $start, $old_end, $new_end, time() );
		$this->assertNotSame( $old_end, $new_end, 'The fixture no longer moves the end, so this covers less than it claims.' );
		$this->assertEqualsWithDelta( $expected['amount'], $this->changes_of( $campaign )[0]['amount_minor'], 2 );
		$this->assertEqualsWithDelta( 30000, $this->changes_of( $campaign )[0]['amount_minor'], 1500 );
	}

	public function test_a_downgrade_on_a_paid_sale_goes_on_the_organizations_balance(): void {
		$sold = $this->sold( true, true );

		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );

		$changes = $this->changes_of( $sold['campaign'] );
		$this->assertSame( Order_Repository::KIND_CREDIT, $changes[0]['kind'] );
		$this->assertSame( Order_Repository::CREDITED, $changes[0]['state'] );

		$notes = $this->sent_to( 'POST', 'credit_notes' );
		$this->assertCount( 1, $notes );
		$this->assertSame( $sold['invoice'], $notes[0]['body']['invoice'] );
		$this->assertSame( '25000', (string) $notes[0]['body']['credit_amount'] );
		$this->assertArrayNotHasKey( 'refund_amount', $notes[0]['body'], 'A downgrade is credit, never a refund.' );
		$this->assertSame( 'aggr-change-' . Invoices::site_key() . '-' . $changes[0]['id'], $notes[0]['key'] );

		$customer = (string) $this->objects[ $sold['invoice'] ]['customer'];
		$this->assertSame( -25000, $this->objects[ $customer ]['balance'] );
		$this->assertSame( 25000, $this->balance( Ledger_Account::CREDITS_ISSUED ) );
		$this->assertSame( -25000, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertTrue( $this->audited( $sold['campaign'], 'order.change_credited' ) );
		$this->assertLedgerBalances();
	}

	public function test_a_downgrade_on_an_unpaid_sale_comes_off_what_is_owed(): void {
		$sold = $this->sold();

		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );

		$notes = $this->sent_to( 'POST', 'credit_notes' );
		$this->assertCount( 1, $notes );
		$this->assertArrayNotHasKey( 'credit_amount', $notes[0]['body'], 'An open invoice is reduced, not credited to the balance.' );
		$this->assertSame( 20000, $this->objects[ $sold['invoice'] ]['amount_remaining'] );
		$this->assertSame( 20000, $this->balance( Ledger_Account::RECEIVABLE ) );

		// Paying the reduced amount settles the receivable to nothing.
		$this->set(
			$sold['invoice'],
			array(
				'status'           => 'paid',
				'amount_paid'      => 20000,
				'amount_remaining' => 0,
				'charge'           => 'ch_reduced',
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		Plugin::instance()->container()->get( Stripe_Events::class )->run();

		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertLedgerBalances();
	}

	public function test_a_credit_waits_for_the_sales_invoice_and_is_given_once(): void {
		$sold = $this->sold( false );

		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );
		$this->assertSame( Order_Repository::OPEN, $this->changes_of( $sold['campaign'] )[0]['state'] );
		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ), 'Credited before there was an invoice to credit.' );

		$container = Plugin::instance()->container();
		$container->get( Invoices::class )->run();
		$container->get( Package_Change_Billing::class )->run();
		$container->get( Package_Change_Billing::class )->run();

		$this->assertSame( Order_Repository::CREDITED, $this->changes_of( $sold['campaign'] )[0]['state'] );
		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );

		// Long after Stripe has forgotten the idempotency key, giving it again
		// still sends nothing: a credited order is done.
		$this->replayed = array();
		$container->get( Package_Change_Billing::class )->give( $this->changes_of( $sold['campaign'] )[0]['id'] );
		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );
		$this->assertLedgerBalances();
	}

	public function test_a_credit_is_bounded_by_what_is_left_to_credit(): void {
		$sold = $this->sold( true, true );

		// Staff already credited 350.00 of the 450.00 paid.
		$this->set( $sold['invoice'], array( 'post_payment_credit_notes_amount' => 35000 ) );
		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );

		$this->assertSame( '10000', (string) $this->sent_to( 'POST', 'credit_notes' )[0]['body']['amount'] );
		$this->assertSame( Order_Repository::CREDITED, $this->changes_of( $sold['campaign'] )[0]['state'] );

		// Nothing left at all: closed, not retried every hour.
		$other = $this->sold( true, true );
		$this->set( $other['invoice'], array( 'post_payment_credit_notes_amount' => 45000 ) );
		$this->assertTrue( $this->change( $other['campaign'], $this->other_package( 20000 ) ) );

		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );
		$this->assertSame( Order_Repository::VOID, $this->changes_of( $other['campaign'] )[0]['state'] );
	}

	public function test_an_invoice_issued_by_another_site_is_never_credited(): void {
		$sold = $this->sold( true, true );

		$this->set( $sold['invoice'], array( 'metadata' => array( 'aggr_site' => 'another-site' ) ) );
		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );

		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ) );
		$this->assertSame( Order_Repository::VOID, $this->changes_of( $sold['campaign'] )[0]['state'] );
	}

	public function test_billing_health_names_a_credit_waiting_more_than_a_day(): void {
		global $wpdb;

		$sold   = $this->sold( false );
		$health = Plugin::instance()->container()->get( \Aggressive\Ads\Install\Billing_Health::class );

		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );
		$this->assertSame( 0, $health->summary()['waiting_credits'], 'A credit approved just now is not late.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ages the order as two days of waiting would.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE id = %d', Plugin::instance()->container()->get( Order_Repository::class )->table_name(), gmdate( 'Y-m-d H:i:s', time() - 2 * self::DAY ), $this->changes_of( $sold['campaign'] )[0]['id'] ) );

		$this->assertSame( 1, $health->summary()['waiting_credits'] );
		$this->assertSame( 'Package change credits are waiting', $health->run_test()['label'] );
	}

	public function test_a_credit_stripe_could_not_take_is_given_by_the_next_run(): void {
		$sold = $this->sold( true, true );

		$this->failing['credit_notes'] = 0;
		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );
		$this->assertSame( Order_Repository::OPEN, $this->changes_of( $sold['campaign'] )[0]['state'] );

		unset( $this->failing['credit_notes'] );
		Plugin::instance()->container()->get( Package_Change_Billing::class )->run();

		$this->assertSame( Order_Repository::CREDITED, $this->changes_of( $sold['campaign'] )[0]['state'] );
		$keys = array_unique( array_column( $this->sent_to( 'POST', 'credit_notes' ), 'key' ) );
		$this->assertCount( 1, $keys, 'A retry must reuse the idempotency key, so Stripe cannot credit twice.' );
		$this->assertSame( 25000, $this->balance( Ledger_Account::CREDITS_ISSUED ) );
	}

	public function test_a_credit_on_a_voided_sale_is_not_given(): void {
		$sold = $this->sold();

		Plugin::instance()->container()->get( Invoice_Repository::class )->transition( $sold['invoice_id'], array( Invoice_Repository::OPEN ), Invoice_Repository::VOID );
		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );

		$this->assertSame( Order_Repository::VOID, $this->changes_of( $sold['campaign'] )[0]['state'] );
		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ) );
		$this->assertTrue( $this->audited( $sold['campaign'], 'order.change_credit_void' ) );
	}

	public function test_nothing_is_settled_with_billing_off_or_without_a_recorded_sale(): void {
		$sold = $this->sold();

		$this->billing( false );
		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 90000 ) ) );
		$this->assertSame( array(), $this->changes_of( $sold['campaign'] ) );

		$this->billing( true );
		$unsold = $this->campaign( Post_Statuses::LIVE );
		$this->assertTrue( $this->change( $unsold, $this->other_package( 90000 ) ) );
		$this->assertSame( array(), $this->changes_of( $unsold ) );
		$this->assertTrue( $this->audited( $unsold, 'order.change_unbilled' ) );
	}

	public function test_a_change_between_currencies_is_left_for_staff(): void {
		$sold = $this->sold();

		do_action(
			Campaign_Change_Manager::PACKAGE_CHANGED,
			$sold['campaign'],
			array(
				'from_cents'    => 45000,
				'from_currency' => 'USD',
				'to_cents'      => 90000,
				'to_currency'   => 'EUR',
			),
			time() + 31 * self::DAY
		);

		$this->assertSame( array(), $this->changes_of( $sold['campaign'] ) );
		$this->assertTrue( $this->audited( $sold['campaign'], 'order.change_not_settled' ) );
	}

	public function test_approval_is_refused_when_the_package_price_moved_after_submission(): void {
		$sold    = $this->sold();
		$premium = $this->other_package( 90000 );

		$this->change( $sold['campaign'], $premium, false );
		update_post_meta( $premium, Package_Repository::META_PRICE_CENTS, 120000 );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$refused = $this->changes->approve( $sold['campaign'] );

		$this->assertWPError( $refused );
		$this->assertSame( 'aggr_live_edit_price_changed', $refused->get_error_code() );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
		$this->assertSame( $this->package_id, ( new Campaign_Repository() )->package_id( $sold['campaign'] ), 'The change was applied.' );
		$this->assertSame( array(), $this->changes_of( $sold['campaign'] ) );
		$this->assertTrue( $this->audited( $sold['campaign'], 'campaign.changes_stale' ) );

		// Withdrawing clears the stored prices with the proposal.
		$this->requests->clear_pending_edits( $sold['campaign'] );
		$this->assertNull( $this->requests->proposed_prices( $sold['campaign'] ) );
	}

	public function test_a_campaign_that_never_ran_voids_what_its_changes_had_not_settled(): void {
		$sold = $this->sold();

		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 90000 ) ) );
		Plugin::instance()->container()->get( Invoices::class )->run();
		$this->assertSame( Order_Repository::INVOICED, $this->changes_of( $sold['campaign'] )[0]['state'] );

		Plugin::instance()->container()->get( Orders::class )->settle_unrun( $sold['campaign'] );

		$this->assertSame( Order_Repository::VOID, $this->changes_of( $sold['campaign'] )[0]['state'] );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertLedgerBalances();
	}

	public function test_voiding_a_sale_credited_before_payment_leaves_nothing_owed_or_owing(): void {
		$sold = $this->sold();

		$this->assertTrue( $this->change( $sold['campaign'], $this->other_package( 20000 ) ) );
		$this->assertSame( 20000, $this->balance( Ledger_Account::RECEIVABLE ) );

		Plugin::instance()->container()->get( Orders::class )->settle_unrun( $sold['campaign'] );

		$this->assertSame( 'void', $this->objects[ $sold['invoice'] ]['status'] );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'The void reversed the credit a second time.' );
		$this->assertLedgerBalances();
	}
}
