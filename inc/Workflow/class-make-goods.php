<?php
/**
 * Make-good flights for under-delivered campaigns.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Renewal_Match;
use Aggressive\Ads\Domain\Shortfall_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use Throwable;
use WP_Error;

/**
 * Resolves a shortfall by owing the advertiser the delivery they missed.
 *
 * A make-good flight is a copy of the campaign that under-delivered, with the
 * same package, placements and ads, a goal of what was not delivered, and the
 * same length, starting the day after it is made. It goes to the review queue
 * like any campaign. It is marked as a make-good before it is submitted, so
 * billing never sells it and the advertiser can read it but not change it.
 *
 * The shortfall is claimed before anything is made: two staff resolving at
 * once cannot both compensate, and a failure part-way releases the claim and
 * removes the half-made campaign, so nothing is ever half-resolved.
 */
final class Make_Goods {

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Repository   $shortfalls Shortfall rows.
	 * @param Make_Good_Repository   $make_goods The make-good marker.
	 * @param Campaign_Repository    $campaigns  Campaign persistence.
	 * @param Package_Repository     $packages   Package length.
	 * @param Org_Repository         $orgs       Organization state.
	 * @param Line_Item_Repository   $line_items The flight's line item.
	 * @param Campaign_Copier        $copier     Makes the flight.
	 * @param Campaign_Editor        $editor     Dates it.
	 * @param Line_Item_Editor       $goals      Sets its goal.
	 * @param Campaign_State_Machine $machine    Submits it.
	 * @param Campaign_Owners        $owners     Carries the account owner over.
	 * @param Audit_Repository       $audit      Audit trail.
	 */
	public function __construct(
		private readonly Shortfall_Repository $shortfalls,
		private readonly Make_Good_Repository $make_goods,
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Org_Repository $orgs,
		private readonly Line_Item_Repository $line_items,
		private readonly Campaign_Copier $copier,
		private readonly Campaign_Editor $editor,
		private readonly Line_Item_Editor $goals,
		private readonly Campaign_State_Machine $machine,
		private readonly Campaign_Owners $owners,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Makes and submits a make-good flight for a shortfall.
	 *
	 * @param int    $shortfall_id Shortfall.
	 * @param string $reason       Optional note for the audit log.
	 * @return int|WP_Error The make-good campaign.
	 */
	public function create( int $shortfall_id, string $reason = '' ): int|WP_Error {
		if ( ! current_user_can( Capabilities::PUBLISH ) || ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to make up under-delivery.', 'aggressive-ads' ), 403 );
		}

		$shortfall = $this->shortfalls->find( $shortfall_id );

		if ( null === $shortfall ) {
			return self::error( 'aggr_shortfall_not_found', __( 'Under-delivery record not found.', 'aggressive-ads' ), 404 );
		}

		if ( Shortfall_Repository::UNDERDELIVERED !== $shortfall['state'] ) {
			return self::error( 'aggr_shortfall_not_open', __( 'This shortfall has already been resolved, or is not finished yet.', 'aggressive-ads' ), 409 );
		}

		$source_id = $shortfall['campaign_id'];
		$owed      = Shortfall_Rules::owed( $shortfall['goal'], $shortfall['delivered'] );

		if ( ! $this->campaigns->exists( $source_id ) ) {
			return self::error( 'aggr_campaign_not_found', __( 'The campaign that under-delivered no longer exists.', 'aggressive-ads' ), 409 );
		}

		if ( ! $this->orgs->is_active( $this->campaigns->org_id( $source_id ) ) ) {
			return self::error( 'aggr_make_good_org_inactive', __( 'This organization is not active, so no make-good flight can be made for it.', 'aggressive-ads' ), 409 );
		}

		if ( $owed < 1 ) {
			return self::error( 'aggr_make_good_nothing_owed', __( 'Nothing is owed on this shortfall.', 'aggressive-ads' ), 409 );
		}

		$reason = mb_substr( trim( sanitize_textarea_field( $reason ) ), 0, Shortfalls::MAX_REASON );

		if ( ! $this->shortfalls->claim( $shortfall_id, Shortfall_Repository::MADE_GOOD, get_current_user_id(), $reason, time() ) ) {
			return self::error( 'aggr_shortfall_not_open', __( 'This shortfall has already been resolved, or is not finished yet.', 'aggressive-ads' ), 409 );
		}

		$campaign_id = $this->copier->copy( $source_id, Campaign_Copier::AS_MAKE_GOOD );

		if ( is_wp_error( $campaign_id ) ) {
			return $this->failed( $shortfall, $campaign_id, 0 );
		}

		try {
			$built = $this->build( $source_id, $campaign_id, $shortfall['metric'], $owed );
		} catch ( Throwable $error ) {
			$built = self::error( 'aggr_make_good_failed', __( 'The make-good flight could not be made. Please try again.', 'aggressive-ads' ), 500 );
		}

		if ( is_wp_error( $built ) ) {
			return $this->failed( $shortfall, $built, $campaign_id );
		}

		if ( ! $this->shortfalls->settle( $shortfall_id, Shortfall_Repository::MADE_GOOD, $campaign_id ) ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'shortfall.make_good_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'campaign',
					object_id: $source_id,
					org_id: $shortfall['org_id'],
					message: 'A make-good campaign was created but its resolution link could not be saved.',
					context: array(
						'shortfall_id'          => $shortfall_id,
						'make_good_campaign_id' => $campaign_id,
					)
				)
			);

			return self::error( 'aggr_make_good_incomplete', __( 'A make-good campaign was created but could not be linked to its shortfall.', 'aggressive-ads' ), 503 );
		}

