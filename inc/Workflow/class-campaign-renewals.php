<?php
/**
 * Running a campaign again, in one click.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Renewal_Match;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Capabilities;
use Throwable;
use WP_Error;
use WP_Post;

/**
 * The one writer of renewals.
 *
 * A renewal is offered before a flight ends — by the ending-soon sweep, or by
 * staff — and the advertiser accepts it in one click. Accepting copies the
 * campaign (Campaign_Copier), dates the copy to start when the source ends
 * (or today, if it already has) for the package's duration, and submits it
 * for review through the state machine, so a renewal passes every check a
 * new campaign does and is billed on approval like any other.
 *
 * The price the advertiser saw is part of the acceptance: if the package's
 * price changed since the page was drawn, acceptance is refused and the page
 * shows the new one. One renewal per flight is the table's unique key, and
 * the acceptance is claimed with a conditional update, so two clicks make one
 * campaign. A step that fails discards the copy and leaves the offer
 * retryable.
 *
 * Staff keep the plain copy (Campaign_Copier) for duplicating; this is the
 * advertiser's Renew.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Campaign_Renewals implements Service {

	/** How long after the source ends an unanswered offer is still shown. */
	public const OFFER_LIFETIME = 14 * DAY_IN_SECONDS;

	/** Offers expired per sweep. */
	private const EXPIRE_BATCH = 200;

	/** Statuses a campaign can be renewed from. */
	public const RENEWABLE = array( Post_Statuses::SCHEDULED, Post_Statuses::LIVE, Post_Statuses::PAUSED, Post_Statuses::COMPLETE );

	/**
	 * Constructor.
	 *
	 * @param Renewal_Repository     $renewals  Renewal rows.
	 * @param Campaign_Repository    $campaigns Campaign persistence.
	 * @param Package_Repository     $packages  Package terms and price.
	 * @param Org_Repository         $orgs      Organization state.
	 * @param Campaign_Copier        $copier    Makes the renewal campaign.
	 * @param Campaign_Editor        $editor    Dates it.
	 * @param Campaign_State_Machine $machine   Submits it.
	 * @param Campaign_Owners        $owners    Carries the account owner over.
	 * @param Audit_Repository       $audit     Audit trail.
	 * @param Make_Good_Repository   $make_goods Which campaigns are make-goods.
	 */
	public function __construct(
		private readonly Renewal_Repository $renewals,
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Org_Repository $orgs,
		private readonly Campaign_Copier $copier,
		private readonly Campaign_Editor $editor,
		private readonly Campaign_State_Machine $machine,
		private readonly Campaign_Owners $owners,
		private readonly Audit_Repository $audit,
		private readonly Make_Good_Repository $make_goods
	) {
	}

	/**
	 * A deleted campaign takes its renewal with it.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'before_delete_post', array( $this, 'forget_deleted' ), 10, 2 );
	}

	/**
	 * Forgets a deleted campaign's renewal rows.
	 *
	 * @param int          $post_id Post being deleted.
	 * @param WP_Post|null $post    The post.
	 * @return void
	 */
	public function forget_deleted( int $post_id, ?WP_Post $post = null ): void {
		if ( null !== $post && Post_Types::CAMPAIGN === $post->post_type ) {
			$this->renewals->forget_campaign( $post_id );
		}
	}

	/**
	 * Offers a renewal, as staff.
	 *
	 * @param int $source_id Campaign to renew.
	 * @return true|WP_Error True when an offer now stands, new or not.
	 */
	public function offer( int $source_id ): bool|WP_Error {
		if ( ! $this->campaigns->exists( $source_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		if ( ! Capabilities::current_user_reviews_campaign( $source_id ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		return $this->record_offer( $source_id, get_current_user_id() );
	}

	/**
	 * Offers a renewal on the plugin's behalf, from the ending-soon sweep.
	 *
	 * @param int $source_id Campaign ending soon.
	 * @return bool Whether an offer now stands.
	 */
	public function offer_as_system( int $source_id ): bool {
		return true === $this->record_offer( $source_id, 0 );
	}

	/**
	 * What accepting would make: the dates and the price, as of now.
	 *
	 * @param int $source_id Source campaign.
	 * @return array{start_ts: int, end_ts: int, price_minor: int, currency: string, package: string}|null Null when it cannot be renewed.
	 */
	public function terms( int $source_id ): ?array {
		if ( true !== $this->can_renew( $source_id ) ) {
			return null;
		}

		$package_id = $this->campaigns->package_id( $source_id );
		$dates      = $this->dates( $source_id, $package_id );

		return array(
			'start_ts'    => $dates['start_ts'],
			'end_ts'      => $dates['end_ts'],
			'price_minor' => $this->packages->price_cents( $package_id ),
			'currency'    => $this->packages->currency( $package_id ),
			'package'     => $this->packages->name( $package_id ),
		);
	}

	/**
	 * Accepts the renewal: makes the renewal campaign and submits it.
	 *
	 * @param int $source_id   Campaign to renew.
	 * @param int $price_shown The price the advertiser was shown, in minor units.
	 * @return int|WP_Error The renewal campaign.
	 */
	public function accept( int $source_id, int $price_shown ): int|WP_Error {
		$lock = $this->campaigns->claim_transition_lock( $source_id );

		// Busy is not proof of a renewal: another request may only be editing or transitioning the source.
		if ( '' === $lock ) {
			return self::error( 'aggr_renewal_failed', __( 'The renewal could not be made. Please try again.', 'aggressive-ads' ), 409 );
		}

		try {
			return $this->accept_locked( $source_id, $price_shown );
		} finally {
			$this->campaigns->release_transition_lock( $source_id, $lock );
		}
	}

	/**
	 * Accepts a renewal with the source lifecycle serialized.
	 *
	 * @param int $source_id Campaign.
	 * @param int $price_shown Agreed minor units.
	 */
	private function accept_locked( int $source_id, int $price_shown ): int|WP_Error {
		$allowed = $this->may_answer( $source_id );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$renewable = $this->can_renew( $source_id );

		if ( is_wp_error( $renewable ) ) {
			return $renewable;
		}

		$package_id = $this->campaigns->package_id( $source_id );
		$price      = $this->packages->price_cents( $package_id );
		$currency   = $this->packages->currency( $package_id );

		if ( $price !== $price_shown ) {
			return self::error( 'aggr_renewal_price_changed', __( 'The price has changed since this page was opened. Check the new price and renew again.', 'aggressive-ads' ), 409 );
		}

		$now  = time();
		$user = get_current_user_id();

		// An offer row is made on demand: a finished campaign can be renewed
		// without having been offered first.
		$this->renewals->offer( $source_id, $this->campaigns->org_id( $source_id ), $this->expiry( $source_id ), $now );

		if ( ! $this->renewals->claim_acceptance( $source_id, $user, $now ) ) {
			return self::error( 'aggr_renewal_taken', __( 'This campaign has already been renewed.', 'aggressive-ads' ), 409 );
		}

		$renewal_id = $this->copier->copy( $source_id, Campaign_Copier::AS_RENEWAL );

		if ( ! is_wp_error( $renewal_id ) && ! $this->renewals->complete_acceptance( $source_id, $renewal_id, $price, $currency ) ) {
			// Another request reclaimed a stale acceptance and finished first.
			$this->copier->discard( $renewal_id );

			return self::error( 'aggr_renewal_taken', __( 'This campaign has already been renewed.', 'aggressive-ads' ), 409 );
		}

		if ( ! is_wp_error( $renewal_id ) ) {
			$renewal_id = $this->submit( $source_id, $renewal_id, $package_id );
		}

		if ( is_wp_error( $renewal_id ) ) {
			// Discarding the renewal already marked the row failed; this
			// records why.
			$this->renewals->fail( $source_id, (string) $renewal_id->get_error_code() );
			$this->record( 'renewal.failed', $source_id, Audit_Event::OUTCOME_FAILED, array( 'code' => (string) $renewal_id->get_error_code() ) );

			return $renewal_id;
		}

		$this->record(
			'renewal.accepted',
			$source_id,
			Audit_Event::OUTCOME_OK,
			array(
				'renewal_campaign_id' => $renewal_id,
				'price_minor'         => $price,
				'currency'            => $currency,
				'auto_approved'       => Post_Statuses::SUBMITTED !== $this->campaigns->status( $renewal_id ),
			)
		);

		return $renewal_id;
	}

	/**
	 * Declines the offer.
	 *
	 * @param int $source_id Campaign not being renewed.
	 * @return true|WP_Error
	 */
	public function decline( int $source_id ): bool|WP_Error {
		$allowed = $this->may_answer( $source_id );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( ! $this->renewals->decline( $source_id, get_current_user_id(), time() ) ) {
			return self::error( 'aggr_renewal_not_open', __( 'There is no renewal offer to decline.', 'aggressive-ads' ), 409 );
		}

		$this->record( 'renewal.declined', $source_id, Audit_Event::OUTCOME_OK, array() );

		return true;
	}

	/**
	 * Expires offers nobody answered.
	 *
	 * @return int How many expired.
	 */
	public function expire_due(): int {
		return $this->renewals->expire_due( time(), self::EXPIRE_BATCH );
	}

	/**
	 * Records an offer if the campaign can be renewed.
	 *
	 * @param int $source_id Source campaign.
	 * @param int $actor     Staff user, or 0 for the plugin.
	 * @return true|WP_Error
	 */
	private function record_offer( int $source_id, int $actor ): bool|WP_Error {
		$renewable = $this->can_renew( $source_id );

		if ( is_wp_error( $renewable ) ) {
			return $renewable;
		}

		if ( $this->renewals->offer( $source_id, $this->campaigns->org_id( $source_id ), $this->expiry( $source_id ), time() ) ) {
			$this->record( 'renewal.offered', $source_id, Audit_Event::OUTCOME_OK, array( 'by_staff' => $actor > 0 ), $actor );
		}

		return true;
	}

	/**
	 * Whether the current user may accept or decline for this campaign's
	 * organization.
	 *
	 * @param int $source_id Source campaign.
	 * @return true|WP_Error
	 */
	private function may_answer( int $source_id ): bool|WP_Error {
		if ( ! $this->campaigns->exists( $source_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		if ( ! current_user_can( Capabilities::SUBMIT_CAMPAIGN ) || ! current_user_can( 'read_aggr_campaign', $source_id ) ) {
			return self::error( 'aggr_forbidden', __( 'You do not have permission to do that.', 'aggressive-ads' ), 403 );
		}

		return true;
	}

	/**
	 * Whether the campaign can be renewed at all, and if not, why.
	 *
	 * Reads only, and says nothing of who may renew it.
	 *
	 * @param int $source_id Source campaign.
	 * @return true|WP_Error
	 */
	public function can_renew( int $source_id ): bool|WP_Error {
		if ( ! $this->campaigns->exists( $source_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ), 404 );
		}

		// A make-good is owed delivery, not a flight the advertiser bought, so
		// there is nothing of theirs to renew. Refused here so it is never
		// offered, not only when the copy is attempted.
		if ( $this->make_goods->is_make_good( $source_id ) ) {
			return self::error( 'aggr_renewal_make_good', __( 'A make-good campaign cannot be renewed.', 'aggressive-ads' ), 409 );
		}

		if ( ! in_array( $this->campaigns->status( $source_id ), self::RENEWABLE, true ) ) {
			return self::error( 'aggr_renewal_not_renewable', __( 'Only a campaign that is running or has finished can be renewed.', 'aggressive-ads' ), 409 );
		}

		$package_id = $this->campaigns->package_id( $source_id );

		if ( $package_id <= 0 || ! $this->packages->is_active( $package_id ) ) {
			return self::error( 'aggr_renewal_package_unavailable', __( 'This campaign’s package is no longer offered, so it cannot be renewed as it is. Create a new campaign instead.', 'aggressive-ads' ), 409 );
		}

		if ( ! $this->orgs->is_active( $this->campaigns->org_id( $source_id ) ) ) {
			return self::error( 'aggr_renewal_org_inactive', __( 'This organization is not active.', 'aggressive-ads' ), 409 );
		}

		$existing = $this->renewals->for_source( $source_id );

		if ( null !== $existing && $existing['renewal_campaign_id'] > 0 ) {
			return self::error( 'aggr_renewal_taken', __( 'This campaign has already been renewed.', 'aggressive-ads' ), 409 );
		}

		return true;
	}

	/**
	 * Dates and submits a recorded renewal, discarding it if that fails.
	 *
	 * Discarding marks the row failed, so the advertiser can renew again.
	 *
	 * @param int $source_id  Source campaign.
	 * @param int $renewal_id Renewal draft, already recorded on the row.
	 * @param int $package_id Its package.
	 * @return int|WP_Error The renewal campaign.
	 */
	private function submit( int $source_id, int $renewal_id, int $package_id ): int|WP_Error {
		try {
			$submitted = $this->date_and_submit( $source_id, $renewal_id, $package_id );
		} catch ( Throwable $error ) {
			$submitted = self::error( 'aggr_renewal_failed', __( 'The renewal could not be made. Please try again.', 'aggressive-ads' ), 500 );
		}

		if ( is_wp_error( $submitted ) ) {
			$this->copier->discard( $renewal_id );

			return $submitted;
		}

		return $renewal_id;
	}

	/**
	 * Gives the renewal its owner and dates, and submits it.
	 *
	 * The renewal is already recorded on its row, so submitting it lets the
	 * state machine approve an unchanged one at once (GUARD_UNCHANGED_RENEWAL).
	 *
	 * @param int $source_id  Campaign being renewed.
	 * @param int $renewal_id Renewal draft.
	 * @param int $package_id Package it is sold on.
	 * @return true|WP_Error
	 */
	private function date_and_submit( int $source_id, int $renewal_id, int $package_id ): true|WP_Error {
		$this->owners->inherit( $source_id, $renewal_id );

		$dates = $this->dates( $source_id, $package_id );
		$saved = $this->editor->save(
			$renewal_id,
			array(
				'start_ts'    => $dates['start_ts'],
				'end_ts'      => $dates['end_ts'],
				'wizard_step' => 'review',
			),
			$this->campaigns->autosave_revision( $renewal_id )
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$submitted = $this->machine->apply( $renewal_id, Post_Statuses::SUBMITTED );

		return is_wp_error( $submitted ) ? $submitted : true;
	}

	/**
	 * A package's length in days, or 0 when the advertiser chooses it.
	 *
	 * @param int $package_id Package.
	 * @return int
	 */
	private function package_days( int $package_id ): int {
		return $this->packages->has_custom_duration( $package_id ) ? 0 : $this->packages->duration_days( $package_id );
	}

	/**
	 * The renewal's dates: from the day after the source ends, or today if it
	 * already has, for the package's duration — or, for a package whose length
	 * the advertiser chooses, the source's own length.
	 *
	 * @param int $source_id  Source campaign.
	 * @param int $package_id Its package.
	 * @return array{start_ts: int, end_ts: int}
	 */
	private function dates( int $source_id, int $package_id ): array {
		$zone       = wp_timezone()->getName();
		$source_end = $this->campaigns->end_ts( $source_id );

		// The two flights never share a day, and a renewal never starts in
		// the past.
		$start = max( Renewal_Match::first_start( $source_end, $zone ), Campaign_Rules::day_start_ts( time(), $zone ) );
		$days  = Renewal_Match::days( $this->package_days( $package_id ), $this->campaigns->start_ts( $source_id ), $source_end );

		return array(
			'start_ts' => $start,
			'end_ts'   => Campaign_Rules::fixed_end_ts( $start, $days, $zone ),
		);
	}

	/**
	 * When an offer for this flight stops being shown.
	 *
	 * @param int $source_id Source campaign.
	 * @return int
	 */
	private function expiry( int $source_id ): int {
		return max( $this->campaigns->end_ts( $source_id ), time() ) + self::OFFER_LIFETIME;
	}

	/**
	 * Audits one renewal event on the source campaign.
	 *
	 * @param string               $event     Event name.
	 * @param int                  $source_id Source campaign.
	 * @param string               $outcome   Outcome.
	 * @param array<string, mixed> $context   Context.
	 * @param int|null             $actor     Actor; the current user when null.
	 * @return void
	 */
	private function record( string $event, int $source_id, string $outcome, array $context, ?int $actor = null ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: $outcome,
				object_type: 'campaign',
				object_id: $source_id,
				org_id: $this->campaigns->org_id( $source_id ),
				message: 'Campaign renewal: ' . $event . '.',
				context: $context,
				actor_user_id: $actor ?? get_current_user_id()
			)
		);
	}

	/**
	 * A refusal with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message What the person reads.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
