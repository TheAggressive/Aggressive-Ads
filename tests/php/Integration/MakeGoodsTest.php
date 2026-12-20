<?php
/**
 * Make-good flights and make-good credits.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Admin\Menu;
use Aggressive\Ads\Admin\Review_Screen;
use Aggressive\Ads\Admin\Shortfall_Screen;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Renewal_Match;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Domain\Stripe_Signature;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Storage\Private_Storage;
use Aggressive\Ads\Tests\Fake_Stripe_Keys;
use Aggressive\Ads\Workflow\Campaign_Copier;
use Aggressive\Ads\Workflow\Campaign_Editor;
use Aggressive\Ads\Workflow\Campaign_Renewals;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Invoices;
use Aggressive\Ads\Workflow\Make_Goods;
use Aggressive\Ads\Workflow\Rollup_Reconciler;
use Aggressive\Ads\Workflow\Shortfall_Credits;
use Aggressive\Ads\Workflow\Shortfall_Detector;
use Aggressive\Ads\Workflow\Stripe_Events;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * See docs/platform-p20-publisher-workflow.md, "Make-good flight" and
 * "Make-good credit amount".
 */
final class MakeGoodsTest extends WP_UnitTestCase {

	use \Aggressive\Ads\Tests\Simulated_Stripe;

	/** The package price, in cents. */
	private const PRICE = 45000;

	/**
	 * The advertiser who owns the organization.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * A reviewer who can publish.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * An administrator, who manages billing.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * The organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * The placement.
	 *
	 * @var int
	 */
	private int $placement_id;

	/**
	 * The 30-day package.
	 *
	 * @var int
	 */
	private int $package_id;

	/**
	 * When the under-delivered flight ended.
	 *
	 * @var int
	 */
	private int $ended;

	/**
	 * Webhook events sent.
	 *
	 * @var int
	 */
	private int $delivered = 0;

	/**
	 * Temporary image files.
	 *
	 * @var list<string>
	 */
	private array $temporary = array();

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->advertiser = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->reviewer   = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Make-good Org',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );

