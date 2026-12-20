<?php
/**
 * Codes that stand for a payment made outside the plugin.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Campaign_Code_Data;
use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Prepaid_Code;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Campaign_Edit_View_Data;
use Aggressive\Ads\Portal\Code_View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;
use Aggressive\Ads\Workflow\Campaign_Code_Manager;
use Aggressive\Ads\Workflow\Campaign_Codes;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Orders;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The publisher is paid directly, makes a code and gives it to the advertiser.
 * The campaign it is used on is never billed. The fixture package costs
 * USD 450.00.
 */
final class PrepaidCodesTest extends WP_UnitTestCase {

	use RunningCampaignFixtures;
	use \Aggressive\Ads\Tests\Simulated_Stripe;

	/**
	 * The workflow.
	 *
	 * @var Campaign_Codes
	 */
	private Campaign_Codes $codes;

	/**
	 * Persistence.
	 *
	 * @var Campaign_Code_Repository
	 */
	private Campaign_Code_Repository $rows;

	/**
	 * Campaigns.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * Someone who manages billing.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_running_campaign();

		$container       = Plugin::instance()->container();
		$this->codes     = $container->get( Campaign_Codes::class );
		$this->rows      = $container->get( Campaign_Code_Repository::class );
		$this->campaigns = $container->get( Campaign_Repository::class );
		$this->admin     = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );

		$container->get( Renewal_Repository::class )->install_table();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
		$container->get( Ledger_Repository::class )->install_tables();

		add_filter( 'pre_http_request', array( $this, 'stripe' ), 10, 3 );
		wp_set_current_user( $this->advertiser );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * A payment for the fixture package, with some facts changed.
	 *
	 * @param array<string, mixed> $over Differences.
	 * @return array<string, mixed>
	 */
	private function payment( array $over = array() ): array {
		return $over + array(
			'package_id'   => $this->package_id,
			'amount_minor' => 40000,
			'currency'     => '',
			'org_id'       => 0,
			'payment_ref'  => 'Check 1042',
			'paid_at'      => time() - self::DAY,
			'ends_at'      => time() + self::DAY,
			'note'         => '',
		);
	}

	/**
	 * Staff make a code; the advertiser is the user again afterwards.
	 *
	 * @param array<string, mixed> $over Differences from the usual payment.
	 * @return string The code as it is given out.
	 */
	private function paid( array $over = array() ): string {
		wp_set_current_user( $this->admin );
		$made = Plugin::instance()->container()->get( Campaign_Code_Manager::class )->create_prepaid( $this->payment( $over ) );
		wp_set_current_user( $this->advertiser );

		$this->assertIsArray( $made );

		return $made['code'];
	}

	/**
	 * Enters a code from an up-to-date page.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $typed       Code.
	 * @return int|WP_Error
	 */
	private function enter( int $campaign_id, string $typed ): int|WP_Error {
		return $this->codes->enter( $campaign_id, $typed, $this->campaigns->autosave_revision( $campaign_id ) );
	}

	/**
	 * Moves a campaign as someone.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $to          Status.
	 * @param int    $user        Who; the advertiser when 0.
	 * @return true|WP_Error
	 */
	private function move( int $campaign_id, string $to, int $user = 0 ): bool|WP_Error {
		wp_set_current_user( $user > 0 ? $user : $this->advertiser );
		$moved = Plugin::instance()->container()->get( Campaign_State_Machine::class )->apply( $campaign_id, $to );
		wp_set_current_user( $this->advertiser );

		return $moved;
	}

	/**
	 * Puts a submitted campaign in a later status, past the checks other tests own.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $from        Status left.
	 * @param string $to          Status reached.
	 */
	private function pass( int $campaign_id, string $from, string $to ): void {
		wp_update_post(
			array(
				'ID'          => $campaign_id,
				'post_status' => $to,
			)
		);
		do_action( 'aggr_campaign_transitioned', $campaign_id, $from, $to, array() );
	}

	/**
	 * A submitted campaign that was paid for already.
	 *
	 * @param array<string, mixed> $over Differences from the usual payment.
	 */
	private function submitted( array $over = array() ): int {
		$campaign = $this->complete_campaign( 'Paid by check' );
		$this->assertIsInt( $this->enter( $campaign, $this->paid( $over ) ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );

		return $campaign;
	}

	/**
	 * Another package on the fixture placement.
	 *
	 * @param int $price Minor units.
	 */
	private function package( int $price = 90000 ): int {
		$package = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Other package',
			)
		);

