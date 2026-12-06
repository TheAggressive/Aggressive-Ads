<?php
/**
 * Produces forecast snapshots, closes the ones whose windows have run, and
 * clears planning rows that have outlived their use.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Admin\Forecast_Data;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Opportunity;
use Aggressive\Ads\Repository\Forecast_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Reservation_Repository;

/**
 * The job that gives the outlook screen something to read.
 *
 * Snapshots are produced on a schedule because a forecast is only useful if it
 * exists before somebody asks. Without this, `aggr_forecasts` stays empty and
 * the outlook screen reports every placement as never forecast — a table
 * nothing writes, read by a screen that looks broken.
 *
 * Daily rather than hourly: the window it forecasts moves once a day, and the
 * history behind it gains one sealed day at a time.
 *
 * **Recovery is the design, as it is for the campaign clock.** Nothing tracks
 * where the last run got to. A missed day costs the version that day would
 * have written; the next run forecasts the window as it stands then, and
 * maturing finds every closed window still waiting.
 *
 * **It also clears up after itself.** Every run writes a new version for every
 * placement and kind, so without a purge `aggr_forecasts` grows by that much a
 * day for as long as the site runs. Snapshots whose window ended outside the
 * tracking retention period go; the accuracy history they fed covers the same
 * span as the events behind it. A hold whose window has passed is expired, so
 * a claim nobody confirmed stops reading as live.
 */
final class Forecast_Scheduler implements Service {

	/** Cron hook. */
	public const HOOK = 'aggr_forecast_inventory';

	/** How often it runs. */
	public const RECURRENCE = 'daily';

	/** Placements forecast in one pass, so a large catalogue cannot stall cron. */
	public const MAX_PER_RUN = 50;

	/** Rows purged or expired in one batch. */
	private const BATCH_SIZE = 1_000;

	/** Batches per run, so a backlog clears over several days without a long lock. */
	private const MAX_BATCHES_PER_RUN = 10;

	/**
	 * Reads the catalogue and writes the snapshots.
	 *
	 * @param Placement_Repository   $placements   Active placements.
	 * @param Forecast_Recorder      $recorder     Snapshot writer.
	 * @param Forecast_Data          $windows      Supplies the window staff will read.
	 * @param Forecast_Repository    $forecasts    Snapshot storage, for the purge.
	 * @param Reservation_Repository $reservations Holds to expire.
	 * @param Settings               $settings     Tracking retention.
	 */
	public function __construct(
		private readonly Placement_Repository $placements,
		private readonly Forecast_Recorder $recorder,
		private readonly Forecast_Data $windows,
		private readonly Forecast_Repository $forecasts,
		private readonly Reservation_Repository $reservations,
		private readonly Settings $settings
	) {}

	/** Registers and repairs the daily schedule. */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run_scheduled' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * The cron entry point.
	 *
	 * Separate from `run()` because an action callback must return nothing,
	 * and `run()`'s count is what makes it testable — the same split
	 * `Rollup_Reconciler` uses.
	 */
	public function run_scheduled(): void {
		$this->run();
	}

	/** Books the recurring event, repairing a wrong recurrence. */
	public function ensure_scheduled(): void {
		$scheduled = wp_next_scheduled( self::HOOK );

		if ( false !== $scheduled && self::RECURRENCE === wp_get_schedule( self::HOOK ) ) {
			return;
		}

		if ( false !== $scheduled ) {
			wp_clear_scheduled_hook( self::HOOK );
		}

		wp_schedule_event( time() + MINUTE_IN_SECONDS, self::RECURRENCE, self::HOOK );
	}

	/** Removes the scheduled job. */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Forecasts the window staff read, then closes what has finished.
	 *
	 * **Both kinds, separately.** Page and refresh are different inventory, and
	 * a screen that can be switched between them needs a snapshot for each or
	 * one of the two reads as never forecast.
	 *
	 * @return int Snapshots written.
	 */
	public function run(): int {
		$window  = $this->windows->default_window();
		$written = 0;
		$seen    = 0;

		foreach ( $this->placements->active_ids() as $placement ) {
			if ( $seen >= self::MAX_PER_RUN ) {
				break;
			}

			++$seen;

			foreach ( Opportunity::all() as $kind ) {
				$result = $this->recorder->snapshot( (int) $placement, $kind, $window['from'], $window['to'] );

				if ( $result['version'] > 0 ) {
					++$written;
				}
			}
		}

		/*
		 * Maturing runs after, and on every pass rather than only when
		 * something was written: a window that closed yesterday is waiting
		 * whether or not today's forecast produced anything.
		 */
		$this->recorder->mature( gmdate( 'Y-m-d' ) );

		$this->clear_up();

		return $written;
	}

	/**
	 * Expires lapsed holds and purges snapshots past retention, in bounded batches.
	 */
	private function clear_up(): void {
		$today = gmdate( 'Y-m-d' );

		for ( $batch = 0; $batch < self::MAX_BATCHES_PER_RUN; ++$batch ) {
			// The repository caps a pass at its own row limit, so that is the batch.
			if ( Reservation_Repository::MAX_ROWS !== $this->reservations->expire_through( $today, Reservation_Repository::MAX_ROWS ) ) {
				break;
			}
		}

		$days = $this->settings->retention_days();

		if ( $days <= 0 ) {
			return;
		}

		$through = gmdate( 'Y-m-d', time() - ( $days * DAY_IN_SECONDS ) );

		for ( $batch = 0; $batch < self::MAX_BATCHES_PER_RUN; ++$batch ) {
			if ( self::BATCH_SIZE !== $this->forecasts->purge_through( $through, self::BATCH_SIZE ) ) {
				break;
			}
		}
	}
}
