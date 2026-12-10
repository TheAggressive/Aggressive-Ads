<?php
/**
 * Releasing a campaign held for payment, until a date.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * The override: expiring, reasoned, audited, and nothing more.
 *
 * It creates no payment and no ledger entry, and it does not change what the
 * order says; it releases the campaign until a date at most
 * Commercial_Standing::MAX_OVERRIDE_DAYS ahead, and then the campaign is held
 * again by itself. A campaign that went live under it keeps serving: only
 * going live is checked.
 *
 * Granting one settles the campaign at once, so one whose start date has
 * arrived goes live now rather than at the next hourly sweep. A paused one
 * stays paused until staff resume it, which hands it back to the clock; the
 * override is what lets the clock put it live.
 */
final class Commercial_Overrides {

	/**
	 * Constructor.
	 *
	 * @param Commercial_Eligibility            $eligibility The standing.
	 * @param Commercial_Eligibility_Repository $rows        The projection.
	 * @param Campaign_Repository               $campaigns   Campaign persistence.
	 * @param Campaign_State_Machine            $machine     The lifecycle.
	 * @param Settings                          $settings    The billing switch.
	 * @param Audit_Repository                  $audit       Audit persistence.
	 */
	public function __construct(
		private readonly Commercial_Eligibility $eligibility,
		private readonly Commercial_Eligibility_Repository $rows,
		private readonly Campaign_Repository $campaigns,
		private readonly Campaign_State_Machine $machine,
		private readonly Settings $settings,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Releases a held campaign until a time.
	 *
	 * Giving one to a campaign already released by an override replaces it,
	 * which is also how an override is shortened.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $until       When it expires, Unix seconds.
	 * @param string $reason      Why, for the audit log and the campaign.
	 * @return array{state: string, basis: string, status: string}|WP_Error
	 */
	public function grant( int $campaign_id, int $until, string $reason ): array|WP_Error {
		if ( ! current_user_can( Capabilities::OVERRIDE_COMMERCIAL_HOLD ) ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to release a campaign awaiting payment.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$status = $this->campaigns->status( $campaign_id );

		if ( '' === $status ) {
			return new WP_Error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		if ( ! $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) ) {
			return new WP_Error( 'aggr_billing_off', __( 'Billing is off, so no campaign is held for payment.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$standing = $this->eligibility->standing( $campaign_id );
		$held     = Commercial_Standing::HELD === $standing['state'] || Commercial_Standing::BASIS_OVERRIDE === $standing['basis'];

		// Only a campaign waiting to go live can be held — approved, scheduled,
		// or paused before it could; one already running is not stopped for
		// money, so there is nothing to release.
		if ( ! $held || ! in_array( $status, array( Post_Statuses::APPROVED, Post_Statuses::SCHEDULED, Post_Statuses::PAUSED ), true ) ) {
			return new WP_Error( 'aggr_not_held', __( 'This campaign is not awaiting payment.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		// Released after its end date, it would go live for its dates that
		// have passed; the clock completes it instead.
		$end = $this->campaigns->end_ts( $campaign_id );

		if ( 0 !== $end && $end < time() ) {
			return new WP_Error( 'aggr_campaign_ended', __( 'This campaign’s dates have passed, so there is nothing to release.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$reason = trim( $reason );

		if ( array() !== Commercial_Standing::override_problems( $until, $reason, time() ) ) {
			return new WP_Error(
				'aggr_override_invalid',
				sprintf(
					/* translators: 1: the longest override in days, e.g. 30. 2: the longest reason in characters, e.g. 500. */
					__( 'Choose a date within the next %1$d days and give a reason of up to %2$d characters.', 'aggressive-ads' ),
					Commercial_Standing::MAX_OVERRIDE_DAYS,
					Commercial_Standing::MAX_REASON_LENGTH
				),
				array( 'status' => 422 )
			);
		}

		$this->rows->save_override( $campaign_id, $until, get_current_user_id(), $reason );

		$this->audit->insert(
			new Audit_Event(
				event: 'billing.hold_overridden',
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				message: 'A campaign awaiting payment was released until a date.',
				context: array(
					'until'  => gmdate( 'c', $until ),
					'basis'  => $standing['basis'],
					'reason' => $reason,
				),
				actor_user_id: get_current_user_id()
			)
		);

		$this->machine->settle( $campaign_id );

		return $this->eligibility->standing( $campaign_id ) + array( 'status' => $this->campaigns->status( $campaign_id ) );
	}
}
