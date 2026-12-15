<?php
/**
 * The under-delivery list, as staff see it.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;

/**
 * Shapes shortfall rows for the staff list.
 *
 * Staff-only: every caller checks `aggr_review_campaigns`.
 */
final class Shortfall_Data {

	/** Rows per page. */
	public const PER_PAGE = 25;

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Repository $shortfalls Shortfall rows.
	 * @param Campaign_Repository  $campaigns  Campaign titles.
	 * @param Org_Repository       $orgs       Organization names.
	 */
	public function __construct(
		private readonly Shortfall_Repository $shortfalls,
		private readonly Campaign_Repository $campaigns,
		private readonly Org_Repository $orgs
	) {
	}

	/**
	 * One page of the list.
	 *
	 * @param string $state One state, or '' for those needing attention.
	 * @param int    $page  1-based page.
	 * @return array{rows: list<array<string, int|string>>, total: int, page: int, perPage: int}
	 */
	public function view( string $state, int $page ): array {
		$found = $this->shortfalls->page( $state, $page, self::PER_PAGE );
		$rows  = array();

		// Every campaign and organization on the page in one load, so each row
		// reads from cache rather than querying.
		$this->campaigns->prime(
			array_merge(
				array_column( $found['rows'], 'campaign_id' ),
				array_column( $found['rows'], 'org_id' ),
				array_filter( array_column( $found['rows'], 'make_good_campaign_id' ) )
			)
		);

		foreach ( $found['rows'] as $row ) {
			$exists    = $this->campaigns->exists( $row['campaign_id'] );
			$make_good = $row['make_good_campaign_id'];

			$rows[] = array(
				'id'           => $row['id'],
				'campaignId'   => $row['campaign_id'],
				'campaign'     => $exists ? $this->campaigns->title( $row['campaign_id'] ) : __( '(deleted campaign)', 'aggressive-ads' ),
				'campaignUrl'  => $exists ? Review_Screen::campaign_url( $row['campaign_id'] ) : '',
				'organization' => $this->orgs->name( $row['org_id'] ),
				'metric'       => $row['metric'],
				'goal'         => $row['goal'],
				'delivered'    => $row['delivered'],
				'owed'         => Shortfall_Rules::owed( $row['goal'], $row['delivered'] ),
				'thresholdPct' => $row['threshold_pct'],
				'state'        => $row['state'],
				'detectedAt'   => $row['detected_at'],
				'resolvedAt'   => $row['resolved_at'],
				'reason'       => $row['resolution_reason'],
				'makeGoodId'   => $make_good,
				'makeGoodUrl'  => $make_good > 0 && $this->campaigns->exists( $make_good ) ? Review_Screen::campaign_url( $make_good ) : '',
			);
		}

		return array(
			'rows'    => $rows,
			'total'   => $found['total'],
			'page'    => max( 1, $page ),
			'perPage' => self::PER_PAGE,
		);
	}
}
