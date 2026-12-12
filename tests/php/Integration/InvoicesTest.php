<?php
/**
 * Issuing invoices in Stripe.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Domain\Ledger_Account;
use Aggressive\Ads\Domain\Settings_Schema;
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
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Accounts;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Orders;
use WP_UnitTestCase;

/**
 * Approval queues an invoice and a worker issues it: customer, draft, line,
 * finalise, email. Stripe is simulated with state, so a resumed run can be
 * shown not to create anything twice.
 */
final class InvoicesTest extends WP_UnitTestCase {

	/**
	 * Requests that reached the simulated Stripe: method, path, body, idempotency key.
	 *
	 * @var list<array{method: string, path: string, body: array<string, mixed>, key: string}>
	 */
	private array $sent = array();

	/**
	 * Stripe's objects, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $objects = array();

	/**
	 * Paths that fail, with the HTTP status they fail with; 0 for a timeout.
	 *
	 * @var array<string, int>
	 */
	private array $failing = array();

	/**
	 * Organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/** Tables, billing on, a connected Stripe and an organization with an owner. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container = Plugin::instance()->container();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
		$container->get( Ledger_Repository::class )->install_tables();

		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );

		$container->get( Stripe_Credentials::class )->store( Stripe_Credentials::SECRET_KEY, 'sk_test_51AbCdEfGhIjKlMnOpQrStUvWx4242' );

		$owner        = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_email' => 'billing@apex.example',
			)
		);
		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Apex Analytics',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $owner );

		add_filter( 'pre_http_request', array( $this, 'stripe' ), 10, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/** Stripe, billing and keys gone. */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Settings::OPTION );
		delete_option( Stripe_Credentials::OPTION );
		wp_clear_scheduled_hook( Invoices::HOOK );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * The simulated Stripe: customers, invoices with a lifecycle, invoice items.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Request URL.
	 * @return mixed
	 */
	public function stripe( mixed $pre, array $args, string $url ): mixed {
		if ( ! str_starts_with( $url, Stripe_Client::BASE_URL ) ) {
			return $pre;
		}

		$path   = (string) wp_parse_url( substr( $url, strlen( Stripe_Client::BASE_URL ) ), PHP_URL_PATH );
		$method = (string) $args['method'];
		$body   = array();

		parse_str( (string) $args['body'], $body );

		$this->sent[] = array(
			'method' => $method,
			'path'   => $path,
			'body'   => $body,
			'key'    => (string) ( $args['headers']['Idempotency-Key'] ?? '' ),
		);

		if ( isset( $this->failing[ $path ] ) ) {
			return 0 === $this->failing[ $path ]
				? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
				: $this->answer( $this->failing[ $path ], array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		$parts = explode( '/', $path );

		return match ( true ) {
			'POST' === $method && 'customers' === $path    => $this->answer( 200, $this->create( 'cus', $body ) ),
			'POST' === $method && 'invoiceitems' === $path => $this->answer( 200, $this->create( 'ii', $body ) ),
			'POST' === $method && 'invoices' === $path     => $this->answer( 200, $this->create( 'in', $body + array( 'status' => 'draft' ) ) ),
			'GET' === $method && 2 === count( $parts )     => isset( $this->objects[ $parts[1] ] )
				? $this->answer( 200, $this->objects[ $parts[1] ] )
				: $this->answer(
					404, array(
						'error' => array(
							'type' => 'invalid_request_error',
							'code' => 'resource_missing',
						),
					)
				),
			'DELETE' === $method                           => $this->delete( $parts[1] ),
			'finalize' === ( $parts[2] ?? '' )             => $this->finalize( $parts[1] ),
			'void' === ( $parts[2] ?? '' )                 => $this->answer( 200, $this->set( $parts[1], array( 'status' => 'void' ) ) ),
			'send' === ( $parts[2] ?? '' )                 => $this->answer( 200, $this->objects[ $parts[1] ] ),
			default                                        => $this->answer( 404, array( 'error' => array( 'type' => 'invalid_request_error' ) ) ),
		};
	}

	/**
	 * Creates a Stripe object.
	 *
	 * @param string               $prefix Id prefix.
	 * @param array<string, mixed> $fields Its fields.
	 * @return array<string, mixed>
	 */
	private function create( string $prefix, array $fields ): array {
		$id = $prefix . '_' . ( count( $this->objects ) + 1 );

		$this->objects[ $id ] = array( 'id' => $id ) + $fields;

		return $this->objects[ $id ];
	}

	/**
	 * Updates a Stripe object.
	 *
	 * @param string               $id     Object.
	 * @param array<string, mixed> $fields Changed fields.
	 * @return array<string, mixed>
	 */
	private function set( string $id, array $fields ): array {
		$this->objects[ $id ] = $fields + $this->objects[ $id ];

		return $this->objects[ $id ];
	}

	/**
	 * Removes a Stripe object.
	 *
	 * @param string $id Object.
	 * @return array<string, mixed>
	 */
	private function drop( string $id ): array {
		unset( $this->objects[ $id ] );

		return array( 'id' => $id );
	}

	/**
	 * Deletes an invoice, as Stripe does: drafts only.
	 *
	 * @param string $id Invoice.
	 * @return array<string, mixed>
	 */
	private function delete( string $id ): array {
		if ( 'draft' !== ( $this->objects[ $id ]['status'] ?? '' ) ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		return $this->answer( 200, array( 'deleted' => true ) + $this->drop( $id ) );
	}

	/**
	 * Finalises a draft, as Stripe does: once.
	 *
	 * @param string $id Invoice.
	 * @return array<string, mixed>
	 */
	private function finalize( string $id ): array {
		if ( 'draft' !== $this->objects[ $id ]['status'] ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		$amount = 0;

		foreach ( $this->objects as $object ) {
			if ( ( $object['invoice'] ?? '' ) === $id ) {
				$amount += (int) $object['amount'];
			}
		}

		return $this->answer(
			200,
			$this->set(
				$id,
				array(
					'status'             => 'open',
					'number'             => 'APEX-' . $id,
					'hosted_invoice_url' => 'https://invoice.stripe.com/i/' . $id,
					'amount_due'         => $amount,
					'due_date'           => time() + DAY_IN_SECONDS,
				)
			)
		);
	}

	/**
	 * A simulated HTTP response.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Body.
	 * @return array<string, mixed>
	 */
	private function answer( int $status, array $body ): array {
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * A priced campaign in review, approved through the real listener.
	 *
	 * @param int    $amount   Minor units.
	 * @param string $currency ISO 4217.
	 */
	private function approved( int $amount = 45000, string $currency = 'USD' ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => Post_Statuses::SCHEDULED,
				'post_title'  => 'Spring sale',
			)
		);

		update_post_meta( $id, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $id, Campaign_Repository::META_BUDGET_CENTS, $amount );
		update_post_meta( $id, Campaign_Repository::META_CURRENCY, $currency );
		update_post_meta( $id, Campaign_Repository::META_START_TS, time() + WEEK_IN_SECONDS );
		update_post_meta( $id, Campaign_Repository::META_END_TS, time() + 2 * WEEK_IN_SECONDS );

		Plugin::instance()->container()->get( Commercial_Eligibility::class )->on_transition( $id, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

		return $id;
	}

	/**
	 * A campaign's invoice row.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array<string, mixed>
	 */
	private function invoice( int $campaign_id ): array {
		$order = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign_id );
		$this->assertNotNull( $order );

		return (array) Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] );
	}

	/** Runs the worker. */
	private function run_worker(): void {
		Plugin::instance()->container()->get( Invoices::class )->run();
	}

	/**
	 * Requests sent to a path.
	 *
	 * @param string $method Method.
	 * @param string $path   Path.
	 * @return list<array{method: string, path: string, body: array<string, mixed>, key: string}>
	 */
	private function sent_to( string $method, string $path ): array {
		return array_values( array_filter( $this->sent, static fn ( array $sent ): bool => $method === $sent['method'] && $path === $sent['path'] ) );
	}

	/** The organization's receivable balance in USD. */
	private function receivable(): int {
		return Plugin::instance()->container()->get( Ledger_Repository::class )->balance( $this->org_id, 'USD', Ledger_Account::RECEIVABLE );
	}

	public function test_the_table_has_its_definition_and_a_migration(): void {
		global $wpdb;

		$table = Plugin::instance()->container()->get( Invoice_Repository::class )->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$columns = \Aggressive\Ads\Install\Billing_Schema::invoices_columns();

		sort( $live );
		sort( $columns );
		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion; the unique keys are what stop a second invoice.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		$this->assertSame( \Aggressive\Ads\Install\Billing_Schema::invoices_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );

		$this->assertArrayHasKey( 41, \Aggressive\Ads\Install\Migration_Map::steps( Plugin::instance()->container() ) );
	}

	public function test_approval_queues_the_invoice_without_waiting_on_stripe(): void {
		$campaign = $this->approved();

		$this->assertSame( array(), $this->sent, 'Approval called Stripe in the reviewer\'s request.' );
		$this->assertSame( Invoice_Repository::PENDING, $this->invoice( $campaign )['state'] );
		$this->assertNotFalse( wp_next_scheduled( Invoices::HOOK ), 'The worker was not asked to run.' );
	}

	public function test_the_worker_issues_and_emails_a_prepay_invoice(): void {
		$campaign = $this->approved();

		$this->run_worker();

		$invoice = $this->invoice( $campaign );

		$this->assertSame( Invoice_Repository::OPEN, $invoice['state'] );
		$this->assertSame( 'https://invoice.stripe.com/i/' . $invoice['provider_invoice'], $invoice['hosted_url'] );
		$this->assertSame( 45000, $invoice['amount_due_minor'] );
		$this->assertGreaterThan( 0, $invoice['emailed_at'] );
		$this->assertSame( Order_Repository::INVOICED, Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign )['state'] );
		$this->assertSame( 45000, $this->receivable(), 'The issued invoice was not posted to the ledger.' );

		// What Stripe was asked for.
		$customer = $this->sent_to( 'POST', 'customers' )[0]['body'];
		$this->assertSame( 'Apex Analytics', $customer['name'] );
		$this->assertSame( 'billing@apex.example', $customer['email'] );
		$this->assertSame( (string) $this->org_id, $customer['metadata']['aggr_org_id'] );

		$draft = $this->sent_to( 'POST', 'invoices' )[0]['body'];
		$this->assertSame( 'send_invoice', $draft['collection_method'] );
		$this->assertSame( '1', $draft['days_until_due'] );
		$this->assertSame( 'usd', $draft['currency'] );
		$this->assertSame( (string) $campaign, $draft['metadata']['aggr_campaign_id'] );

		$item = $this->sent_to( 'POST', 'invoiceitems' )[0]['body'];
		$this->assertSame( '45000', $item['amount'] );
		$this->assertSame( $invoice['provider_invoice'], $item['invoice'] );

		// Every write carries its own idempotency key, scoped to this site.
		$keys = array_column( array_filter( $this->sent, static fn ( array $sent ): bool => 'POST' === $sent['method'] ), 'key' );
		$this->assertCount( count( $keys ), array_unique( $keys ) );
		$this->assertStringStartsWith( 'aggr-' . Invoices::site_key() . '-', $keys[0] );

		// Paid on prepay terms only by payment: issuing is not paying.
		$this->assertSame( 'held', Plugin::instance()->container()->get( Commercial_Eligibility::class )->standing( $campaign )['state'] );
		$this->assertContains( 'invoice.issued', $this->events() );
	}

	public function test_invoice_terms_set_the_due_date_and_one_customer_serves_every_campaign(): void {
		Plugin::instance()->container()->get( Commercial_Accounts::class )->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 );

		$this->approved();
		$this->approved( 1000 );
		$this->run_worker();

		$this->assertCount( 1, $this->sent_to( 'POST', 'customers' ), 'A second Stripe customer was created for the same organization.' );
		$this->assertSame( '30', $this->sent_to( 'POST', 'invoices' )[0]['body']['days_until_due'] );
	}

	public function test_an_interrupted_issue_resumes_without_duplicating_anything(): void {
		global $wpdb;

		$campaign = $this->approved();

		// Stripe falls over between adding the line and finalising.
		$this->failing = array( 'invoices/in_2/finalize' => 503 );
		$this->run_worker();

		$invoice = $this->invoice( $campaign );
		$this->assertSame( Invoice_Repository::PENDING, $invoice['state'] );
		$this->assertSame( 'aggr_stripe_unavailable', $invoice['last_error_code'] );
		$this->assertSame( 1, $invoice['attempts'] );
		$this->assertEqualsWithDelta( time() + 5 * MINUTE_IN_SECONDS, $invoice['next_attempt_at'], 5 );
		$this->assertSame( 0, $this->receivable() );
		$this->assertContains( 'invoice.issue_failed', $this->events() );

		// Not due yet: nothing is retried early.
		$sent = count( $this->sent );
		$this->run_worker();
		$this->assertCount( $sent, $this->sent );

		// Due, and Stripe is back: only the finalise is retried.
		$this->failing = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Moving the retry into the past.
		$wpdb->update( Plugin::instance()->container()->get( Invoice_Repository::class )->table_name(), array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'id' => $invoice['id'] ) );
		$this->run_worker();

		$this->assertSame( Invoice_Repository::OPEN, $this->invoice( $campaign )['state'] );
		$this->assertCount( 1, $this->sent_to( 'POST', 'invoices' ), 'A second draft was created on resume.' );
		$this->assertCount( 1, $this->sent_to( 'POST', 'invoiceitems' ), 'The line was added twice on resume.' );
		$this->assertSame( 45000, $this->receivable() );
	}

	public function test_a_finalise_whose_answer_was_lost_is_found_finalised(): void {
		$campaign = $this->approved();

		// The first finalise reached Stripe, but its answer never came back.
		$this->failing = array( 'invoices/in_2/finalize' => 503 );
		$this->run_worker();
		$this->failing = array();
		$this->finalize( 'in_2' );

		$invoice = $this->invoice( $campaign );
		Plugin::instance()->container()->get( Invoices::class )->issue( $invoice['id'] );

		$this->assertSame( Invoice_Repository::OPEN, $this->invoice( $campaign )['state'] );
		$this->assertSame( 45000, $this->receivable() );
	}

	public function test_an_order_voided_before_it_was_issued_is_cancelled_with_its_draft(): void {
		$campaign = $this->approved();
		$order    = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign );

		// A draft exists, then the campaign is re-approved free.
		$this->failing = array( 'invoices/in_2/finalize' => 503 );
		$this->run_worker();
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 0 );
		Plugin::instance()->container()->get( Orders::class )->record_sale( $campaign );
		$this->failing = array();

		$invoice = Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] );
		Plugin::instance()->container()->get( Invoices::class )->issue( $invoice['id'] );

		$this->assertSame( Invoice_Repository::CANCELLED, Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] )['state'] );
		$this->assertCount( 1, $this->sent_to( 'DELETE', 'invoices/in_2' ) );
		$this->assertCount( 0, $this->sent_to( 'POST', 'invoices/in_2/send' ), 'An invoice for nothing was emailed.' );
	}

	public function test_an_issued_invoice_is_voided_when_its_campaign_ends_without_running(): void {
		$campaign = $this->approved();
		$this->run_worker();
		$this->assertSame( 45000, $this->receivable() );

		$order = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign );
		Plugin::instance()->container()->get( Orders::class )->settle_unrun( $campaign );

		$this->assertCount( 1, $this->sent_to( 'POST', 'invoices/in_2/void' ) );
		$this->assertSame( Invoice_Repository::VOID, Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] )['state'] );
		$this->assertSame( Order_Repository::VOID, Plugin::instance()->container()->get( Order_Repository::class )->find( $order['id'] )['state'] );
		$this->assertSame( 0, $this->receivable(), 'The voided invoice is still owed in the ledger.' );

		// Stripe refusing the void leaves the order owed, and says so.
		$other = $this->approved();
		$this->run_worker();
		$this->failing = array( 'invoices/' . $this->invoice( $other )['provider_invoice'] . '/void' => 503 );
		Plugin::instance()->container()->get( Orders::class )->settle_unrun( $other );

		$this->assertSame( Order_Repository::INVOICED, Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $other )['state'] ?? '' );
		$this->assertContains( 'invoice.void_failed', $this->events() );
	}

	public function test_nothing_is_issued_while_billing_is_off_or_in_a_currency_stripe_was_not_checked_for(): void {
		$campaign = $this->approved();

		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = false;
		update_option( Settings::OPTION, $settings );
		$this->run_worker();
		$this->assertSame( array(), $this->sent );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );
		$odd = $this->approved( 1000, 'XAF' );
		$this->run_worker();

		$this->assertSame( Invoice_Repository::OPEN, $this->invoice( $campaign )['state'] );
		$this->assertSame( 'aggr_stripe_currency', $this->invoice( $odd )['last_error_code'] );
	}

	public function test_staff_see_where_the_invoice_is_and_the_advertiser_gets_the_link_to_pay(): void {
		global $wpdb;

		$campaign = $this->approved();
		$review   = Plugin::instance()->container()->get( \Aggressive\Ads\Admin\Review_Data::class );

		$this->assertSame( 'The invoice is being created in Stripe.', $review->campaign( $campaign )['payment']['invoice']['summary'] );

		$this->run_worker();
		$invoice = $this->invoice( $campaign );
		$shown   = $review->campaign( $campaign )['payment']['invoice'];

		$this->assertStringContainsString( 'APEX-' . $invoice['provider_invoice'], $shown['summary'] );
		$this->assertSame( $invoice['hosted_url'], $shown['url'] );

		$owner = (int) get_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, true );
		wp_set_current_user( $owner );
		Plugin::instance()->container()->get( \Aggressive\Ads\Security\Ownership::class )->flush_cache();
		$row = Plugin::instance()->container()->get( \Aggressive\Ads\Portal\View_Data::class )->campaign( $campaign );

		$this->assertSame( $invoice['hosted_url'], $row['pay']['url'] );

		// A link that is not Stripe's own page is never passed on.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A tampered row.
		$wpdb->update( Plugin::instance()->container()->get( Invoice_Repository::class )->table_name(), array( 'hosted_url' => 'https://stripe.com.attacker.example/pay' ), array( 'id' => $invoice['id'] ) );
		$this->assertNull( Plugin::instance()->container()->get( \Aggressive\Ads\Portal\View_Data::class )->campaign( $campaign )['pay'] );
	}

	/**
	 * Runs a callback the moment Stripe is asked to finalise, as another
	 * request would act while the worker waits on Stripe.
	 *
	 * @param callable(): void $then What happens meanwhile.
	 */
	private function while_finalising( callable $then ): void {
		add_filter(
			'pre_http_request',
			static function ( mixed $pre, array $args, string $url ) use ( $then ): mixed {
				if ( str_ends_with( $url, '/finalize' ) ) {
					$then();
				}

				return $pre;
			},
			5,
			3
		);
	}

	public function test_an_order_voided_while_its_invoice_is_finalised_leaves_the_ledger_square(): void {
		$campaign = $this->approved();
		$orders   = Plugin::instance()->container()->get( Order_Repository::class );
		$order    = $orders->open_for_campaign( $campaign );

		$this->while_finalising( static fn () => $orders->void_open( $order['id'] ) );
		$this->run_worker();

		$invoice = Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] );
		$this->assertSame( Invoice_Repository::VOID, $invoice['state'] );
		$this->assertCount( 1, $this->sent_to( 'POST', 'invoices/' . $invoice['provider_invoice'] . '/void' ) );
		$this->assertSame( 0, $this->receivable(), 'The void credited a receivable that was never debited.' );
		$this->assertSame( 0, Plugin::instance()->container()->get( Ledger_Repository::class )->balance( $this->org_id, 'USD', Ledger_Account::BILLED ) );
	}

	public function test_an_order_paid_while_its_invoice_is_finalised_is_not_voided(): void {
		$campaign = $this->approved();
		$orders   = Plugin::instance()->container()->get( Order_Repository::class );
		$order    = $orders->open_for_campaign( $campaign );

		// A customer balance covers it and the payment event lands first.
		$this->while_finalising( static fn () => $orders->transition( $order['id'], Order_Repository::OPEN, Order_Repository::PAID ) );
		$this->run_worker();

		$invoice = Plugin::instance()->container()->get( Invoice_Repository::class )->for_order( $order['id'] );
		$this->assertSame( Invoice_Repository::OPEN, $invoice['state'] );
		$this->assertCount( 0, $this->sent_to( 'POST', 'invoices/' . $invoice['provider_invoice'] . '/void' ), 'A paid invoice was voided.' );
		$this->assertSame( Order_Repository::PAID, $orders->find( $order['id'] )['state'] );
	}

	public function test_a_draft_finalised_before_its_cancellation_is_voided_not_left_payable(): void {
		$campaign = $this->approved();
		$order    = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign );

		// Finalised in Stripe, but its answer never came back.
		$this->failing = array( 'invoices/in_2/finalize' => 503 );
		$this->run_worker();
		$this->failing = array();
		$this->finalize( 'in_2' );

		// The order is voided; Stripe will not delete what is no longer a draft.
		Plugin::instance()->container()->get( Order_Repository::class )->void_open( $order['id'] );
		$invoices = Plugin::instance()->container()->get( Invoice_Repository::class );

		// And while Stripe refuses the void too, it stays pending to be tried again.
		$this->failing = array( 'invoices/in_2/void' => 503 );
		Plugin::instance()->container()->get( Invoices::class )->issue( $invoices->for_order( $order['id'] )['id'] );
		$this->assertSame( Invoice_Repository::PENDING, $invoices->for_order( $order['id'] )['state'], 'Marked cancelled over an invoice still payable in Stripe.' );

		$this->failing = array();
		Plugin::instance()->container()->get( Invoices::class )->issue( $invoices->for_order( $order['id'] )['id'] );

		$this->assertSame( Invoice_Repository::CANCELLED, $invoices->for_order( $order['id'] )['state'] );
		$this->assertSame( 'void', $this->objects['in_2']['status'] );
		$this->assertSame( 0, $this->receivable() );
	}

	public function test_orders_recorded_before_invoices_existed_are_invoiced(): void {
		$orders = Plugin::instance()->container()->get( Order_Repository::class );
		$ids    = array();

		foreach ( array( 1, 2 ) as $n ) {
			$campaign = (int) self::factory()->post->create( array( 'post_type' => Post_Types::CAMPAIGN ) );
			update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $this->org_id );
			update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 45000 );
			update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );

			$ids[ $n ]       = $orders->create(
				array(
					'org_id'       => $this->org_id,
					'campaign_id'  => $campaign,
					'currency'     => 'USD',
					'amount_minor' => 45000,
					'terms'        => 'prepay',
					'net_days'     => 0,
					'created_by'   => 0,
				)
			);
			$campaigns[ $n ] = $campaign;
		}

		$invoices = Plugin::instance()->container()->get( Invoice_Repository::class );

		// Approved again unchanged: queued now.
		Plugin::instance()->container()->get( Orders::class )->record_sale( $campaigns[1] );
		$this->assertSame( Invoice_Repository::PENDING, $invoices->for_order( $ids[1] )['state'] ?? '' );

		// The upgrade queues the rest.
		\Aggressive\Ads\Install\Migration_Map::steps( Plugin::instance()->container() )[41]();
		$this->assertSame( Invoice_Repository::PENDING, $invoices->for_order( $ids[2] )['state'] ?? '' );
	}

	public function test_a_customer_the_key_cannot_see_is_replaced(): void {
		Plugin::instance()->container()->get( Commercial_Account_Repository::class )->record_customer( $this->org_id, 'cus_from_the_test_account' );

		$campaign = $this->approved();
		$this->run_worker();

		$this->assertSame( Invoice_Repository::OPEN, $this->invoice( $campaign )['state'] );
		$customer = Plugin::instance()->container()->get( Commercial_Account_Repository::class )->find( $this->org_id )['provider_customer'];
		$this->assertNotSame( 'cus_from_the_test_account', $customer );
		$this->assertSame( $customer, $this->sent_to( 'POST', 'invoices' )[0]['body']['customer'] );

		// And one it can see is used as it is.
		$this->approved( 1000 );
		$this->run_worker();
		$this->assertCount( 1, $this->sent_to( 'POST', 'customers' ) );
	}

	public function test_a_retry_after_stripe_answered_uses_a_new_key_and_after_a_timeout_the_same(): void {
		global $wpdb;

		$campaign = $this->approved();
		$table    = Plugin::instance()->container()->get( Invoice_Repository::class )->table_name();
		$due      = static function () use ( $wpdb, $table ): void {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bringing the retry due.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_attempt_at = %s', $table, gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
		};

		// A timeout: Stripe may have made it, so the same key goes again.
		$this->failing = array( 'invoices' => 0 );
		$this->run_worker();
		$due();
		$this->run_worker();

		// A refusal: Stripe keeps that answer under the key, so the next is new.
		$this->failing = array( 'invoices' => 400 );
		$due();
		$this->run_worker();
		$this->failing = array();
		$due();
		$this->run_worker();

		$keys = array_column( $this->sent_to( 'POST', 'invoices' ), 'key' );

		$this->assertCount( 4, $keys );
		$this->assertSame( $keys[0], $keys[1], 'A retry after a timeout changed the key, so Stripe could create a second invoice.' );
		$this->assertSame( $keys[1], $keys[2] );
		$this->assertNotSame( $keys[2], $keys[3], 'A retry after Stripe refused reused the key, so it got the refusal back.' );
		$this->assertSame( Invoice_Repository::OPEN, $this->invoice( $campaign )['state'] );
	}

	public function test_the_site_keeps_its_id_when_its_address_changes(): void {
		$before = Invoices::site_key();

		update_option( 'home', 'https://moved.example' );
		$this->assertSame( $before, Invoices::site_key() );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $before );
	}

	/**
	 * Audit events for invoices, oldest first.
	 *
	 * @return array<int, string>
	 */
	private function events(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit table.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i WHERE object_type = %s ORDER BY id', ( new Audit_Repository() )->table_name(), 'invoice' ) );
	}
}
