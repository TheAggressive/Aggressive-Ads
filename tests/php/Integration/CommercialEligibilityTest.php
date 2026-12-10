<?php
/**
 * Holding a sold campaign until it is paid.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Domain\Transition_Table;
use Aggressive\Ads\Install\Billing_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Migration_Map;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Clock;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Commercial_Accounts;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Commercial_Overrides;
use Aggressive\Ads\Workflow\Transition_Guards;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Prepay holds, invoice terms release, overrides expire, and what was sold
 * before billing is grandfathered.
 */
final class CommercialEligibilityTest extends WP_UnitTestCase {

	/**
	 * Campaign persistence.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * The projection.
	 *
	 * @var Commercial_Eligibility_Repository
	 */
	private Commercial_Eligibility_Repository $rows;

	/**
	 * The standing.
	 *
	 * @var Commercial_Eligibility
	 */
	private Commercial_Eligibility $eligibility;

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

		$container         = Plugin::instance()->container();
		$this->campaigns   = $container->get( Campaign_Repository::class );
		$this->rows        = $container->get( Commercial_Eligibility_Repository::class );
		$this->eligibility = $container->get( Commercial_Eligibility::class );
		$this->orders      = $container->get( Order_Repository::class );

		( new Commercial_Account_Repository() )->install_table();
		$this->orders->install_table();
		$this->rows->install_table();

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
	 * Turns the billing module on or off, as any writer of the option does.
	 *
	 * @param bool $on Whether billing is on.
	 */
	private function billing( bool $on ): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = $on;