		$this->placement_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_title'  => 'Homepage Leaderboard',
			)
		);
		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $this->placement_id, Placement_Repository::META_SIZE, '728x90' );

		$this->package_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Launch package',
			)
		);
		add_post_meta( $this->package_id, Package_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $this->package_id, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, self::PRICE );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 1 );

		update_option( 'timezone_string', 'UTC' );

		$this->ended = strtotime( gmdate( 'Y-m-d', time() - ( 3 * DAY_IN_SECONDS ) ) . ' 23:59:59 UTC' );

		update_option( Shortfall_Repository::OPTION_SINCE, $this->ended - ( 60 * DAY_IN_SECONDS ), false );
		update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', $this->ended ), false );
		delete_option( Shortfall_Detector::OPTION_CURSOR );

		$container = Plugin::instance()->container();
		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();
		$container->get( Invoice_Repository::class )->install_table();
		$container->get( Money_Movement_Repository::class )->install_table();
		$container->get( Provider_Event_Repository::class )->install_table();
		$container->get( Ledger_Repository::class )->install_tables();

		$container->get( Org_Repository::class )->flush_cache();
		$container->get( Ownership::class )->flush_cache();

		add_filter( 'pre_http_request', array( $this, 'stripe' ), 10, 3 );
		do_action( 'rest_api_init', rest_get_server() );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'stripe' ), 10 );
		delete_option( Settings::OPTION );
		delete_option( Stripe_Credentials::OPTION );
		wp_clear_scheduled_hook( Invoices::HOOK );
		wp_clear_scheduled_hook( Stripe_Events::HOOK );

		foreach ( $this->temporary as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function test_a_make_good_owes_the_shortfall_from_tomorrow_and_waits_for_review(): void {
		$shortfall = $this->shortfall( 1000, 400 );

		// The list price has moved since the original was sold.
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, self::PRICE + 5000 );

		wp_set_current_user( $this->reviewer );
		$made = $this->make_goods()->create( $shortfall['id'], 'Agreed on the phone.' );

		$this->assertIsInt( $made, is_wp_error( $made ) ? $made->get_error_code() . ': ' . $made->get_error_message() : '' );

		$campaigns = $this->campaigns();
		$this->assertSame( Post_Statuses::SUBMITTED, $campaigns->status( $made ) );
		$this->assertSame( $shortfall['campaign_id'], ( new Make_Good_Repository() )->source_of( $made ) );
		$this->assertStringEndsWith( '(make-good)', $campaigns->title( $made ) );
		$this->assertSame( $this->org_id, $campaigns->org_id( $made ) );
		$this->assertCount( 1, Plugin::instance()->container()->get( Creative_Repository::class )->for_campaign( $made ), 'The ads come with it.' );
		$this->assertSame( $campaigns->budget_cents( $shortfall['campaign_id'] ), $campaigns->budget_cents( $made ), 'Owed on the original sale, so it carries its figure.' );
		$this->assertSame( self::PRICE, $campaigns->budget_cents( $made ) );

		$line_item = Plugin::instance()->container()->get( Line_Item_Repository::class )->default_for_campaign( $made );
		$this->assertSame( 'impressions', $line_item['goal_type'] ?? '' );
		$this->assertSame( 600, $line_item['goal_amount'] ?? 0, 'The goal is what was not delivered.' );

		$tomorrow = Renewal_Match::first_start( time(), 'UTC' );
		$this->assertSame( $tomorrow, $campaigns->start_ts( $made ) );
		$this->assertSame( $tomorrow + ( 30 * DAY_IN_SECONDS ) - 1, $campaigns->end_ts( $made ), 'As long as the package the original was sold.' );

		$row = $this->rows()->find( $shortfall['id'] );
		$this->assertSame( Shortfall_Repository::MADE_GOOD, $row['state'] ?? '' );
		$this->assertSame( $made, $row['make_good_campaign_id'] ?? 0 );
		$this->assertSame( $this->reviewer, $row['resolved_by'] ?? 0 );
		$this->assertSame( 'Agreed on the phone.', $row['resolution_reason'] ?? '' );
		$this->assertContains( 'shortfall.made_good', $this->events( $shortfall['campaign_id'] ) );

		$again = $this->make_goods()->create( $shortfall['id'] );
		$this->assertWPError( $again );
		$this->assertSame( 'aggr_shortfall_not_open', $again->get_error_code() );
	}

	public function test_billing_never_sells_a_make_good(): void {
		$this->billing();
		$shortfall = $this->shortfall( 1000, 400 );

		wp_set_current_user( $this->reviewer );
		$made = $this->make_goods()->create( $shortfall['id'] );
		$this->assertIsInt( $made );

		$machine = Plugin::instance()->container()->get( Campaign_State_Machine::class );
		$this->assertTrue( $machine->apply( $made, Post_Statuses::REVIEW ) );
		$this->assertTrue( $machine->apply( $made, Post_Statuses::APPROVED ) );

		$this->assertNull( Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $made ), 'Nothing is sold.' );

		$standing = Plugin::instance()->container()->get( Commercial_Eligibility::class )->standing( $made );
		$this->assertSame( Commercial_Standing::ELIGIBLE, $standing['state'] );
		$this->assertSame( Commercial_Standing::BASIS_MAKE_GOOD, $standing['basis'] );
		$this->assertSame( array(), $this->sent_to( 'POST', 'invoices' ), 'No invoice is issued for it.' );
	}

	public function test_the_advertiser_reads_a_make_good_but_cannot_change_withdraw_copy_or_renew_it(): void {
		$shortfall = $this->shortfall( 1000, 400 );

		wp_set_current_user( $this->reviewer );
		$made = $this->make_goods()->create( $shortfall['id'] );
		$this->assertIsInt( $made );

		wp_set_current_user( $this->advertiser );
		$this->assertTrue( current_user_can( 'read_aggr_campaign', $made ) );
		$this->assertFalse( current_user_can( 'edit_aggr_campaign', $made ) );
		$this->assertFalse( current_user_can( 'delete_aggr_campaign', $made ) );
		$this->assertTrue( current_user_can( 'edit_aggr_campaign', $shortfall['campaign_id'] ), 'Their own campaigns are unaffected.' );

		$portal = Plugin::instance()->container()->get( \Aggressive\Ads\Portal\View_Data::class )->campaign( $made );
		$this->assertIsArray( $portal );
		$this->assertFalse( $portal['can_withdraw'], 'The portal offers nothing the advertiser may not do.' );
		$this->assertFalse( $portal['can_copy'] );
		$this->assertFalse( $portal['editable'] );
		$this->assertTrue( Plugin::instance()->container()->get( \Aggressive\Ads\Portal\View_Data::class )->campaign( $shortfall['campaign_id'] )['can_copy'] ?? false );

		$withdrawn = Plugin::instance()->container()->get( Campaign_State_Machine::class )->apply( $made, Post_Statuses::DRAFT );
		$this->assertWPError( $withdrawn );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns()->status( $made ) );

		$copied = Plugin::instance()->container()->get( Campaign_Copier::class )->copy( $made );
		$this->assertWPError( $copied );
		$this->assertSame( 'aggr_campaign_make_good_not_copyable', $copied->get_error_code() );

		wp_update_post(
			array(
				'ID'          => $made,
				'post_status' => Post_Statuses::COMPLETE,
			)
		);
		$renewed = Plugin::instance()->container()->get( Campaign_Renewals::class )->accept( $made, self::PRICE );
		$this->assertWPError( $renewed );
		$this->assertSame( 'aggr_renewal_make_good', $renewed->get_error_code() );

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( current_user_can( 'edit_aggr_campaign', $made ), 'Staff still manage it.' );
	}

	public function test_a_make_good_that_fails_leaves_the_shortfall_open_and_nothing_behind(): void {
		$shortfall = $this->shortfall( 1000, 400 );
		$before    = $this->count_campaigns();

		// The copy is made, aimed and dated, then refused at submission.
		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 0 );

		wp_set_current_user( $this->reviewer );
		$result = $this->make_goods()->create( $shortfall['id'] );

		$this->assertWPError( $result );
		$this->assertSame( $before, $this->count_campaigns(), 'The half-made flight is removed.' );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows()->find( $shortfall['id'] )['state'] ?? '' );
		$this->assertContains( 'shortfall.make_good_failed', $this->events( $shortfall['campaign_id'] ) );

		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		$this->assertIsInt( $this->make_goods()->create( $shortfall['id'] ), 'It can be tried again.' );
	}

	public function test_only_staff_who_review_and_publish_make_good(): void {
		$shortfall = $this->shortfall( 1000, 400 );

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_forbidden', $this->make_goods()->create( $shortfall['id'] )->get_error_code() );

		$no_publish = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		get_userdata( $no_publish )->add_cap( Capabilities::PUBLISH, false );
		wp_set_current_user( $no_publish );
		$this->assertSame( 'aggr_forbidden', $this->make_goods()->create( $shortfall['id'] )->get_error_code() );

		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows()->find( $shortfall['id'] )['state'] ?? '' );
	}

	public function test_a_met_or_waived_flight_cannot_be_made_good(): void {
		$met = $this->shortfall( 1000, 950 );
		$this->assertSame( Shortfall_Repository::MET, $met['state'] );

		wp_set_current_user( $this->reviewer );
		$this->assertSame( 'aggr_shortfall_not_open', $this->make_goods()->create( $met['id'] )->get_error_code() );
	}

	public function test_a_credit_is_the_undelivered_share_of_the_sale_and_is_given_once(): void {
		$this->billing();
		$sale      = $this->sold_and_paid();
		$shortfall = $this->shortfall( 1000, 400, $sale['campaign'] );

		wp_set_current_user( $this->admin );
		$credited = $this->credits()->credit( $shortfall['id'], 'Rather than another flight.' );

		$this->assertIsArray( $credited, is_wp_error( $credited ) ? $credited->get_error_code() : '' );
		$this->assertSame( 27000, $credited['amount'], '600 of 1,000 owed on 45,000.' );
		$this->assertSame( 'USD', $credited['currency'] );

		$notes = $this->sent_to( 'POST', 'credit_notes' );
		$this->assertCount( 1, $notes );
		$this->assertSame( '27000', (string) $notes[0]['body']['credit_amount'] );
		$this->assertSame( (string) $shortfall['id'], (string) $notes[0]['body']['metadata']['aggr_shortfall'] );
		$this->assertStringContainsString( '-' . $shortfall['id'], $notes[0]['key'] );

		$row = $this->rows()->find( $shortfall['id'] );
		$this->assertSame( Shortfall_Repository::CREDITED, $row['state'] ?? '' );
		$this->assertGreaterThan( 0, $row['credit_movement_id'] ?? 0, 'Linked to the credit as recorded.' );
		$this->assertContains( 'shortfall.credited', $this->events( $sale['campaign'] ) );
		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced() );

		$again = $this->credits()->credit( $shortfall['id'] );
		$this->assertSame( 'aggr_shortfall_not_open', $again->get_error_code() );
		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );
	}

	public function test_shortfall_credit_recovers_without_a_second_compensation(): void {
		global $wpdb;

		$this->billing();
		$sale      = $this->sold_and_paid();
		$shortfall = $this->shortfall( 1000, 400, $sale['campaign'] );
		wp_set_current_user( $this->admin );
		$table = Plugin::instance()->container()->get( Ledger_Repository::class )->entries_table();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, $table ) && str_contains( $query, 'credits_issued' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old   = $wpdb->suppress_errors( true );

		try {
			$this->assertWPError( $this->credits()->credit( $shortfall['id'] ) );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( Shortfall_Repository::CREDITED, $this->rows()->find( $shortfall['id'] )['state'] );
		$this->assertWPError( $this->make_goods()->create( $shortfall['id'] ) );
		$wpdb->update( $this->rows()->table_name(), array( 'resolved_at' => time() - Shortfall_Repository::CLAIM_TIMEOUT - 1 ), array( 'id' => $shortfall['id'] ) );

		$credited = $this->credits()->credit( $shortfall['id'] );
		$this->assertIsArray( $credited );
		$this->assertSame( 27000, $credited['amount'] );
		$this->assertCount( 1, $this->sent_to( 'POST', 'credit_notes' ) );
		$this->assertGreaterThan( 0, $this->rows()->find( $shortfall['id'] )['credit_movement_id'] );
	}

	public function test_resolving_never_changes_an_earlier_commercial_or_delivery_record(): void {
		$this->billing();
		$sale      = $this->sold_and_paid();
		$shortfall = $this->shortfall( 1000, 400, $sale['campaign'] );
		$other     = $this->shortfall( 1000, 100 );

		$before = $this->records();
		$this->assertCount( 6, $before, 'Every table has rows to compare, so the check is not vacuous.' );

		wp_set_current_user( $this->admin );
		$this->assertIsArray( $this->credits()->credit( $shortfall['id'] ) );
		$this->assertIsInt( $this->make_goods()->create( $other['id'] ) );

		$after = $this->records();

		foreach ( $before as $table => $rows ) {
			foreach ( $rows as $key => $row ) {
				$this->assertSame( $row, $after[ $table ][ $key ] ?? null, "A row in {$table} changed or disappeared." );
			}
		}

		$this->assertSame( array(), Plugin::instance()->container()->get( Ledger_Repository::class )->unbalanced() );
	}

	public function test_a_credit_needs_billing_permission_and_an_issued_invoice(): void {
		$this->billing();
		$unsold = $this->shortfall( 1000, 400 );

		wp_set_current_user( $this->reviewer );
		$this->assertSame( 'aggr_forbidden', $this->credits()->credit( $unsold['id'] )->get_error_code(), 'Reviewers do not move money.' );

		wp_set_current_user( $this->admin );
		$this->assertSame( 'aggr_shortfall_no_invoice', $this->credits()->credit( $unsold['id'] )->get_error_code() );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows()->find( $unsold['id'] )['state'] ?? '' );
		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ) );
	}

	public function test_a_credit_stripe_refused_leaves_the_shortfall_open_for_a_retry(): void {
		$this->billing();
		$sale      = $this->sold_and_paid();
		$shortfall = $this->shortfall( 1000, 400, $sale['campaign'] );

		$this->failing['credit_notes'] = 400;

		wp_set_current_user( $this->admin );
		$this->assertWPError( $this->credits()->credit( $shortfall['id'] ) );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows()->find( $shortfall['id'] )['state'] ?? '' );
		$this->assertContains( 'shortfall.credit_failed', $this->events( $sale['campaign'] ) );

		unset( $this->failing['credit_notes'] );
		$this->assertIsArray( $this->credits()->credit( $shortfall['id'] ) );
		$this->assertSame( Shortfall_Repository::CREDITED, $this->rows()->find( $shortfall['id'] )['state'] ?? '' );
	}

	public function test_a_shortfall_is_claimed_once_and_a_dead_claim_only_by_the_same_resolution(): void {
		$shortfall = $this->shortfall( 1000, 400 );
		$rows      = $this->rows();
		$now       = time();

		$this->assertTrue( $rows->claim( $shortfall['id'], Shortfall_Repository::CREDITED, $this->admin, '', $now ) );
		$this->assertFalse( $rows->claim( $shortfall['id'], Shortfall_Repository::MADE_GOOD, $this->reviewer, '', $now ), 'Two resolutions at once: one wins.' );
		$this->assertFalse( $rows->claim( $shortfall['id'], Shortfall_Repository::CREDITED, $this->admin, '', $now ), 'A live claim is not taken again.' );

		$later = $now + Shortfall_Repository::CLAIM_TIMEOUT + 1;
		$this->assertFalse( $rows->claim( $shortfall['id'], Shortfall_Repository::MADE_GOOD, $this->reviewer, '', $later ), 'A credit that may have reached Stripe never becomes a make-good too.' );
		$this->assertTrue( $rows->claim( $shortfall['id'], Shortfall_Repository::CREDITED, $this->admin, '', $later ), 'A dead claim is retried as itself.' );

		$this->assertTrue( $rows->settle( $shortfall['id'], Shortfall_Repository::CREDITED, 0 ) );
		$this->assertFalse( $rows->release( $shortfall['id'], Shortfall_Repository::CREDITED ), 'A settled resolution is never undone.' );
		$this->assertFalse( $rows->claim( $shortfall['id'], Shortfall_Repository::CREDITED, $this->admin, '', $later + Shortfall_Repository::CLAIM_TIMEOUT + 1 ), 'Nor claimed again.' );
		$this->assertFalse( $rows->claim( $shortfall['id'], Shortfall_Repository::WAIVED, $this->admin, '', $now ), 'Claims are for make-goods and credits.' );
	}

	public function test_the_rest_routes_need_their_own_capability(): void {
		$shortfall = $this->shortfall( 1000, 400 );

		wp_set_current_user( $this->reviewer );
		$credit = rest_do_request( new WP_REST_Request( 'POST', '/aggr/v1/delivery/shortfalls/' . $shortfall['id'] . '/credit' ) );
		$this->assertSame( 403, $credit->get_status() );

		wp_set_current_user( $this->advertiser );
		$made = rest_do_request( new WP_REST_Request( 'POST', '/aggr/v1/delivery/shortfalls/' . $shortfall['id'] . '/make-good' ) );
		$this->assertSame( 403, $made->get_status() );

		wp_set_current_user( $this->reviewer );
		$made = rest_do_request( new WP_REST_Request( 'POST', '/aggr/v1/delivery/shortfalls/' . $shortfall['id'] . '/make-good' ) );
		$this->assertSame( 201, $made->get_status() );
		$this->assertSame( Shortfall_Repository::MADE_GOOD, $made->get_data()['state'] ?? '' );
		$this->assertGreaterThan( 0, $made->get_data()['make_good_campaign_id'] ?? 0 );
		$this->assertSame( \Aggressive\Ads\Admin\Review_Screen::campaign_url( $made->get_data()['make_good_campaign_id'] ), $made->get_data()['make_good_url'] ?? '' );
	}

	public function test_a_credit_is_quoted_before_anything_is_sent(): void {
		$this->billing();
		$sale      = $this->sold_and_paid();
		$shortfall = $this->shortfall( 1000, 400, $sale['campaign'] );
		$path      = '/aggr/v1/delivery/shortfalls/' . $shortfall['id'] . '/credit';

		wp_set_current_user( $this->reviewer );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', $path ) )->get_status(), 'Reviewers do not see what money would move.' );

		wp_set_current_user( $this->admin );
		$quote = rest_do_request( new WP_REST_Request( 'GET', $path ) );

		$this->assertSame( 200, $quote->get_status() );
		$this->assertSame(
			array(
				'amount'   => 27000,
				'currency' => 'USD',
			),
			$quote->get_data()
		);
		$this->assertSame( array(), $this->sent_to( 'POST', 'credit_notes' ), 'A quote sends nothing.' );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows()->find( $shortfall['id'] )['state'] ?? '' );

		$this->assertSame( 27000, $this->credits()->credit( $shortfall['id'] )['amount'] ?? 0, 'The credit gives what was quoted.' );
		$this->assertSame( 409, rest_do_request( new WP_REST_Request( 'GET', $path ) )->get_status(), 'A resolved shortfall has nothing to quote.' );
	}

	public function test_a_listed_shortfall_links_its_campaign_and_its_make_good(): void {
		$shortfall = $this->shortfall( 1000, 400 );

		wp_set_current_user( $this->reviewer );
		$make_good = $this->make_goods()->create( $shortfall['id'] );
		$this->assertIsInt( $make_good );

		$request = new WP_REST_Request( 'GET', '/aggr/v1/delivery/shortfalls' );
		$request->set_param( 'state', Shortfall_Repository::MADE_GOOD );
		$rows = rest_do_request( $request )->get_data()['rows'];

		$this->assertCount( 1, $rows );
		$this->assertSame( 600, $rows[0]['owed'] );
		$this->assertSame( Review_Screen::campaign_url( $shortfall['campaign_id'] ), $rows[0]['campaignUrl'] );
		$this->assertSame( Review_Screen::campaign_url( $make_good ), $rows[0]['makeGoodUrl'] );

		wp_delete_post( $make_good, true );
		$rows = rest_do_request( $request )->get_data()['rows'];
		$this->assertSame( '', $rows[0]['makeGoodUrl'], 'No link to a deleted make-good.' );
	}

	public function test_the_under_delivery_screen_offers_only_what_the_viewer_may_do(): void {
		$screen  = Plugin::instance()->container()->get( Shortfall_Screen::class );
		$payload = new \ReflectionMethod( $screen, 'payload' );
		$listed  = function () use ( $screen ): bool {
			global $submenu;

			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh sidebar per check.
			$screen->register_menu();

			return in_array( Shortfall_Screen::MENU_SLUG, array_column( (array) ( $submenu[ Menu::PARENT_SLUG ] ?? array() ), 2 ), true );
		};

		wp_set_current_user( $this->advertiser );
		$this->assertFalse( $listed() );

		wp_set_current_user( $this->admin );
		$this->assertFalse( $payload->invoke( $screen )['canCredit'], 'No billing, nothing to credit against.' );

		$this->billing();
		$this->assertTrue( $payload->invoke( $screen )['canCredit'] );

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $listed() );
		$seen = $payload->invoke( $screen );
		$this->assertTrue( $seen['canResolve'] );
		$this->assertFalse( $seen['canCredit'], 'Reviewers do not move money, even with billing on.' );
	}

	/**
	 * A finished campaign with an ad, measured against an impressions goal.
	 *
	 * @param int $goal        Goal.
	 * @param int $delivered   Impressions delivered.
	 * @param int $campaign_id An existing campaign to finish and measure, or 0.
	 * @return array{id: int, campaign_id: int, state: string}
	 */
	private function shortfall( int $goal, int $delivered, int $campaign_id = 0 ): array {
		$campaign_id = 0 === $campaign_id ? $this->campaign() : $campaign_id;
		$start       = $this->ended - ( 30 * DAY_IN_SECONDS ) + 1;

		update_post_meta( $campaign_id, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $campaign_id, Campaign_Repository::META_END_TS, $this->ended );
		wp_update_post(
			array(
				'ID'          => $campaign_id,
				'post_status' => Post_Statuses::COMPLETE,
			)
		);

		$items = Plugin::instance()->container()->get( Line_Item_Repository::class );
		$items->sync_default_from_campaign( $campaign_id );
		$row = $items->ensure_default( $campaign_id );
		$this->assertIsArray( $row );
		$this->assertIsInt(
			$items->update(
				$row['id'],
				$campaign_id,
				array(
					'goal_type'   => 'impressions',
					'goal_amount' => $goal,
				),
				$row['revision']
			)
		);

		$writer = new Rollup_Repository();
		$day    = gmdate( 'Y-m-d', $this->ended - DAY_IN_SECONDS );

		for ( $i = 0; $i < $delivered; $i++ ) {
			$this->assertTrue( $writer->increment( 'impressions', 1, $campaign_id, $day, $row['id'], $this->org_id ) );
		}

		Plugin::instance()->container()->get( Shortfall_Detector::class )->measure_finished( time() );

		$measured = $this->rows()->for_line_item( $row['id'] );
		$this->assertIsArray( $measured, 'The flight was not measured.' );

		return array(
			'id'          => $measured['id'],
			'campaign_id' => $campaign_id,
			'state'       => $measured['state'],
		);
	}

	/**
	 * A campaign with a stored ad, in draft.
	 *
	 * @return int
	 */
	private function campaign(): int {
		wp_set_current_user( $this->advertiser );

		$editor      = Plugin::instance()->container()->get( Campaign_Editor::class );
		$creatives   = Plugin::instance()->container()->get( Creative_Repository::class );
		$campaign_id = $editor->create( 'Spring flight' );
		$this->assertIsInt( $campaign_id );

		$this->assertTrue(
			$this->campaigns()->update_draft(
				$campaign_id,
				array(
					'package_id'    => $this->package_id,
					'placement_ids' => array( $this->placement_id ),
					'budget_cents'  => self::PRICE,
					'currency'      => 'USD',
					'start_ts'      => time() + DAY_IN_SECONDS,
					'end_ts'        => time() + ( 31 * DAY_IN_SECONDS ),
				)
			)
		);

		$creative_id = $creatives->create(
			$campaign_id,
			$this->org_id,
			$this->placement_id,
			array(
				'kind'      => 'image',
				'click_url' => 'https://example.com/tickets',
				'alt_text'  => 'Season poster',
				'size'      => '728x90',
			)
		);
		$this->assertGreaterThan( 0, $creative_id );

		$image = imagecreatetruecolor( 728, 90 );
		ob_start();
		imagepng( $image );
		$path = wp_tempnam( 'aggr-make-good' );
		$this->assertNotFalse( file_put_contents( $path, (string) ob_get_clean() ) );
		$this->temporary[] = $path;

		$stored = Plugin::instance()->container()->get( Private_Storage::class )->store( $path, 'png' );
		$this->assertIsArray( $stored );

		$creatives->record_upload(
			$creative_id,
			array(
				'path'   => $stored['path'],
				'token'  => $stored['token'],
				'sha256' => $stored['sha256'],
				'bytes'  => $stored['bytes'],
				'mime'   => 'image/png',
				'width'  => 728,
				'height' => 90,
				'name'   => 'poster.png',
			)
		);

		wp_set_current_user( 0 );

		return $campaign_id;
	}

	/**
	 * A campaign sold, invoiced through the simulated Stripe and paid.
	 *
	 * @return array{campaign: int, invoice_id: int}
	 */
	private function sold_and_paid(): array {
		$campaign  = $this->campaign();
		$container = Plugin::instance()->container();

		wp_update_post(
			array(
				'ID'          => $campaign,
				'post_status' => Post_Statuses::SCHEDULED,
			)
		);
		$container->get( Commercial_Eligibility::class )->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

		$sale = $container->get( Order_Repository::class )->open_for_campaign( $campaign );
		$this->assertNotNull( $sale, 'No sale was recorded.' );

		$container->get( Invoices::class )->run();
		$invoice = $container->get( Invoice_Repository::class )->for_order( $sale['id'] );
		$this->assertNotNull( $invoice );
		$this->assertNotSame( '', $invoice['provider_invoice'], 'The invoice was not issued: ' . $invoice['last_error_code'] );

		$this->set(
			(string) $invoice['provider_invoice'],
			array(
				'status'           => 'paid',
				'amount_paid'      => self::PRICE,
				'amount_remaining' => 0,
				'charge'           => 'ch_' . $invoice['id'],
			)
		);
		$this->deliver( 'invoice.paid', (string) $invoice['provider_invoice'] );
		$container->get( Stripe_Events::class )->run();

		$this->assertSame( Invoice_Repository::PAID, $container->get( Invoice_Repository::class )->for_order( $sale['id'] )['state'] ?? '' );

		return array(
			'campaign'   => $campaign,
			'invoice_id' => (int) $invoice['id'],
		);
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
	 * Sends a signed Stripe event to the webhook.
	 *
	 * @param string $type Event type.
	 * @param string $ref  Object id.
	 */
	private function deliver( string $type, string $ref ): void {
		$payload = (string) wp_json_encode(
			array(
				'id'   => 'evt_mg' . ( ++$this->delivered ),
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

		$this->assertSame( 200, rest_do_request( $request )->get_status() );

		wp_set_current_user( $user );
	}

	/**
	 * Every row of the commercial and delivery tables, by table and key.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function records(): array {
		global $wpdb;

		$container = Plugin::instance()->container();
		$tables    = array(
			$container->get( Order_Repository::class )->table_name(),
			$container->get( Invoice_Repository::class )->table_name(),
			$container->get( Money_Movement_Repository::class )->table_name(),
			$wpdb->prefix . Ledger_Repository::TRANSACTIONS,
			$wpdb->prefix . Ledger_Repository::ENTRIES,
			( new Rollup_Repository() )->table_name(),
		);
		$records   = array();

		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration snapshot of the plugin's own tables.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ), ARRAY_A );

			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				// By id where the table has one; a keyless row (a rollup) is
				// keyed by its whole content, so a changed one reads as gone.
				$key                       = isset( $row['id'] ) ? 'id:' . $row['id'] : 'row:' . md5( (string) wp_json_encode( $row ) );
				$records[ $table ][ $key ] = $row;
			}
		}

		return $records;
	}

	private function make_goods(): Make_Goods {
		return Plugin::instance()->container()->get( Make_Goods::class );
	}

	private function credits(): Shortfall_Credits {
		return Plugin::instance()->container()->get( Shortfall_Credits::class );
	}

	private function rows(): Shortfall_Repository {
		return Plugin::instance()->container()->get( Shortfall_Repository::class );
	}

	private function campaigns(): Campaign_Repository {
		return Plugin::instance()->container()->get( Campaign_Repository::class );
	}

	/** Campaigns of any status. */
	private function count_campaigns(): int {
		return count(
			get_posts(
				array(
					'post_type'   => Post_Types::CAMPAIGN,
					'post_status' => array_keys( get_post_stati() ),
					'numberposts' => 100,
					'fields'      => 'ids',
				)
			)
		);
	}

	/**
	 * Audit event names on a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<string>
	 */
	private function events( int $campaign_id ): array {
		return array_values( array_column( ( new Audit_Repository() )->for_object( 'campaign', $campaign_id, $this->org_id ), 'event' ) );
	}
}
