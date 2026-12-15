<?php
/**
 * Under-delivery: detection and the waive decision.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Rollup_Reconciler;
use Aggressive\Ads\Workflow\Shortfall_Detector;
use Aggressive\Ads\Workflow\Shortfalls;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * P20 shortfall detection, through the real line-item and rollup writers.
 */
final class ShortfallsTest extends WP_UnitTestCase {

	/**
	 * The organization.
	 *
	 * @var int
	 */
	private int $org;

	/**
	 * When the finished flights in these tests ended.
	 *
	 * @var int
	 */
	private int $ended;

	/**
	 * Line items.
	 *
	 * @var Line_Item_Repository
	 */
	private Line_Item_Repository $items;

	/**
	 * Shortfall rows.
	 *
	 * @var Shortfall_Repository
	 */
	private Shortfall_Repository $rows;

	/**
	 * The sweep.
	 *
	 * @var Shortfall_Detector
	 */
	private Shortfall_Detector $detector;

	public function set_up(): void {
		parent::set_up();

		$services       = Plugin::instance()->container();
		$this->items    = $services->get( Line_Item_Repository::class );
		$this->rows     = $services->get( Shortfall_Repository::class );
		$this->detector = $services->get( Shortfall_Detector::class );

		$owner     = (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$org       = $services->get( Org_Repository::class )->create_for_owner( 'Shortfall org ' . $owner, $owner );
		$this->org = (int) $org;

		update_option( 'timezone_string', 'UTC' );

		$this->ended = strtotime( gmdate( 'Y-m-d', time() - ( 3 * DAY_IN_SECONDS ) ) . ' 12:00:00 UTC' );

		// Measuring started before these flights ended, and their last day
		// is final.
		update_option( Shortfall_Repository::OPTION_SINCE, $this->ended - ( 30 * DAY_IN_SECONDS ), false );
		update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', $this->ended ), false );
		delete_option( Shortfall_Detector::OPTION_CURSOR );
	}

	public function test_the_table_has_the_declared_shape(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $this->rows->table_name() ) );
		$columns = Publisher_Schema::shortfalls_columns();

