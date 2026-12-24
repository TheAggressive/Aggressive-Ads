<?php
/**
 * What a publisher was told, and whether it survives being told otherwise.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Decision_Outcome;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Domain\Forecast_Error;
use Aggressive\Ads\Domain\Supply_Forecast;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Forecast_Recorder;
use Aggressive\Ads\Workflow\Forecast_Scheduler;
use Aggressive\Ads\Workflow\Rollup_Reconciler;
use WP_UnitTestCase;

/**
 * The inventory-commerce contract makes one demand of this table that no
 * amount of care in the caller can satisfy: *forecasts are immutable
 * snapshots; reforecasting creates a new version and preserves observed error
 * for the old one.* A figure a publisher quoted in March has to survive being
 * re-forecast in April, or the error recorded against the March number is
 * measuring whatever the table happens to hold now.
 *
 * So these assert the negatives as much as the positives: what a second
 * forecast must not overwrite, what a second maturing run must not rewrite,
 * and what an open window must not be recorded as.
 */
final class ForecastSnapshotTest extends WP_UnitTestCase {

	/**
	 * Snapshot storage.
	 *
	 * @var Forecast_Repository
	 */
	private Forecast_Repository $forecasts;

	/**
	 * Writer under test.
	 *
	 * @var Forecast_Recorder
	 */
	private Forecast_Recorder $recorder;

	/**
	 * Counter writes.
	 *
	 * @var Decision_Rollup_Repository
	 */
	private Decision_Rollup_Repository $rollups;

	/**
	 * The last day whose counters are sealed.
	 *
	 * @var string
	 */
	private string $last = '';

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install();

		$container       = Plugin::instance()->container();
		$this->forecasts = $container->get( Forecast_Repository::class );
		$this->recorder  = $container->get( Forecast_Recorder::class );
		$this->rollups   = $container->get( Decision_Rollup_Repository::class );

		$this->rollups->install_table();
		$this->forecasts->install_table();

