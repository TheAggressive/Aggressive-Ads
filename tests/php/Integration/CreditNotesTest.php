<?php
/**
 * Credits and refunds on paid invoices, through Stripe credit notes.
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
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Credit_Notes;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Stripe_Events;
use WP_REST_Request;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;

/**
 * A refund and an account credit post what Stripe holds; account credit is
 * used by the organization's next invoice and the ledger still balances;
 * amounts are bounded by what was paid; the staff action, its webhook and the
 * daily check record a credit note once; refunds that fail or credit notes
 * voided are reversed, not edited.
 */
final class CreditNotesTest extends WP_UnitTestCase {

	use \Aggressive\Ads\Tests\Simulated_Stripe;


	/**
	 * Organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Events delivered so far, to number the next.
	 *
	 * @var int
	 */
	private int $delivered = 0;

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

		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );

		$credentials = $container->get( Stripe_Credentials::class );
		$credentials->store( Stripe_Credentials::SECRET_KEY, Fake_Stripe_Keys::secret_key() );
		$credentials->store( Stripe_Credentials::WEBHOOK_SECRET, Fake_Stripe_Keys::signing_secret() );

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

	/** Stripe, billing and keys gone. */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Settings::OPTION );
		delete_option( Stripe_Credentials::OPTION );
		wp_clear_scheduled_hook( Invoices::HOOK );
		wp_clear_scheduled_hook( Stripe_Events::HOOK );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * A campaign approved and invoiced in Stripe.
	 *
	 * @param int $price Minor units.
	 * @return array{campaign: int, invoice: string, id: int}
	 */
	private function invoiced( int $price = 45000 ): array {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::APPROVED,
				'post_title'  => 'Spring sale',
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, $price );
		update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - HOUR_IN_SECONDS );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, time() + WEEK_IN_SECONDS );

		Plugin::instance()->container()->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );
		Plugin::instance()->container()->get( Invoices::class )->run();

		$order   = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign );
		$invoice = Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] );

		return array(
			'campaign' => $campaign,
			'invoice'  => (string) $invoice['provider_invoice'],
			'id'       => (int) $invoice['id'],
		);
	}

	/**
	 * A campaign invoiced and paid in full by card.
	 *
	 * @param int $price Minor units.
	 * @return array{campaign: int, invoice: string, id: int}
	 */
	private function paid( int $price = 45000 ): array {
		$sold = $this->invoiced( $price );

		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => $price,
				'charge'      => 'ch_' . $sold['id'],
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();

		return $sold;
	}

	/**
	 * Asks for a credit or refund as the Billing screen would.
	 *
	 * @param int    $invoice Local invoice.
	 * @param string $kind    Credit or refund.
	 * @param int    $amount  Minor units.
	 * @param string $reason  Why.
	 * @param string $operation_id Stable request id, or a new one.
	 */
	private function ask( int $invoice, string $kind, int $amount, string $reason = 'Ran two days short.', string $operation_id = '' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/aggr/v1/billing/invoices/' . $invoice . '/credit-notes' );
		$request->set_body_params(
			array(
				'kind'         => $kind,
				'amount'       => $amount,
				'reason'       => $reason,
				'operation_id' => '' === $operation_id ? wp_generate_uuid4() : $operation_id,
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Delivers an event to the endpoint as Stripe would.
	 *
	 * @param string $type   Event type.
	 * @param string $ref    The object's id.
	 */
	private function deliver( string $type, string $ref ): \WP_REST_Response {
		$payload = (string) wp_json_encode(
			array(
				'id'   => 'evt_cn' . ( ++$this->delivered ),
				'type' => $type,
				'data' => array( 'object' => array( 'id' => $ref ) ),
			)
		);
		$user    = get_current_user_id();

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/billing/stripe/events' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'stripe-signature', Stripe_Signature::header( $payload, Fake_Stripe_Keys::signing_secret(), time() ) );
		$request->set_body( $payload );

		$response = rest_do_request( $request );

		wp_set_current_user( $user );

		return $response;
	}

	/** Runs the event worker. */
	private function process(): void {
		Plugin::instance()->container()->get( Stripe_Events::class )->run();
	}

	/**
	 * A ledger balance in USD.
	 *
	 * @param string $account Ledger account.
	 */
	private function balance( string $account ): int {
		return Plugin::instance()->container()->get( Ledger_Repository::class )->balance( $this->org_id, 'USD', $account );
	}

	/**
	 * An invoice's movements.
	 *
	 * @param int $invoice Local invoice.
	 * @return list<array{kind: string, provider_ref: string, provider_note: string, currency: string, amount_minor: int, state: string, occurred_at: int}>
	 */
	private function movements( int $invoice ): array {
		return Plugin::instance()->container()->get( Money_Movement_Repository::class )->for_invoice( $invoice );
	}

	/**
	 * Every ledger transaction still balances.
	 */
	private function assertLedgerBalances(): void {
		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced(), 'A ledger transaction does not balance.' );
	}

	public function test_the_table_and_the_invoice_total_have_their_definition(): void {
		global $wpdb;

		$table = Plugin::instance()->container()->get( Money_Movement_Repository::class )->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$columns = Billing_Schema::movements_columns();

		sort( $live );
		sort( $columns );
		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion; the unique key records each provider object once.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		$this->assertSame( Billing_Schema::movements_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$this->assertContains( 'total_minor', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', Plugin::instance()->container()->get( Invoice_Repository::class )->table_name() ) ) );
	}

	public function test_a_partial_refund_is_posted_when_stripe_has_made_it(): void {
		$sold     = $this->paid();
		$response = $this->ask( $sold['id'], Credit_Notes::REFUND, 10000 );

		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( 35000, $response->get_data()['creditable'] );

		$sent = $this->sent_to( 'POST', 'credit_notes' );
		$this->assertCount( 1, $sent );
		$this->assertSame( '10000', $sent[0]['body']['refund_amount'] );
		$this->assertArrayNotHasKey( 'credit_amount', $sent[0]['body'] );
		$this->assertSame( Invoices::site_key(), $sent[0]['body']['metadata']['aggr_site'] );

		$this->assertSame( 10000, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( 35000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'A refund changed what the organization owes.' );
		$this->assertSame( array( Money_Movement_Repository::PAYMENT, Money_Movement_Repository::REFUND ), array_column( $this->movements( $sold['id'] ), 'kind' ) );
		$this->assertLedgerBalances();

		$events = array_column( ( new Audit_Repository() )->for_object( 'invoice', $sold['id'], $this->org_id ), 'event' );
		$this->assertContains( 'invoice.refund_issued', $events );
		$this->assertContains( 'invoice.refunded', $events );
	}

	public function test_account_credit_is_used_by_the_next_invoice_and_the_ledger_comes_back_to_zero(): void {
		$first = $this->paid();

		$this->assertSame( 201, $this->ask( $first['id'], Credit_Notes::CREDIT, 15000 )->get_status() );
		$this->assertSame( 15000, $this->balance( Ledger_Account::CREDITS_ISSUED ) );
		$this->assertSame( -15000, $this->balance( Ledger_Account::RECEIVABLE ), 'The credit is not standing to the organization.' );
		$this->assertSame( '15000', $this->sent_to( 'POST', 'credit_notes' )[0]['body']['credit_amount'] );

		// The next invoice: Stripe takes the credit off it, and the rest is paid by card.
		$next    = $this->invoiced( 40000 );
		$invoice = Plugin::instance()->container()->get( Invoice_Repository::class )->find( $next['id'] );
		$this->assertSame( 40000, $invoice['total_minor'] );
		$this->assertSame( 25000, $invoice['amount_due_minor'] );

		$this->set(
			$next['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 25000,
			)
		);
		$this->deliver( 'invoice.paid', $next['invoice'] );
		$this->process();

		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'The credit used by the next invoice was left on the books.' );
		$this->assertSame( 45000 + 25000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertLedgerBalances();
	}

	public function test_credit_that_covers_the_next_invoice_pays_it_without_an_email_or_a_zero_payment(): void {
		$first = $this->paid();
		$this->ask( $first['id'], Credit_Notes::CREDIT, 45000 );

		$next = $this->invoiced( 30000 );

		$this->assertSame( array(), $this->sent_to( 'POST', 'invoices/' . $next['invoice'] . '/send' ), 'An invoice nothing was owed on was emailed.' );

		$this->deliver( 'invoice.paid', $next['invoice'] );
		$this->process();

		$this->assertSame( Post_Statuses::LIVE, get_post_status( $next['campaign'] ), 'A campaign paid for by credit did not go live.' );
		$this->assertSame( -15000, $this->balance( Ledger_Account::RECEIVABLE ), 'What is left of the credit is not standing to the organization.' );
		$this->assertSame( array(), array_column( $this->movements( $next['id'] ), 'kind' ), 'A payment of nothing was recorded.' );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit context.
		$context = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT context FROM %i WHERE event = %s AND object_type = %s AND object_id = %d', ( new Audit_Repository() )->table_name(), 'invoice.paid', 'invoice', $next['id'] ) );
		$this->assertNotSame( '', $context );
		$this->assertStringNotContainsString( 'ledger_error', $context, 'A payment of nothing was sent to the ledger.' );
		$this->assertLedgerBalances();
	}

	public function test_a_voided_invoice_gives_back_the_credit_it_used(): void {
		$first = $this->paid();
		$this->ask( $first['id'], Credit_Notes::CREDIT, 10000 );

		$next = $this->invoiced( 30000 );
		$this->set( $next['invoice'], array( 'status' => 'void' ) );
		$this->deliver( 'invoice.voided', $next['invoice'] );
		$this->process();

		$this->assertSame( -10000, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertLedgerBalances();
	}

	public function test_the_amount_is_bounded_by_what_was_paid_less_what_was_credited(): void {
		$sold = $this->paid();

		$this->assertSame( 201, $this->ask( $sold['id'], Credit_Notes::REFUND, 30000 )->get_status() );

		$over = $this->ask( $sold['id'], Credit_Notes::CREDIT, 15001 );
		$this->assertSame( 400, $over->get_status() );
		$this->assertSame( 'aggr_credit_too_large', $over->get_data()['code'] );
		$this->assertSame( 15000, $over->get_data()['data']['creditable'] );

		$this->assertSame( 201, $this->ask( $sold['id'], Credit_Notes::CREDIT, 15000 )->get_status(), 'Exactly what was left was refused.' );
		$this->assertCount( 2, $this->sent_to( 'POST', 'credit_notes' ), 'An amount over the bound reached Stripe.' );
	}

	public function test_an_unpaid_invoice_a_missing_reason_or_another_sites_invoice_is_refused(): void {
		$open = $this->invoiced();

		$this->assertSame( 409, $this->ask( $open['id'], Credit_Notes::REFUND, 100 )->get_status() );

		$sold = $this->paid();
		$this->assertSame( 400, $this->ask( $sold['id'], Credit_Notes::REFUND, 100, '' )->get_status() );
		$this->assertSame( 400, $this->ask( $sold['id'], Credit_Notes::REFUND, 0 )->get_status() );
		$this->assertSame( 404, $this->ask( 999999, Credit_Notes::REFUND, 100 )->get_status() );

		$this->set( $sold['invoice'], array( 'metadata' => array( 'aggr_site' => 'another-site' ) ) );
		$this->assertSame( 404, $this->ask( $sold['id'], Credit_Notes::REFUND, 100 )->get_status() );

		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ) );
	}

	public function test_only_a_billing_manager_may_credit_or_refund(): void {
		$sold = $this->paid();

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$this->assertSame( 403, $this->ask( $sold['id'], Credit_Notes::REFUND, 100 )->get_status() );

		// The workflow checks again, for any caller that is not the route.
		$this->assertSame( 'aggr_forbidden', Plugin::instance()->container()->get( Credit_Notes::class )->issue( $sold['id'], Credit_Notes::REFUND, 100, 'Short.' )->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
		$this->assertSame( 403, $this->ask( $sold['id'], Credit_Notes::REFUND, 100 )->get_status() );

		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ) );
	}

	public function test_the_staff_action_its_webhook_and_the_daily_check_record_it_once(): void {
		$sold = $this->paid();

		$this->ask( $sold['id'], Credit_Notes::REFUND, 5000 );

		$cn = array_values( array_filter( array_keys( $this->objects ), static fn ( string $id ): bool => str_starts_with( $id, 'cn_' ) ) )[0];
		$re = (string) $this->objects[ $cn ]['refund'];

		$this->deliver( 'credit_note.created', $cn );
		$this->deliver( 'charge.refund.updated', $re );
		$this->process();
		Plugin::instance()->container()->get( Stripe_Events::class )->reconcile();

		$this->assertSame( 5000, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertCount( 1, array_filter( $this->movements( $sold['id'] ), static fn ( array $row ): bool => Money_Movement_Repository::REFUND === $row['kind'] ) );
		$this->assertLedgerBalances();
	}

	public function test_a_repeated_request_creates_one_credit_note(): void {
		$sold = $this->paid();
		$key  = wp_generate_uuid4();

		$this->assertSame( 201, $this->ask( $sold['id'], Credit_Notes::REFUND, 5000, 'Short.', $key )->get_status() );
		$this->assertSame( 201, $this->ask( $sold['id'], Credit_Notes::REFUND, 5000, 'Short.', $key )->get_status() );
		$this->assertSame( 409, $this->ask( $sold['id'], Credit_Notes::REFUND, 6000, 'Short.', $key )->get_status() );
		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );
		$this->assertCount( 1, array_filter( array_keys( $this->objects ), static fn ( string $id ): bool => str_starts_with( $id, 'cn_' ) ) );
		$this->assertSame( 5000, $this->balance( Ledger_Account::REFUNDS_PAID ) );
	}

	public function test_a_failed_refund_posting_and_reversal_resume_from_provider_state(): void {
		global $wpdb;

		$sold  = $this->paid();
		$key   = wp_generate_uuid4();
		$table = Plugin::instance()->container()->get( Ledger_Repository::class )->entries_table();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, $table ) && str_contains( $query, 'refunds_paid' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		$old   = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );

		try {
			$this->assertGreaterThanOrEqual( 400, $this->ask( $sold['id'], Credit_Notes::REFUND, 8000, 'Short.', $key )->get_status() );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( 0, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( array( Money_Movement_Repository::PAYMENT ), array_column( $this->movements( $sold['id'] ), 'kind' ) );
		$events = Plugin::instance()->container()->get( Stripe_Events::class );
		$events->reconcile();
		$this->assertSame( 8000, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( 201, $this->ask( $sold['id'], Credit_Notes::REFUND, 8000, 'Short.', $key )->get_status() );
		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );

		$refund = array_values( array_filter( array_keys( $this->objects ), static fn ( string $id ): bool => str_starts_with( $id, 're_' ) ) )[0];
		$this->set( $refund, array( 'status' => 'failed' ) );
		$this->deliver( 'charge.refund.updated', $refund );
		$fail = static fn ( string $query ): string => str_contains( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, $table ) && str_contains( $query, "'refunds_paid', 'USD', -8000" ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old  = $wpdb->suppress_errors( true );

		try {
			$this->process();
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( 8000, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$events->reconcile();
		$events->reconcile();
		$this->assertSame( 0, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertLedgerBalances();
	}

	public function test_a_refund_recorded_without_its_posting_is_posted_by_reconciliation(): void {
		global $wpdb;

		$sold = $this->paid();
		$this->assertSame( 201, $this->ask( $sold['id'], Credit_Notes::REFUND, 8000 )->get_status() );

		$ledger = Plugin::instance()->container()->get( Ledger_Repository::class );
		$count  = static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE kind = %s', $ledger->transactions_table(), 'refund' ) );
		$id     = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE kind = %s', $ledger->transactions_table(), 'refund' ) );
		$this->assertGreaterThan( 0, $id );

		// What an earlier worker could leave: the refund recorded as succeeded, its posting never written.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE transaction_id = %d', $ledger->entries_table(), $id ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', $ledger->transactions_table(), $id ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( Money_Movement_Repository::SUCCEEDED, array_column( $this->movements( $sold['id'] ), 'state', 'kind' )[ Money_Movement_Repository::REFUND ] );

		$events = Plugin::instance()->container()->get( Stripe_Events::class );
		$events->reconcile();
		$events->reconcile();

		$this->assertSame( 8000, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( 37000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( 1, $count(), 'Reconciliation posted the refund more than once.' );
		$this->assertLedgerBalances();
	}

	public function test_a_provider_reference_already_recorded_differently_is_refused(): void {
		$movements = Plugin::instance()->container()->get( Money_Movement_Repository::class );
		$movement  = array(
			'kind'          => Money_Movement_Repository::REFUND,
			'org_id'        => $this->org_id,
			'invoice_id'    => 101,
			'provider_ref'  => 're_shared',
			'provider_note' => 'cn_1',
			'currency'      => 'USD',
			'amount'        => 500,
			'state'         => Money_Movement_Repository::SUCCEEDED,
			'occurred_at'   => time(),
		);

		$this->assertSame( '', $movements->project( $movement ) );
		$this->assertSame( Money_Movement_Repository::SUCCEEDED, $movements->project( $movement ), 'An identical replay is not a conflict.' );

		$differences = array(
			'org_id'        => $this->org_id + 1,
			'invoice_id'    => 102,
			'provider_note' => 'cn_2',
			'currency'      => 'EUR',
			'amount'        => 501,
		);

		foreach ( $differences as $field => $value ) {
			$result = $movements->project( array_merge( $movement, array( $field => $value ) ) );

			$this->assertWPError( $result, $field );
			$this->assertSame( 'aggr_movement_conflict', $result->get_error_code(), $field );
		}

		$this->assertSame( array( 500 ), array_column( $movements->for_invoice( 101 ), 'amount_minor' ) );
		$this->assertSame( array(), $movements->for_invoice( 102 ) );
	}

	public function test_a_pending_refund_is_posted_when_it_settles_and_reversed_if_it_then_fails(): void {
		$sold = $this->paid();

		$this->refund_status = 'pending';
		$this->ask( $sold['id'], Credit_Notes::REFUND, 8000 );
		$this->assertSame( 0, $this->balance( Ledger_Account::REFUNDS_PAID ), 'A refund was posted before it went through.' );

		$re = array_values( array_filter( array_keys( $this->objects ), static fn ( string $id ): bool => str_starts_with( $id, 're_' ) ) )[0];

		// No event arrives; the daily check finds it settled.
		$this->set( $re, array( 'status' => 'succeeded' ) );
		Plugin::instance()->container()->get( Stripe_Events::class )->reconcile();
		$this->assertSame( 8000, $this->balance( Ledger_Account::REFUNDS_PAID ) );

		// Then the card network returns it.
		$this->set( $re, array( 'status' => 'failed' ) );
		$this->deliver( 'charge.refund.updated', $re );
		$this->process();

		$this->assertSame( 0, $this->balance( Ledger_Account::REFUNDS_PAID ), 'A failed refund stayed posted.' );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertContains( 'invoice.refund_failed', array_column( ( new Audit_Repository() )->for_object( 'invoice', $sold['id'], $this->org_id ), 'event' ) );
		$this->assertLedgerBalances();
	}

	public function test_a_credit_note_voided_in_stripe_is_reversed(): void {
		$sold = $this->paid();
		$this->ask( $sold['id'], Credit_Notes::CREDIT, 12000 );

		$cn = array_values( array_filter( array_keys( $this->objects ), static fn ( string $id ): bool => str_starts_with( $id, 'cn_' ) ) )[0];
		$this->set( $cn, array( 'status' => 'void' ) );
		$this->deliver( 'credit_note.voided', $cn );
		$this->process();

		$this->assertSame( 0, $this->balance( Ledger_Account::CREDITS_ISSUED ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertSame( Money_Movement_Repository::VOID, Plugin::instance()->container()->get( Money_Movement_Repository::class )->state_of( Money_Movement_Repository::CREDIT, $cn ) );
		$this->assertLedgerBalances();
	}

	public function test_a_credit_note_made_in_stripe_on_an_unpaid_invoice_reduces_its_write_off(): void {
		$sold = $this->invoiced();

		// Made in Stripe's dashboard: no metadata, before any payment.
		$cn = $this->create(
			'cn',
			array(
				'invoice'  => $sold['invoice'],
				'currency' => 'usd',
				'amount'   => 5000,
				'status'   => 'issued',
				'refund'   => null,
				'created'  => time(),
			)
		)['id'];
		$this->deliver( 'credit_note.created', (string) $cn );

		$this->set( $sold['invoice'], array( 'status' => 'uncollectible' ) );
		$this->deliver( 'invoice.marked_uncollectible', $sold['invoice'] );
		$this->process();

		$this->assertSame( 5000, $this->balance( Ledger_Account::CREDITS_ISSUED ) );
		$this->assertSame( 40000, $this->balance( Ledger_Account::WRITE_OFF ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertLedgerBalances();
	}

	public function test_stripe_unreachable_during_a_refund_posts_nothing(): void {
		$sold = $this->paid();

		$this->failing['credit_notes'] = 0;
		$response                      = $this->ask( $sold['id'], Credit_Notes::REFUND, 5000 );

		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 0, $this->balance( Ledger_Account::REFUNDS_PAID ) );
		$this->assertSame( array( Money_Movement_Repository::PAYMENT ), array_column( $this->movements( $sold['id'] ), 'kind' ) );
		$this->assertContains( 'invoice.credit_failed', array_column( ( new Audit_Repository() )->for_object( 'invoice', $sold['id'], $this->org_id ), 'event' ) );
	}

	public function test_a_burst_of_money_actions_is_stopped(): void {
		$sold = $this->paid();

		for ( $i = 0; $i < 30; $i++ ) {
			$this->assertSame( 400, $this->ask( $sold['id'], Credit_Notes::REFUND, 999999 )->get_status() );
		}

		$this->assertSame( 429, $this->ask( $sold['id'], Credit_Notes::REFUND, 100 )->get_status() );
	}
}