		update_option( Settings::OPTION, $settings );
	}

	/**
	 * A campaign at a price, whose start has arrived unless told otherwise.
	 *
	 * @param string $status Campaign status.
	 * @param int    $amount Minor units; 0 for free.
	 * @param int    $start  Start timestamp.
	 */
	private function campaign( string $status, int $amount = 45000, int $start = 0 ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
			)
		);

		update_post_meta( $id, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $id, Campaign_Repository::META_BUDGET_CENTS, $amount );
		update_post_meta( $id, Campaign_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $id, Campaign_Repository::META_START_TS, 0 === $start ? time() - HOUR_IN_SECONDS : $start );
		update_post_meta( $id, Campaign_Repository::META_END_TS, time() + WEEK_IN_SECONDS );

		return $id;
	}

	/**
	 * The lifecycle with the real eligibility guard; validation, publication
	 * and the provider side of pause and resume are stand-ins.
	 */
	private function machine(): Campaign_State_Machine {
		return new Campaign_State_Machine(
			$this->campaigns,
			new Audit_Repository(),
			new Transition_Guards(
				$this->campaigns,
				array(
					Transition_Table::GUARD_APPROVABLE => static fn (): bool => true,
					Transition_Table::GUARD_COMMERCIALLY_ELIGIBLE => $this->eligibility->as_guard(),
				)
			),
			array(
				Transition_Table::EFFECT_PUBLISH   => static fn (): bool => true,
				Transition_Table::EFFECT_SUPPRESS  => static fn (): bool => true,
				Transition_Table::EFFECT_RESUME    => static fn (): bool => true,
				Transition_Table::EFFECT_UNPUBLISH => static fn (): bool => true,
			)
		);
	}

	/**
	 * Approves a campaign in review through the lifecycle.
	 *
	 * @param int $campaign_id Campaign in review.
	 */
	private function approve( int $campaign_id ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::APPROVED ) );
	}

	/**
	 * Audit events recorded for a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<string>
	 */
	private function events( int $campaign_id ): array {
		return array_values( array_column( ( new Audit_Repository() )->for_object( 'campaign', $campaign_id, $this->org_id ), 'event' ) );
	}

	/**
	 * Plugin-wide audit events, oldest first.
	 *
	 * @return array<int, string>
	 */
	private function plugin_events(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the audit table.
		return $wpdb->get_col( $wpdb->prepare( 'SELECT event FROM %i WHERE object_type = %s ORDER BY id', ( new Audit_Repository() )->table_name(), 'plugin' ) );
	}

	/**
	 * An order's state, voided or not.
	 *
	 * @param int $order_id Order.
	 */
	private function order_state( int $order_id ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the orders table.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT state FROM %i WHERE id = %d', $this->orders->table_name(), $order_id ) );
	}

	/**
	 * Audit events recorded for an order.
	 *
	 * @param int $order_id Order.
	 * @return list<string>
	 */
	private function order_events( int $order_id ): array {
		return array_values( array_column( ( new Audit_Repository() )->for_object( 'order', $order_id, $this->org_id ), 'event' ) );
	}

	/**
	 * Grants an override as a user with a role.
	 *
	 * @param string $role        Role.
	 * @param int    $campaign_id Campaign.
	 * @param int    $until       Expiry.
	 * @return array<string, string>|WP_Error
	 */
	private function override_as( string $role, int $campaign_id, int $until ): array|WP_Error {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		return Plugin::instance()->container()->get( Commercial_Overrides::class )->grant( $campaign_id, $until, 'Paid by bank transfer; reference 4471.' );
	}

	public function test_the_table_has_its_definition_and_a_migration(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->rows->table_name() ) );
		$columns = Billing_Schema::eligibility_columns();

		sort( $live );
		sort( $columns );
		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion; the primary key is what makes the guard one lookup.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $this->rows->table_name() ), ARRAY_A );
		$this->assertSame( Billing_Schema::eligibility_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );

		$this->assertArrayHasKey( 39, Migration_Map::steps( Plugin::instance()->container() ) );
	}

	public function test_only_administrators_may_release_a_held_campaign(): void {
		$this->assertTrue( user_can( self::factory()->user->create( array( 'role' => 'administrator' ) ), Capabilities::OVERRIDE_COMMERCIAL_HOLD ) );
		$this->assertFalse( user_can( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ), Capabilities::OVERRIDE_COMMERCIAL_HOLD ) );
		$this->assertGreaterThanOrEqual( 6, Roles::VERSION );
	}

	public function test_with_billing_off_nothing_is_held_or_written(): void {
		$campaign = $this->campaign( Post_Statuses::REVIEW );

		$this->approve( $campaign );

		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign ) );
		$this->assertNull( $this->rows->find( $campaign ) );
	}

	public function test_a_prepay_sale_is_held_on_approval_and_goes_live_once_paid(): void {
		global $wpdb;

		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW );

		$this->approve( $campaign );

		$this->assertSame( Post_Statuses::APPROVED, $this->campaigns->status( $campaign ), 'An unpaid prepay campaign went live.' );
		$this->assertSame(
			array(
				'state' => Commercial_Standing::HELD,
				'basis' => Commercial_Standing::BASIS_AWAITING_PAYMENT,
			),
			$this->eligibility->standing( $campaign )
		);
		$this->assertNotContains( 'campaign.transition_denied', $this->events( $campaign ), 'Holding a campaign was recorded as a refusal.' );

		Plugin::instance()->container()->get( Campaign_Clock::class )->reconcile_campaign( $campaign );
		$this->assertSame( Post_Statuses::APPROVED, $this->campaigns->status( $campaign ), 'The hourly sweep put an unpaid campaign live.' );

		// The payment slice writes this; standing in for it.
		$order = $this->orders->open_for_campaign( $campaign );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Standing in for the invoice-paid webhook.
		$wpdb->update( $this->orders->table_name(), array( 'state' => Order_Repository::PAID ), array( 'id' => $order['id'] ) );
		$this->eligibility->recompute( $campaign );

		Plugin::instance()->container()->get( Campaign_Clock::class )->reconcile_campaign( $campaign );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign ) );
	}

	public function test_invoice_terms_and_free_campaigns_go_live_on_approval(): void {
		$this->billing( true );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Plugin::instance()->container()->get( Commercial_Accounts::class )->set_terms( $this->org_id, Billing_Terms::INVOICE, 30, 0 );

		$invoiced = $this->campaign( Post_Statuses::REVIEW );
		$free     = $this->campaign( Post_Statuses::REVIEW, 0 );

		$this->approve( $invoiced );
		$this->approve( $free );

		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $invoiced ) );
		$this->assertSame( Commercial_Standing::BASIS_INVOICE_TERMS, $this->rows->find( $invoiced )['basis'] );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $free ) );
		$this->assertNull( $this->rows->find( $free ), 'A free campaign was given a commercial record.' );
	}

	public function test_a_priced_campaign_whose_sale_was_not_recorded_is_held(): void {
		$this->billing( true );

		// Approved with billing on, but no approval ever reached the listener.
		$campaign = $this->campaign( Post_Statuses::APPROVED );

		Plugin::instance()->container()->get( Campaign_Clock::class )->reconcile_campaign( $campaign );

		$this->assertSame( Post_Statuses::APPROVED, $this->campaigns->status( $campaign ) );
		$this->assertSame( Commercial_Standing::BASIS_UNRECORDED, $this->eligibility->standing( $campaign )['basis'] );
	}

	public function test_switching_billing_on_grandfathers_what_was_already_sold(): void {
		$sold     = array(
			$this->campaign( Post_Statuses::APPROVED ),
			$this->campaign( Post_Statuses::SCHEDULED, 45000, time() + WEEK_IN_SECONDS ),
			$this->campaign( Post_Statuses::LIVE ),
			$this->campaign( Post_Statuses::PAUSED ),
		);
		$unsold   = $this->campaign( Post_Statuses::REVIEW );
		$approved = $sold[0];

		$this->billing( true );

		foreach ( $sold as $campaign ) {
			$this->assertSame( Commercial_Standing::BASIS_GRANDFATHERED, $this->rows->find( $campaign )['basis'] ?? null );
		}

		$this->assertNull( $this->rows->find( $unsold ), 'A campaign still in review was grandfathered.' );

		Plugin::instance()->container()->get( Campaign_Clock::class )->reconcile_campaign( $approved );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $approved ) );

		// Re-approving it does not start billing it, and nothing rewrites it.
		do_action( 'aggr_campaign_transitioned', $sold[1], Post_Statuses::REVIEW, Post_Statuses::APPROVED, array() );
		$this->rows->save_standing( $sold[1], Commercial_Standing::HELD, Commercial_Standing::BASIS_AWAITING_PAYMENT );

		$this->assertNull( $this->orders->open_for_campaign( $sold[1] ), 'A grandfathered campaign was billed on re-approval.' );
		$this->assertSame( Commercial_Standing::BASIS_GRANDFATHERED, $this->rows->find( $sold[1] )['basis'] );
	}

	public function test_turning_billing_off_and_on_restores_a_hold_rather_than_forgiving_it(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );

		$this->billing( false );
		$this->assertSame( Commercial_Standing::BASIS_BILLING_OFF, $this->eligibility->standing( $campaign )['basis'] );

		$this->billing( true );
		$this->assertSame(
			array(
				'state' => Commercial_Standing::HELD,
				'basis' => Commercial_Standing::BASIS_AWAITING_PAYMENT,
			),
			$this->eligibility->standing( $campaign ),
			'Switching billing off and on forgave an unpaid campaign.'
		);
	}

	public function test_an_override_releases_a_held_campaign_at_once_and_is_audited(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW );
		$this->approve( $campaign );

		$refused = $this->override_as( Roles::REVIEWER, $campaign, time() + DAY_IN_SECONDS );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'aggr_forbidden', $refused->get_error_code() );

		$too_long = $this->override_as( 'administrator', $campaign, time() + ( Commercial_Standing::MAX_OVERRIDE_DAYS + 1 ) * DAY_IN_SECONDS );
		$this->assertSame( 'aggr_override_invalid', $too_long->get_error_code() );

		$granted = $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS );

		$this->assertIsArray( $granted );
		$this->assertSame( Commercial_Standing::BASIS_OVERRIDE, $granted['basis'] );
		$this->assertSame( Post_Statuses::LIVE, $granted['status'], 'A released campaign waited for the hourly sweep.' );
		$this->assertContains( 'billing.hold_overridden', $this->events( $campaign ) );
		$this->assertSame( Commercial_Standing::BASIS_AWAITING_PAYMENT, $this->rows->find( $campaign )['basis'], 'The override rewrote what the order says.' );
	}

	public function test_a_release_that_was_not_saved_says_so_and_holds(): void {
		global $wpdb;

		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW );
		$this->approve( $campaign );

		$table = $this->rows->table_name();
		$fail  = static fn ( string $query ): string => str_starts_with( $query, "INSERT INTO `{$table}` (campaign_id, state, basis, override_until" ) ? 'SELECT * FROM aggr_no_such_table' : $query;

		add_filter( 'query', $fail );
		$suppressed = $wpdb->suppress_errors( true );
		$granted    = $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail );

		$this->assertInstanceOf( WP_Error::class, $granted );
		$this->assertSame( 'aggr_override_not_saved', $granted->get_error_code() );
		$this->assertSame( Post_Statuses::APPROVED, $this->campaigns->status( $campaign ) );
		$this->assertNotContains( 'billing.hold_overridden', $this->events( $campaign ), 'A release that was not saved was audited as given.' );
	}

	public function test_a_standing_that_was_not_saved_holds_rather_than_keeping_a_stale_release(): void {
		global $wpdb;

		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW );

		// Paid for once; approved again as a new, unpaid prepay sale.
		$this->rows->save_standing( $campaign, Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_PAID );

		$table = $this->rows->table_name();
		$fail  = static fn ( string $query ): string => str_starts_with( $query, "INSERT INTO `{$table}` (campaign_id, state, basis, updated_at)" ) ? 'SELECT * FROM aggr_no_such_table' : $query;

		add_filter( 'query', $fail );
		$suppressed = $wpdb->suppress_errors( true );
		$this->approve( $campaign );
		$wpdb->suppress_errors( $suppressed );
		remove_filter( 'query', $fail );

		$this->assertSame( Post_Statuses::APPROVED, $this->campaigns->status( $campaign ), 'A stale paid row put an unpaid sale live.' );
		$this->assertSame( Commercial_Standing::BASIS_UNRECORDED, $this->eligibility->standing( $campaign )['basis'] );
		$this->assertContains( 'billing.standing_not_saved', $this->events( $campaign ) );
	}

	public function test_an_override_expires_by_itself_and_only_releases_a_held_campaign(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );

		$this->assertIsArray( $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS ) );
		$this->assertSame( Commercial_Standing::ELIGIBLE, $this->eligibility->standing( $campaign )['state'] );

		// The day has passed.
		$this->rows->save_override( $campaign, time() - MINUTE_IN_SECONDS, get_current_user_id(), 'Expired.' );
		$this->assertSame( Commercial_Standing::HELD, $this->eligibility->standing( $campaign )['state'] );

		$free = $this->campaign( Post_Statuses::REVIEW, 0, time() + WEEK_IN_SECONDS );
		$this->approve( $free );
		$this->assertSame( 'aggr_not_held', $this->override_as( 'administrator', $free, time() + DAY_IN_SECONDS )->get_error_code() );
	}

	public function test_pausing_and_resuming_does_not_release_a_held_campaign(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );
		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign ) );

		// A reviewer approves ads; releasing an unpaid one is not theirs to do.
		$reviewer = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		wp_set_current_user( $reviewer );

		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::PAUSED ) );

		// Its start date arrives while it is paused; resuming hands it to the
		// clock, which still holds it for payment.
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - HOUR_IN_SECONDS );
		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::SCHEDULED ) );
		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign ), 'Pause and resume released an unpaid campaign without an override.' );

		// An administrator's override is what lets it go live.
		$this->assertSame( Post_Statuses::LIVE, $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS )['status'] );
	}

	public function test_a_paused_campaign_can_be_released_before_it_is_resumed(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );
		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::PAUSED ) );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - HOUR_IN_SECONDS );

		// The override does not resume it: pausing was somebody's decision.
		$this->assertSame( Post_Statuses::PAUSED, $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS )['status'] );

		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::SCHEDULED ) );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign ) );
	}

	public function test_a_held_campaign_whose_dates_pass_completes_and_cannot_be_released(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );
		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign ) );

		// Never paid, and its whole window has gone by.
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - WEEK_IN_SECONDS );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, time() - DAY_IN_SECONDS );

		// Released now, it would go live for dates that have passed.
		$this->assertSame( 'aggr_campaign_ended', $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS )->get_error_code() );

		$order = $this->orders->open_for_campaign( $campaign );

		$this->assertTrue( $this->machine()->settle( $campaign ) );
		$this->assertSame( Post_Statuses::COMPLETE, $this->campaigns->status( $campaign ), 'A held campaign was stuck after its end date.' );

		// It never ran, so nothing is owed.
		$this->assertNull( $this->orders->open_for_campaign( $campaign ), 'An order stayed open for a campaign that never ran.' );
		$this->assertSame( Order_Repository::VOID, $this->order_state( $order['id'] ) );
	}

	public function test_a_campaign_that_ran_unpaid_still_owes_when_it_is_cancelled(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW );
		$this->approve( $campaign );

		// Released, it goes live, and the first time is recorded.
		$this->assertSame( Post_Statuses::LIVE, $this->override_as( 'administrator', $campaign, time() + DAY_IN_SECONDS )['status'] );
		$first = $this->campaigns->first_live_at( $campaign );
		$this->assertGreaterThan( 0, $first );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::PAUSED ) );
		$this->campaigns->stamp_first_live( $campaign, $first + HOUR_IN_SECONDS );
		$this->assertSame( $first, $this->campaigns->first_live_at( $campaign ), 'Going live again moved when it first ran.' );

		// A stamp of zero is refused, so it can never read as "never ran" and block the real one.
		$fresh = $this->campaign( Post_Statuses::SCHEDULED );
		$this->campaigns->stamp_first_live( $fresh, 0 );
		$this->campaigns->stamp_first_live( $fresh, 1234 );
		$this->assertSame( 1234, $this->campaigns->first_live_at( $fresh ) );

		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::CANCELLED ) );
		$this->assertSame( Order_Repository::OPEN, $this->orders->open_for_campaign( $campaign )['state'] ?? '', 'The order of a campaign that ran was voided.' );
	}

	public function test_cancelling_before_it_ran_voids_an_unpaid_order_and_flags_a_paid_one(): void {
		global $wpdb;

		$this->billing( true );
		$unpaid = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$paid   = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $unpaid );
		$this->approve( $paid );

		$paid_order = $this->orders->open_for_campaign( $paid );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Standing in for the invoice-paid webhook.
		$wpdb->update( $this->orders->table_name(), array( 'state' => Order_Repository::PAID ), array( 'id' => $paid_order['id'] ) );

		// Billing switched off meanwhile: an order left from when it was on is still settled.
		$this->billing( false );
		$this->assertTrue( $this->machine()->apply( $unpaid, Post_Statuses::CANCELLED ) );
		$this->assertTrue( $this->machine()->apply( $paid, Post_Statuses::CANCELLED ) );

		$this->assertNull( $this->orders->open_for_campaign( $unpaid ) );
		$this->assertSame( Order_Repository::PAID, $this->orders->open_for_campaign( $paid )['state'] ?? '', 'A paid order was voided instead of being left for a refund.' );
		$this->assertContains( 'order.paid_unrun', $this->order_events( $paid_order['id'] ) );
	}

	public function test_re_approving_with_nothing_to_bill_voids_the_order_and_releases_the_campaign(): void {
		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );
		$this->assertSame( Commercial_Standing::HELD, $this->eligibility->standing( $campaign )['state'] );

		// Made free, and approved again.
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 0 );
		$this->eligibility->on_transition( $campaign, Post_Statuses::REVIEW, Post_Statuses::APPROVED );

		$this->assertNull( $this->orders->open_for_campaign( $campaign ), 'The order for a sale that no longer exists was left open.' );
		$this->assertSame(
			array(
				'state' => Commercial_Standing::ELIGIBLE,
				'basis' => Commercial_Standing::BASIS_NOT_BILLED,
			),
			$this->eligibility->standing( $campaign )
		);
	}

	public function test_grandfathering_reaches_every_campaign_past_one_batch(): void {
		global $wpdb;

		$count = Commercial_Eligibility_Repository::GRANDFATHER_BATCH + 1;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$rows  = implode( ', ', array_fill( 0, $count, '(%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)' ) );
		$args  = array();

		for ( $i = 0; $i < $count; $i++ ) {
			array_push( $args, Post_Types::CAMPAIGN, Post_Statuses::LIVE, 'Sold', '', '', '', '', '', $now, $now, $now );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Fixture: more campaigns than one batch, faster than the factory; every value is bound.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->posts} (post_type, post_status, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered, post_date, post_date_gmt, post_modified) VALUES {$rows}", $args ) );

		$this->billing( true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion over the projection.
		$grandfathered = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE basis = %s', $this->rows->table_name(), Commercial_Standing::BASIS_GRANDFATHERED ) );

		$this->assertSame( $count, $grandfathered );
		$this->assertContains( 'billing.grandfathered', $this->plugin_events() );
	}

	public function test_billing_stays_off_when_grandfathering_fails(): void {
		global $wpdb;

		// The grandfathering insert fails, as on a lock timeout.
		$table = $this->rows->table_name();
		$fail  = static fn ( string $query ): string => str_starts_with( $query, "INSERT IGNORE INTO `{$table}`" ) ? 'SELECT * FROM aggr_no_such_table' : $query;

		$this->campaign( Post_Statuses::LIVE );
		$this->billing( false );
		$settings   = Plugin::instance()->container()->get( Settings::class );
		$suppressed = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );

		// Switched on by updating the stored settings.
		$this->billing( true );
		$this->assertFalse( $settings->module_enabled( Settings_Schema::MODULE_BILLING ), 'Billing went on with nothing grandfathered.' );

		// And by adding them directly, which no filter sees first.
		$document = $settings->get();

		$document['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		delete_option( Settings::OPTION );
		add_option( Settings::OPTION, $document );
		$this->assertFalse( $settings->module_enabled( Settings_Schema::MODULE_BILLING ), 'Adding the settings switched billing on with nothing grandfathered.' );

		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppressed );
		$this->assertContains( 'billing.grandfather_failed', $this->plugin_events() );

		// Once it can, switching on works.
		$this->billing( true );
		$this->assertTrue( Plugin::instance()->container()->get( Settings::class )->module_enabled( Settings_Schema::MODULE_BILLING ) );
	}

	public function test_saving_the_settings_screen_leaves_billing_as_it_was(): void {
		$this->billing( true );
		$settings = Plugin::instance()->container()->get( Settings::class );
		$document = $settings->get();

		// The screen has no billing control, so its form says off.
		$document['modules'][ Settings_Schema::MODULE_BILLING ] = false;
		$document['brand']['tagline']                           = 'Changed';

		$this->assertTrue( $settings->save( $document ) );
		$this->assertTrue( $settings->module_enabled( Settings_Schema::MODULE_BILLING ), 'Saving the settings screen released every held campaign.' );
		$this->assertSame( 'Changed', $settings->get()['brand']['tagline'] );
	}

	public function test_the_upgrade_switches_off_a_billing_flag_left_by_the_old_switch(): void {
		$this->billing( true );

		Migration_Map::steps( Plugin::instance()->container() )[39]();

		$this->assertFalse( Plugin::instance()->container()->get( Settings::class )->module_enabled( Settings_Schema::MODULE_BILLING ) );
		$this->assertContains( 'billing.stale_switch_cleared', $this->plugin_events() );
	}

	public function test_the_upgrade_records_which_campaigns_already_ran(): void {
		$audit   = new Audit_Repository();
		$live    = $this->campaign( Post_Statuses::LIVE );
		$resumed = $this->campaign( Post_Statuses::SCHEDULED );
		$waiting = $this->campaign( Post_Statuses::SCHEDULED );
		$ended   = $this->campaign( Post_Statuses::COMPLETE );

		// Went live a month ago, was paused and resumed; only the log knows.
		$audit->insert(
			new \Aggressive\Ads\Audit\Audit_Event(
				event: 'campaign.transitioned',
				object_type: 'campaign',
				object_id: $resumed,
				org_id: $this->org_id,
				from_state: Post_Statuses::SCHEDULED,
				to_state: Post_Statuses::LIVE
			)
		);

		// Paused now; went live in a row written before created_at_ts existed.
		$old = $this->campaign( Post_Statuses::PAUSED );
		$audit->insert(
			new \Aggressive\Ads\Audit\Audit_Event(
				event: 'campaign.transitioned',
				object_type: 'campaign',
				object_id: $old,
				org_id: $this->org_id,
				from_state: Post_Statuses::SCHEDULED,
				to_state: Post_Statuses::LIVE
			)
		);
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A row from before created_at_ts was recorded.
		$wpdb->update(
			$audit->table_name(),
			array( 'created_at_ts' => 0 ),
			array(
				'object_id'   => $old,
				'object_type' => 'campaign',
			)
		);

		// And again later, in a row that has its time: that time is the answer.
		$later = $audit->insert(
			new \Aggressive\Ads\Audit\Audit_Event(
				event: 'campaign.transitioned',
				object_type: 'campaign',
				object_id: $old,
				org_id: $this->org_id,
				from_state: Post_Statuses::SCHEDULED,
				to_state: Post_Statuses::LIVE
			)
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Dating the later row.
		$wpdb->update( $audit->table_name(), array( 'created_at_ts' => 1700000000 ), array( 'id' => $later ) );

		Migration_Map::steps( Plugin::instance()->container() )[40]();

		$this->assertSame( 1700000000, $this->campaigns->first_live_at( $old ), 'A row without a time hid the earliest one that has one.' );
		$this->assertGreaterThan( 0, $this->campaigns->first_live_at( $old ), 'A campaign that ran before created_at_ts existed was stamped as never having run.' );
		$this->assertGreaterThan( 0, $this->campaigns->first_live_at( $live ), 'A live campaign whose log was pruned was not recorded as having run.' );
		$this->assertGreaterThan( 0, $this->campaigns->first_live_at( $resumed ) );
		$this->assertSame( 0, $this->campaigns->first_live_at( $waiting ), 'A campaign that never ran was recorded as having run.' );
		$this->assertSame( 0, $this->campaigns->first_live_at( $ended ), 'A finished campaign was given a stamp it cannot use.' );
	}

	public function test_the_route_is_capability_gated_and_thin(): void {
		do_action( 'rest_api_init', rest_get_server() );

		$this->billing( true );
		$campaign = $this->campaign( Post_Statuses::REVIEW, 45000, time() + WEEK_IN_SECONDS );
		$this->approve( $campaign );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/campaigns/' . $campaign . '/commercial-override' );
		$request->set_body_params(
			array(
				'until'  => gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ),
				'reason' => 'Paid by bank transfer.',
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Commercial_Standing::BASIS_OVERRIDE, $response->get_data()['basis'] );
	}
}
