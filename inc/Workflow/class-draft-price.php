<?php
/**
 * The price a draft is submitted at, when its package's price has moved.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use WP_Error;

/**
 * Nobody is billed a price they were not shown, or sold one no longer offered.
 *
 * A draft carries the price its package had when it was chosen, and may be
 * submitted months later. The wizard shows a price that has moved; submitting
 * posts the total that was on screen, and that total is what is accepted. Only
 * a draft's price moves: a campaign already submitted once and sent back keeps the
 * price it was submitted at, and one agreed in a proposal or renewal, or given
 * as a make-good, never had a price of its own to go out of date.
 */
final class Draft_Price {

	public const ERROR = 'aggr_price_changed';

	/**
	 * Constructor.
	 *
	 * @param Campaign_Repository  $campaigns  Campaigns.
	 * @param Package_Repository   $packages   Packages.
	 * @param Line_Item_Repository $line_items The default line item mirrors the price.
	 * @param Campaign_Codes       $codes      What a code makes of a price.
	 * @param Audit_Repository     $audit      Audit log.
	 */
	public function __construct(
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Line_Item_Repository $line_items,
		private readonly Campaign_Codes $codes,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * How a draft's price differs from what it would cost today.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{from_minor: int, from_currency: string, list_minor: int, price_minor: int, currency: string, package_id: int, code_ends: bool}|null Null when nothing moved, or the price is not the package's to move.
	 */
	public function change( int $campaign_id ): ?array {
		if ( Post_Statuses::DRAFT !== $this->campaigns->status( $campaign_id ) || ! $this->codes->accepts_codes( $campaign_id ) ) {
			return null;
		}

		$package_id = $this->campaigns->package_id( $campaign_id );
		$from       = $this->campaigns->budget_cents( $campaign_id );
		$was        = $this->campaigns->currency( $campaign_id );

		// Missing terms are the submission validator's to report, not a change.
		if ( $package_id <= 0 || $from <= 0 || '' === $was || ! $this->packages->is_active( $package_id ) ) {
			return null;
		}

		$list     = $this->packages->price_cents( $package_id );
		$currency = $this->packages->currency( $package_id );
		$price    = $this->codes->price( $campaign_id, $package_id, $list, $currency );

		if ( $price === $from && $currency === $was ) {
			return null;
		}

		return array(
			'from_minor'    => $from,
			'from_currency' => $was,
			'list_minor'    => $list,
			'price_minor'   => $price,
			'currency'      => $currency,
			'package_id'    => $package_id,
			'code_ends'     => ! $this->codes->covers( $campaign_id, $package_id, $list, $currency ),
		);
	}

	/**
	 * Whether a submission agrees to what the campaign costs now.
	 *
	 * The total is the one the page or client showed: `total_minor` and
	 * `total_currency` in the transition's context. One that is not today's
	 * price is refused, so a price that moves while the page is open is shown
	 * before it is agreed. With none given, only an unchanged price passes.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $context     The submission's context.
	 * @return true|WP_Error The refusal carries the total to show.
	 */
	public function check( int $campaign_id, array $context ): bool|WP_Error {
		$change   = $this->change( $campaign_id );
		$price    = null === $change ? $this->campaigns->budget_cents( $campaign_id ) : $change['price_minor'];
		$currency = null === $change ? $this->campaigns->currency( $campaign_id ) : $change['currency'];

		// The validator ran on the old price, and nothing is sold for nothing.
		if ( null !== $change && $price <= 0 ) {
			return new WP_Error( 'aggr_package_unavailable', __( 'That package is not available.', 'aggressive-ads' ), array( 'status' => 422 ) );
		}

		$agreed = isset( $context['total_minor'] )
			? $context['total_minor'] === $price && ( $context['total_currency'] ?? '' ) === $currency
			: null === $change;

		return $agreed ? true : new WP_Error(
			self::ERROR,
			__( 'The price of this package has changed. Check the new total, then submit again.', 'aggressive-ads' ),
			array(
				'status'         => 409,
				'total_minor'    => $price,
				'total_currency' => $currency,
			)
		);
	}

	/**
	 * Moves a draft to the price its submission agreed to.
	 *
	 * Run by the state machine while it holds the campaign, after every guard,
	 * so a submission refused for another reason leaves the old price alone.
	 * Checked again here: the guard's answer is a moment old.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $context     The submission's context.
	 * @return true|WP_Error
	 */
	public function accept( int $campaign_id, array $context ): bool|WP_Error {
		$checked = $this->check( $campaign_id, $context );
		$change  = $this->change( $campaign_id );

		return is_wp_error( $checked ) || null === $change ? $checked : $this->write( $campaign_id, $change );
	}

	/**
	 * Writes the accepted price.
	 *
	 * @param int                                                                                                                                  $campaign_id Campaign.
	 * @param array{from_minor: int, from_currency: string, list_minor: int, price_minor: int, currency: string, package_id: int, code_ends: bool} $change      What moved.
	 * @return true|WP_Error
	 */
	private function write( int $campaign_id, array $change ): bool|WP_Error {
		$saved = $this->campaigns->update_draft(
			$campaign_id,
			array(
				'budget_cents' => $change['price_minor'],
				'currency'     => $change['currency'],
			)
		);

		if ( is_wp_error( $saved ) ) {
			return new WP_Error( 'aggr_campaign_not_saved', __( 'The campaign could not be saved. Please try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
		}

		$this->codes->priced( $campaign_id, $change['package_id'], $change['list_minor'], $change['price_minor'], $change['currency'] );
		$this->line_items->sync_default_from_campaign( $campaign_id );
		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.price_accepted',
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				message: 'New package price accepted.',
				context: array(
					'package_id'    => $change['package_id'],
					'from_minor'    => $change['from_minor'],
					'from_currency' => $change['from_currency'],
					'price_minor'   => $change['price_minor'],
					'currency'      => $change['currency'],
				),
				actor_user_id: get_current_user_id()
			)
		);

		return true;
	}
}
