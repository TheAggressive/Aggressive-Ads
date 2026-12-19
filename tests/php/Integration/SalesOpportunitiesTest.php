<?php
/**
 * Sales opportunities: what is suggested, what is not, and dismissing one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Sales_Opportunity_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\Sales_Opportunity_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Renewals;
use Aggressive\Ads\Workflow\Proposals;
use Aggressive\Ads\Workflow\Sales_Opportunities;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Through the real campaign, line-item, renewal, shortfall and proposal
 * writers. See docs/platform-opportunities.md.
 */
final class SalesOpportunitiesTest extends WP_UnitTestCase {

	/**
	 * What stands.
	 *
	 * @var Sales_Opportunity_Repository
	 */
	private Sales_Opportunity_Repository $rows;

	/**
	 * Dismissals.
	 *
	 * @var Sales_Opportunities
	 */
	private Sales_Opportunities $workflow;

	/**
	 * The staff list.
	 *
	 * @var Sales_Opportunity_Data
	 */
	private Sales_Opportunity_Data $data;

	/**
	 * A reviewer, signed in.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * An active package with one placement.
	 *
	 * @var int
	 */
	private int $package;

	/**
	 * Its placement.
	 *
	 * @var int
	 */
	private int $placement;

	public function set_up(): void {
		parent::set_up();

		$services       = Plugin::instance()->container();
		$this->rows     = $services->get( Sales_Opportunity_Repository::class );
		$this->workflow = $services->get( Sales_Opportunities::class );
		$this->data     = $services->get( Sales_Opportunity_Data::class );

		update_option( 'timezone_string', 'UTC' );

		$this->placement = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_title'  => 'Homepage leaderboard',
			)
		);
		update_post_meta( $this->placement, Placement_Repository::META_IS_ACTIVE, 1 );

		$this->package = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Homepage month',
			)
		);
		add_post_meta( $this->package, Package_Repository::META_PLACEMENT_ID, $this->placement );
		update_post_meta( $this->package, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $this->package, Package_Repository::META_PRICE_CENTS, 45000 );
		update_post_meta( $this->package, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $this->package, Package_Repository::META_IS_ACTIVE, 1 );

		$this->reviewer = (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		wp_set_current_user( $this->reviewer );
	}

	public function test_the_table_has_the_declared_shape(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion.
		$this->assertSame( Publisher_Schema::sales_dismissals_columns(), $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->rows->table_name() ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion; the unique subject key is "one dismissal each".
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $this->rows->table_name() ), ARRAY_A );
		$this->assertSame( Publisher_Schema::sales_dismissals_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );
	}

	public function test_a_running_campaign_is_suggested_only_inside_the_window(): void {
		$org    = $this->org();
		$inside = $this->campaign( $org, Post_Statuses::LIVE, 13 );
		$paused = $this->campaign( $org, Post_Statuses::PAUSED, 5 );
		$this->campaign( $org, Post_Statuses::LIVE, 15 );
		$this->campaign( $org, Post_Statuses::SCHEDULED, 10 );
		$this->campaign( $org, Post_Statuses::LIVE, -1 );
		$this->campaign( $org, Post_Statuses::LIVE, 0 );

		// The nearest end first.
		$this->assertSame( array( $paused, $inside ), $this->subjects( Sales_Opportunity_Rules::ENDING_SOON ) );
	}

	public function test_a_renewal_made_or_declined_closes_the_suggestion_but_an_open_offer_does_not(): void {
		$org      = $this->org();
		$offered  = $this->campaign( $org, Post_Statuses::LIVE, 3 );
		$declined = $this->campaign( $org, Post_Statuses::LIVE, 4 );
		$renewed  = $this->campaign( $org, Post_Statuses::LIVE, 5 );
		$offers   = Plugin::instance()->container()->get( Renewal_Repository::class );
		$now      = time();

		foreach ( array( $offered, $declined, $renewed ) as $campaign ) {
			$this->assertTrue( Plugin::instance()->container()->get( Campaign_Renewals::class )->offer( $campaign ) );
		}

		$this->assertTrue( $offers->decline( $declined, 1, $now ) );
		$this->assertTrue( $offers->claim_acceptance( $renewed, 1, $now ) );
		$this->assertTrue( $offers->complete_acceptance( $renewed, $this->campaign( $org, Post_Statuses::SUBMITTED, 40 ), 45000, 'USD' ) );

		$this->assertSame( array( $offered ), $this->subjects( Sales_Opportunity_Rules::ENDING_SOON ) );
	}

	public function test_a_make_good_and_a_suspended_advertiser_are_not_renewal_leads(): void {
		$make_good = $this->campaign( $this->org(), Post_Statuses::LIVE, 5 );
		$this->assertTrue( ( new Make_Good_Repository() )->mark( $make_good, 12345 ) );

		$suspended = $this->org();
		$this->campaign( $suspended, Post_Statuses::LIVE, 5 );
		$lapsed = $this->org();
		$this->campaign( $lapsed, Post_Statuses::COMPLETE, -40 );

		$orgs = Plugin::instance()->container()->get( Org_Repository::class );
		$this->assertTrue( $orgs->set_state( $suspended, Org_Repository::STATE_SUSPENDED ) );
		$this->assertTrue( $orgs->set_state( $lapsed, Org_Repository::STATE_SUSPENDED ) );

		$this->assertSame( array(), $this->subjects( Sales_Opportunity_Rules::ENDING_SOON ) );
		$this->assertSame( array(), $this->subjects( Sales_Opportunity_Rules::LAPSED ) );

		$this->assertTrue( $orgs->set_state( $lapsed, Org_Repository::STATE_ACTIVE ) );
		$this->assertSame( array( $lapsed ), $this->subjects( Sales_Opportunity_Rules::LAPSED ) );
	}

	public function test_an_advertiser_lapses_on_their_last_campaign_and_not_forever(): void {
		$lapsed = $this->org();
		$this->campaign( $lapsed, Post_Statuses::COMPLETE, -200 );
		$last = $this->campaign( $lapsed, Post_Statuses::COMPLETE, -45 );
		$this->campaign( $lapsed, Post_Statuses::CANCELLED, -2 );

		$recent = $this->org();
		$this->campaign( $recent, Post_Statuses::COMPLETE, -45 );
		$this->campaign( $recent, Post_Statuses::COMPLETE, -29 );

		$this->campaign( $this->org(), Post_Statuses::COMPLETE, -366 );

		$later = $this->org();
		$this->campaign( $later, Post_Statuses::COMPLETE, -31 );

		$found = $this->rows->slice( Sales_Opportunity_Rules::LAPSED, time(), 0, 10 );

		// The most recently lapsed first.
		$this->assertSame( array( $later, $lapsed ), array_column( (array) $found, 'subject_id' ) );
		$this->assertSame( $last, $found[1]['campaign_id'] );
	}

	/**
	 * Anything booked closes it, including a campaign still in review, whose
	 * line item is only a draft.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function statuses(): array {
		return array(
			'draft'     => array( Post_Statuses::DRAFT, true ),
			'cancelled' => array( Post_Statuses::CANCELLED, true ),
			'rejected'  => array( Post_Statuses::REJECTED, true ),
			'submitted' => array( Post_Statuses::SUBMITTED, false ),
			'review'    => array( Post_Statuses::REVIEW, false ),
			'changes'   => array( Post_Statuses::CHANGES, false ),
			'approved'  => array( Post_Statuses::APPROVED, false ),
			'scheduled' => array( Post_Statuses::SCHEDULED, false ),
			'live'      => array( Post_Statuses::LIVE, false ),
			'paused'    => array( Post_Statuses::PAUSED, false ),
		);
	}

	/**
	 * A booked campaign ends the lapse; one that is not booked does not.
	 *
	 * @dataProvider statuses
	 *
	 * @param string $status Status of the advertiser's other campaign.
	 * @param bool   $lapsed Whether they still count as lapsed.
	 */
	public function test_anything_booked_means_the_advertiser_has_not_lapsed( string $status, bool $lapsed ): void {
		$org = $this->org();
		$this->campaign( $org, Post_Statuses::COMPLETE, -60 );
		$this->campaign( $org, $status, 30 );

		$this->assertSame( $lapsed ? array( $org ) : array(), $this->subjects( Sales_Opportunity_Rules::LAPSED ) );
	}

	public function test_an_open_proposal_means_somebody_is_already_on_it(): void {
		$org = $this->org();
		$this->campaign( $org, Post_Statuses::COMPLETE, -60 );
		$this->assertSame( array( $org ), $this->subjects( Sales_Opportunity_Rules::LAPSED ) );

		$proposals = Plugin::instance()->container()->get( Proposals::class );
		$proposal  = $proposals->create( $org, $this->reviewer );
		$this->assertIsInt( $proposal );
		$this->assertSame( array(), $this->subjects( Sales_Opportunity_Rules::LAPSED ) );

		$this->assertNotWPError( $proposals->withdraw( $proposal ) );
		$this->assertSame( array( $org ), $this->subjects( Sales_Opportunity_Rules::LAPSED ) );
	}

	public function test_under_delivery_stands_until_it_is_resolved(): void {
		$short  = $this->shortfall( Shortfall_Repository::UNDERDELIVERED );
		$behind = $this->shortfall( Shortfall_Repository::AT_RISK );
		$this->shortfall( Shortfall_Repository::MET );

		$this->assertSame( array( $short ), $this->subjects( Sales_Opportunity_Rules::UNDER_DELIVERED ) );
		$this->assertSame( array( $behind ), $this->subjects( Sales_Opportunity_Rules::BEHIND_PACE ) );

		$this->assertTrue( ( new Shortfall_Repository() )->waive( $short, $this->reviewer, 'Agreed.', time() ) );
		$this->assertSame( array(), $this->subjects( Sales_Opportunity_Rules::UNDER_DELIVERED ) );
	}

	public function test_a_dismissed_suggestion_stays_away_until_its_fact_changes(): void {
		$org      = $this->org();
		$campaign = $this->campaign( $org, Post_Statuses::LIVE, 5 );
		$other    = $this->campaign( $org, Post_Statuses::LIVE, 6 );
		$fact     = $this->fact( Sales_Opportunity_Rules::ENDING_SOON, $campaign );

		$this->assertTrue( $this->workflow->dismiss( Sales_Opportunity_Rules::ENDING_SOON, $campaign, $fact, ' Seasonal; call in March. ' ) );
		$this->assertSame( array( $other ), $this->subjects( Sales_Opportunity_Rules::ENDING_SOON ) );

		$events = array_values( array_filter( ( new Audit_Repository() )->for_object( 'campaign', $campaign, $org ), static fn ( array $event ): bool => 'opportunity.dismissed' === $event['event'] ) );
		$this->assertCount( 1, $events );
		$this->assertSame( $this->reviewer, (int) $events[0]['actor_user_id'] );

		// Extended by a day: a different end, so the conversation is open again.
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, $fact + DAY_IN_SECONDS );
		$this->assertTrue( Plugin::instance()->container()->get( Line_Item_Repository::class )->sync_default_from_campaign( $campaign ) );
		$this->assertContains( $campaign, $this->subjects( Sales_Opportunity_Rules::ENDING_SOON ) );

		// And can be set aside again on the new fact.
		$this->assertTrue( $this->workflow->dismiss( Sales_Opportunity_Rules::ENDING_SOON, $campaign, $fact + DAY_IN_SECONDS, 'Still seasonal.' ) );
		$this->assertSame( array( $other ), $this->subjects( Sales_Opportunity_Rules::ENDING_SOON ) );
	}

	public function test_dismissing_changes_nothing_else(): void {
		$short = $this->shortfall( Shortfall_Repository::UNDERDELIVERED );

		$this->assertTrue( $this->workflow->dismiss( Sales_Opportunity_Rules::UNDER_DELIVERED, $short, $this->fact( Sales_Opportunity_Rules::UNDER_DELIVERED, $short ), 'Handled by phone.' ) );

		$this->assertSame( array(), $this->subjects( Sales_Opportunity_Rules::UNDER_DELIVERED ) );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, ( new Shortfall_Repository() )->find( $short )['state'] ?? '', 'Still waiting on the Under-delivery screen.' );
	}

	public function test_a_dismissal_needs_staff_a_reason_and_the_fact_as_it_stands(): void {
		$campaign = $this->campaign( $this->org(), Post_Statuses::LIVE, 5 );
		$kind     = Sales_Opportunity_Rules::ENDING_SOON;
		$fact     = $this->fact( $kind, $campaign );

		$this->assertSame( 'aggr_opportunity_reason_required', $this->workflow->dismiss( $kind, $campaign, $fact, "  \n " )->get_error_code() );
		$this->assertSame( 'aggr_opportunity_reason_required', $this->workflow->dismiss( $kind, $campaign, $fact, str_repeat( 'x', 501 ) )->get_error_code() );
		$this->assertSame( 'aggr_opportunity_changed', $this->workflow->dismiss( $kind, $campaign, $fact + 1, 'Stale page.' )->get_error_code() );
		$this->assertSame( 'aggr_opportunity_changed', $this->workflow->dismiss( $kind, $campaign + 999, $fact, 'No such row.' )->get_error_code() );
		$this->assertSame( 'aggr_opportunity_changed', $this->workflow->dismiss( 'made_up', $campaign, $fact, 'No such kind.' )->get_error_code() );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
		$this->assertSame( 'aggr_forbidden', $this->workflow->dismiss( $kind, $campaign, $fact, 'Not staff.' )->get_error_code() );

		$this->assertSame( array( $campaign ), $this->subjects( $kind ) );
	}

	public function test_the_list_runs_the_kinds_in_order_with_their_facts(): void {
		$lapsed = $this->org( 'Lapsed Ltd' );
		$this->campaign( $lapsed, Post_Statuses::COMPLETE, -45 );
		$ending = $this->campaign( $this->org( 'Ending Ltd' ), Post_Statuses::LIVE, 5 );
		$this->shortfall( Shortfall_Repository::AT_RISK );
		$this->shortfall( Shortfall_Repository::UNDERDELIVERED );

		$view = $this->data->view( '', 1 );
		$this->assertIsArray( $view );
		$this->assertSame( 4, $view['total'] );
		$this->assertSame( Sales_Opportunity_Rules::KINDS, array_column( $view['rows'], 'kind' ) );

		$under = self::facts( $view['rows'][0] );
		$this->assertSame( '400 of 1,000 impressions', $under['Delivered'] );
		$this->assertStringContainsString( 'page=aggr-shortfalls', $view['rows'][0]['actionUrl'] );

		$row   = $view['rows'][2];
		$facts = self::facts( $row );
		$this->assertSame( 'ENDING LTD', $row['organization'], 'Organization names are stored in capitals.' );
		$this->assertSame( 'Not offered yet', $facts['Renewal'] );
		$this->assertStringContainsString( 'USD 450.00', $facts['Next flight'] );
		$this->assertSame( 'Not certain; check the Outlook', $facts['Same placements then'], 'Nothing is forecast, and no forecast is not a yes.' );
		$this->assertSame( 'None offered before', $facts['Earlier renewals'] );
		$this->assertStringContainsString( 'campaign=' . $ending, $row['actionUrl'] );

		$row = $view['rows'][3];
		$this->assertStringContainsString( '45 days ago', self::facts( $row )['Last campaign ended'] );
		$this->assertStringContainsString( 'page=aggr-proposals', $row['actionUrl'] );
		$this->assertStringContainsString( 'organization=' . $lapsed, $row['actionUrl'] );

		$only = $this->data->view( Sales_Opportunity_Rules::LAPSED, 1 );
		$this->assertSame( 1, $only['total'] );
		$this->assertSame( array( Sales_Opportunity_Rules::LAPSED ), array_column( $only['rows'], 'kind' ) );
	}

	public function test_a_campaign_whose_package_is_withdrawn_says_so_and_points_to_a_proposal(): void {
		$this->campaign( $this->org(), Post_Statuses::LIVE, 5 );
		update_post_meta( $this->package, Package_Repository::META_IS_ACTIVE, 0 );

		$row = $this->data->view( Sales_Opportunity_Rules::ENDING_SOON, 1 )['rows'][0];

		$this->assertStringContainsString( 'no longer offered', self::facts( $row )['Renewal'] );
		$this->assertArrayNotHasKey( 'Next flight', self::facts( $row ) );
		$this->assertStringContainsString( 'page=aggr-proposals', $row['actionUrl'] );
	}

	public function test_earlier_answers_are_counted_for_the_same_advertiser_only(): void {
		$org    = $this->org();
		$offers = Plugin::instance()->container()->get( Renewal_Repository::class );
		$now    = time();

		foreach ( array( $org, $org, $this->org() ) as $owner ) {
			$old = $this->campaign( $owner, Post_Statuses::COMPLETE, -90 );
			$this->assertTrue( $offers->offer( $old, $owner, $now + DAY_IN_SECONDS, $now ) );
			$this->assertTrue( $offers->decline( $old, 1, $now ) );
		}

		$this->campaign( $org, Post_Statuses::LIVE, 5 );

		$row = $this->data->view( Sales_Opportunity_Rules::ENDING_SOON, 1 )['rows'][0];
		$this->assertSame( '0 accepted, 2 declined, 0 unanswered', self::facts( $row )['Earlier renewals'] );
	}

	public function test_a_failed_read_is_an_error_and_never_an_empty_list(): void {
		global $wpdb;

		$this->campaign( $this->org(), Post_Statuses::LIVE, 5 );

		$table = $this->rows->table_name();
		$break = static fn ( string $query ): string => str_contains( $query, $table ) ? 'SELECT broken FROM nowhere_at_all' : $query;
		$quiet = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		$view = $this->data->view( '', 1 );
		$kept = $this->rows->standing( Sales_Opportunity_Rules::ENDING_SOON, 1, 1, time() );

		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $quiet );

		$this->assertWPError( $view );
		$this->assertSame( 'aggr_opportunities_unavailable', $view->get_error_code() );
		$this->assertNull( $kept );
	}

	public function test_a_full_page_stays_within_a_query_budget(): void {
		global $wpdb;

		for ( $i = 0; $i < Sales_Opportunity_Data::PER_PAGE + 1; $i++ ) {
			$this->campaign( $this->org(), Post_Statuses::LIVE, 5 );
		}

		wp_cache_flush();
		$before = $wpdb->num_queries;
		$view   = $this->data->view( '', 1 );
		$spent  = $wpdb->num_queries - $before;

		$this->assertCount( Sales_Opportunity_Data::PER_PAGE, $view['rows'] );
		$this->assertSame( Sales_Opportunity_Data::PER_PAGE + 1, $view['total'] );
		$this->assertCount( 1, $this->data->view( '', 2 )['rows'] );

		// Ending soon is the dearest kind: each row reads its renewal row and
		// one availability answer per placement.
		$this->assertLessThanOrEqual( 20 + ( 5 * Sales_Opportunity_Data::PER_PAGE ), $spent );
	}

	public function test_the_routes_are_for_staff(): void {
		$campaign = $this->campaign( $this->org(), Post_Statuses::LIVE, 5 );
		$fact     = $this->fact( Sales_Opportunity_Rules::ENDING_SOON, $campaign );

		do_action( 'rest_api_init' );

		$list    = new WP_REST_Request( 'GET', '/aggr/v1/sales/opportunities' );
		$dismiss = new WP_REST_Request( 'POST', '/aggr/v1/sales/opportunities/dismiss' );
		$dismiss->set_body_params(
			array(
				'kind'       => Sales_Opportunity_Rules::ENDING_SOON,
				'subject_id' => $campaign,
				'fact'       => $fact,
				'reason'     => 'Handled.',
			)
		);

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
		$this->assertSame( 403, rest_do_request( $list )->get_status() );
		$this->assertSame( 403, rest_do_request( $dismiss )->get_status() );

		wp_set_current_user( $this->reviewer );
		$this->assertSame( 1, rest_do_request( $list )->get_data()['total'] );
		$this->assertSame( 200, rest_do_request( $dismiss )->get_status() );
		$this->assertSame( 0, rest_do_request( $list )->get_data()['total'] );
		$this->assertSame( 409, rest_do_request( $dismiss )->get_status() );

		$list->set_param( 'kind', 'made_up' );
		$this->assertSame( 400, rest_do_request( $list )->get_status() );
	}

	/**
	 * An organization, through its writer.
	 *
	 * @param string $name Name.
	 */
	private function org( string $name = 'Opportunity org' ): int {
		$owner = (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$org   = Plugin::instance()->container()->get( Org_Repository::class )->create_for_owner( $name . ( 'Opportunity org' === $name ? ' ' . $owner : '' ), $owner );
		$this->assertIsInt( $org );

		return $org;
	}

	/**
	 * A 30-day campaign and its default line item.
	 *
	 * @param int    $org    Organization.
	 * @param string $status Campaign status.
	 * @param int    $ends   Days from now it ends; 0 for open-ended.
	 */
	private function campaign( int $org, string $status, int $ends ): int {
		$end      = 0 === $ends ? 0 : time() + ( $ends * DAY_IN_SECONDS );
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => 'Opportunity flight',
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $org );
		update_post_meta( $campaign, Campaign_Repository::META_PACKAGE_ID, $this->package );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, ( 0 === $end ? time() : $end ) - ( 30 * DAY_IN_SECONDS ) );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end );
		add_post_meta( $campaign, Campaign_Repository::META_PLACEMENT_ID, $this->placement );

		$this->assertIsArray( Plugin::instance()->container()->get( Line_Item_Repository::class )->ensure_default( $campaign ) );

		return $campaign;
	}

	/**
	 * A measured flight in one shortfall state, ended long ago enough to
	 * belong to no other kind.
	 *
	 * @param string $state Shortfall state.
	 * @return int Shortfall id.
	 */
	private function shortfall( string $state ): int {
		$org      = $this->org();
		$campaign = $this->campaign( $org, Shortfall_Repository::AT_RISK === $state ? Post_Statuses::LIVE : Post_Statuses::COMPLETE, Shortfall_Repository::AT_RISK === $state ? 20 : -3 );
		$item     = Plugin::instance()->container()->get( Line_Item_Repository::class )->default_for_campaign( $campaign );
		$rows     = new Shortfall_Repository();
		$flight   = array(
			'campaign_id'   => $campaign,
			'line_item_id'  => (int) ( $item['id'] ?? 0 ),
			'org_id'        => $org,
			'metric'        => 'impressions',
			'goal'          => 1000,
			'delivered'     => 400,
			'threshold_pct' => 90,
		);

		$this->assertTrue( Shortfall_Repository::AT_RISK === $state ? $rows->mark_at_risk( $flight, time() ) : $rows->record_final( $flight, $state, time() ) );

		return (int) ( $rows->for_line_item( $flight['line_item_id'] )['id'] ?? 0 );
	}

	/**
	 * Subjects of one kind, in the order listed.
	 *
	 * @param string $kind Kind.
	 * @return list<int>
	 */
	private function subjects( string $kind ): array {
		$found = $this->rows->slice( $kind, time(), 0, 50 );
		$this->assertIsArray( $found );
		$this->assertSame( count( $found ), $this->rows->count( $kind, time() ), 'The count and the rows answer one question.' );

		return array_column( $found, 'subject_id' );
	}

	/**
	 * The fact one suggestion stands on.
	 *
	 * @param string $kind    Kind.
	 * @param int    $subject Subject.
	 */
	private function fact( string $kind, int $subject ): int {
		$facts = array_column( (array) $this->rows->slice( $kind, time(), 0, 50 ), 'fact', 'subject_id' );

		return $facts[ $subject ] ?? 0;
	}

	/**
	 * A row's facts by label.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, string>
	 */
	private static function facts( array $row ): array {
		return array_column( $row['facts'], 'value', 'label' );
	}
}
