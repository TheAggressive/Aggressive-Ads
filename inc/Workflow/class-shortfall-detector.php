<?php
/**
 * Finds flights that fall short of their goal.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Report_Goal;
use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Rollup_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;

/**
 * The hourly shortfall sweep (P20).
 *
 * Finished flights are measured once their last day's delivery is final:
 * after the rollup reconciler has rebuilt that day from the event ledger,
 * so a late event still counts. A flight that ended while cron was down is
 * measured by the next run. Only flights that ended after measuring started
 * on this site are measured.
 *
 * Running flights are flagged at risk when they are behind pace after half
 * their flight, and unflagged when they recover.
 *
 * Nothing here runs on the fill path, and it reads only rollups.
 */
final class Shortfall_Detector implements Service {

	/** The cron hook. */
	public const HOOK = 'aggr_detect_shortfalls';

	/** How often it runs. */
	public const RECURRENCE = 'hourly';

	/** Flights read per query. */
	public const BATCH = 100;

	/** Where the running sweep resumes. */
	public const OPTION_CURSOR = 'aggr_shortfalls_cursor';

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Repository $shortfalls Shortfall rows.
	 * @param Rollup_Repository    $rollups    Delivery totals.
	 * @param Rollup_Reconciler    $reconciler How far delivery is final.
	 * @param Settings             $settings   The threshold.
	 * @param Audit_Repository     $audit      Audit log.
	 */
	public function __construct(
		private readonly Shortfall_Repository $shortfalls,
		private readonly Rollup_Repository $rollups,
		private readonly Rollup_Reconciler $reconciler,
		private readonly Settings $settings,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Attaches the sweep and keeps it scheduled.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
	}

	/**
	 * Schedules the sweep, repairing a drifted recurrence.
	 *
	 * @return void
	 */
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

	/**
	 * Removes the scheduled sweep.
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * The cron callback.
	 *
	 * @return void
	 */
	public function run(): void {
		$now = time();

		$this->measure_finished( $now );
		$this->watch_running( $now );
	}

	/**
	 * Records finished flights whose delivery is final.
	 *
	 * @param int $now Clock.
	 * @return int Shortfalls recorded.
	 */
	public function measure_finished( int $now ): int {
		$through = $this->reconciler->reconciled_through();
		$final   = '' === $through ? false : strtotime( $through . ' +1 day UTC' );
		$since   = $this->shortfalls->since();

		if ( false === $final || $since <= 0 ) {
			return 0;
		}

		$flights   = $this->shortfalls->unmeasured_flights( $since, min( $final, $now ), self::BATCH );
		$totals    = $this->rollups->goal_totals_for_line_items( array_column( $flights, 'id' ) );
		$threshold = $this->settings->shortfall_threshold_pct();
		$recorded  = 0;

		foreach ( $flights as $flight ) {
			$measured = self::measurement( $flight, $totals, $threshold );
			$short    = Shortfall_Rules::underdelivered( $measured['goal'], $measured['delivered'], $threshold );

			if ( ! $this->shortfalls->record_final( $measured, $short ? Shortfall_Repository::UNDERDELIVERED : Shortfall_Repository::MET, $now ) || ! $short ) {
				continue;
			}

			++$recorded;
			$this->audit->insert(
				new Audit_Event(
					event: 'shortfall.recorded',
					object_type: 'campaign',
					object_id: $measured['campaign_id'],
					org_id: $measured['org_id'],
					message: 'A finished flight delivered less than its goal.',
					context: array(
						'line_item_id'  => $measured['line_item_id'],
						'metric'        => $measured['metric'],
						'goal'          => $measured['goal'],
						'delivered'     => $measured['delivered'],
						'threshold_pct' => $threshold,
					),
					actor_user_id: 0
				)
			);
		}

		return $recorded;
	}

	/**
	 * Flags or unflags one batch of running flights, resuming where the last
	 * run stopped.
	 *
	 * @param int $now Clock.
	 * @return void
	 */
	public function watch_running( int $now ): void {
		$after     = (int) get_option( self::OPTION_CURSOR, 0 );
		$flights   = $this->shortfalls->running_flights( $after, self::BATCH );
		$totals    = $this->rollups->goal_totals_for_line_items( array_column( $flights, 'id' ) );
		$threshold = $this->settings->shortfall_threshold_pct();
		$flagged   = $this->shortfalls->at_risk_among( array_column( $flights, 'id' ) );

		foreach ( $flights as $flight ) {
			$measured = self::measurement( $flight, $totals, $threshold );
			$goal     = Report_Goal::evaluate(
				$flight,
				array(
					'impressions' => $totals[ $flight['id'] ]['impressions'] ?? 0,
					'clicks'      => $totals[ $flight['id'] ]['clicks'] ?? 0,
					'viewables'   => null,
					'conversions' => null,
				),
				$now
			);

			// Writes only what changed: most running flights are on pace and
			// unflagged, and stay that way.
			$at_risk = Shortfall_Rules::at_risk( $goal['state'], $goal['elapsed'] );

			if ( $at_risk && ( $flagged[ $flight['id'] ] ?? -1 ) !== $measured['delivered'] ) {
				$this->shortfalls->mark_at_risk( $measured, $now );
			} elseif ( ! $at_risk && isset( $flagged[ $flight['id'] ] ) ) {
				$this->shortfalls->clear_at_risk( $flight['id'] );
			}
		}

		// A short batch reached the end: start from the beginning next time.
		update_option( self::OPTION_CURSOR, count( $flights ) < self::BATCH ? 0 : (int) end( $flights )['id'], false );
	}

	/**
	 * A flight's measurement.
	 *
	 * @param array{id: int, campaign_id: int, organization_id: int, goal_type: string, goal_amount: int} $flight    Flight.
	 * @param array<int, array{impressions: int, clicks: int}>                                            $totals    Delivery by line item.
	 * @param int                                                                                         $threshold Threshold percent.
	 * @return array{campaign_id: int, line_item_id: int, org_id: int, metric: string, goal: int, delivered: int, threshold_pct: int}
	 */
	private static function measurement( array $flight, array $totals, int $threshold ): array {
		$metric = 'clicks' === $flight['goal_type'] ? 'clicks' : 'impressions';

		return array(
			'campaign_id'   => $flight['campaign_id'],
			'line_item_id'  => $flight['id'],
			'org_id'        => $flight['organization_id'],
			'metric'        => $metric,
			'goal'          => $flight['goal_amount'],
			'delivered'     => $totals[ $flight['id'] ][ $metric ] ?? 0,
			'threshold_pct' => $threshold,
		);
	}
}
