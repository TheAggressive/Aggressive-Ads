<?php
/**
 * One-click renewal: offers, acceptance, decline, expiry.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Renewal_View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Storage\Private_Storage;
use Aggressive\Ads\Workflow\Campaign_Bulk_Actions;
use Aggressive\Ads\Workflow\Campaign_Clock;
use Aggressive\Ads\Workflow\Campaign_Messages;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Renewal_Approval_Guard;
use Aggressive\Ads\Workflow\Campaign_Editor;
use Aggressive\Ads\Workflow\Campaign_Renewals;
use Aggressive\Ads\Workflow\Ending_Soon_Notifier;
use WP_Error;
use WP_UnitTestCase;

/**
 * See docs/platform-p20-publisher-workflow.md.
 */
final class CampaignRenewalsTest extends WP_UnitTestCase {

	/**
	 * The renewal workflow.
	 *
	 * @var Campaign_Renewals
	 */
	private Campaign_Renewals $renewals;

	/**
	 * Renewal rows.
	 *
	 * @var Renewal_Repository
	 */
	private Renewal_Repository $rows;

	/**
	 * Campaign persistence.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * Draft workflow.
	 *
	 * @var Campaign_Editor
	 */
	private Campaign_Editor $editor;

	/**
	 * Creative persistence.
	 *
	 * @var Creative_Repository
	 */
	private Creative_Repository $creatives;

	/**
	 * The advertiser.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * An advertiser of another organization.
	 *
	 * @var int
	 */
	private int $stranger;

	/**
	 * A reviewer.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * The advertiser's organization.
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
	 * The package: 30 days at 450.00 USD.
	 *
	 * @var int
	 */
	private int $package_id;

	/**
	 * Temporary files.
	 *
	 * @var list<string>
	 */
	private array $temporary = array();

	/**
	 * Every wp_mail call.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $mail = array();

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->advertiser = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_email' => 'advertiser@example.test',
			)
		);
		$this->stranger   = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->reviewer   = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Renewal Org',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );

		$other_org = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $other_org, Org_Repository::META_OWNER_USER, $this->stranger );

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
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 45000 );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 1 );

		$container       = Plugin::instance()->container();
		$this->renewals  = $container->get( Campaign_Renewals::class );
		$this->rows      = $container->get( Renewal_Repository::class );
		$this->campaigns = $container->get( Campaign_Repository::class );
		$this->editor    = $container->get( Campaign_Editor::class );
		$this->creatives = $container->get( Creative_Repository::class );

		$container->get( Org_Repository::class )->flush_cache();
		$container->get( Ownership::class )->flush_cache();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );

		foreach ( $this->temporary as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Records outgoing mail instead of sending it.
	 *
	 * @param mixed                $short Short-circuit value.
	 * @param array<string, mixed> $atts  wp_mail arguments.
	 * @return bool
	 */
	public function capture_mail( mixed $short, array $atts ): bool {
		$this->mail[] = $atts;

		return true;
	}

	public function test_the_table_has_the_declared_shape(): void {
		global $wpdb;

		$table = $this->rows->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$columns = Publisher_Schema::renewals_columns();

		sort( $live );
		sort( $columns );

		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion; the unique source key is "one renewal per flight".
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );

		$this->assertSame( Publisher_Schema::renewals_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );
	}

	public function test_an_unchanged_renewal_runs_without_review_from_the_day_it_could_start(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$this->campaigns->set_account_owner( $source, $this->reviewer );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );

		// Nothing a reviewer has not already approved, so it is approved at
		// once and, starting today, goes live.
		$this->assertIsInt( $renewal );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $renewal ) );

		// The advertiser hears "approved" once; no reviewer is asked to look.
		$reviewer_email = get_userdata( $this->reviewer )->user_email;
		$to             = array_map( static fn ( array $mail ): string => is_array( $mail['to'] ) ? implode( ',', $mail['to'] ) : (string) $mail['to'], $this->mail );
		$this->assertSame( array( 'advertiser@example.test' ), $to );
		$this->assertNotContains( $reviewer_email, $to );
		$this->assertSame( $this->org_id, $this->campaigns->org_id( $renewal ) );
		$this->assertSame( $this->package_id, $this->campaigns->package_id( $renewal ) );
		$this->assertCount( 1, $this->creatives->for_campaign( $renewal ) );
		$this->assertStringEndsWith( ' (renewal)', $this->campaigns->title( $renewal ) );

		// The source ended yesterday, so the renewal starts today, for the
		// package's 30 days.
		$zone  = wp_timezone()->getName();
		$start = Campaign_Rules::day_start_ts( time(), $zone );
		$this->assertSame( $start, $this->campaigns->start_ts( $renewal ) );
		$this->assertSame( Campaign_Rules::fixed_end_ts( $start, 30, $zone ), $this->campaigns->end_ts( $renewal ) );

		$this->assertSame( $this->reviewer, $this->campaigns->account_owner( $renewal ) );

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( Renewal_Repository::ACCEPTED, $row['state'] );
		$this->assertSame( $renewal, $row['renewal_campaign_id'] );
		$this->assertSame( 45000, $row['price_minor'] );
		$this->assertSame( 'USD', $row['currency'] );
		$this->assertSame( $this->advertiser, $row['decided_by'] );

		$this->assertContains( 'renewal.accepted', $this->events( $source ) );
		$this->assertSame( Post_Statuses::COMPLETE, $this->campaigns->status( $source ) );
	}

	public function test_an_unchanged_renewal_is_sold_and_a_prepay_one_waits_for_payment(): void {
		$container = Plugin::instance()->container();

		( new Commercial_Account_Repository() )->install_table();
		$container->get( Order_Repository::class )->install_table();
		$container->get( Commercial_Eligibility_Repository::class )->install_table();

		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );

		$source = $this->campaign( Post_Statuses::COMPLETE );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );

		$this->assertIsInt( $renewal );

		// Approved without a reviewer, and sold like any approval: the order
		// is the price the advertiser accepted.
		$order = $container->get( Order_Repository::class )->open_for_campaign( $renewal );
		$this->assertNotNull( $order, 'An approved renewal is a sale.' );
		$this->assertSame( 45000, $order['amount_minor'] );
		$this->assertSame( 'USD', $order['currency'] );

		// The organization prepays, so it waits for payment instead of going live.
		$this->assertSame( Post_Statuses::APPROVED, $this->campaigns->status( $renewal ) );
		$standing = $container->get( Commercial_Eligibility_Repository::class )->find( $renewal );
		$this->assertSame( Commercial_Standing::HELD, $standing['state'] ?? '' );
		$this->assertSame( Commercial_Standing::BASIS_AWAITING_PAYMENT, $standing['basis'] ?? '' );

		delete_option( Settings::OPTION );
	}

	public function test_a_renewal_that_differs_from_its_source_goes_to_review(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$change = $this->change_renewal_links( $source );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );
		remove_action( 'transition_post_status', $change, 10 );

		$this->assertIsInt( $renewal );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $renewal ) );
	}

	public function test_the_guard_refuses_anything_a_reviewer_has_not_approved(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );
		$this->assertIsInt( $renewal );

		$guard = Plugin::instance()->container()->get( Renewal_Approval_Guard::class )->as_guard();
		$this->assertTrue( $guard( $renewal ) );

		// Not a renewal at all.
		$this->assertWPError( $guard( $source ) );

		$creative = $this->creatives->for_campaign( $renewal )[0]['id'];
		update_post_meta( $creative, Creative_Repository::META_ALT_TEXT, 'A different poster' );
		$this->assertWPError( $guard( $renewal ), 'a changed ad' );
		update_post_meta( $creative, Creative_Repository::META_ALT_TEXT, 'Season poster' );

		update_post_meta( $renewal, Campaign_Repository::META_CLICK_TRACKER, 'https://tracker.example.com/?u={url}' );
		$this->assertWPError( $guard( $renewal ), 'a changed click tracker' );
		delete_post_meta( $renewal, Campaign_Repository::META_CLICK_TRACKER );

		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 50000 );
		$this->assertWPError( $guard( $renewal ), 'a price other than the one accepted' );
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 45000 );

		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'EUR' );
		$this->assertWPError( $guard( $renewal ), 'a currency other than the one accepted' );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'USD' );

		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 0 );
		$this->assertWPError( $guard( $renewal ), 'a withdrawn package' );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 1 );

		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => Post_Statuses::CANCELLED,
			)
		);
		$this->assertWPError( $guard( $renewal ), 'a cancelled source' );
		wp_update_post(
			array(
				'ID'          => $source,
				'post_status' => Post_Statuses::COMPLETE,
			)
		);

		$start  = $this->campaigns->start_ts( $renewal );
		$end    = $this->campaigns->end_ts( $renewal );
		$budget = $this->campaigns->budget_cents( $renewal );

		update_post_meta( $renewal, Campaign_Repository::META_END_TS, $end + DAY_IN_SECONDS );
		$this->assertWPError( $guard( $renewal ), 'a longer flight for the same price' );
		update_post_meta( $renewal, Campaign_Repository::META_END_TS, $end );

		update_post_meta( $renewal, Campaign_Repository::META_START_TS, $start - DAY_IN_SECONDS );
		update_post_meta( $renewal, Campaign_Repository::META_END_TS, $end - DAY_IN_SECONDS );
		$this->assertWPError( $guard( $renewal ), 'a flight overlapping the source' );
		update_post_meta( $renewal, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $renewal, Campaign_Repository::META_END_TS, $end );

		update_post_meta( $renewal, Campaign_Repository::META_BUDGET_CENTS, $budget + 100 );
		$this->assertWPError( $guard( $renewal ), 'a larger budget' );
		update_post_meta( $renewal, Campaign_Repository::META_BUDGET_CENTS, $budget );

		$this->assertTrue( $guard( $renewal ), 'every change above was restored' );

		wp_set_current_user( $this->reviewer );
		Plugin::instance()->container()->get( Campaign_Messages::class )->record_feedback( $renewal, 'Please use the new logo.' );
		$this->assertWPError( $guard( $renewal ), 'a reviewer sent it back' );
	}

	public function test_a_renewal_sent_back_needs_a_reviewer_when_resubmitted_unchanged(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$change = $this->change_renewal_links( $source );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );
		$this->assertIsInt( $renewal );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $renewal ) );

		// Put the source's link back: only the request for changes now
		// stands between the renewal and approval.
		remove_action( 'transition_post_status', $change, 10 );
		update_post_meta( $renewal, Campaign_Repository::META_DEFAULT_CLICK_URL, $this->campaigns->default_click_url( $source ) );

		$machine = Plugin::instance()->container()->get( Campaign_State_Machine::class );

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $machine->apply( $renewal, Post_Statuses::REVIEW ) );
		$this->assertTrue( $machine->apply( $renewal, Post_Statuses::CHANGES, array( 'review_notes' => 'Please use the new logo.' ) ) );

		wp_set_current_user( $this->advertiser );
		$this->assertTrue( $machine->apply( $renewal, Post_Statuses::SUBMITTED ) );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $renewal ) );

		wp_set_current_user( 0 );
		Plugin::instance()->container()->get( Campaign_Clock::class )->reconcile_campaign( $renewal );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $renewal ) );
	}

	public function test_the_clock_never_approves_a_campaign_that_is_not_a_renewal(): void {
		$campaign = $this->campaign( Post_Statuses::SUBMITTED, time() + DAY_IN_SECONDS, time() + ( 30 * DAY_IN_SECONDS ) );

		$this->assertFalse( Plugin::instance()->container()->get( Campaign_Clock::class )->reconcile_campaign( $campaign ) );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $campaign ) );
	}

	public function test_a_running_campaign_renews_from_the_day_after_it_ends(): void {
		$end    = time() + ( 3 * DAY_IN_SECONDS );
		$source = $this->campaign( Post_Statuses::LIVE, time() - ( 20 * DAY_IN_SECONDS ), $end );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );

		$this->assertIsInt( $renewal );
		$zone = wp_timezone()->getName();
		$day  = Campaign_Rules::day_start_ts( $end, $zone );
		$this->assertSame( Campaign_Rules::fixed_end_ts( $day, 1, $zone ) + 1, $this->campaigns->start_ts( $renewal ) );
		$this->assertGreaterThan( $end, $this->campaigns->start_ts( $renewal ) );
	}

	public function test_a_flight_is_renewed_once(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );

		wp_set_current_user( $this->advertiser );
		$first  = $this->renewals->accept( $source, 45000 );
		$second = $this->renewals->accept( $source, 45000 );

		$this->assertIsInt( $first );
		$this->assertWPError( $second );
		$this->assertSame( 'aggr_renewal_taken', $second->get_error_code() );
		$this->assertSame( 1, $this->count_renewal_drafts() );
	}

	public function test_a_busy_source_is_retryable_rather_than_reported_renewed(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$lock   = 'aggr_transition_' . get_current_blog_id() . '_' . $source;
		$other  = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( 1, (int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		wp_set_current_user( $this->advertiser );

		try {
			$busy = $this->renewals->accept( $source, 45000 );
			$this->assertWPError( $busy );
			$this->assertSame( 'aggr_renewal_failed', $busy->get_error_code() );
			$this->assertSame( 0, $this->count_renewal_drafts() );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		$this->assertIsInt( $this->renewals->accept( $source, 45000 ) );
		$this->assertSame( 1, $this->count_renewal_drafts() );
	}

	public function test_a_changed_price_is_refused_and_nothing_is_made(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 50000 );

		wp_set_current_user( $this->advertiser );
		$result = $this->renewals->accept( $source, 45000 );

		$this->assertWPError( $result );
		$this->assertSame( 'aggr_renewal_price_changed', $result->get_error_code() );
		$this->assertSame( 409, $result->get_error_data()['status'] );
		$this->assertSame( 0, $this->count_renewal_drafts() );

		// The price now shown is accepted, and it is the renewal's price: the
		// one billing invoices at approval, not the source's older one.
		$renewal = $this->renewals->accept( $source, 50000 );
		$this->assertIsInt( $renewal );
		$this->assertSame( 50000, $this->campaigns->budget_cents( $renewal ) );
		$this->assertSame( 'USD', $this->campaigns->currency( $renewal ) );
		$this->assertNotSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $renewal ), 'Repricing to the accepted price is not a change a reviewer must see.' );
	}

	public function test_a_withdrawn_package_cannot_be_renewed(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 0 );

		wp_set_current_user( $this->advertiser );
		$result = $this->renewals->accept( $source, 45000 );

		$this->assertWPError( $result );
		$this->assertSame( 'aggr_renewal_package_unavailable', $result->get_error_code() );
		$this->assertNull( $this->renewals->terms( $source ) );
	}

	public function test_a_campaign_not_yet_running_cannot_be_renewed(): void {
		$source = $this->campaign( Post_Statuses::DRAFT );

		wp_set_current_user( $this->advertiser );
		$result = $this->renewals->accept( $source, 45000 );

		$this->assertWPError( $result );
		$this->assertSame( 'aggr_renewal_not_renewable', $result->get_error_code() );
	}

	public function test_another_organization_cannot_renew_or_decline(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );

		wp_set_current_user( $this->stranger );
		$accept  = $this->renewals->accept( $source, 45000 );
		$decline = $this->renewals->decline( $source );

		$this->assertWPError( $accept );
		$this->assertSame( 'aggr_forbidden', $accept->get_error_code() );
		$this->assertWPError( $decline );
		$this->assertSame( 'aggr_forbidden', $decline->get_error_code() );
		$this->assertNull( $this->rows->for_source( $source ) );
		$this->assertSame( 0, $this->count_renewal_drafts() );
	}

	public function test_a_failed_acceptance_discards_its_copy_and_can_be_retried(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );

		// Without its ad, the copy is not ready to submit.
		foreach ( $this->creatives->for_campaign( $source ) as $creative ) {
			wp_delete_post( $creative['id'], true );
		}

		wp_set_current_user( $this->advertiser );
		$result = $this->renewals->accept( $source, 45000 );

		$this->assertWPError( $result );
		$this->assertSame( 0, $this->count_renewal_drafts() );

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( Renewal_Repository::FAILED, $row['state'] );
		$this->assertSame( (string) $result->get_error_code(), $row['last_error_code'] );
		$this->assertContains( 'renewal.failed', $this->events( $source ) );
		$this->assertSame( 'recommended', Plugin::instance()->container()->get( \Aggressive\Ads\Install\Publisher_Health::class )->renewals_test()['status'] );

		$this->assertTrue( $this->rows->claim_acceptance( $source, $this->advertiser, time() ) );
	}

	public function test_a_renewal_refused_at_submission_leaves_nothing_behind(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );

		// The copy is made and dated, then refused by the submit check.
		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 0 );

		wp_set_current_user( $this->advertiser );
		$result = $this->renewals->accept( $source, 45000 );

		$this->assertWPError( $result );
		$this->assertSame( 'aggr_campaign_invalid', $result->get_error_code() );
		$this->assertSame( 0, $this->count_renewal_drafts() );
	}

	public function test_declining_closes_the_offer_once(): void {
		$source = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, time() + ( 3 * DAY_IN_SECONDS ) );
		$this->assertTrue( $this->renewals->offer_as_system( $source ) );

		wp_set_current_user( $this->advertiser );
		$this->assertTrue( $this->renewals->decline( $source ) );

		$again = $this->renewals->decline( $source );
		$this->assertWPError( $again );
		$this->assertSame( 'aggr_renewal_not_open', $again->get_error_code() );

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( Renewal_Repository::DECLINED, $row['state'] );
		$this->assertContains( 'renewal.declined', $this->events( $source ) );

		// A running campaign does not show a declined offer again.
		$this->assertNull( Plugin::instance()->container()->get( Renewal_View_Data::class )->for_campaign( $source ) );
	}

	public function test_an_unanswered_offer_expires(): void {
		$source = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, time() + DAY_IN_SECONDS );
		$this->assertTrue( $this->renewals->offer_as_system( $source ) );

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( $this->campaigns->end_ts( $source ) + Campaign_Renewals::OFFER_LIFETIME, $row['expires_at'] );

		$this->assertSame( 0, $this->rows->expire_due( $row['expires_at'] - 1, 10 ) );
		$this->assertSame( 1, $this->rows->expire_due( $row['expires_at'], 10 ) );

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( Renewal_Repository::EXPIRED, $row['state'] );
	}

	public function test_the_ending_soon_sweep_offers_once_and_links_the_offer(): void {
		$source = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, time() + ( 3 * DAY_IN_SECONDS ) );
		$sweep  = Plugin::instance()->container()->get( Ending_Soon_Notifier::class );

		$sweep->notify();

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( Renewal_Repository::OFFERED, $row['state'] );

		$sent = array_values( array_filter( $this->mail, static fn ( array $mail ): bool => 'advertiser@example.test' === $mail['to'] ) );
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( '#aggr-renewal-heading', (string) $sent[0]['message'] );

		delete_option( 'aggr_ending_soon_cursor' );
		$sweep->notify();

		$offers = array_filter( $this->events( $source ), static fn ( string $event ): bool => 'renewal.offered' === $event );
		$this->assertCount( 1, $offers );
	}

	public function test_staff_offer_in_bulk_and_advertisers_cannot(): void {
		$live  = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, time() + ( 9 * DAY_IN_SECONDS ) );
		$draft = $this->campaign( Post_Statuses::DRAFT );
		$bulk  = Plugin::instance()->container()->get( Campaign_Bulk_Actions::class );

		wp_set_current_user( $this->advertiser );
		$refused = $bulk->run( Campaign_Bulk_Actions::ACTION_OFFER_RENEWAL, array( $live ) );
		$this->assertWPError( $refused );
		$this->assertNull( $this->rows->for_source( $live ) );

		wp_set_current_user( $this->reviewer );
		$result = $bulk->run( Campaign_Bulk_Actions::ACTION_OFFER_RENEWAL, array( $live, $draft ) );

		$this->assertIsArray( $result );
		$outcomes = array_column( $result, 'outcome', 'id' );
		$this->assertSame( Campaign_Bulk_Actions::DONE, $outcomes[ $live ] );
		$this->assertSame( Campaign_Bulk_Actions::REFUSED, $outcomes[ $draft ] );

		$row = $this->rows->for_source( $live );
		$this->assertNotNull( $row );
		$this->assertSame( Renewal_Repository::OFFERED, $row['state'] );
		$this->assertNull( $this->rows->for_source( $draft ) );
	}

	public function test_only_one_request_can_claim_an_acceptance_until_it_goes_stale(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$now    = time();
		$this->assertTrue( $this->rows->offer( $source, $this->org_id, $now + DAY_IN_SECONDS, $now ) );
		$this->assertFalse( $this->rows->offer( $source, $this->org_id, $now + DAY_IN_SECONDS, $now ) );

		$this->assertTrue( $this->rows->claim_acceptance( $source, $this->advertiser, $now ) );
		$this->assertFalse( $this->rows->claim_acceptance( $source, $this->advertiser, $now + 1 ) );

		// A claim whose request died is free again once stale, and not before.
		$this->assertFalse( $this->rows->claim_acceptance( $source, $this->advertiser, $now + Renewal_Repository::STALE_ACCEPT ) );
		$this->assertTrue( $this->rows->claim_acceptance( $source, $this->advertiser, $now + Renewal_Repository::STALE_ACCEPT + 1 ) );

		// Once a campaign is recorded, nothing claims it again.
		$this->assertTrue( $this->rows->complete_acceptance( $source, 999, 45000, 'USD' ) );
		$this->assertFalse( $this->rows->claim_acceptance( $source, $this->advertiser, $now + YEAR_IN_SECONDS ) );
		$this->assertFalse( $this->rows->decline( $source, $this->advertiser, $now ) );
	}

	public function test_only_staff_offer_a_renewal(): void {
		$source = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, time() + ( 9 * DAY_IN_SECONDS ) );

		wp_set_current_user( $this->advertiser );
		$refused = $this->renewals->offer( $source );
		$this->assertWPError( $refused );
		$this->assertSame( 'aggr_forbidden', $refused->get_error_code() );
		$this->assertNull( $this->rows->for_source( $source ) );

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $this->renewals->offer( $source ) );
		$this->assertContains( 'renewal.offered', $this->events( $source ) );
	}

	public function test_deleting_the_renewal_leaves_the_source_renewable_again(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->renewals->accept( $source, 45000 );
		$this->assertIsInt( $renewal );
		$this->assertNull( $this->renewals->terms( $source ) );

		wp_delete_post( $renewal, true );

		$row = $this->rows->for_source( $source );
		$this->assertNotNull( $row );
		$this->assertSame( 0, $row['renewal_campaign_id'] );
		$this->assertNotNull( $this->renewals->terms( $source ) );
		$this->assertIsInt( $this->renewals->accept( $source, 45000 ) );
	}

	public function test_deleting_the_source_forgets_its_renewal(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$this->assertTrue( $this->renewals->offer_as_system( $source ) );

		wp_delete_post( $source, true );

		$this->assertNull( $this->rows->for_source( $source ) );
	}

	public function test_the_portal_panel_and_the_review_screen_show_the_renewal(): void {
		$source = $this->campaign( Post_Statuses::COMPLETE );
		$view   = Plugin::instance()->container()->get( Renewal_View_Data::class );

		wp_set_current_user( $this->advertiser );
		$panel = $view->for_campaign( $source );

		$this->assertIsArray( $panel );
		$this->assertSame( 'open', $panel['state'] );
		$this->assertSame( 45000, $panel['price_minor'] );
		$this->assertStringContainsString( '450', (string) $panel['price_text'] );
		$this->assertFalse( $panel['can_decline'] );

		$renewal = $this->renewals->accept( $source, 45000 );
		$this->assertIsInt( $renewal );

		$panel = $view->for_campaign( $source );
		$this->assertIsArray( $panel );
		$this->assertSame( 'renewed', $panel['state'] );
		$this->assertStringContainsString( (string) $renewal, (string) $panel['renewed_url'] );

		wp_set_current_user( $this->reviewer );
		$detail = Plugin::instance()->container()->get( Review_Data::class )->campaign( $renewal );
		$this->assertIsArray( $detail );
		$this->assertSame( $this->campaigns->title( $source ), $detail['renewal_of'] );

		$plain = Plugin::instance()->container()->get( Review_Data::class )->campaign( $source );
		$this->assertIsArray( $plain );
		$this->assertSame( '', $plain['renewal_of'] );
	}

	/**
	 * A campaign with an ad, in the given status.
	 *
	 * @param string $status Status.
	 * @param int    $start  Start; default 40 days ago.
	 * @param int    $end    End; default yesterday.
	 * @return int
	 */
	private function campaign( string $status, int $start = 0, int $end = 0 ): int {
		wp_set_current_user( $this->advertiser );

		$campaign_id = $this->editor->create( 'Spring flight' );
		$this->assertIsInt( $campaign_id );

		$this->assertTrue(
			$this->campaigns->update_draft(
				$campaign_id,
				array(
					'package_id'    => $this->package_id,
					'placement_ids' => array( $this->placement_id ),
					'budget_cents'  => 45000,
					'currency'      => 'USD',
					'start_ts'      => 0 === $start ? time() - ( 40 * DAY_IN_SECONDS ) : $start,
					'end_ts'        => 0 === $end ? time() - DAY_IN_SECONDS : $end,
				)
			)
		);

		$creative_id = $this->creatives->create(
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
		$path = wp_tempnam( 'aggr-renewal' );
		$this->assertNotFalse( file_put_contents( $path, (string) ob_get_clean() ) );
		$this->temporary[] = $path;

		$stored = Plugin::instance()->container()->get( Private_Storage::class )->store( $path, 'png' );
		$this->assertIsArray( $stored );

		$this->creatives->record_upload(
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

		if ( Post_Statuses::DRAFT !== $status ) {
			wp_update_post(
				array(
					'ID'          => $campaign_id,
					'post_status' => $status,
				)
			);
		}

		wp_set_current_user( 0 );

		return $campaign_id;
	}

	/**
	 * Gives the renewal a different click URL as it is submitted, as one
	 * edited away from its source would have.
	 *
	 * @param int $source_id Source campaign.
	 * @return \Closure The hook, to remove.
	 */
	private function change_renewal_links( int $source_id ): \Closure {
		$change = static function ( string $new_status, string $old_status, \WP_Post $post ) use ( $source_id ): void {
			if ( Post_Statuses::SUBMITTED === $new_status && Post_Types::CAMPAIGN === $post->post_type && $post->ID !== $source_id ) {
				update_post_meta( $post->ID, Campaign_Repository::META_DEFAULT_CLICK_URL, 'https://example.com/a-different-page' );
			}
		};

		add_action( 'transition_post_status', $change, 10, 3 );

		return $change;
	}

	/**
	 * Renewal campaigns made so far.
	 *
	 * @return int
	 */
	private function count_renewal_drafts(): int {
		$found = get_posts(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => array_keys( get_post_stati() ),
				'numberposts' => 100,
			)
		);

		return count( array_filter( $found, static fn ( \WP_Post $post ): bool => str_ends_with( $post->post_title, ' (renewal)' ) ) );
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
