<?php
/**
 * Sales opportunities: what is suggested, what is not, and dismissing one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Forecast_Data;
use Aggressive\Ads\Admin\Sales_Opportunity_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Sales_Opportunity_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Renewals;
use Aggressive\Ads\Workflow\Proposals;
use Aggressive\Ads\Workflow\Rollup_Reconciler;
use Aggressive\Ads\Workflow\Sales_Opportunities;
use WP_REST_Request;
use WP_UnitTestCase;
use Aggressive\Ads\Tests\Even_Claim;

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
		update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) );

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

		$found = $this->rows->slice( Sales_Opportunity_Rules::LAPSED, $this->workflow->basis(), 0, 10 );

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
		$this->ad( $this->campaign( $this->org(), Post_Statuses::LIVE, 20 ), array( 10000, 100 ), array( 10000, 50 ) );
		$this->served_with_a_larger_package();

		$view = $this->data->view( '', 1 );
		$this->assertIsArray( $view );
		$this->assertSame( 6, $view['total'] );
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

		$row = $view['rows'][5];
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
		$kept = $this->rows->standing( Sales_Opportunity_Rules::ENDING_SOON, 1, 1, $this->workflow->basis() );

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
	 * Two weeks of one ad, and whether the fall is worth a warning.
	 *
	 * @return array<string, array{0: array{0: int, 1: int}, 1: array{0: int, 1: int}, 2: bool}>
	 */
	public static function weeks(): array {
		return array(
			'halved'                             => array( array( 10000, 100 ), array( 10000, 50 ), true ),
			'fell by exactly the limit'          => array( array( 10000, 100 ), array( 10000, 70 ), true ),
			'fell by just less'                  => array( array( 10000, 100 ), array( 10000, 71 ), false ),
			'halved on half the impressions'     => array( array( 10000, 100 ), array( 5000, 25 ), true ),
			'same rate on half as many'          => array( array( 10000, 100 ), array( 5000, 50 ), false ),
			'at the least evidence'              => array( array( 1000, 40 ), array( 1000, 10 ), true ),
			'too few the week before'            => array( array( 999, 40 ), array( 1000, 10 ), false ),
			'too few last week'                  => array( array( 1000, 40 ), array( 999, 10 ), false ),
			'three clicks then two is a blip'    => array( array( 1000, 3 ), array( 1000, 2 ), false ),
			'nobody clicked in either week'      => array( array( 5000, 0 ), array( 5000, 0 ), false ),
			'every impression clicked, then not' => array( array( 1000, 1000 ), array( 1000, 10 ), true ),
			'rose'                               => array( array( 10000, 50 ), array( 10000, 100 ), false ),
			'a very large campaign'              => array( array( 900000000, 9000000 ), array( 900000000, 4500000 ), true ),
		);
	}

	/**
	 * A fall is a warning only with the evidence behind it.
	 *
	 * @dataProvider weeks
	 *
	 * @param array{0: int, 1: int} $before Impressions and clicks in the first week.
	 * @param array{0: int, 1: int} $after  Impressions and clicks in the second.
	 * @param bool                  $warns  Whether staff are told.
	 */
	public function test_a_click_rate_warning_needs_a_real_fall( array $before, array $after, bool $warns ): void {
		$ad = $this->ad( $this->campaign( $this->org(), Post_Statuses::LIVE, 20 ), $before, $after );

		$this->assertSame( $warns ? array( $ad ) : array(), $this->subjects( Sales_Opportunity_Rules::CLICK_RATE_FELL ) );
	}

	public function test_only_current_ads_of_running_campaigns_are_judged(): void {
		$org    = $this->org();
		$live   = $this->campaign( $org, Post_Statuses::LIVE, 20 );
		$paused = $this->campaign( $org, Post_Statuses::PAUSED, 20 );
		$this->ad( $paused, array( 10000, 100 ), array( 10000, 50 ) );
		$replaced = $this->ad( $live, array( 10000, 100 ), array( 10000, 50 ) );
		$trashed  = $this->ad( $live, array( 10000, 100 ), array( 10000, 50 ) );
		$current  = $this->ad( $live, array( 10000, 100 ), array( 10000, 50 ) );
		update_post_meta( $replaced, Creative_Repository::META_REPLACED_BY, $current );
		wp_trash_post( $trashed );

		$this->assertSame( array( $current ), $this->subjects( Sales_Opportunity_Rules::CLICK_RATE_FELL ) );
	}

	public function test_the_staffs_own_limits_decide_the_warning(): void {
		$this->ad( $this->campaign( $this->org(), Post_Statuses::LIVE, 20 ), array( 10000, 100 ), array( 10000, 50 ) );
		$this->assertCount( 1, $this->subjects( Sales_Opportunity_Rules::CLICK_RATE_FELL ) );

		$this->set_delivery( array( 'click_rate_fall_pct' => 51 ) );
		$this->assertCount( 0, $this->subjects( Sales_Opportunity_Rules::CLICK_RATE_FELL ) );

		$this->set_delivery(
			array(
				'click_rate_fall_pct'        => 50,
				'click_rate_min_impressions' => 10001,
			)
		);
		$this->assertCount( 0, $this->subjects( Sales_Opportunity_Rules::CLICK_RATE_FELL ) );

		$this->set_delivery( array( 'click_rate_min_impressions' => 10000 ) );
		$row = $this->data->view( Sales_Opportunity_Rules::CLICK_RATE_FELL, 1 )['rows'][0];
		$this->assertStringContainsString( 'fell by 50% or more', $row['rule'] );
		$this->assertStringContainsString( 'at least 10,000 impressions', $row['rule'] );
	}

	public function test_nothing_is_judged_before_any_day_is_final(): void {
		$this->ad( $this->campaign( $this->org(), Post_Statuses::LIVE, 20 ), array( 10000, 100 ), array( 10000, 50 ) );
		delete_option( Rollup_Reconciler::OPTION );

		$this->assertSame( array(), $this->subjects( Sales_Opportunity_Rules::CLICK_RATE_FELL ) );
	}

	public function test_a_click_rate_warning_shows_both_weeks_and_lasts_until_the_next(): void {
		$campaign = $this->campaign( $this->org(), Post_Statuses::LIVE, 20 );
		$ad       = $this->ad( $campaign, array( 10000, 100 ), array( 10000, 50 ) );
		$kind     = Sales_Opportunity_Rules::CLICK_RATE_FELL;
		$row      = $this->data->view( $kind, 1 )['rows'][0];
		$facts    = array_column( $row['facts'], 'value' );

		$this->assertSame( 'Homepage leaderboard, Autumn sale', $facts[0] );
		$this->assertSame( '1.00% (100 clicks, 10,000 impressions)', $facts[1] );
		$this->assertSame( '0.50% (50 clicks, 10,000 impressions)', $facts[2] );
		$this->assertSame( '50%', $facts[3] );
		$this->assertStringContainsString( 'campaign=' . $campaign, $row['actionUrl'] );

		$this->assertTrue( $this->workflow->dismiss( $kind, $ad, $row['fact'], 'New artwork is on its way.' ) );
		$this->assertSame( array(), $this->subjects( $kind ) );

		// Another whole week, and the rate has halved again.
		$weeks = $this->workflow->basis()->weeks;
		$this->delivered( $campaign, $ad, $weeks[2], 10000, 25 );
		update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', strtotime( $weeks[2] . ' +6 days UTC' ) ) );
		$this->assertSame( array( $ad ), $this->subjects( $kind ) );
	}

	public function test_a_larger_package_is_suggested_with_both_prices(): void {
		list( $org, $larger, $added ) = $this->served_with_a_larger_package();

		$row   = $this->data->view( Sales_Opportunity_Rules::LARGER_PACKAGE, 1 )['rows'][0];
		$facts = self::facts( $row );

		$this->assertSame( $org, $row['subjectId'] );
		$this->assertSame( 'Homepage month, USD 400.00', $facts['Bought'], 'What they paid, not what it costs now.' );
		$this->assertSame( get_the_title( $larger ) . ', USD 900.00', $facts['Larger package'] );
		$this->assertSame( get_the_title( $added ), $facts['Adds'] );
		$this->assertArrayHasKey( 'Free', $facts );
		$this->assertStringContainsString( 'organization=' . $org, $row['actionUrl'] );

		$this->assertTrue( $this->workflow->dismiss( Sales_Opportunity_Rules::LARGER_PACKAGE, $org, $row['fact'], 'Budget is fixed this year.' ) );
		$this->assertSame( 0, $this->data->view( Sales_Opportunity_Rules::LARGER_PACKAGE, 1 )['total'] );
		$this->assertContains( 'opportunity.dismissed', array_column( ( new Audit_Repository() )->for_object( 'organization', $org, $org ), 'event' ) );
	}

	public function test_a_larger_package_is_suggested_only_while_every_placement_is_free(): void {
		list( , $larger, $added ) = $this->served_with_a_larger_package();
		$outlook                  = Plugin::instance()->container()->get( Forecast_Data::class )->default_window();
		$total                    = fn (): int => $this->data->view( Sales_Opportunity_Rules::LARGER_PACKAGE, 1 )['total'];

		$this->assertSame( 1, $total() );

		// Booked for other dates that only overlap the period, all but one impression.
		$this->book( $added, 99999, gmdate( 'Y-m-d', strtotime( $outlook['to'] . ' UTC' ) ), gmdate( 'Y-m-d', strtotime( $outlook['to'] . ' +9 days UTC' ) ) );
		$this->assertSame( 1, $total() );

		// A goal shares out evenly, and half of this one is more than the one left.
		( new Package_Repository() )->save_terms(
			$larger,
			array(
				'goal_type'   => 'impressions',
				'goal_amount' => 4,
			)
		);
		$this->assertSame( 0, $total() );

		( new Package_Repository() )->save_terms( $larger, array() );
		$this->book( $added, 1, $outlook['from'], $outlook['to'] );
		$this->assertSame( 0, $total() );
	}

	public function test_yesterdays_forecast_serves_until_todays_has_run(): void {
		$this->served_with_a_larger_package( -1 );
		$this->assertSame( 1, $this->data->view( Sales_Opportunity_Rules::LARGER_PACKAGE, 1 )['total'] );
	}

	public function test_no_forecast_is_not_a_free_placement(): void {
		$this->served_with_a_larger_package( -2 );
		$this->assertSame( 0, $this->data->view( Sales_Opportunity_Rules::LARGER_PACKAGE, 1 )['total'] );
	}

	public function test_a_failed_availability_read_is_an_error_and_not_a_sold_out_list(): void {
		global $wpdb;

		$this->served_with_a_larger_package();

		foreach ( array( ( new Forecast_Repository() )->table_name(), ( new Reservation_Repository() )->table_name() ) as $table ) {
			$break = static fn ( string $query ): string => str_contains( $query, $table ) ? 'SELECT broken FROM nowhere_at_all' : $query;
			$quiet = $wpdb->suppress_errors( true );
			add_filter( 'query', $break );
			$view = $this->data->view( '', 1 );
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );

			$this->assertWPError( $view );
		}
	}

	public function test_larger_packages_cost_the_same_however_many_advertisers_there_are(): void {
		global $wpdb;

		$this->served_with_a_larger_package();

		for ( $i = 0; $i < Sales_Opportunity_Data::PER_PAGE; $i++ ) {
			$this->finished( $this->org(), -3, Shortfall_Repository::MET );
			$this->ad( $this->campaign( $this->org(), Post_Statuses::LIVE, 20 ), array( 10000, 100 ), array( 10000, 50 ) );
		}

		foreach ( array( Sales_Opportunity_Rules::LARGER_PACKAGE, Sales_Opportunity_Rules::CLICK_RATE_FELL ) as $kind ) {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$view   = $this->data->view( $kind, 1 );
			$spent  = $wpdb->num_queries - $before;

			$this->assertCount( Sales_Opportunity_Data::PER_PAGE, $view['rows'] );
			// An ad's own record is read per row; nothing else is.
			$this->assertLessThanOrEqual( 25 + ( Sales_Opportunity_Rules::CLICK_RATE_FELL === $kind ? Sales_Opportunity_Data::PER_PAGE : 0 ), $spent, $kind );
		}
	}

	public function test_a_larger_package_is_only_for_an_advertiser_just_well_served(): void {
		$this->served_with_a_larger_package();
		$kind = Sales_Opportunity_Rules::LARGER_PACKAGE;

		$short = $this->org();
		$this->finished( $short, -3, Shortfall_Repository::UNDERDELIVERED );
		$unmeasured = $this->org();
		$this->campaign( $unmeasured, Post_Statuses::COMPLETE, -3 );
		$booked = $this->org();
		$this->finished( $booked, -3, Shortfall_Repository::MET );
		$this->campaign( $booked, Post_Statuses::SUBMITTED, 30 );
		$made_good = $this->org();
		$this->assertTrue( ( new Make_Good_Repository() )->mark( $this->finished( $made_good, -3, Shortfall_Repository::MET ), 12345 ) );
		$later = $this->org();
		$this->finished( $later, -29, Shortfall_Repository::MET );
		$lapsed = $this->org();
		$this->finished( $lapsed, -31, Shortfall_Repository::MET );

		$found = array_column( $this->data->view( $kind, 1 )['rows'], 'subjectId' );

		$this->assertCount( 2, $found );
		$this->assertSame( $later, $found[1], 'The most recent campaign first.' );
		$this->assertSame( array( $lapsed ), $this->subjects( Sales_Opportunity_Rules::LAPSED ), 'In one list or the other, never both.' );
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
	 * A finished campaign with its measured outcome.
	 *
	 * @param int    $org   Organization.
	 * @param int    $ends  Days from now it ended.
	 * @param string $state Shortfall state.
	 * @return int Campaign id.
	 */
	private function finished( int $org, int $ends, string $state ): int {
		$campaign = $this->campaign( $org, Post_Statuses::COMPLETE, $ends );
		$item     = Plugin::instance()->container()->get( Line_Item_Repository::class )->default_for_campaign( $campaign );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 40000 );
		update_post_meta( $campaign, Campaign_Repository::META_CURRENCY, 'USD' );
		$this->assertTrue(
			( new Shortfall_Repository() )->record_final(
				array(
					'campaign_id'   => $campaign,
					'line_item_id'  => (int) ( $item['id'] ?? 0 ),
					'org_id'        => $org,
					'metric'        => 'impressions',
					'goal'          => 1000,
					'delivered'     => 1000,
					'threshold_pct' => 90,
				),
				$state,
				time()
			)
		);

		return $campaign;
	}

	/**
	 * An advertiser whose last campaign met its goal, and a larger package
	 * with both placements forecast.
	 *
	 * @param int $shift Days to move the forecast window by.
	 * @return array{0: int, 1: int, 2: int} Organization, larger package and the placement it adds.
	 */
	private function served_with_a_larger_package( int $shift = 0 ): array {
		$added = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_title'  => 'Homepage sidebar',
			)
		);
		update_post_meta( $added, Placement_Repository::META_IS_ACTIVE, 1 );

		$larger = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Homepage takeover',
			)
		);
		add_post_meta( $larger, Package_Repository::META_PLACEMENT_ID, $this->placement );
		add_post_meta( $larger, Package_Repository::META_PLACEMENT_ID, $added );
		update_post_meta( $larger, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $larger, Package_Repository::META_PRICE_CENTS, 90000 );
		update_post_meta( $larger, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $larger, Package_Repository::META_IS_ACTIVE, 1 );

		$window = Plugin::instance()->container()->get( Forecast_Data::class )->default_window();

		foreach ( array( $this->placement, $added ) as $placement ) {
			$this->assertSame(
				1,
				( new Forecast_Repository() )->record(
					$placement,
					'page',
					gmdate( 'Y-m-d', strtotime( $window['from'] . ' UTC' ) + ( $shift * DAY_IN_SECONDS ) ),
					gmdate( 'Y-m-d', strtotime( $window['to'] . ' UTC' ) + ( $shift * DAY_IN_SECONDS ) ),
					array(
						'estimate'      => 100000,
						'optimistic'    => 120000,
						'confidence'    => 'high',
						'days_observed' => 30,
						'days_forecast' => 30,
					)
				)
			);
		}

		$org = $this->org();
		$this->finished( $org, -3, Shortfall_Repository::MET );

		return array( $org, $larger, $added );
	}

	/**
	 * Another advertiser's booking.
	 *
	 * @param int    $placement Placement.
	 * @param int    $quantity  Impressions.
	 * @param string $from      First day.
	 * @param string $to        Last day.
	 */
	private function book( int $placement, int $quantity, string $from, string $to ): void {
		$claim = ( new Reservation_Repository() )->claim(
			Even_Claim::of(
				array(
					'placement'        => $placement,
					'opportunity'      => 'page',
					'from'             => $from,
					'to'               => $to,
					'campaign'         => 0,
					'org'              => 999,
					'quantity'         => $quantity,
					'capacity'         => 100000,
					'forecast_version' => 1,
				)
			)
		);
		$this->assertSame( '', $claim['refused'] );
	}

	/**
	 * An ad and what it delivered in each of the two weeks compared, with more
	 * on either side that must not count.
	 *
	 * @param int                   $campaign Campaign.
	 * @param array{0: int, 1: int} $before   Impressions and clicks in the first week.
	 * @param array{0: int, 1: int} $after    Impressions and clicks in the second.
	 * @return int Creative id.
	 */
	private function ad( int $campaign, array $before, array $after ): int {
		$weeks = $this->workflow->basis()->weeks;
		$ad    = Plugin::instance()->container()->get( Creative_Repository::class )->create( $campaign, (int) get_post_meta( $campaign, Campaign_Repository::META_ORG_ID, true ), $this->placement, array( 'alt_text' => 'Autumn sale' ) );
		$this->assertGreaterThan( 0, $ad );

		$this->delivered( $campaign, $ad, $weeks[0], $before[0], $before[1] );
		$this->delivered( $campaign, $ad, gmdate( 'Y-m-d', strtotime( $weeks[1] . ' +6 days UTC' ) ), $after[0], $after[1] );
		$this->delivered( $campaign, $ad, gmdate( 'Y-m-d', strtotime( $weeks[0] . ' -1 day UTC' ) ), 5000, 0 );
		$this->delivered( $campaign, $ad, $weeks[2], 5000, 5000 );

		return $ad;
	}

	/**
	 * One day's delivery of one ad: the real writer makes the row, and its
	 * counts are then raised rather than written a thousand times.
	 *
	 * @param int    $campaign Campaign.
	 * @param int    $ad       Creative.
	 * @param string $day      UTC day.
	 * @param int    $shown    Impressions.
	 * @param int    $clicks   Clicks.
	 */
	private function delivered( int $campaign, int $ad, string $day, int $shown, int $clicks ): void {
		global $wpdb;

		$rollups = Plugin::instance()->container()->get( Rollup_Repository::class );
		$this->assertTrue( $rollups->increment( 'impressions', $this->placement, $campaign, $day, 0, 0, $ad ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET impressions = %d, clicks = %d WHERE creative_id = %d AND day_utc = %s', $rollups->table_name(), $shown, $clicks, $ad, $day ) ) );
	}

	/**
	 * Changes some of the delivery settings.
	 *
	 * @param array<string, int> $values Settings.
	 */
	private function set_delivery( array $values ): void {
		$stored             = Plugin::instance()->container()->get( Settings::class )->get();
		$stored['delivery'] = array_merge( $stored['delivery'], $values );
		update_option( Settings::OPTION, $stored );
	}

	/**
	 * Subjects of one kind, in the order listed.
	 *
	 * @param string $kind Kind.
	 * @return list<int>
	 */
	private function subjects( string $kind ): array {
		$found = $this->rows->slice( $kind, $this->workflow->basis(), 0, 50 );
		$this->assertIsArray( $found );
		$this->assertSame( count( $found ), $this->rows->count( $kind, $this->workflow->basis() ), 'The count and the rows answer one question.' );

		return array_column( $found, 'subject_id' );
	}

	/**
	 * The fact one suggestion stands on.
	 *
	 * @param string $kind    Kind.
	 * @param int    $subject Subject.
	 */
	private function fact( string $kind, int $subject ): int {
		$facts = array_column( (array) $this->rows->slice( $kind, $this->workflow->basis(), 0, 50 ), 'fact', 'subject_id' );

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
