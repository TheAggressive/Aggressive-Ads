<?php
/**
 * Setting a sales opportunity aside.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Click_Rate_Rules;
use Aggressive\Ads\Domain\Sales_Opportunity_Basis;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Sales_Opportunity_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * The one change the Opportunities screen can make (#284).
 *
 * Dismissing hides a suggestion and nothing else: it waives no shortfall,
 * declines no renewal and tells the advertiser nothing. Acting on a suggestion
 * happens on the screen that owns it, under that screen's own rules.
 */
final class Sales_Opportunities {

	/**
	 * Constructor.
	 *
	 * @param Sales_Opportunity_Repository $opportunities What stands, and what was set aside.
	 * @param Audit_Repository             $audit         Audit log.
	 * @param Settings                     $settings      The staff's own limits.
	 * @param Rollup_Reconciler            $reconciler    Which days are final.
	 */
	public function __construct(
		private readonly Sales_Opportunity_Repository $opportunities,
		private readonly Audit_Repository $audit,
		private readonly Settings $settings,
		private readonly Rollup_Reconciler $reconciler
	) {
	}

	/** What a reading taken now is measured against. */
	public function basis(): Sales_Opportunity_Basis {
		return new Sales_Opportunity_Basis(
			time(),
			Click_Rate_Rules::weeks( $this->reconciler->reconciled_through() ),
			$this->settings->click_rate_min_impressions(),
			$this->settings->click_rate_fall_pct()
		);
	}

	/**
	 * Sets one opportunity aside until the fact behind it changes.
	 *
	 * @param string $kind       A `Sales_Opportunity_Rules` kind.
	 * @param int    $subject_id What it is about.
	 * @param int    $fact       The fact it was shown with.
	 * @param string $reason     Why; required.
	 * @return true|WP_Error
	 */
	public function dismiss( string $kind, int $subject_id, int $fact, string $reason ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		$reason = trim( sanitize_textarea_field( $reason ) );

		if ( '' === $reason || mb_strlen( $reason ) > Sales_Opportunity_Rules::MAX_REASON ) {
			return self::error( 'aggr_opportunity_reason_required', __( 'Give a reason of up to 500 characters.', 'aggressive-ads' ), 422 );
		}

		$basis    = $this->basis();
		$standing = Sales_Opportunity_Rules::is_kind( $kind ) ? $this->opportunities->standing( $kind, $subject_id, $fact, $basis ) : null;

		if ( null === $standing ) {
			return self::error( 'aggr_opportunity_changed', __( 'This suggestion has changed or is already closed. Reload the list.', 'aggressive-ads' ), 409 );
		}

		$user = get_current_user_id();

		if ( ! $this->opportunities->dismiss( $kind, $standing, $user, $reason, $basis->now ) ) {
			return self::error( 'aggr_opportunity_not_saved', __( 'The suggestion could not be dismissed. Please try again.', 'aggressive-ads' ), 500 );
		}

		$about_org = in_array( $kind, Sales_Opportunity_Rules::ABOUT_ORGANIZATION, true );

		$this->audit->insert(
			new Audit_Event(
				event: 'opportunity.dismissed',
				object_type: $about_org ? 'organization' : 'campaign',
				object_id: $about_org ? $standing['org_id'] : $standing['campaign_id'],
				org_id: $standing['org_id'],
				message: 'A sales suggestion was dismissed.',
				context: array(
					'kind'       => $kind,
					'subject_id' => $standing['subject_id'],
					'fact'       => $standing['fact'],
					'reason'     => $reason,
				),
				actor_user_id: $user
			)
		);

		return true;
	}

	/**
	 * A refusal with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message What the person reads.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