		$this->audit->insert(
			new Audit_Event(
				event: 'shortfall.made_good',
				object_type: 'campaign',
				object_id: $source_id,
				org_id: $shortfall['org_id'],
				message: 'Under-delivery made good with a free flight.',
				context: array(
					'shortfall_id'          => $shortfall_id,
					'make_good_campaign_id' => $campaign_id,
					'metric'                => $shortfall['metric'],
					'owed'                  => $owed,
					'reason'                => $reason,
				),
				actor_user_id: get_current_user_id()
			)
		);

		return $campaign_id;
	}

	/**
	 * Marks, owns, aims, dates and submits the copy.
	 *
	 * Marked first: everything after it, including the review that follows,
	 * must already see a make-good rather than a sale.
	 *
	 * @param int    $source_id   The campaign that under-delivered.
	 * @param int    $campaign_id The copy.
	 * @param string $metric      impressions or clicks.
	 * @param int    $owed        What the flight must deliver.
	 * @return true|WP_Error
	 */
	private function build( int $source_id, int $campaign_id, string $metric, int $owed ): true|WP_Error {
		if ( ! $this->make_goods->mark( $campaign_id, $source_id ) ) {
			return self::error( 'aggr_make_good_failed', __( 'The make-good flight could not be made. Please try again.', 'aggressive-ads' ), 500 );
		}

		$this->owners->inherit( $source_id, $campaign_id );

		$line_item = $this->line_items->ensure_default( $campaign_id );

		if ( null === $line_item ) {
			return self::error( 'aggr_make_good_failed', __( 'The make-good flight could not be made. Please try again.', 'aggressive-ads' ), 500 );
		}

		$aimed = $this->goals->update(
			$campaign_id,
			(int) $line_item['id'],
			array(
				'goal_type'   => $metric,
				'goal_amount' => $owed,
			),
			(int) $line_item['revision']
		);

		if ( is_wp_error( $aimed ) ) {
			return $aimed;
		}

		$dates = $this->dates( $source_id );
		$saved = $this->editor->save(
			$campaign_id,
			array(
				'start_ts'    => $dates['start_ts'],
				'end_ts'      => $dates['end_ts'],
				'wizard_step' => 'review',
			),
			$this->campaigns->autosave_revision( $campaign_id )
		);

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		$submitted = $this->machine->apply( $campaign_id, Post_Statuses::SUBMITTED );

		return is_wp_error( $submitted ) ? $submitted : true;
	}

	/**
	 * The flight's dates: from tomorrow, as long as the original.
	 *
	 * @param int $source_id The campaign that under-delivered.
	 * @return array{start_ts: int, end_ts: int}
	 */
	private function dates( int $source_id ): array {
		$zone       = wp_timezone()->getName();
		$package_id = $this->campaigns->package_id( $source_id );
		$fixed      = $this->packages->has_custom_duration( $package_id ) ? 0 : $this->packages->duration_days( $package_id );
		$start      = Renewal_Match::first_start( time(), $zone );
		$days       = Renewal_Match::days( $fixed, $this->campaigns->start_ts( $source_id ), $this->campaigns->end_ts( $source_id ) );

		return array(
			'start_ts' => $start,
			'end_ts'   => Campaign_Rules::fixed_end_ts( $start, $days, $zone ),
		);
	}

	/**
	 * Undoes a make-good that failed part-way and says why.
	 *
	 * @param array{id: int, campaign_id: int, org_id: int} $shortfall   The shortfall.
	 * @param WP_Error                                      $error       Why.
	 * @param int                                           $campaign_id The half-made copy, or 0.
	 * @return WP_Error
	 */
	private function failed( array $shortfall, WP_Error $error, int $campaign_id ): WP_Error {
		if ( $campaign_id > 0 ) {
			$this->copier->discard( $campaign_id );
		}

		if ( $campaign_id <= 0 || ! $this->campaigns->exists( $campaign_id ) ) {
			$this->shortfalls->release( $shortfall['id'], Shortfall_Repository::MADE_GOOD );
		}

		$this->audit->insert(
			new Audit_Event(
				event: 'shortfall.make_good_failed',
				outcome: Audit_Event::OUTCOME_FAILED,
				object_type: 'campaign',
				object_id: $shortfall['campaign_id'],
				org_id: $shortfall['org_id'],
				message: 'A make-good flight did not complete.',
				context: array(
					'shortfall_id' => $shortfall['id'],
					'code'         => (string) $error->get_error_code(),
				),
				actor_user_id: get_current_user_id()
			)
		);

		return $error;
	}

	/**
	 * A REST-shaped error.
	 *
	 * @param string $code    Code.
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
