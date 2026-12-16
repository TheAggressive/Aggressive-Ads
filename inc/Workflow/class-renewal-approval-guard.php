<?php
/**
 * Decides whether a submitted renewal can approve itself.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Domain\Renewal_Match;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use WP_Error;

/**
 * GUARD_UNCHANGED_RENEWAL (P20).
 *
 * A renewal approves itself only when a reviewer would be asked to approve
 * exactly what they already approved: it was made by an accepted renewal, at
 * the price accepted, on a package still offered, from a campaign still in a
 * renewable status, running the flight renewing gives it on the source's
 * budget, with the same placements, links and byte-identical ads, and no
 * reviewer has ever sent it back. Anything else goes to review.
 *
 * Reads repositories only. Campaign_Renewals depends on the state machine,
 * which depends on its guards, so the guard cannot depend on it.
 */
final class Renewal_Approval_Guard {

	/**
	 * Constructor.
	 *
	 * @param Renewal_Repository          $renewals  Renewal rows.
	 * @param Campaign_Repository         $campaigns Campaign persistence.
	 * @param Package_Repository          $packages  Package terms and price.
	 * @param Creative_Repository         $creatives Ads and their stored files.
	 * @param Campaign_Message_Repository $messages  Reviewer feedback.
	 */
	public function __construct(
		private readonly Renewal_Repository $renewals,
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Creative_Repository $creatives,
		private readonly Campaign_Message_Repository $messages
	) {}

	/**
	 * The guard, as the state machine calls it.
	 *
	 * @return callable(int): (true|WP_Error)
	 */
	public function as_guard(): callable {
		return fn ( int $campaign_id ): true|WP_Error => $this->check( $campaign_id )
			? true
			: new WP_Error( 'aggr_renewal_review_required', __( 'This campaign needs a reviewer’s approval.', 'aggressive-ads' ), array( 'status' => 409 ) );
	}

	/**
	 * Whether the campaign is an unchanged renewal.
	 *
	 * @param int $campaign_id Submitted campaign.
	 * @return bool
	 */
	private function check( int $campaign_id ): bool {
		$renewal = $this->renewals->for_renewal_campaign( $campaign_id );

		if ( null === $renewal || Renewal_Repository::ACCEPTED !== $renewal['state'] ) {
			return false;
		}

		$source_id  = $renewal['source_campaign_id'];
		$package_id = $this->campaigns->package_id( $campaign_id );

		if ( ! $this->campaigns->exists( $source_id )
			|| ! in_array( $this->campaigns->status( $source_id ), Campaign_Renewals::RENEWABLE, true )
			|| $package_id <= 0
			|| ! $this->packages->is_active( $package_id )
			|| $this->packages->price_cents( $package_id ) !== $renewal['price_minor']
			|| $this->packages->currency( $package_id ) !== $renewal['currency']
			|| $this->messages->has_feedback( $campaign_id ) ) {
			return false;
		}

		$package_days = $this->packages->has_custom_duration( $package_id ) ? 0 : $this->packages->duration_days( $package_id );

		// The renewal is sold at the price accepted, not the source's: the
		// budget it may carry is that price.
		$source = array( 'budget' => $renewal['price_minor'] ) + $this->flight( $source_id );

		return Renewal_Match::same_flight( $source, $this->flight( $campaign_id ), $package_days, wp_timezone()->getName() )
			&& Renewal_Match::unchanged( $this->facts( $source_id ), $this->facts( $campaign_id ) );
	}

	/**
	 * A campaign's dates and budget.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{start: int, end: int, budget: int}
	 */
	private function flight( int $campaign_id ): array {
		return array(
			'start'  => $this->campaigns->start_ts( $campaign_id ),
			'end'    => $this->campaigns->end_ts( $campaign_id ),
			'budget' => $this->campaigns->budget_cents( $campaign_id ),
		);
	}

	/**
	 * What a reviewer approves about a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{package_id: int, placement_ids: array<int, int>, default_click_url: string, click_tracker: string, creatives: array<int, array<string, int|string>>}
	 */
	private function facts( int $campaign_id ): array {
		$creatives = array();

		foreach ( $this->creatives->for_campaign( $campaign_id ) as $creative ) {
			$stored = $this->creatives->storage_details( $creative['id'] );

			$creatives[] = array(
				'placement_id' => $creative['placement_id'],
				'size'         => $creative['size'],
				'kind'         => $creative['kind'],
				'sha256'       => null === $stored ? '' : $stored['sha256'],
				'click_url'    => $creative['click_url'],
				'alt_text'     => $creative['alt_text'],
			);
		}

		return array(
			'package_id'        => $this->campaigns->package_id( $campaign_id ),
			'placement_ids'     => $this->campaigns->placement_ids( $campaign_id ),
			'default_click_url' => $this->campaigns->default_click_url( $campaign_id ),
			'click_tracker'     => $this->campaigns->click_tracker( $campaign_id ),
			'creatives'         => $creatives,
		);
	}
}