		sort( $live );
		sort( $columns );
		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion; the unique line_item key is "measured once".
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $this->rows->table_name() ), ARRAY_A );
		$this->assertSame( Publisher_Schema::shortfalls_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );
	}

	public function test_a_finished_flight_below_the_threshold_is_recorded_once(): void {
		$short = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 89 );
		$met   = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 90 );

		$this->assertSame( 1, $this->detector->measure_finished( time() ) );
		$this->assertSame( 0, $this->detector->measure_finished( time() ), 'Measured once.' );
		$this->assertSame( array(), $this->rows->unmeasured_flights( $this->rows->since(), time(), 100 ), 'A measured flight leaves the sweep.' );

		$row = $this->rows->for_line_item( $short['id'] );
		$this->assertNotNull( $row );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $row['state'] );
		$this->assertSame( 100, $row['goal'] );
		$this->assertSame( 89, $row['delivered'] );
		$this->assertSame( 90, $row['threshold_pct'] );
		$this->assertSame( $this->org, $row['org_id'] );
		$this->assertContains( 'shortfall.recorded', $this->events( $short['campaign_id'] ) );

		// Exactly the threshold is not a shortfall.
		$this->assertSame( Shortfall_Repository::MET, $this->rows->for_line_item( $met['id'] )['state'] ?? '' );
		$this->assertNotContains( 'shortfall.recorded', $this->events( $met['campaign_id'] ) );
	}

	public function test_a_clicks_goal_is_measured_in_clicks(): void {
		$flight = $this->flight( Post_Statuses::COMPLETE, 'clicks', 10, 1000, 5 );

		$this->detector->measure_finished( time() );

		$row = $this->rows->for_line_item( $flight['id'] );
		$this->assertSame( 'clicks', $row['metric'] ?? '' );
		$this->assertSame( 5, $row['delivered'] ?? -1 );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $row['state'] ?? '' );
	}

	public function test_a_flight_waits_until_its_last_day_is_final(): void {
		$flight = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );

		update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', $this->ended - DAY_IN_SECONDS ), false );
		$this->detector->measure_finished( time() );
		$this->assertNull( $this->rows->for_line_item( $flight['id'] ) );

		update_option( Rollup_Reconciler::OPTION, gmdate( 'Y-m-d', $this->ended ), false );
		$this->detector->measure_finished( time() );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows->for_line_item( $flight['id'] )['state'] ?? '' );
	}

	public function test_flights_that_ended_before_measuring_started_are_never_measured(): void {
		$flight = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );

		update_option( Shortfall_Repository::OPTION_SINCE, $this->ended + 1, false );
		$this->detector->measure_finished( time() );

		$this->assertNull( $this->rows->for_line_item( $flight['id'] ) );

		// With no start recorded, nothing is measured rather than all history.
		delete_option( Shortfall_Repository::OPTION_SINCE );
		$this->detector->measure_finished( time() );

		$this->assertNull( $this->rows->for_line_item( $flight['id'] ) );
	}

	public function test_a_time_based_or_unfinished_flight_is_not_measured(): void {
		$none    = $this->flight( Post_Statuses::COMPLETE, 'none', 0, 0 );
		$running = $this->flight( Post_Statuses::LIVE, 'impressions', 100, 10 );

		$this->detector->measure_finished( time() );

		$this->assertNull( $this->rows->for_line_item( $none['id'] ) );
		$this->assertNull( $this->rows->for_line_item( $running['id'] ) );
	}

	public function test_the_threshold_is_the_setting(): void {
		$flight = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 95 );

		$this->set_threshold( 100 );
		$this->detector->measure_finished( time() );

		$row = $this->rows->for_line_item( $flight['id'] );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $row['state'] ?? '' );
		$this->assertSame( 100, $row['threshold_pct'] ?? 0 );
	}

	public function test_a_running_flight_behind_pace_is_at_risk_until_it_recovers_or_ends(): void {
		$now    = time();
		$flight = $this->flight( Post_Statuses::LIVE, 'impressions', 1000, 100, 0, $now - ( 20 * DAY_IN_SECONDS ), $now + ( 10 * DAY_IN_SECONDS ) );

		$this->detector->watch_running( $now );
		$this->assertSame( Shortfall_Repository::AT_RISK, $this->rows->for_line_item( $flight['id'] )['state'] ?? '' );

		// Still behind, with more delivered: the row shows the new count.
		$this->deliver( $flight, 200, 0 );
		$this->detector->watch_running( $now );
		$this->assertSame( 300, (int) ( $this->rows->for_line_item( $flight['id'] )['delivered'] ?? 0 ) );

		// Catches up: the projection is removed.
		$this->deliver( $flight, 400, 0 );
		$this->detector->watch_running( $now );
		$this->assertNull( $this->rows->for_line_item( $flight['id'] ) );

		// Falls behind again, then ends short: the at-risk row becomes the fact.
		$young = $this->flight( Post_Statuses::LIVE, 'impressions', 1000, 100, 0, $now - ( 20 * DAY_IN_SECONDS ), $now + ( 10 * DAY_IN_SECONDS ) );
		$this->detector->watch_running( $now );
		$this->assertSame( Shortfall_Repository::AT_RISK, $this->rows->for_line_item( $young['id'] )['state'] ?? '' );

		$this->finish( $young['campaign_id'] );
		$this->assertSame( 1, $this->detector->measure_finished( time() ) );
		$this->assertSame( Shortfall_Repository::UNDERDELIVERED, $this->rows->for_line_item( $young['id'] )['state'] ?? '' );
	}

	public function test_a_sweep_with_nothing_changed_writes_nothing(): void {
		$now = time();
		$this->flight( Post_Statuses::LIVE, 'impressions', 1000, 100, 0, $now - ( 20 * DAY_IN_SECONDS ), $now + ( 10 * DAY_IN_SECONDS ) );
		$this->flight( Post_Statuses::LIVE, 'impressions', 1000, 700, 0, $now - ( 20 * DAY_IN_SECONDS ), $now + ( 10 * DAY_IN_SECONDS ) );

		$this->detector->watch_running( $now );
		delete_option( Shortfall_Detector::OPTION_CURSOR );

		$table  = $this->rows->table_name();
		$writes = 0;
		$count  = static function ( string $query ) use ( $table, &$writes ): string {
			if ( str_contains( $query, $table ) && 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE)/i', $query ) ) {
				++$writes;
			}

			return $query;
		};

		add_filter( 'query', $count );
		$this->detector->watch_running( $now );
		remove_filter( 'query', $count );

		$this->assertSame( 0, $writes, 'One flagged and one on-pace flight, both unchanged: no writes.' );
	}

	public function test_a_running_flight_before_half_way_is_not_at_risk(): void {
		$now    = time();
		$flight = $this->flight( Post_Statuses::LIVE, 'impressions', 1000, 0, 0, $now - ( 5 * DAY_IN_SECONDS ), $now + ( 25 * DAY_IN_SECONDS ) );

		$this->detector->watch_running( $now );

		$this->assertNull( $this->rows->for_line_item( $flight['id'] ) );
	}

	public function test_a_shortfall_is_waived_once_with_a_reason_by_staff_who_publish(): void {
		$flight = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );
		$this->detector->measure_finished( time() );
		$id = (int) ( $this->rows->for_line_item( $flight['id'] )['id'] ?? 0 );

		$waive = Plugin::instance()->container()->get( Shortfalls::class );

		$no_publish = (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		get_userdata( $no_publish )->add_cap( Capabilities::PUBLISH, false );
		wp_set_current_user( $no_publish );
		$this->assertSame( 'aggr_forbidden', $waive->waive( $id, 'Client agreed.' )->get_error_code() );

		$reviewer = (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		wp_set_current_user( $reviewer );
		$this->assertSame( 'aggr_shortfall_reason_required', $waive->waive( $id, '   ' )->get_error_code() );
		$this->assertTrue( $waive->waive( $id, 'Client agreed the shortfall in writing.' ) );
		$this->assertSame( 'aggr_shortfall_not_open', $waive->waive( $id, 'Again.' )->get_error_code() );

		$row = $this->rows->find( $id );
		$this->assertSame( Shortfall_Repository::WAIVED, $row['state'] ?? '' );
		$this->assertSame( $reviewer, $row['resolved_by'] ?? 0 );
		$this->assertSame( 'Client agreed the shortfall in writing.', $row['resolution_reason'] ?? '' );
		$this->assertContains( 'shortfall.waived', $this->events( $flight['campaign_id'] ) );
	}

	public function test_an_at_risk_flight_cannot_be_waived(): void {
		$now    = time();
		$flight = $this->flight( Post_Statuses::LIVE, 'impressions', 1000, 100, 0, $now - ( 20 * DAY_IN_SECONDS ), $now + ( 10 * DAY_IN_SECONDS ) );
		$this->detector->watch_running( $now );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$result = Plugin::instance()->container()->get( Shortfalls::class )->waive( (int) $this->rows->for_line_item( $flight['id'] )['id'], 'Not yet.' );

		$this->assertSame( 'aggr_shortfall_not_open', $result->get_error_code() );
	}

	public function test_the_rest_list_is_for_staff_and_shows_what_needs_a_decision(): void {
		$short = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );
		$this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 100 );
		$this->detector->measure_finished( time() );

		do_action( 'rest_api_init' );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/aggr/v1/delivery/shortfalls' ) )->get_status() );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/aggr/v1/delivery/shortfalls' ) );
		$this->assertSame( 200, $response->get_status() );

		$data = $response->get_data();
		$this->assertSame( 1, $data['total'] );
		$this->assertSame( $short['campaign_id'], $data['rows'][0]['campaignId'] );
		$this->assertSame( 'Shortfall flight', $data['rows'][0]['campaign'] );

		$waive = new WP_REST_Request( 'POST', '/aggr/v1/delivery/shortfalls/' . $data['rows'][0]['id'] . '/waive' );
		$waive->set_param( 'reason', 'Make-good not wanted.' );
		$this->assertSame( 200, rest_do_request( $waive )->get_status() );
		$this->assertSame( 0, rest_do_request( new WP_REST_Request( 'GET', '/aggr/v1/delivery/shortfalls' ) )->get_data()['total'] );
	}

	public function test_the_list_costs_the_same_however_many_rows(): void {
		$data = Plugin::instance()->container()->get( \Aggressive\Ads\Admin\Shortfall_Data::class );

		$this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );
		$this->detector->measure_finished( time() );
		$one = $this->queries( static fn () => $data->view( '', 1 ) );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );
		}
		$this->detector->measure_finished( time() );
		$six = $this->queries( static fn () => $data->view( '', 1 ) );

		$this->assertSame( 6, count( $data->view( '', 1 )['rows'] ) );
		$this->assertSame( $one, $six, 'No query per row.' );
	}

	public function test_site_health_flags_a_shortfall_left_undecided_for_two_weeks(): void {
		global $wpdb;

		$health = Plugin::instance()->container()->get( \Aggressive\Ads\Install\Publisher_Health::class );
		$this->assertSame( 'good', $health->shortfalls_test()['status'] );

		$flight = $this->flight( Post_Statuses::COMPLETE, 'impressions', 100, 10 );
		$this->detector->measure_finished( time() );
		$this->assertSame( 'good', $health->shortfalls_test()['status'], 'Recorded today: not yet overdue.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ages the fact; nothing writes an old detection time.
		$wpdb->update( $this->rows->table_name(), array( 'detected_at' => time() - ( 15 * DAY_IN_SECONDS ) ), array( 'line_item_id' => $flight['id'] ) );
		$this->assertSame( 'recommended', $health->shortfalls_test()['status'] );
	}

	/**
	 * A campaign and its default line item, through the real writers, with
	 * delivery recorded.
	 *
	 * @param string $status      Campaign status.
	 * @param string $goal        Goal type.
	 * @param int    $amount      Goal.
	 * @param int    $impressions Impressions delivered.
	 * @param int    $clicks      Clicks delivered.
	 * @param int    $start       Start, or 0 for 30 days before the end.
	 * @param int    $end         End, or 0 for the test's ended time.
	 * @return array{id: int, campaign_id: int, revision: int}
	 */
	private function flight( string $status, string $goal, int $amount, int $impressions, int $clicks = 0, int $start = 0, int $end = 0 ): array {
		$end   = 0 === $end ? $this->ended : $end;
		$start = 0 === $start ? $end - ( 30 * DAY_IN_SECONDS ) : $start;

		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => 'Shortfall flight',
			)
		);
		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $this->org );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, $end );

		$row = $this->items->ensure_default( $campaign );
		$this->assertIsArray( $row );
		$this->assertIsInt(
			$this->items->update(
				$row['id'],
				$campaign,
				array(
					'goal_type'   => $goal,
					'goal_amount' => $amount,
				),
				$row['revision']
			)
		);

		$plan = $this->items->default_for_campaign( $campaign );
		$this->assertIsArray( $plan );

		$flight = array(
			'id'          => (int) $plan['id'],
			'campaign_id' => $campaign,
			'revision'    => (int) $plan['revision'],
		);
		$this->deliver( $flight, $impressions, $clicks );

		return $flight;
	}

	/**
	 * Records delivery through the rollup writer.
	 *
	 * @param array{id: int, campaign_id: int} $flight      Flight.
	 * @param int                              $impressions Impressions.
	 * @param int                              $clicks      Clicks.
	 * @return void
	 */
	private function deliver( array $flight, int $impressions, int $clicks ): void {
		$writer = new Rollup_Repository();
		$day    = gmdate( 'Y-m-d', $this->ended - DAY_IN_SECONDS );

		// The writer counts one event per call.
		for ( $i = 0; $i < $impressions; $i++ ) {
			$this->assertTrue( $writer->increment( 'impressions', 1, $flight['campaign_id'], $day, $flight['id'], $this->org ) );
		}

		for ( $i = 0; $i < $clicks; $i++ ) {
			$this->assertTrue( $writer->increment( 'clicks', 1, $flight['campaign_id'], $day, $flight['id'], $this->org ) );
		}
	}

	/**
	 * Ends a campaign as the clock would, so its line item follows.
	 *
	 * @param int $campaign Campaign.
	 * @return void
	 */
	private function finish( int $campaign ): void {
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, $this->ended );
		wp_update_post(
			array(
				'ID'          => $campaign,
				'post_status' => Post_Statuses::COMPLETE,
			)
		);
		$this->items->sync_default_from_campaign( $campaign );
	}

	/**
	 * Saves the threshold setting.
	 *
	 * @param int $pct Percent.
	 * @return void
	 */
	private function set_threshold( int $pct ): void {
		$stored                                        = Plugin::instance()->container()->get( Settings::class )->get();
		$stored['delivery']['shortfall_threshold_pct'] = $pct;
		update_option( Settings::OPTION, $stored );
	}

	/**
	 * Queries a call makes, with the object cache cleared first.
	 *
	 * @param callable $call The call.
	 * @return int
	 */
	private function queries( callable $call ): int {
		global $wpdb;

		wp_cache_flush();
		$before = $wpdb->num_queries;
		$call();

		return $wpdb->num_queries - $before;
	}

	/**
	 * Audit event names on a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<string>
	 */
	private function events( int $campaign_id ): array {
		return array_values( array_column( ( new Audit_Repository() )->for_object( 'campaign', $campaign_id, $this->org ), 'event' ) );
	}
}
