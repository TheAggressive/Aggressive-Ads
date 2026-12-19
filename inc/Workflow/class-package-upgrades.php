<?php
/**
 * The larger package each advertiser could be offered.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Admin\Forecast_Data;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Domain\Utc_Day;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Inventory_Availability_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use WP_Error;

/**
 * Finds the next package up that is free for the period the Outlook forecasts
 * (#284).
 *
 * Every advertiser is judged on the same period, so availability is read once
 * however many there are. Nothing is held: free now is not a promise, which
 * the proposal's own checks still make.
 *
 * @phpstan-import-type Opportunity_Row from \Aggressive\Ads\Repository\Sales_Opportunity_Repository
 * @phpstan-import-type Package_Offer from Sales_Opportunity_Rules
 */
final class Package_Upgrades {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Repository               $campaigns    What each advertiser bought.
	 * @param Package_Repository                $packages     What is on offer.
	 * @param Inventory_Availability_Repository $availability What is left to sell.
	 * @param Forecast_Data                     $outlook      The period the Outlook forecasts.
	 */
	public function __construct(
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Inventory_Availability_Repository $availability,
		private readonly Forecast_Data $outlook
	) {
	}

	/**
	 * The larger package for each advertiser that has one free.
	 *
	 * @param list<array> $rows Advertisers whose last campaign met its goal.
	 * @return array{from: string, to: string, offers: array<int, Package_Offer>}|WP_Error Offers by organization.
	 *
	 * @phpstan-param list<Opportunity_Row> $rows
	 */
	public function offers( array $rows ): array|WP_Error {
		$period   = $this->outlook->default_window();
		$packages = array() === $rows ? array() : $this->on_offer();
		$slots    = array_merge( ...array_column( $packages, 'placements' ) );
		$free     = $this->availability->remaining( $slots, $period['from'], $period['to'] );

		// Until today's forecast has run, the newest one is yesterday's.
		if ( array() === $free && array() !== $slots ) {
			$period = array_map( self::day_before( ... ), $period );
			$free   = $this->availability->remaining( $slots, $period['from'], $period['to'] );
		}

		if ( is_wp_error( $free ) ) {
			return $free;
		}

		$this->campaigns->prime( array_column( $rows, 'campaign_id' ) );

		$offers = array();

		foreach ( $rows as $row ) {
			$campaign = $row['campaign_id'];
			$offer    = Sales_Opportunity_Rules::larger_package(
				$this->campaigns->package_id( $campaign ),
				array_values( $this->campaigns->placement_ids( $campaign ) ),
				$this->campaigns->currency( $campaign ),
				$packages,
				$free
			);

			if ( null !== $offer ) {
				$offers[ $row['org_id'] ] = $offer;
			}
		}

		return $period + array( 'offers' => $offers );
	}

	/**
	 * Every package an advertiser could buy now.
	 *
	 * @return list<Package_Offer>
	 */
	private function on_offer(): array {
		$offers = array();
		$active = $this->packages->active_ids();

		$this->packages->prime( $active );

		foreach ( $active as $id ) {
			$placements = array_values( $this->packages->placement_ids( $id ) );
			$terms      = $this->packages->line_item_terms( $id );

			if ( array() !== $placements ) {
				$offers[] = array(
					'id'          => $id,
					'placements'  => $placements,
					'price'       => $this->packages->price_cents( $id ),
					'currency'    => $this->packages->currency( $id ),
					'impressions' => 'impressions' === ( $terms['goal_type'] ?? '' ) ? max( 0, (int) ( $terms['goal_amount'] ?? 0 ) ) : 0,
				);
			}
		}

		return $offers;
	}

	/**
	 * The UTC day before this one.
	 *
	 * @param string $day `Y-m-d`.
	 */
	private static function day_before( string $day ): string {
		return Utc_Day::parse( $day )?->modify( '-1 day' )->format( Utc_Day::FORMAT ) ?? '';
	}
}
