<?php
/**
 * What the campaign page shows about renewing it.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Campaign_Renewals;

/**
 * The renewal panel's view model.
 *
 * The terms come from Campaign_Renewals, the same code that checks them when
 * the advertiser clicks, so the page cannot promise dates or a price the
 * workflow would not honour. The price drawn here is posted back with the
 * acceptance and compared, never trusted.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Renewal_View_Data {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Renewals   $workflow  Renewal terms.
	 * @param Renewal_Repository  $renewals  The flight's renewal row.
	 * @param Campaign_Repository $campaigns Campaign status and titles.
	 */
	public function __construct(
		private readonly Campaign_Renewals $workflow,
		private readonly Renewal_Repository $renewals,
		private readonly Campaign_Repository $campaigns
	) {
	}

	/**
	 * The panel for one campaign, or null when there is nothing to show.
	 *
	 * Shown for a finished campaign, and for a running one once an offer was
	 * made; a declined offer on a running campaign is not shown again.
	 *
	 * @param int $campaign_id Campaign being viewed.
	 * @return array<string, mixed>|null
	 */
	public function for_campaign( int $campaign_id ): ?array {
		if ( ! current_user_can( Capabilities::SUBMIT_CAMPAIGN ) ) {
			return null;
		}

		$row = $this->renewals->for_source( $campaign_id );

		if ( null !== $row && $row['renewal_campaign_id'] > 0 ) {
			$renewal_id = $row['renewal_campaign_id'];
			$readable   = $this->campaigns->exists( $renewal_id ) && current_user_can( 'read_post', $renewal_id );

			return array(
				'state'         => 'renewed',
				'renewed_url'   => $readable ? Routes::url( Request::ROUTE_CAMPAIGNS, $renewal_id ) : '',
				'renewed_title' => $readable ? $this->campaigns->title( $renewal_id ) : '',
			);
		}

		$terms = $this->workflow->terms( $campaign_id );

		if ( null === $terms ) {
			return null;
		}

		$state   = null === $row ? '' : $row['state'];
		$offered = in_array( $state, array( Renewal_Repository::OFFERED, Renewal_Repository::FAILED ), true );

		if ( Post_Statuses::COMPLETE !== $this->campaigns->status( $campaign_id ) && ! $offered ) {
			return null;
		}

		$date_format = (string) get_option( 'date_format' );

		return array(
			'state'        => 'open',
			'can_decline'  => Renewal_Repository::OFFERED === $state,
			'package'      => $terms['package'],
			'price_minor'  => $terms['price_minor'],
			'price_text'   => Money::format( $terms['price_minor'], $terms['currency'] ),
			'start_text'   => (string) wp_date( $date_format, $terms['start_ts'] ),
			'end_text'     => (string) wp_date( $date_format, $terms['end_ts'] ),
			'expires_text' => Renewal_Repository::OFFERED === $state && null !== $row ? (string) wp_date( $date_format, $row['expires_at'] ) : '',
		);
	}
}
