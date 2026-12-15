<?php
/**
 * Staff writing off an unpaid invoice from the Billing screen.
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
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Stripe_Events;
use Aggressive\Ads\Workflow\Write_Offs;
use WP_REST_Request;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;

/**
 * Only those who manage billing write off; only an open invoice; Stripe is
 * told first and once, and what it answers is posted exactly as the
 * dashboard's mark would be; a refusal posts nothing; the webhook that follows
 * changes nothing; and a payment afterwards still reverses the write-off.
 */
final class WriteOffsTest extends WP_UnitTestCase {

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
	 * A campaign approved and invoiced in Stripe, unpaid.
	 *
	 * @return array{invoice: string, id: int}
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

		$container = Plugin::instance()->container();
		$container->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );
		$container->get( Invoices::class )->run();

		$order   = $container->get( Order_Repository::class )->open_for_campaign( $campaign );
		$invoice = $container->get( Invoice_Repository::class )->for_order( $order['id'] );

		return array(
			'invoice' => (string) $invoice['provider_invoice'],
			'id'      => (int) $invoice['id'],
		);
	}

	/**
	 * Asks for a write-off as the Billing screen would.
	 *
	 * @param int    $invoice Local invoice.
	 * @param string $reason  Why.
	 */
	private function ask( int $invoice, string $reason = 'Advertiser closed; no reply in 60 days.' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/aggr/v1/billing/invoices/' . $invoice . '/write-off' );
		$request->set_body_params( array( 'reason' => $reason ) );

		return rest_do_request( $request );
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
				'id'   => 'evt_wo' . ( ++$this->delivered ),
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
		rest_do_request( $request );

		wp_set_current_user( $user );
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
	 * The local invoice's state.
	 *
	 * @param int $id Local invoice.
	 */
	private function state( int $id ): string {
		return (string) Plugin::instance()->container()->get( Invoice_Repository::class )->find( $id )['state'];
	}

	/**
	 * Audit events on an invoice.
	 *
	 * @param int $id Local invoice.
	 * @return list<string>
	 */
	private function audited( int $id ): array {
		return array_column( ( new Audit_Repository() )->for_object( 'invoice', $id, $this->org_id ), 'event' );
	}

	public function test_an_open_invoice_is_marked_in_stripe_once_and_written_off(): void {
		$sold = $this->invoiced();

		$first = $this->ask( $sold['id'] );
		$this->assertSame( 200, $first->get_status(), (string) wp_json_encode( $first->get_data() ) );
		$this->assertSame( array( 'state' => Invoice_Repository::UNCOLLECTIBLE ), $first->get_data() );

		$sent = $this->sent_to( 'POST', 'invoices/' . $sold['invoice'] . '/mark_uncollectible' );
		$this->assertCount( 1, $sent );
		$this->assertStringStartsWith( 'aggr-uc-', $sent[0]['key'], 'A retry must not mark it twice.' );

		$this->assertSame( Invoice_Repository::UNCOLLECTIBLE, $this->state( $sold['id'] ) );
		$this->assertSame( 45000, $this->balance( Ledger_Account::WRITE_OFF ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ), 'What was owed is no longer receivable.' );
		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced() );

		$staff = array_values( array_filter( ( new Audit_Repository() )->for_object( 'invoice', $sold['id'], $this->org_id ), static fn ( array $row ): bool => 'invoice.written_off' === $row['event'] ) );
		$this->assertCount( 1, $staff );
		$this->assertSame( get_current_user_id(), $staff[0]['actor_user_id'], 'The write-off names who did it.' );

		// Stripe's own event for the mark arrives afterwards and changes nothing.
		$this->deliver( 'invoice.marked_uncollectible', $sold['invoice'] );
		$this->assertSame( 45000, $this->balance( Ledger_Account::WRITE_OFF ), 'The webhook wrote it off a second time.' );
		$this->assertSame( 1, count( array_keys( $this->audited( $sold['id'] ), 'invoice.uncollectible', true ) ) );
	}

	public function test_a_payment_after_a_write_off_reverses_it_first(): void {
		$sold = $this->invoiced();

		$this->assertSame( 200, $this->ask( $sold['id'] )->get_status() );

		$this->set(
			$sold['invoice'],
			array(
				'status'      => 'paid',
				'amount_paid' => 45000,
				'charge'      => 'ch_late',
			)
		);
		$this->deliver( 'invoice.paid', $sold['invoice'] );

		$this->assertSame( Invoice_Repository::PAID, $this->state( $sold['id'] ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::WRITE_OFF ), 'The write-off was not reversed when the invoice was paid.' );
		$this->assertSame( 0, $this->balance( Ledger_Account::RECEIVABLE ) );
		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced() );
	}

	public function test_only_an_open_invoice_with_a_reason_is_written_off(): void {
		$sold     = $this->invoiced();
		$invoices = Plugin::instance()->container()->get( Invoice_Repository::class );

		$this->assertSame( 400, $this->ask( $sold['id'], '' )->get_status(), 'A reason is required.' );
		$this->assertSame( 400, Plugin::instance()->container()->get( Write_Offs::class )->mark_uncollectible( $sold['id'], '   ' )->get_error_data()['status'], 'Blank is not a reason.' );
		$this->assertSame( 404, $this->ask( $sold['id'] + 999 )->get_status() );

		$invoices->record_paid( $sold['id'], 45000 );

		$paid = $this->ask( $sold['id'] );
		$this->assertSame( 409, $paid->get_status() );
		$this->assertSame( 'aggr_invoice_not_open', $paid->get_data()['code'] );
		$this->assertSame( array(), $this->sent_to( 'POST', 'invoices/' . $sold['invoice'] . '/mark_uncollectible' ), 'Nothing was asked of Stripe.' );
		$this->assertSame( 0, $this->balance( Ledger_Account::WRITE_OFF ) );
	}

	public function test_only_those_who_manage_billing_write_off(): void {
		$sold = $this->invoiced();

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );

		$this->assertSame( 403, $this->ask( $sold['id'] )->get_status() );
		$this->assertSame( 'aggr_forbidden', Plugin::instance()->container()->get( Write_Offs::class )->mark_uncollectible( $sold['id'], 'Because.' )->get_error_code() );
		$this->assertSame( array(), $this->sent_to( 'POST', 'invoices/' . $sold['invoice'] . '/mark_uncollectible' ) );
		$this->assertSame( Invoice_Repository::OPEN, $this->state( $sold['id'] ) );
	}

	public function test_a_refusal_or_timeout_from_stripe_posts_nothing(): void {
		$sold = $this->invoiced();
		$path = 'invoices/' . $sold['invoice'] . '/mark_uncollectible';

		foreach ( array( 400, 0 ) as $failure ) {
			$this->failing[ $path ] = $failure;

			$this->assertSame( 502, $this->ask( $sold['id'] )->get_status() );
			$this->assertSame( Invoice_Repository::OPEN, $this->state( $sold['id'] ) );
			$this->assertSame( 0, $this->balance( Ledger_Account::WRITE_OFF ) );
		}

		$this->assertContains( 'invoice.write_off_failed', $this->audited( $sold['id'] ) );
		$this->assertNotContains( 'invoice.written_off', $this->audited( $sold['id'] ) );
	}

	public function test_another_sites_invoice_is_not_written_off_here(): void {
		$sold = $this->invoiced();

		$this->set( $sold['invoice'], array( 'metadata' => array( 'aggr_site' => 'another-site' ) ) );

		$this->assertSame( 404, $this->ask( $sold['id'] )->get_status() );
		$this->assertSame( Invoice_Repository::OPEN, $this->state( $sold['id'] ) );
		$this->assertSame( 0, $this->balance( Ledger_Account::WRITE_OFF ) );
	}
}