		$this->last = Rollup_Reconciler::latest_closed_day();
	}

	/**
	 * A placement old enough to have history behind it.
	 *
	 * @return int
	 */
	private function placement(): int {
		$created = gmdate( 'Y-m-d H:i:s', time() - 400 * DAY_IN_SECONDS );

		$placement_id = (int) self::factory()->post->create(
			array(
				'post_type'     => Post_Types::PLACEMENT,
				'post_status'   => 'publish',
				'post_name'     => 'slot-' . wp_generate_password( 8, false ),
				'post_title'    => 'Slot',
				'post_date_gmt' => $created,
				'post_date'     => $created,
			)
		);

		update_post_meta( $placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $placement_id, Placement_Repository::META_SIZE, '728x90' );

		return $placement_id;
	}

	/**
	 * A UTC day relative to the last sealed one.
	 *
	 * @param int $ago Days back; negative for the future.
	 * @return string
	 */
	private function day( int $ago ): string {
		return gmdate( 'Y-m-d', strtotime( $this->last . ' 00:00:00 UTC' ) - $ago * DAY_IN_SECONDS );
	}

	/**
	 * Records opportunities through the production write path.
	 *
	 * @param int    $placement Placement post id.
	 * @param int    $from_ago  First day back from the sealed day.
	 * @param int    $to_ago    Last day back, inclusive and smaller.
	 * @param int    $each      Opportunities per day.
	 * @param string $kind      Opportunity kind.
	 */
	private function record_days( int $placement, int $from_ago, int $to_ago, int $each, string $kind = Opportunity::PAGE ): void {
		for ( $ago = $from_ago; $ago >= $to_ago; $ago-- ) {
			$this->rollups->add( $this->day( $ago ), $placement, array( Decision_Outcome::REQUEST => $each ), $kind );
		}
	}

	public function test_a_forecast_is_stored_as_version_one(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );

		$result = $this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 30 );

		$this->assertSame( 1, $result['version'] );
		$this->assertSame( 3500, $result['forecast']['estimate'] );

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) );

		$this->assertIsArray( $stored );
		$this->assertSame( 3500, $stored['estimate'] );
		$this->assertSame( Supply_Forecast::CONFIDENCE_HIGH, $stored['confidence'] );
		$this->assertNull( $stored['actual'], 'A window nobody has measured is not a window that supplied nothing.' );
	}

	public function test_a_snapshot_stores_its_estimate_day_by_day(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 30 );

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) );

		$this->assertIsArray( $stored );
		$this->assertSame( Supply_Forecast::days_in_window( $this->day( -1 ), $this->day( -7 ) ), array_keys( (array) $stored['daily'] ) );
		$this->assertSame( $stored['estimate'], array_sum( (array) $stored['daily'] ), 'The days are the estimate broken down, not a second forecast.' );
	}

	public function test_a_breakdown_that_does_not_add_up_is_not_stored(): void {
		$placement = $this->placement();
		$days      = Supply_Forecast::days_in_window( $this->day( -1 ), $this->day( -3 ) );
		$forecast  = array(
			'estimate'      => 300,
			'optimistic'    => 600,
			'confidence'    => Supply_Forecast::CONFIDENCE_HIGH,
			'days_observed' => 30,
			'days_forecast' => 3,
		);

		$this->forecasts->record( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -3 ), $forecast + array( 'daily' => array_fill_keys( $days, 101 ) ) );

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -3 ) );

		$this->assertIsArray( $stored );
		$this->assertSame( 300, $stored['estimate'], 'The total is still stored.' );
		$this->assertNull( $stored['daily'], 'A breakdown that disagrees with its total would make the days say something the window does not.' );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The column itself: the read above would hide a bad breakdown that was written.
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT daily FROM %i WHERE placement_id = %d', $this->forecasts->table_name(), $placement ) ), 'Not written at all.' );

		$this->forecasts->record( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -3 ), $forecast + array( 'daily' => array_fill_keys( $days, 100 ) ) );

		$this->assertSame( array_fill_keys( $days, 100 ), $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -3 ) )['daily'] ?? null );
	}

	public function test_reforecasting_preserves_what_was_said_before(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );

		// A lean stretch further back, which a wider history would see.
		$this->record_days( $placement, 60, 31, 50 );

		$first = $this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 30 );

		/*
		 * The same window, re-forecast against sixty days rather than thirty.
		 * A quantile over the wider run reaches down into the lean stretch, so
		 * the second answer is genuinely lower — which is the situation the
		 * immutability rule exists for.
		 */
		$second = $this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 60 );

		$this->assertSame( 1, $first['version'] );
		$this->assertSame( 2, $second['version'] );

		$versions = $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) );

		$this->assertCount( 2, $versions );
		$this->assertSame(
			3500,
			$versions[0]['estimate'],
			'The March figure has to survive being told something else in April, or the error recorded against it measures whatever the table holds now.'
		);
		$this->assertLessThan( 3500, $versions[1]['estimate'] );
	}

	public function test_a_forecast_with_no_estimate_is_not_stored(): void {
		/*
		 * Made today, so there is no day it existed for and nothing to draw
		 * from. A placement that merely produced nothing is a different case:
		 * that one has a real zero forecast, which is worth storing.
		 */
		$placement = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_name'   => 'slot-' . wp_generate_password( 8, false ),
			)
		);

		$result = $this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) );

		$this->assertNull( $result['forecast']['estimate'] );
		$this->assertSame(
			0,
			$result['version'],
			'A row with nothing to be wrong about adds a version whose error can never be computed, and makes an unmeasurable placement look re-forecast.'
		);
		$this->assertSame( array(), $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) ) );
	}

	public function test_a_closed_window_records_what_it_actually_supplied(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 40, 15, 500 );

		// A window that has already ended, forecast after the fact so the
		// snapshot exists to be matured.
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ), 40 );
		$this->record_days( $placement, 7, 1, 300 );

		$closed = $this->recorder->mature( $this->last );

		$this->assertSame( 1, $closed );

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ) );

		$this->assertIsArray( $stored );
		$this->assertSame( 2100, $stored['actual'], 'Seven days at three hundred is what the window really produced.' );
	}

	public function test_an_outcome_is_written_once(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 40, 15, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ), 40 );
		$this->record_days( $placement, 7, 1, 300 );

		$this->assertSame( 1, $this->recorder->mature( $this->last ) );

		$written = $this->forecasts->record_actual( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ), 999999 );

		$this->assertSame(
			0,
			$written,
			'A matured figure that can be rewritten is a figure an inconvenient forecast error can be edited out of.'
		);

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ) );

		$this->assertIsArray( $stored );
		$this->assertSame( 2100, $stored['actual'] );
	}

	public function test_every_version_of_a_window_is_judged_against_the_same_outcome(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 40, 15, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ), 40 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ), 40 );
		$this->record_days( $placement, 7, 1, 300 );

		$this->recorder->mature( $this->last );

		$versions = $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ) );

		$this->assertCount( 2, $versions );

		foreach ( $versions as $version ) {
			$this->assertSame(
				2100,
				$version['actual'],
				'Each version forecast the same days, so each one is wrong or right about the same outcome.'
			);
		}
	}

	public function test_an_open_window_is_not_matured(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );

		// A window running into the future: it cannot have supplied anything yet.
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 30 );

		$this->assertSame(
			0,
			$this->recorder->mature( $this->last ),
			'A partial window summed as though it were complete reports every placement as over-forecast — an error that says the model is pessimistic when what happened is that nobody waited.'
		);

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) );

		$this->assertIsArray( $stored );
		$this->assertNull( $stored['actual'] );
	}

	public function test_a_caller_that_asks_too_early_still_matures_nothing(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 30 );

		/*
		 * `awaiting_actuals()` filters windows that have not ended, so the
		 * guards below it are only reached by a caller that asks about a day
		 * the clock has not got to — a wrong argument, or a skewed clock. That
		 * is precisely when a partial window would be written down as an
		 * outcome, so the guards are asserted through it rather than trusted.
		 */
		$this->assertSame(
			0,
			$this->recorder->mature( $this->day( -30 ) ),
			'A window still running cannot have supplied anything, and recording what it has produced so far as its outcome reports the placement as over-forecast for ever.'
		);

		$stored = $this->forecasts->latest( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) );

		$this->assertIsArray( $stored );
		$this->assertNull( $stored['actual'] );
	}

	public function test_a_refresh_window_is_not_judged_by_page_supply(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 40, 0, 100, Opportunity::REFRESH );
		$this->record_days( $placement, 40, 0, 9000, Opportunity::PAGE );

		$this->recorder->snapshot( $placement, Opportunity::REFRESH, $this->day( 7 ), $this->day( 1 ), 40 );
		$this->recorder->mature( $this->last );

		$stored = $this->forecasts->latest( $placement, Opportunity::REFRESH, $this->day( 7 ), $this->day( 1 ) );

		$this->assertIsArray( $stored );
		$this->assertSame(
			700,
			$stored['actual'],
			'Page and refresh are separate inventory. Measuring one against the other would report a refresh forecast as catastrophically low.'
		);
	}

	public function test_a_reversed_window_stores_nothing(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );

		$this->assertSame(
			0,
			$this->forecasts->record(
				$placement,
				Opportunity::PAGE,
				$this->day( -7 ),
				$this->day( -1 ),
				array(
					'estimate'      => 100,
					'optimistic'    => 200,
					'confidence'    => Supply_Forecast::CONFIDENCE_HIGH,
					'days_observed' => 30,
					'days_forecast' => 7,
				)
			)
		);
	}

	public function test_an_unknown_opportunity_stores_nothing(): void {
		$this->assertSame(
			0,
			$this->forecasts->record(
				$this->placement(),
				'invented',
				$this->day( -1 ),
				$this->day( -7 ),
				array(
					'estimate'      => 100,
					'optimistic'    => 200,
					'confidence'    => Supply_Forecast::CONFIDENCE_HIGH,
					'days_observed' => 30,
					'days_forecast' => 7,
				)
			)
		);
	}

	public function test_purging_removes_windows_that_have_ended(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 40, 0, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ), 40 );

		$this->assertCount( 1, $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ) ) );

		$removed = $this->forecasts->purge_through( $this->day( 0 ), 100 );

		$this->assertSame( 1, $removed );
		$this->assertSame( array(), $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 7 ), $this->day( 1 ) ) );
	}

	/**
	 * The daily job purges snapshots past tracking retention.
	 *
	 * It writes a version per placement and kind every day; without the purge
	 * `aggr_forecasts` grew by that much for as long as the site ran.
	 */
	public function test_the_daily_job_purges_snapshots_past_tracking_retention(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 160, 0, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 125 ), $this->day( 120 ), 30 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 15 ), $this->day( 10 ), 30 );

		$this->assertCount( 1, $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 125 ), $this->day( 120 ) ) );

		Plugin::instance()->container()->get( Forecast_Scheduler::class )->run();

		$this->assertSame( array(), $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 125 ), $this->day( 120 ) ), 'A snapshot past retention was kept.' );
		$this->assertCount( 1, $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 15 ), $this->day( 10 ) ), 'A snapshot inside retention was purged.' );
	}

	public function test_purging_leaves_a_window_that_has_not_ended(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 30, 0, 500 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 30 );

		$this->assertSame(
			0,
			$this->forecasts->purge_through( $this->day( 0 ), 100 ),
			'Retention that reached a live window would delete the forecast a publisher is currently selling against.'
		);
		$this->assertCount( 1, $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ) ) );
	}

	/**
	 * Forecasts a window that has already closed, then matures it.
	 *
	 * @param int $placement Placement post id.
	 * @param int $from_ago  First day of the window, back from the sealed day.
	 * @param int $to_ago    Last day of the window, back from the sealed day.
	 * @param int $supplied  What the window really produced, per day.
	 */
	private function closed_window( int $placement, int $from_ago, int $to_ago, int $supplied ): void {
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( $from_ago ), $this->day( $to_ago ), 90 );
		$this->record_days( $placement, $from_ago, $to_ago, $supplied );
		$this->recorder->mature( $this->last );
	}

	public function test_accuracy_reads_what_maturing_wrote(): void {
		$placement = $this->placement();

		// A quiet stretch to forecast from, so the estimate is modest.
		$this->record_days( $placement, 90, 31, 100 );

		$this->closed_window( $placement, 30, 24, 400 );

		$accuracy = $this->recorder->accuracy( $placement, Opportunity::PAGE );

		$this->assertSame(
			1,
			$accuracy['judged'],
			'The read half and the write half have to meet somewhere, and a summary computed from rows nothing produced is arithmetic rather than a measurement.'
		);
		$this->assertSame( 0, $accuracy['oversold'] );
		$this->assertNotNull( $accuracy['mean_absolute'] );
	}

	public function test_a_window_the_placement_could_not_fill_is_counted_as_oversold(): void {
		$placement = $this->placement();

		/*
		 * The window sits outside the history the forecast draws from, which is
		 * what lets the two disagree at all. A window inside its own history is
		 * zero-filled while it is still empty, so the forecast for it comes out
		 * low and the placement beats it — true, and not the case under test.
		 */
		$this->record_days( $placement, 19, 0, 5000 );
		$this->record_days( $placement, 60, 54, 1 );

		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 60 ), $this->day( 54 ), 20 );
		$this->recorder->mature( $this->last );

		$accuracy = $this->recorder->accuracy( $placement, Opportunity::PAGE );

		$this->assertSame( 1, $accuracy['judged'] );
		$this->assertSame(
			1,
			$accuracy['oversold'],
			'This is the case the phase exists to prevent: a publisher sold against inventory that did not arrive.'
		);
	}

	public function test_a_much_revised_window_is_still_one_measurement(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 90, 31, 100 );

		foreach ( array( 90, 60, 45 ) as $history ) {
			$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 30 ), $this->day( 24 ), $history );
		}

		$this->record_days( $placement, 30, 24, 400 );
		$this->recorder->mature( $this->last );

		$this->assertCount(
			3,
			$this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 30 ), $this->day( 24 ) )
		);
		$this->assertSame(
			1,
			$this->recorder->accuracy( $placement, Opportunity::PAGE )['judged'],
			'Four forecasts of one window are four opinions about one outcome. Counting them all weights a much-revised window four times as heavily, and revision usually means somebody was uncertain.'
		);
	}

	public function test_the_newest_judged_version_is_the_one_measured(): void {
		$placement = $this->placement();

		// Two histories that disagree, so the two snapshots do too.
		$this->record_days( $placement, 40, 20, 100 );
		$this->record_days( $placement, 19, 0, 5000 );
		$this->record_days( $placement, 60, 54, 1 );

		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 60 ), $this->day( 54 ), 20 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 60 ), $this->day( 54 ), 41 );
		$this->recorder->mature( $this->last );

		$versions = $this->recorder->history_for( $placement, Opportunity::PAGE, $this->day( 60 ), $this->day( 54 ) );

		$this->assertCount( 2, $versions );
		$this->assertNotSame( $versions[0]['estimate'], $versions[1]['estimate'] );

		$accuracy = $this->recorder->accuracy( $placement, Opportunity::PAGE );

		$this->assertSame( 1, $accuracy['judged'] );
		$this->assertSame(
			(float) abs( 7 - $versions[1]['estimate'] ),
			$accuracy['mean_absolute'],
			'The latest opinion about a window is the one it is judged on. Measuring the first would score the model on a figure it had already replaced.'
		);
	}

	public function test_re_forecasting_a_matured_window_does_not_unjudge_it(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 19, 0, 5000 );
		$this->record_days( $placement, 60, 54, 1 );

		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 60 ), $this->day( 54 ), 20 );
		$this->recorder->mature( $this->last );

		$judged = $this->recorder->accuracy( $placement, Opportunity::PAGE );

		$this->assertSame( 1, $judged['judged'] );

		/*
		 * A window that has already matured, forecast again — comparing a
		 * model against a known outcome is a reasonable thing for staff to do.
		 * The new version carries no actual, because `record_actual()` is
		 * write-once and has already run for this window.
		 */
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( 60 ), $this->day( 54 ), 20 );

		$after = $this->recorder->accuracy( $placement, Opportunity::PAGE );

		$this->assertSame(
			$judged,
			$after,
			'The unmatured newcomer must not become the version measured, or re-forecasting a closed window would quietly erase what the model was judged on.'
		);
	}

	public function test_an_open_window_contributes_nothing_to_accuracy(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 90, 0, 100 );
		$this->recorder->snapshot( $placement, Opportunity::PAGE, $this->day( -1 ), $this->day( -7 ), 90 );

		$accuracy = $this->recorder->accuracy( $placement, Opportunity::PAGE );

		$this->assertSame( 0, $accuracy['judged'] );
		$this->assertNull(
			$accuracy['mean_absolute'],
			'A placement nobody has measured must not read as the most accurate one on the screen.'
		);
	}

	public function test_accuracy_does_not_cross_the_opportunity_grain(): void {
		$placement = $this->placement();

		$this->record_days( $placement, 90, 31, 100 );
		$this->closed_window( $placement, 30, 24, 400 );

		$this->assertSame( 1, $this->recorder->accuracy( $placement, Opportunity::PAGE )['judged'] );
		$this->assertSame(
			0,
			$this->recorder->accuracy( $placement, Opportunity::REFRESH )['judged'],
			'Page and refresh are separate inventory, so one kind\'s accuracy says nothing about the other.'
		);
	}

	public function test_the_container_supplies_both_halves(): void {
		$container = Plugin::instance()->container();

		$this->assertInstanceOf( Forecast_Repository::class, $container->get( Forecast_Repository::class ) );
		$this->assertInstanceOf( Forecast_Recorder::class, $container->get( Forecast_Recorder::class ) );
	}
}