		add_post_meta( $package, Package_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $package, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $package, Package_Repository::META_PRICE_CENTS, $price );
		update_post_meta( $package, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $package, Package_Repository::META_IS_ACTIVE, 1 );

		return $package;
	}

	/**
	 * Another active organization, and its advertiser as the user.
	 *
	 * @return int The organization.
	 */
	private function switch_advertiser(): int {
		$this->advertiser = (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->org_id     = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Second Street Gallery',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );
		Plugin::instance()->container()->get( Org_Repository::class )->flush_cache();
		Plugin::instance()->container()->get( Ownership::class )->flush_cache();
		wp_set_current_user( $this->advertiser );

		return $this->org_id;
	}

	/** Turns billing on with simulated Stripe keys. */
	private function billing(): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );

		$credentials = Plugin::instance()->container()->get( Stripe_Credentials::class );
		$credentials->store( Stripe_Credentials::SECRET_KEY, Fake_Stripe_Keys::secret_key() );
		$credentials->store( Stripe_Credentials::WEBHOOK_SECRET, Fake_Stripe_Keys::signing_secret() );
	}

	/**
	 * Runs something while "was this paid for?" cannot be read.
	 *
	 * @param callable(): mixed $run   What to run.
	 * @param int               $first How many of those reads work first.
	 * @return mixed
	 */
	private function unreadable( callable $run, int $first = 0 ): mixed {
		$break = static function ( string $query ) use ( &$first ): string {
			return str_contains( $query, 'codes.kind =' ) && $first-- <= 0 ? 'SELECT broken FROM nowhere_at_all' : $query;
		};

		$GLOBALS['wpdb']->suppress_errors( true );
		add_filter( 'query', $break );
		$result = $run();
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( false );

		return $result;
	}

	/**
	 * Everything the audit log keeps about something, context included.
	 *
	 * @param string $type Object type.
	 * @param int    $id   Object id.
	 */
	private function log( string $type, int $id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The repository leaves the context out.
		return (string) wp_json_encode( $wpdb->get_results( $wpdb->prepare( 'SELECT event, message, context FROM %i WHERE object_type = %s AND object_id = %d', ( new Audit_Repository() )->table_name(), $type, $id ), ARRAY_A ) );
	}

	/**
	 * A refusal's code.
	 *
	 * @param mixed $result Result.
	 */
	private function refusal( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}

	public function test_only_billing_staff_make_one_and_it_is_shown_once(): void {
		$request = new WP_REST_Request( 'POST', '/aggr/v1/codes/prepaid' );
		$request->set_body_params(
			array(
				'package_id'   => $this->package_id,
				'amount_minor' => 40000,
				'payment_ref'  => ' Check <b>1042</b> ',
				'paid_on'      => gmdate( 'Y-m-d', time() - ( 2 * self::DAY ) ),
				'end_date'     => gmdate( 'Y-m-d', time() + ( 30 * self::DAY ) ),
				'note'         => 'Paid at the counter',
			)
		);

		foreach ( array( $this->advertiser, (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) ) as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( 403, rest_do_request( $request )->get_status() );
			$this->assertSame( 'aggr_forbidden', $this->refusal( Plugin::instance()->container()->get( Campaign_Code_Manager::class )->create_prepaid( $this->payment() ) ) );
		}

		wp_set_current_user( $this->admin );
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		[ 'id' => $id, 'code' => $code ] = $response->get_data();
		$plain                           = Prepaid_Code::normalize( $code );
		$this->assertSame( Prepaid_Code::display( $plain ), $code );

		$row = $this->rows->find( $id );
		$this->assertIsArray( $row );
		$this->assertSame(
			array( Campaign_Code_Rules::PREPAID, Prepaid_Code::masked( $plain ), 40000, 'USD', array( $this->package_id ), 1, 'Check 1042', $this->admin ),
			array( $row['kind'], $row['code'], $row['amount_minor'], $row['currency'], $row['package_ids'], $row['max_uses'], $row['payment_ref'], $row['created_by'] )
		);

		// Stored as a hash, and nowhere as itself: not the row, the list or the log.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the raw row to look for the code.
		$raw = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->rows->codes_table(), $id ), ARRAY_A );
		$this->assertSame( hash( 'sha256', $plain ), $raw['secret_hash'] );

		$log  = $this->log( 'code', $id );
		$list = (string) wp_json_encode( rest_do_request( new WP_REST_Request( 'GET', '/aggr/v1/codes' ) )->get_data() );
		$this->assertStringContainsString( 'code.prepaid_created', $log );
		$this->assertStringNotContainsString( 'Check 1042', $log, 'A reference can name a bank account.' );

		foreach ( array( (string) wp_json_encode( $raw ), $log, $list ) as $kept ) {
			$this->assertStringNotContainsString( $plain, $kept );
			$this->assertStringNotContainsString( $code, $kept );
		}

		$this->assertStringNotContainsString( $raw['secret_hash'], $list . $log );
	}

	public function test_a_payment_that_could_never_be_used_is_refused_with_its_field(): void {
		$closed = $this->package();
		update_post_meta( $closed, Package_Repository::META_IS_ACTIVE, 0 );
		$suspended = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $suspended, Org_Repository::META_ORG_STATE, Org_Repository::STATE_SUSPENDED );
		wp_set_current_user( $this->admin );

		foreach ( array(
			array( array( 'package_id' => 999999 ), 'amount_minor' ),
			array( array( 'package_id' => $this->placement_id ), 'amount_minor' ),
			array( array( 'package_id' => $closed ), 'package_id' ),
			array( array( 'org_id' => $suspended ), 'org_id' ),
			array( array( 'org_id' => $this->package_id ), 'org_id' ),
			array( array( 'payment_ref' => ' <i></i> ' ), 'payment_ref' ),
			array( array( 'paid_at' => time() + self::DAY ), 'paid_on' ),
			array( array( 'ends_at' => time() - 1 ), 'end_date' ),
		) as [ $over, $field ] ) {
			$refused = Plugin::instance()->container()->get( Campaign_Code_Manager::class )->create_prepaid( $this->payment( $over ) );
			$this->assertInstanceOf( WP_Error::class, $refused, (string) wp_json_encode( $over ) );
			$this->assertSame( $field, $refused->get_error_data()['field'], (string) wp_json_encode( $over ) );
		}

		$this->assertSame( 0, $this->rows->page( 1, 10 )['total'] ?? -1 );
	}

	public function test_the_advertiser_enters_it_and_the_campaign_costs_what_was_paid(): void {
		$campaign = $this->complete_campaign( 'Paid by check' );
		$code     = $this->paid();

		$this->assertIsInt( $this->enter( $campaign, ' ' . strtolower( str_replace( '-', ' ', $code ) ) ) );
		$this->assertSame( 40000, $this->campaigns->budget_cents( $campaign ) );

		$panel = Plugin::instance()->container()->get( Code_View_Data::class )->for_campaign( $campaign );
		$this->assertSame( array( true, substr( $code, -4 ) ), array( $panel['prepaid'], $panel['code'] ) );

		// The editor saves the package again; a price change since is not owed.
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 60000 );
		$this->actions->process_save( $campaign, array( 'package_id' => $this->package_id ), $this->campaigns->autosave_revision( $campaign ) );
		$this->assertSame( 40000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		$this->assertTrue( $this->codes->prepaid( $campaign ) );

		$log = $this->log( 'campaign', $campaign );
		$this->assertStringContainsString( 'campaign.code_used', $log );
		$this->assertStringContainsString( 'list_price_minor', $log );
		$this->assertStringNotContainsString( '-' . substr( $code, -4 ), $log );

		// A reviewer reads that it was paid for; billing staff find the campaign.
		wp_set_current_user( $this->admin );
		$detail = Plugin::instance()->container()->get( Review_Data::class )->campaign( $campaign );
		$this->assertSame( 'USD 400.00 already paid directly', $detail['code'] ?? '' );

		$row = Plugin::instance()->container()->get( Campaign_Code_Data::class )->view( 1 )['rows'][0];
		$this->assertNull( $row['terms'], 'A payment is not something to make another of.' );
		$this->assertSame(
			array( true, 'USD 400.00 already paid', 'Launch package', '1 of 1', 'used_up' ),
			array( $row['prepaid'], $row['discount'], $row['covers'], $row['uses'], $row['standing'] )
		);
		$this->assertStringStartsWith( 'Check 1042, paid ', $row['payment'] );
		$this->assertStringContainsString( (string) $campaign, $row['campaign'] );
	}

	public function test_paying_the_full_price_or_more_is_still_paying(): void {
		foreach ( array( 45000, 50000 ) as $amount ) {
			$campaign = $this->complete_campaign( 'Paid in full' );
			$this->assertIsInt( $this->enter( $campaign, $this->paid( array( 'amount_minor' => $amount ) ) ) );
			$this->actions->process_save( $campaign, array( 'package_id' => $this->package_id ), $this->campaigns->autosave_revision( $campaign ) );
			$this->assertSame( $amount, $this->campaigns->budget_cents( $campaign ) );
			$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
			$this->assertTrue( $this->codes->prepaid( $campaign ) );
		}
	}

	public function test_it_pays_for_its_own_package_only(): void {
		$other    = $this->package();
		$code     = $this->paid( array( 'package_id' => $other ) );
		$campaign = $this->complete_campaign( 'Wrong package' );

		$this->assertSame( 'aggr_code_other_package', $this->refusal( $this->enter( $campaign, $code ) ) );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $campaign ) );

		$this->actions->process_save( $campaign, array( 'package_id' => $other ), $this->campaigns->autosave_revision( $campaign ) );
		$this->assertIsInt( $this->enter( $campaign, $code ) );
		$this->assertSame( 40000, $this->campaigns->budget_cents( $campaign ) );

		// Moving the draft back leaves the payment for the package it was for.
		$this->actions->process_save( $campaign, array( 'package_id' => $this->package_id ), $this->campaigns->autosave_revision( $campaign ) );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		$this->assertFalse( $this->codes->prepaid( $campaign ), 'A dropped code pays for nothing.' );
	}

	public function test_one_kept_for_an_organization_tells_anyone_else_nothing(): void {
		$first = $this->org_id;
		$owned = $this->paid( array( 'org_id' => $first ) );

		$mine = $this->complete_campaign( 'Mine' );
		$this->assertIsInt( $this->enter( $mine, $owned ) );

		$this->switch_advertiser();
		$theirs = $this->complete_campaign( 'Theirs' );
		$other  = $this->paid(
			array(
				'org_id'     => $first,
				'package_id' => $this->package(),
			)
		);

		// Even for another package, which its own organization would be told.
		$messages = array();

		foreach ( array( $owned, $other, 'ABCD-EFGH-JKMN-PQRS' ) as $typed ) {
			$refused = $this->enter( $theirs, $typed );
			$this->assertSame( 'aggr_code_refused', $this->refusal( $refused ) );
			$messages[] = $refused instanceof WP_Error ? $refused->get_error_message() : '';
		}

		$this->assertCount( 1, array_unique( $messages ) );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $theirs ) );
	}

	public function test_one_payment_runs_one_campaign(): void {
		$code   = $this->paid();
		$first  = $this->complete_campaign( 'First' );
		$second = $this->complete_campaign( 'Second' );

		$this->assertIsInt( $this->enter( $first, $code ) );
		$this->assertIsInt( $this->enter( $second, $code ), 'A draft has not spent it.' );
		$this->assertTrue( $this->move( $first, Post_Statuses::SUBMITTED ) );
		$this->assertSame( 'aggr_code_gone', $this->refusal( $this->move( $second, Post_Statuses::SUBMITTED ) ) );
		$this->assertSame( Post_Statuses::DRAFT, $this->campaigns->status( $second ) );

		// The first is withdrawn, so the payment is free again.
		$this->assertTrue( $this->move( $first, Post_Statuses::DRAFT ) );
		$this->assertFalse( $this->codes->prepaid( $first ) );
		$this->assertTrue( $this->move( $second, Post_Statuses::SUBMITTED ) );
	}

	public function test_one_answer_decides_whether_it_is_sold(): void {
		$this->billing();
		$paid = $this->submitted();

		// The first read says it was paid for. A second that fails must not undo that.
		$this->unreadable( fn () => Plugin::instance()->container()->get( Orders::class )->record_sale( $paid ), 1 );
		$this->assertNull( Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $paid ) );
	}

	public function test_a_price_it_did_not_give_is_not_recorded_as_its_own(): void {
		$campaign = $this->complete_campaign( 'Half saved' );
		$this->assertIsInt( $this->enter( $campaign, $this->paid() ) );

		// The editor read no code, so it wrote the list price; the code is back by now.
		$this->campaigns->update_draft( $campaign, array( 'budget_cents' => 45000 ) );
		$this->codes->priced( $campaign, $this->package_id, 45000, 45000, 'USD' );

		$this->assertSame( 'aggr_code_price_changed', $this->refusal( $this->codes->take( $campaign ) ) );
	}

	public function test_an_ended_or_expired_one_is_over(): void {
		$campaign = $this->complete_campaign( 'Late' );
		$code     = $this->paid();
		$id       = (int) ( $this->rows->find_by_secret( Prepaid_Code::hash( Prepaid_Code::normalize( $code ) ) )['id'] ?? 0 );

		wp_set_current_user( $this->admin );
		$this->assertTrue( Plugin::instance()->container()->get( Campaign_Code_Manager::class )->end( $id ) );
		wp_set_current_user( $this->advertiser );

		$this->assertSame( 'aggr_code_refused', $this->refusal( $this->enter( $campaign, $code ) ) );

		$expired = 'ABCDEFGHJKMNPQRS';
		$this->assertGreaterThan(
			0,
			$this->rows->create_prepaid(
				array(
					'currency' => 'USD',
					'ends_at'  => time() - 1,
				) + $this->payment(),
				Prepaid_Code::masked( $expired ),
				Prepaid_Code::hash( $expired ),
				1,
				time()
			)
		);
		$this->assertSame( 'aggr_code_refused', $this->refusal( $this->enter( $campaign, $expired ) ) );
	}

	public function test_a_running_campaign_already_paid_for_keeps_its_package(): void {
		$campaign = $this->submitted();
		$this->pass( $campaign, Post_Statuses::SCHEDULED, Post_Statuses::LIVE );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - self::DAY );
		$this->allow( Settings_Schema::edit_keys() );

		$other   = $this->package();
		$refused = $this->changes->stage( $campaign, array( 'package_id' => $other ) );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertStringContainsString( 'live_edit_prepaid_locked', (string) wp_json_encode( array( $refused->get_error_codes(), $refused->get_all_error_data() ) ) );

		// A name is not a package.
		$renamed = $this->changes->stage( $campaign, array( 'title' => 'New name' ) );
		$this->assertIsArray( $renamed );
		$this->assertSame( 'New name', $this->requests->pending_edits( $campaign )['title'] ?? '' );

		// Not being able to tell refuses too, on a campaign billing did sell.
		$sold = $this->running_campaign();
		$this->assertInstanceOf( WP_Error::class, $this->unreadable( fn () => $this->changes->stage( $sold, array( 'package_id' => $other ) ) ) );
		$this->assertIsArray( $this->changes->stage( $sold, array( 'package_id' => $other ) ) );
	}

	public function test_billing_does_not_sell_what_was_already_paid_for(): void {
		$this->billing();
		$paid = $this->submitted();
		$sold = $this->complete_campaign( 'Not paid' );
		$this->assertTrue( $this->move( $sold, Post_Statuses::SUBMITTED ) );

		$container = Plugin::instance()->container();
		$this->assertFalse( $container->get( Orders::class )->billed( $paid ) );
		$this->assertTrue( $container->get( Orders::class )->billed( $sold ) );

		foreach ( array( $paid, $sold ) as $campaign ) {
			$this->pass( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );
		}

		$container->get( Invoices::class )->run();

		$this->assertNull( $container->get( Order_Repository::class )->open_for_campaign( $paid ) );
		$this->assertNotNull( $container->get( Order_Repository::class )->open_for_campaign( $sold ) );
		$this->assertCount( 1, $this->sent_to( 'POST', 'invoices' ), 'Only the other campaign is invoiced.' );

		$standing = $container->get( Commercial_Eligibility::class )->standing( $paid );
		$this->assertSame( array( Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_PREPAID ), array( $standing['state'], $standing['basis'] ) );
		$this->assertNotSame( Commercial_Standing::BASIS_PREPAID, $container->get( Commercial_Eligibility::class )->standing( $sold )['basis'] );

		// Running it spends the code, and it stays paid for after it ends.
		$this->pass( $paid, Post_Statuses::SCHEDULED, Post_Statuses::LIVE );
		$this->pass( $paid, Post_Statuses::LIVE, Post_Statuses::COMPLETE );
		$this->assertTrue( $this->codes->prepaid( $paid ) );
	}

	public function test_billing_holds_a_campaign_it_cannot_tell_was_paid_for(): void {
		$this->billing();
		$container = Plugin::instance()->container();
		$paid      = $this->submitted();

		$this->unreadable( fn () => $this->pass( $paid, Post_Statuses::REVIEW, Post_Statuses::APPROVED ) );

		$this->assertNull( $container->get( Order_Repository::class )->open_for_campaign( $paid ), 'Nobody who paid is invoiced on a guess.' );
		$this->assertStringContainsString( 'order.not_recorded', $this->log( 'campaign', $paid ) );

		$row = $container->get( Commercial_Eligibility_Repository::class )->find( $paid );
		$this->assertNotSame( Commercial_Standing::ELIGIBLE, $row['state'] ?? '', 'Nor does it run on a guess.' );

		// Once it can be read, it is what it always was.
		$container->get( Commercial_Eligibility::class )->recompute( $paid );
		$this->assertSame( Commercial_Standing::BASIS_PREPAID, $container->get( Commercial_Eligibility::class )->standing( $paid )['basis'] );
	}
}
