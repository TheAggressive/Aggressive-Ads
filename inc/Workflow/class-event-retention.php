<?php
/**
 * Deletes native fill events, and the records only they can rebuild, past the
 * configured retention window.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Repository\Conversion_Repository;
use Aggressive\Ads\Repository\Decision_Rollup_Repository;
use Aggressive\Ads\Repository\Event_Repository;
use Aggressive\Ads\Repository\Report_Bucket_Repository;

/**
 * Bounded hourly retention for the delivery ledgers and their rebuildable
 * projections. Only days already reconciled into rollups are eligible.
 *
 * One cutoff for all of them: `aggr_events`, `aggr_conversions`, the
 * quarter-hour `aggr_report_buckets` and the `aggr_decision_rollups` counters.
 * A projection kept after its ledger is gone could never be rebuilt, and each
 * of these otherwise grew for as long as the site ran. The daily
 * `aggr_rollups` are not purged: they are the permanent reporting history, and
 * what a report falls back to for days the buckets no longer cover.
 */
final class Event_Retention implements Service {

	public const HOOK       = 'aggr_purge_fill_events';
	public const RECURRENCE = 'hourly';

	private const BATCH_SIZE          = 10_000;
	private const MAX_BATCHES_PER_RUN = 10;

	/** The most rows one run removes from each table. */
	public const MAX_ROWS_PER_RUN = self::BATCH_SIZE * self::MAX_BATCHES_PER_RUN;

	/**
	 * Constructor.
	 *
	 * @param Event_Repository           $events     Append-only log.
	 * @param Settings                   $settings   Retention days.
	 * @param Rollup_Reconciler          $reconciler Closed-day projection repair.
	 * @param Decision_Rollup_Repository $decisions  Per-day decision counters.
	 * @param Report_Bucket_Repository   $buckets    Quarter-hour report projection.
	 * @param Conversion_Repository      $conversions Attributed-conversion ledger.
	 */
	public function __construct(
		private readonly Event_Repository $events,
		private readonly Settings $settings,
		private readonly Rollup_Reconciler $reconciler,
		private readonly Decision_Rollup_Repository $decisions,
		private readonly Report_Bucket_Repository $buckets,
		private readonly Conversion_Repository $conversions
	) {
	}

	/**
	 * Attaches the sweep and keeps it scheduled.
	 */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Schedules the sweep, repairing a drifted recurrence.
	 */
	public function ensure_scheduled(): void {
		$scheduled = wp_next_scheduled( self::HOOK );

		if ( false !== $scheduled && self::RECURRENCE === wp_get_schedule( self::HOOK ) ) {
			return;
		}

		if ( false !== $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}

		wp_schedule_event( time() + HOUR_IN_SECONDS, self::RECURRENCE, self::HOOK );
	}

	/**
	 * Removes the scheduled sweep.
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * One sweep.
	 */
	public function run(): void {
		$days = $this->settings->retention_days();

		if ( $days <= 0 ) {
			return;
		}

		$this->reconciler->run();

		// Purging moves where local-day history starts, so there must be a
		// start to move. Install sets it; a lost one restarts at now, which
		// claims less history than exists rather than more.
		$this->buckets->start_history();

		$through = $this->reconciler->reconciled_through();
		$safe    = '' === $through ? false : strtotime( $through . ' +1 day UTC' );

		if ( false === $safe ) {
			return;
		}

		$cutoff = min( time() - ( $days * DAY_IN_SECONDS ), $safe );

		// Whole days only: the day the cutoff falls in still has events.
		$last_day = gmdate( 'Y-m-d', $cutoff - DAY_IN_SECONDS );

		$this->in_batches( fn (): int => $this->events->purge_before( $cutoff, self::BATCH_SIZE ) );
		$this->in_batches( fn (): int => $this->conversions->purge_before( $cutoff, self::BATCH_SIZE ) );
		$this->in_batches( fn (): int => $this->buckets->purge_before( $cutoff, self::BATCH_SIZE ) );
		$this->in_batches( fn (): int => $this->decisions->purge_through( $last_day, self::BATCH_SIZE ) );
	}

	/**
	 * Repeats a bounded delete until a batch comes back short or the run's cap.
	 *
	 * @param callable(): int $purge One batch; returns rows deleted.
	 */
	private function in_batches( callable $purge ): void {
		for ( $batch = 0; $batch < self::MAX_BATCHES_PER_RUN; ++$batch ) {
			if ( self::BATCH_SIZE !== $purge() ) {
				break;
			}
		}
	}
}
