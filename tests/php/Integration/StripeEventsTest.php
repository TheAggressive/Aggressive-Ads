<?php
/**
 * Stripe's webhook: stored on arrival, projected by a worker.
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
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Stripe_Events;
use WP_REST_Request;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;

/**
 * Valid, wrong secret, stale, replayed, oversized, unknown object, another
 * site's object, out of order, before the invoice was recorded as issued, and
 * Stripe unreachable while processing. Paid releases the campaign.
 */
final class StripeEventsTest extends WP_UnitTestCase {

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

	/** Tables, billing on, Stripe connected with a signing secret, an organization. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container = Plugin::instance()->container();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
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
	 * A campaign whose start has arrived, approved and held, with its invoice
	 * issued in Stripe.
	 *
	 * @return array{campaign: int, invoice: string}
	 */
	private function invoiced(): array {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::APPROVED,
				'post_title'  => 'Spring sale',
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
		update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - HOUR_IN_SECONDS );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, time() + WEEK_IN_SECONDS );

		Plugin::instance()->container()->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );
		Plugin::instance()->container()->get( Invoices::class )->run();

		$order = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign );

		return array(
			'campaign' => $campaign,
			'invoice'  => (string) Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] )['provider_invoice'],
		);
	}

	/**
	 * Delivers an event to the endpoint as Stripe would.
	 *
	 * @param string   $type    Event type.
	 * @param string   $invoice Invoice id.
	 * @param int|null $signed  When it was signed; now when null.
	 * @param string   $secret  Signing secret; the site's own when empty.
	 * @param string   $id      Event id; a new one when empty.
	 * @return \WP_REST_Response
	 */
	private function deliver( string $type, string $invoice, ?int $signed = null, string $secret = '', string $id = '' ): \WP_REST_Response {
		$secret  = '' === $secret ? Fake_Stripe_Keys::signing_secret() : $secret;
		$payload = (string) wp_json_encode(
			array(
				'id'   => '' === $id ? 'evt_' . ( ++$this->delivered ) : $id,
				'type' => $type,
				'data' => array( 'object' => array( 'id' => $invoice ) ),
			)
		);

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/billing/stripe/events' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'stripe-signature', Stripe_Signature::header( $payload, $secret, $signed ?? time() ) );
		$request->set_body( $payload );

		return rest_do_request( $request );
	}

	/** Runs the event worker. */
	private function process(): void {
		Plugin::instance()->container()->get( Stripe_Events::class )->run();
	}

	/**
	 * Stored events' states.
	 *
	 * @return array<int, string>
	 */
	private function event_states(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the inbox.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT state FROM %i ORDER BY id', Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name() ) );
	}

	/**
	 * A ledger balance in USD.
	 *
	 * @param string $account Ledger account.
	 */
	private function balance( string $account ): int {
		return Plugin::instance()->container()->get( Ledger_Repository::class )->balance( $this->org_id, 'USD', $account );
	}

	public function test_the_table_has_its_definition(): void {
		global $wpdb;

		$table = Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$columns = \Aggressive\Ads\Install\Billing_Schema::events_columns();

		sort( $live );
		sort( $columns );
		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion; the unique key is what makes a redelivery store nothing.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		$this->assertSame( \Aggressive\Ads\Install\Billing_Schema::events_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );
	}

	public function test_a_paid_invoice_releases_its_campaign_and_is_posted(): void {
		$sold = $this->invoiced();
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ), 'The campaign went live before it was paid.' );

		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$answer = $this->deliver( 'invoice.paid', $sold['invoice'] );

		// Answered before anything is processed.
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( array( Provider_Event_Repository::RECEIVED ), $this->event_states() );
		$this->assertNotFalse( wp_next_scheduled( Stripe_Events::HOOK ) );

		$this->process();

		$this->assertSame( array( Provider_Event_Repository::PROCESSED ), $this->event_states() );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ), 'A paid campaign whose start has arrived did not go live.' );
		$this->assertSame( Order_Repository::PAID, Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $sold['campaign'] )['state'] );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'Paid, and still owed in the ledger.' );
		$this->assertCount( 1, $this->sent_to( 'GET', 'invoices/' . $sold['invoice'] ), 'The event was trusted instead of the invoice.' );

		// The payload is kept sealed.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the inbox.
		$payload = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT payload FROM %i', Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name() ) );
		$this->assertStringNotContainsString( 'invoice.paid', $payload );
	}

	public function test_an_unsigned_stale_or_oversized_request_stores_nothing(): void {
		$sold = $this->invoiced();

		$this->assertSame( 400, $this->deliver( 'invoice.paid', $sold['invoice'], null, 'whsec_someone_else_entirely' )->get_status() );
		$this->assertSame( 400, $this->deliver( 'invoice.paid', $sold['invoice'], time() - Stripe_Signature::TOLERANCE - 60 )->get_status(), 'A replayed request was accepted.' );

		$huge    = str_repeat( 'x', Stripe_Events::MAX_BODY + 1 );
		$request = new WP_REST_Request( 'POST', '/aggr/v1/billing/stripe/events' );
		$request->set_header( 'stripe-signature', Stripe_Signature::header( $huge, Fake_Stripe_Keys::signing_secret(), time() ) );
		$request->set_body( $huge );
		$this->assertSame( 413, rest_do_request( $request )->get_status() );

		$this->assertSame( array(), $this->event_states() );

		// Without a signing secret the endpoint is not there at all.
		Plugin::instance()->container()->get( Stripe_Credentials::class )->forget( Stripe_Credentials::WEBHOOK_SECRET );
		$this->assertSame( 404, $this->deliver( 'invoice.paid', $sold['invoice'] )->get_status() );
	}

	/**
	 * A signed body whose event id is not Stripe's shape is refused and not
	 * stored. The id is the inbox's dedupe key and is written to the audit log.
	 */
	public function test_an_event_whose_id_is_not_stripes_is_refused(): void {
		$sold = $this->invoiced();

		foreach ( array( 'not-an-event', 'evt_', 'evt_../../x', 'evt_' . str_repeat( 'a', 181 ) ) as $id ) {
			$this->assertSame( 400, $this->deliver( 'invoice.paid', $sold['invoice'], null, '', $id )->get_status(), $id );
		}

		$this->assertSame( array(), $this->event_states() );
	}

	/**
	 * An event already settled is not handled again, so a stray call cannot
	 * send Stripe another request on its behalf.
	 */
	public function test_a_settled_event_is_not_processed_again(): void {
		global $wpdb;

		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();

		$this->assertSame( array( Provider_Event_Repository::PROCESSED ), $this->event_states() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration fixture lookup.
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i', Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name() ) );
		$asked = count( $this->sent );

		Plugin::instance()->container()->get( Stripe_Events::class )->process( $id );

		$this->assertCount( $asked, $this->sent, 'A settled event asked Stripe again.' );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
	}

	public function test_failed_payment_entries_leave_the_event_retryable(): void {
		global $wpdb;

		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );

		$table = Plugin::instance()->container()->get( Ledger_Repository::class )->entries_table();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, $table ) && str_contains( $query, 'cash_provider' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		$old   = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );

		try {
			$this->process();
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( array( Provider_Event_Repository::RECEIVED ), $this->event_states() );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertTrue( Plugin::instance()->container()->get( Ledger_Repository::class )->has_incomplete_header() );

		$events = Plugin::instance()->container()->get( Stripe_Events::class );
		$events->reconcile();
		$events->reconcile();

		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
	}

	public function test_terminal_invoice_with_unsettled_order_is_repaired(): void {
		global $wpdb;

		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$table = Plugin::instance()->container()->get( Order_Repository::class )->table_name();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'UPDATE' ) && str_contains( $query, $table ) && str_contains( $query, 'open_campaign_id' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old   = $wpdb->suppress_errors( true );

		try {
			$this->process();
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( array( Provider_Event_Repository::RECEIVED ), $this->event_states() );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ) );

		$events = Plugin::instance()->container()->get( Stripe_Events::class );
		$events->reconcile();
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
	}

	public function test_payment_worker_waits_for_an_independent_invoice_projection_lock(): void {
		global $wpdb;

		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$id = Plugin::instance()->container()->get( Invoice_Repository::class )->id_for_provider( $sold['invoice'] );
		$this->assertGreaterThan( 0, $id );
		$lock  = 'aggr_invoice_' . get_current_blog_id() . '_' . $id;
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( 1, (int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			$this->process();
			$this->assertSame( array( Provider_Event_Repository::RECEIVED ), $this->event_states() );
			$this->assertSame( 0, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		Plugin::instance()->container()->get( Stripe_Events::class )->reconcile();
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
	}

	public function test_provider_currency_mismatch_cannot_release_a_campaign(): void {
		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
				'currency'    => 'eur',
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();
		$this->assertSame( array( Provider_Event_Repository::RECEIVED ), $this->event_states() );
		$this->assertSame( 0, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ) );
	}

	public function test_a_redelivered_event_is_stored_and_posted_once(): void {
		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);

		$this->assertSame( 200, $this->deliver( 'invoice.paid', $sold['invoice'], null, Fake_Stripe_Keys::signing_secret(), 'evt_same' )->get_status() );
		$this->assertSame( 200, $this->deliver( 'invoice.paid', $sold['invoice'], null, Fake_Stripe_Keys::signing_secret(), 'evt_same' )->get_status() );
		$this->assertCount( 1, $this->event_states() );

		// And two different events about one payment still post it once.
		$this->deliver( 'invoice.payment_succeeded', $sold['invoice'] );
		$this->process();

		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
	}

	public function test_the_invoice_as_it_is_now_decides_not_the_event(): void {
		$sold = $this->invoiced();

		// A stale "voided" arrives after the invoice was in fact paid.
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.voided', $sold['invoice'] );
		$this->process();

		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
	}

	public function test_an_invoice_voided_in_stripe_closes_its_order_and_reverses_the_posting(): void {
		$sold = $this->invoiced();
		$this->assertSame( 45000, $this->balance( Ledger_Account::RECEIVABLE ) );

		$this->set( $sold['invoice'], array( 'status' => 'void' ) );
		$this->deliver( 'invoice.voided', $sold['invoice'] );
		$this->process();

		$this->assertNull( Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $sold['campaign'] ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ), 'A voided invoice released its campaign.' );
	}

	public function test_another_sites_or_unknown_objects_and_other_types_are_ignored(): void {
		$sold = $this->invoiced();

		$this->deliver( 'invoice.paid', 'in_not_ours' );
		$this->deliver( 'customer.updated', 'cus_1' );
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
				'metadata'    => array( 'aggr_site' => 'elsewhere' ),
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();

		$this->assertSame( array_fill( 0, 3, Provider_Event_Repository::IGNORED ), $this->event_states() );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ), 'Another site\'s payment released this campaign.' );
	}

	public function test_a_payment_that_arrives_before_the_invoice_was_recorded_as_issued_is_kept(): void {
		global $wpdb;

		$sold     = $this->invoiced();
		$invoices = Plugin::instance()->container()->get( Invoice_Repository::class );
		$local    = $invoices->id_for_provider( $sold['invoice'] );

		// The issuing worker's answer was lost: Stripe has it, the row does not.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Rewinding the row to before it was recorded as issued.
		$wpdb->update( $invoices->table_name(), array( 'state' => Invoice_Repository::PENDING ), array( 'id' => $local ) );
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);

		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();
		$this->assertSame( array( Provider_Event_Repository::RECEIVED ), $this->event_states(), 'The payment was settled before the invoice it pays was recorded.' );

		// The worker catches up, the event is retried, the payment lands.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bringing the retry due.
		$wpdb->update( $invoices->table_name(), array( 'state' => Invoice_Repository::OPEN ), array( 'id' => $local ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bringing the retry due.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_attempt_at = %s', Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name(), gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		$this->process();

		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
	}

	public function test_stripe_unreachable_while_processing_retries_then_gives_up_loudly(): void {
		global $wpdb;

		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->failing = array( 'invoices/' . $sold['invoice'] => 503 );

		$table = Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name();

		for ( $attempt = 1; $attempt <= Stripe_Events::MAX_ATTEMPTS; $attempt++ ) {
			$this->process();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bringing the retry due.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_attempt_at = %s', $table, gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		}

		$this->assertSame( array( Provider_Event_Repository::FAILED ), $this->event_states() );
		$this->assertContains( 'billing.stripe_event_failed', $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i WHERE object_type = %s', ( new Audit_Repository() )->table_name(), 'plugin' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion.
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $sold['campaign'] ) );
	}

	public function test_old_payloads_are_emptied_and_the_rows_kept(): void {
		global $wpdb;

		$this->invoiced();
		$this->deliver( 'customer.updated', 'cus_1' );
		$this->process();

		$table = Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ageing the row.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET received_at = %s', $table, gmdate( 'Y-m-d H:i:s', time() - ( Stripe_Events::PAYLOAD_DAYS + 1 ) * DAY_IN_SECONDS ) ) );
		$this->process();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the inbox.
		$this->assertSame( array( '0' ), $wpdb->get_col( $wpdb->prepare( 'SELECT LENGTH(payload) FROM %i', $table ) ) );
	}

	public function test_an_uncollectible_invoice_is_written_off_and_reversed_exactly_if_paid_after_all(): void {
		$sold = $this->invoiced();

		$this->set( $sold['invoice'], array( 'status' => 'uncollectible' ) );
		$this->deliver( 'invoice.marked_uncollectible', $sold['invoice'] );
		$this->process();

		$this->assertSame( 45000, $this->balance( Ledger_Account::WRITE_OFF ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );

		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();

		$this->assertSame( 0, $this->balance( Ledger_Account::WRITE_OFF ), 'The write-off was not reversed when the invoice was paid.' );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'Paid after a write-off, and the receivable was credited twice.' );
		$this->assertSame( 45000, $this->balance( Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced() );
	}

	public function test_an_uncollectible_invoice_voided_after_all_leaves_nothing_owed_or_written_off(): void {
		$sold = $this->invoiced();

		$this->set( $sold['invoice'], array( 'status' => 'uncollectible' ) );
		$this->deliver( 'invoice.marked_uncollectible', $sold['invoice'] );
		$this->set( $sold['invoice'], array( 'status' => 'void' ) );
		$this->deliver( 'invoice.voided', $sold['invoice'] );
		$this->process();

		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::WRITE_OFF ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::BILLED ) );
	}

	public function test_reconciliation_catches_a_payment_whose_event_never_arrived(): void {
		$sold  = $this->invoiced();
		$other = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);

		Plugin::instance()->container()->get( Stripe_Events::class )->reconcile();

		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $other['campaign'] ), 'An unpaid invoice was changed by reconciliation.' );

		$outcome = get_option( Stripe_Events::RECONCILED_OPTION );
		$this->assertSame( 2, $outcome['checked'] );
		$this->assertSame( 1, $outcome['corrected'] );
		$this->assertContains( 'billing.reconciled', $this->invoice_events() );

		// Stripe unreachable: counted, nothing changed.
		$this->failing = array( 'invoices/' . $other['invoice'] => 503 );
		Plugin::instance()->container()->get( Stripe_Events::class )->reconcile();
		$this->assertSame( 1, get_option( Stripe_Events::RECONCILED_OPTION )['failed'] );
	}

	public function test_failed_events_can_be_retried_by_someone_who_manages_billing(): void {
		global $wpdb;

		$sold = $this->invoiced();
		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );

		$table = Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An event already given up on.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s', $table, Provider_Event_Repository::FAILED ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$request = new WP_REST_Request( 'POST', '/aggr/v1/settings/billing/stripe/events/retry' );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		// The workflow refuses on its own, whatever adapter calls it.
		$this->assertSame( 'aggr_forbidden', Plugin::instance()->container()->get( Stripe_Events::class )->retry_failed()->get_error_code() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 'retried' => 1 ), rest_do_request( $request )->get_data() );
		$this->process();

		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
	}

	public function test_billing_health_names_what_needs_attention(): void {
		global $wpdb;

		$health = Plugin::instance()->container()->get( \Aggressive\Ads\Install\Billing_Health::class );

		// Connected, nothing failing, reconciled: good.
		Plugin::instance()->container()->get( Stripe_Events::class )->reconcile();
		$this->assertSame( 'good', $health->run_test()['status'] );

		// The site's security keys changed: the saved keys no longer open, and it says so.
		add_filter( 'salt', $rotated = static fn (): string => 'rotated salt' );
		$lost = $health->run_test();
		remove_filter( 'salt', $rotated );
		$this->assertSame( 'critical', $lost['status'] );
		$this->assertSame( 'The saved Stripe keys need to be entered again', $lost['label'] );

		// Signing secret gone: recommended.
		$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );
		$credentials->forget( Stripe_Credentials::WEBHOOK_SECRET );
		$this->assertSame( 'recommended', $health->run_test()['status'] );
		$credentials->store( Stripe_Credentials::WEBHOOK_SECRET, Fake_Stripe_Keys::signing_secret() );

		// An event given up on: critical.
		$this->deliver( 'customer.updated', 'cus_1' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- An event given up on.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s', Plugin::instance()->container()->get( Provider_Event_Repository::class )->table_name(), Provider_Event_Repository::FAILED ) );
		$result = $health->run_test();
		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringNotContainsString( 'whsec_', $result['description'] );

		// Billing off: nothing to report.
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = false;
		update_option( Settings::OPTION, $settings );
		$this->assertSame( 'good', $health->run_test()['status'] );
	}

	public function test_a_payment_that_lands_before_the_order_was_moved_to_invoiced_releases_the_campaign(): void {
		global $wpdb;

		$sold   = $this->invoiced();
		$orders = Plugin::instance()->container()->get( Order_Repository::class );
		$order  = $orders->open_for_campaign( $sold['campaign'] );

		// Recorded as issued, but the worker had not moved the order on yet,
		// nor posted the finalisation.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The moment between the two writes.
		$wpdb->update( $orders->table_name(), array( 'state' => Order_Repository::OPEN ), array( 'id' => $order['id'] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The moment between the two writes.
		$wpdb->query( $wpdb->prepare( 'DELETE e, t FROM %i e JOIN %i t ON t.id = e.transaction_id', Plugin::instance()->container()->get( Ledger_Repository::class )->entries_table(), Plugin::instance()->container()->get( Ledger_Repository::class )->transactions_table() ) );

		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );
		$this->process();

		$this->assertSame( Order_Repository::PAID, $orders->find( $order['id'] )['state'], 'The payment left the order open, so the campaign stays held.' );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $sold['campaign'] ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'The payment credited a receivable that was never debited.' );
	}

	public function test_reconciliation_carries_on_where_it_stopped_so_no_invoice_is_starved(): void {
		// Two that stay unpaid ahead of one paid without its event arriving.
		$first  = $this->invoiced();
		$second = $this->invoiced();
		$paid   = $this->invoiced();
		$this->set(
			$paid['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);

		$events = Plugin::instance()->container()->get( Stripe_Events::class );

		// One invoice read a run: the third run reaches the paid one.
		$events->reconcile( 1 );
		$events->reconcile( 1 );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $paid['campaign'] ) );
		$events->reconcile( 1 );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $paid['campaign'] ), 'Each run re-read the oldest invoices instead of carrying on.' );

		// Past the end it starts again from the beginning.
		$this->set(
			$first['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
			)
		);
		$events->reconcile( 1 );
		$this->assertSame( Post_Statuses::LIVE, get_post_status( $first['campaign'] ), 'Reconciliation stopped at the end instead of wrapping round.' );
		$this->assertSame( Post_Statuses::APPROVED, get_post_status( $second['campaign'] ) );
	}

	public function test_a_write_off_never_credits_a_receivable_that_was_never_debited(): void {
		global $wpdb;

		$sold   = $this->invoiced();
		$ledger = Plugin::instance()->container()->get( Ledger_Repository::class );

		// The issuing worker stopped after recording the invoice, before posting it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The moment between the two writes.
		$wpdb->query( $wpdb->prepare( 'DELETE e, t FROM %i e JOIN %i t ON t.id = e.transaction_id', $ledger->entries_table(), $ledger->transactions_table() ) );

		$this->set( $sold['invoice'], array( 'status' => 'uncollectible' ) );
		$this->deliver( 'invoice.marked_uncollectible', $sold['invoice'] );
		$this->process();

		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'The write-off left a credit on the receivable.' );
		$this->assertSame( 45000, $this->balance( Ledger_Account::WRITE_OFF ) );
	}

	public function test_a_newly_connected_site_is_not_warned_about_a_reconciliation_still_to_come(): void {
		$health = Plugin::instance()->container()->get( \Aggressive\Ads\Install\Billing_Health::class );

		// Just connected: never reconciled, the first run scheduled for later.
		delete_option( Stripe_Events::RECONCILED_OPTION );
		wp_clear_scheduled_hook( Stripe_Events::RECONCILE_HOOK );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Stripe_Events::RECONCILE_HOOK );
		$this->assertSame( 'good', $health->run_test()['status'], 'A site was warned about a check that has not had its first chance to run.' );

		// The first run is more than a day late: cron is not running.
		wp_clear_scheduled_hook( Stripe_Events::RECONCILE_HOOK );
		wp_schedule_event( time() - 2 * DAY_IN_SECONDS, 'daily', Stripe_Events::RECONCILE_HOOK );
		$this->assertSame( 'Billing reconciliation has not run recently', $health->run_test()['label'] );

		// It ran, but three days ago.
		update_option( Stripe_Events::RECONCILED_OPTION, array( 'at' => time() - 3 * DAY_IN_SECONDS ), false );
		$this->assertSame( 'Billing reconciliation has not run recently', $health->run_test()['label'] );

		// It ran today.
		update_option( Stripe_Events::RECONCILED_OPTION, array( 'at' => time() - HOUR_IN_SECONDS ), false );
		$this->assertSame( 'good', $health->run_test()['status'] );
	}

	/**
	 * Audit events for invoices.
	 *
	 * @return array<int, string>
	 */
	private function invoice_events(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit table.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i WHERE object_type = %s ORDER BY id', ( new Audit_Repository() )->table_name(), 'invoice' ) );
	}
}
