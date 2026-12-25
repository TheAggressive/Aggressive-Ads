<?php
/**
 * The version-to-migration map.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Service_Container;

/**
 * What each database version does, in one place.
 *
 * Starts at the baseline (`Schema::BASELINE`): a fresh install builds the whole
 * schema, and the history before it was retired. A migration added later is
 * keyed by the `Schema::DB_VERSION` it produces, names the service doing the
 * work, and must be safe to run again, because an interrupted run is retried
 * from the same step.
 *
 * Separate from `Service_Registrar` because a wrong factory throws on boot
 * while a wrong migration runs once against real data.
 */
final class Migration_Map {

	/**
	 * Every migration step, keyed by the database version it produces.
	 *
	 * @param Service_Container $c Container, for resolving the services each step drives.
	 * @return array<int, callable(): void>
	 */
	public static function steps( Service_Container $c ): array {
		return array(
			// Invoices by organization, for the advertiser's billing page.
			45 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Invoice_Repository::class )->install_table();
			},
			// The report-bucket backfill's cursor, retired with it.
			46 => static function (): void {
				delete_option( 'aggr_report_buckets_backfill_next' );
				delete_option( 'aggr_report_buckets_backfill_until' );
			},
			// The campaign message log.
			47 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Campaign_Message_Repository::class )->install_table();
			},
			// Renewal offers, one per flight.
			48 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Renewal_Repository::class )->install_table();
			},
			49 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Shortfall_Repository::class )->install_table();
			},
			// Proposals, their versions and lines.
			50 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class )->install_table();
			},
			// Proposal lines gain conversion's columns (#282). dbDelta adds the
			// columns a site installed at 50 before they existed.
			51 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Proposal_Repository::class )->install_table();
			},
			// Dismissed sales suggestions, and renewals by organization (#284).
			52 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Renewal_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Repository\Sales_Opportunity_Repository::class )->install_table();
			},
			// Discount codes and their uses.
			53 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class )->install_table();
			},
			// Codes that stand for a payment already made.
			54 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Campaign_Code_Repository::class )->install_table();
			},
			// Day-level reservations (#351): forecasts keep their per-day
			// breakdown, reservations their daily plan, and the reservations
			// already held are planned by the rule new ones use.
			55 => static function () use ( $c ): void {
				$c->get( \Aggressive\Ads\Repository\Forecast_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Repository\Reservation_Repository::class )->install_table();
				$c->get( \Aggressive\Ads\Workflow\Campaign_Bookings::class )->plan_unplanned();
			},
		);
	}
}
