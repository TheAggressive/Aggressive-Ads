<?php
/**
 * The only thing that writes a campaign's status.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Transition;
use Aggressive\Ads\Domain\Transition_Table;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Security\Capabilities;
use Throwable;
use WP_Error;

/**
 * Applies a status change, or explains why it cannot.
 *
 * The ordering below is the design, not an implementation detail:
 *
 *   1. the edge exists          6. write post_status
 *   2. the actor holds the caps 7. write the transition's meta
 *   3. ownership                8. audit
 *   4. guards                   9. domain event
 *   5. failable side effects   10. notifications
 *
 * Side effects that can fail run at step 5, **before** the status write. A
 * failed publish therefore leaves the campaign in review with an error, rather
 * than marked live with nothing behind it. Notifications run last and their
 * failure is swallowed: a submitted campaign stays submitted when the mail
 * server is down.
 *
 * See docs/campaign-workflow.md.
 */
final class Campaign_State_Machine implements Service {

	/**
	 * Effects that can refuse the transition, so they run before it is written.
	 *
	 * @var array<int, string>
	 */
	private const FAILABLE_EFFECTS = array(
		Transition_Table::EFFECT_PUBLISH,
		Transition_Table::EFFECT_UNPUBLISH,
		Transition_Table::EFFECT_SUPPRESS,
		Transition_Table::EFFECT_RESUME,
		Transition_Table::EFFECT_ACCEPT_PRICE,
		Transition_Table::EFFECT_TAKE_CODE,
	);

	/**
	 * Most clock edges one campaign can travel at once.
	 *
	 * Each pass takes one edge, and a campaign may be due more than one: a
	 * person's transition lands it, and the clock moves it on from there.
	 * Bounded rather than `while (true)`:
	 * a guard that wrongly reported true forever must not take the site down.
	 */
	private const MAX_CLOCK_HOPS = 4;

	/**
	 * Notices held while apply() settles a campaign, keyed by campaign id.
	 *
	 * @var array<int, array<int, array{0: string, 1: string, 2: array<string, mixed>}>>
	 */
	private array $held = array();

	/**
	 * Depth of in-flight apply() status writes.
	 *
	 * Static, and deliberately so. "The state machine is writing right now" is
	 * a fact about the request, not about an object: the instance attached to
	 * transition_post_status at boot is not necessarily the instance calling
	 * apply(), and with per-instance state the listener flags the state
	 * machine's own write as foreign. A counter rather than a boolean so a
	 * nested write cannot clear the flag early.
	 *
	 * @var int
	 */
	private static int $applying = 0;

	/**
	 * Constructor.
	 *
	 * @param Campaign_Repository                                                                      $campaigns Campaign persistence.
	 * @param Audit_Repository                                                                         $audit     Audit persistence.
	 * @param Transition_Guards                                                                        $guards    Guard evaluation.
	 * @param Campaign_Messages                                                                        $messages  Where the review feedback is recorded.
	 * @param array<string, callable(int, Campaign_Transition, array<string, mixed>): (true|WP_Error)> $effects   Failable effect handlers, keyed by effect name.
	 */
	public function __construct(
		private readonly Campaign_Repository $campaigns,
		private readonly Audit_Repository $audit,
		private readonly Transition_Guards $guards,
		private readonly Campaign_Messages $messages,
		private readonly array $effects = array()
	) {
	}

	/**
	 * Attaches the divergence listener.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'transition_post_status', array( $this, 'note_foreign_status_change' ), 10, 3 );
	}

	/**
	 * Moves a campaign to a new status.
	 *
	 * Returns WP_Error rather than throwing for anything a caller can cause —
	 * an advertiser POSTing `aggr_approved` is an expected event, not an
	 * exceptional one. Exceptions are reserved for genuine faults.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param string               $to          Target status.
	 * @param array<string, mixed> $context     Caller-supplied context, e.g. review_notes.
	 * @return true|WP_Error
	 */
	public function apply( int $campaign_id, string $to, array $context = array() ) {
		// Re-entered for the same campaign from a transition listener: the
		// outer call is already holding its notices and will send them.
		if ( isset( $this->held[ $campaign_id ] ) ) {
			return $this->transition( $campaign_id, $to, $context, false );
		}

		$this->held[ $campaign_id ] = array();

		try {
			$applied = $this->transition( $campaign_id, $to, $context, false );

			// A person's transition can land on a status the clock has already
			// moved past: approving a campaign whose start date has arrived.
			// Left for the hourly sweep, it sat approved — not served — for up
			// to an hour after "Approve and publish".
			if ( true === $applied ) {
				$this->settle( $campaign_id );
			}
		} finally {
			$held = $this->held[ $campaign_id ];
			unset( $this->held[ $campaign_id ] );
		}

		$this->notify_once( $campaign_id, $held );

		return $applied;
	}

	/**
	 * Sends one notice for a person's transition and the clock steps it set off.
	 *
	 * Approving a started campaign is approved → live in one request, and the
	 * advertiser should hear one thing — that it is running — not "approved,
	 * will run on its dates" and "now running" in the same second. The notice
	 * spans from the first status to the last and names every status between,
	 * so the recipient can decide which of them is worth announcing.
	 *
	 * @param int                                                              $campaign_id Campaign post id.
	 * @param array<int, array{0: string, 1: string, 2: array<string, mixed>}> $held        Notices, in order.
	 */
	private function notify_once( int $campaign_id, array $held ): void {
		if ( array() === $held ) {
			return;
		}

		[ $from, , $context ] = $held[0];
		$to                   = $held[ count( $held ) - 1 ][1];

		if ( count( $held ) > 1 ) {
			$context['passed_through'] = array_map( static fn ( array $notice ): string => $notice[1], array_slice( $held, 0, -1 ) );
		}

		$this->notify( $campaign_id, $from, $to, $context );
	}

	/**
	 * Advances a campaign along the clock edges as far as the time now allows.
	 *
	 * The guards decide, not this method: scheduled versus live is
	 * GUARD_STARTED versus GUARD_NOT_STARTED, which are mutually exclusive.
	 *
	 * "Not due yet" is the normal answer, so an edge is only attempted once
	 * its guards already pass. Attempting it anyway audited a denial for every
	 * running campaign on every hourly sweep, and would put one under the
	 * reviewer's name on every approval. The locked transition checks again.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return bool Whether the campaign moved at all.
	 */
	public function settle( int $campaign_id ): bool {
		$moved = false;

		for ( $hop = 0; $hop < self::MAX_CLOCK_HOPS; $hop++ ) {
			$status = $this->campaigns->status( $campaign_id );

			if ( '' === $status || ! $this->advance_by_clock( $campaign_id, $status ) ) {
				break;
			}

			$moved = true;
		}

		return $moved;
	}

	/**
	 * Tries every clock edge out of a status, stopping at the first that takes.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $status      Current status.
	 * @return bool Whether an edge was taken.
	 */
	private function advance_by_clock( int $campaign_id, string $status ): bool {
		foreach ( Transition_Table::available_to( $status, Transition_Table::ACTOR_SYSTEM ) as $transition ) {
			if ( true !== $this->guards->check( $transition->guards, $campaign_id, array() ) ) {
				continue;
			}

			if ( true === $this->apply_system( $campaign_id, $transition->to ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Moves a campaign along a clock-driven edge, with no acting user.
	 *
	 * Separate from apply() **as a security boundary, not as convenience.**
	 * The clock-driven edges are the ones that put a campaign live, and they
	 * carry no capability requirement because during cron there is no current
	 * user to check one against. If that bypass were selected by a flag inside
	 * the caller-supplied context array, then the first controller to forward
	 * request data into that array would hand every advertiser a one-key
	 * escalation to aggr_live on their own campaign.
	 *
	 * Being a distinct method means no request body can ever reach it.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param string               $to          Target status.
	 * @param array<string, mixed> $context     Caller-supplied context.
	 * @return true|WP_Error
	 */
	public function apply_system( int $campaign_id, string $to, array $context = array() ) {
		return $this->transition( $campaign_id, $to, $context, true );
	}

	/**
	 * The shared implementation.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param string               $to          Target status.
	 * @param array<string, mixed> $context     Caller-supplied context.
	 * @param bool                 $as_system   Whether this is a clock-driven transition.
	 * @return true|WP_Error
	 */
	private function transition( int $campaign_id, string $to, array $context, bool $as_system ) {
		if ( ! $this->campaigns->exists( $campaign_id ) ) {
			return $this->deny( $campaign_id, 0, '', $to, 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ) );
		}

		$lock = $this->campaigns->claim_transition_lock( $campaign_id );

		if ( '' === $lock ) {
			$from   = $this->campaigns->status( $campaign_id );
			$org_id = '' === $from ? 0 : $this->campaigns->org_id( $campaign_id );

			return $this->deny(
				$campaign_id,
				$org_id,
				$from,
				$to,
				'aggr_transition_busy',
				__( 'Another request is already updating this campaign. Please try again.', 'aggressive-ads' )
			);
		}

		try {
			return $this->transition_locked( $campaign_id, $to, $context, $as_system );
		} finally {
			$this->campaigns->release_transition_lock( $campaign_id, $lock );
		}
	}

	/**
	 * Applies a transition while the caller owns the campaign lock.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param string               $to          Target status.
	 * @param array<string, mixed> $context     Caller-supplied context.
	 * @param bool                 $as_system   Whether this is a clock-driven transition.
	 * @return true|WP_Error
	 */
	private function transition_locked( int $campaign_id, string $to, array $context, bool $as_system ) {
		$from = $this->campaigns->status( $campaign_id );

		if ( '' === $from ) {
			return $this->deny( $campaign_id, 0, '', $to, 'aggr_campaign_not_found', __( 'Campaign not found.', 'aggressive-ads' ) );
		}

		$org_id = $this->campaigns->org_id( $campaign_id );

		// 1. The edge exists.
		$transition = Transition_Table::find( $from, $to );

		if ( null === $transition ) {
			return $this->deny(
				$campaign_id,
				$org_id,
				$from,
				$to,
				'aggr_illegal_transition',
				__( 'That is not something this campaign can do right now.', 'aggressive-ads' )
			);
		}

		/*
		 * The two paths are mutually exclusive, in both directions.
		 *
		 * A clock-driven caller may only take a clock-driven edge, or
		 * apply_system() becomes a way to reach any transition in the table
		 * without holding a capability — approval included.
		 *
		 * And a person may never take one. This direction is the one that
		 * bites: the clock-driven edges declare **no capabilities**, because
		 * during cron there is no user to check one against. So the capability
		 * loop below iterates an empty array and passes for absolutely anyone.
		 * Without this check, any logged-in visitor could move a scheduled
		 * campaign straight to live by calling apply() — no context flag
		 * required, no capability held.
		 */
		if ( $as_system !== $transition->is_system() ) {
			return $this->deny(
				$campaign_id,
				$org_id,
				$from,
				$to,
				$as_system ? 'aggr_not_a_system_transition' : 'aggr_system_transition',
				__( 'That is not something this campaign can do right now.', 'aggressive-ads' )
			);
		}

		/*
		 * Capabilities say what a person may do; actors say in which role they may
		 * do it. Reviewers intentionally inherit the advertiser capability set, so
		 * checking capabilities alone lets a reviewer submit or withdraw somebody
		 * else's draft even though the transition table says advertiser-only.
		 */
		if ( ! $as_system ) {
			$actor = current_user_can( Capabilities::REVIEW_CAMPAIGNS )
				? Transition_Table::ACTOR_STAFF
				: Transition_Table::ACTOR_ADVERTISER;

			if ( ! $transition->allows_actor( $actor ) ) {
				return $this->deny(
					$campaign_id,
					$org_id,
					$from,
					$to,
					'aggr_forbidden',
					__( 'You do not have permission to do that.', 'aggressive-ads' ),
					array( 'actor' => $actor )
				);
			}
		}

		// 2 and 3. Capabilities, and ownership through them: every capability
		// is checked against the object, so the org-scoped map_meta_cap filter
		// answers the ownership question in the same call.
		if ( ! $as_system ) {
			foreach ( $transition->capabilities as $capability ) {
				if ( ! current_user_can( $capability, $campaign_id ) ) {
					return $this->deny(
						$campaign_id,
						$org_id,
						$from,
						$to,
						'aggr_forbidden',
						__( 'You do not have permission to do that.', 'aggressive-ads' ),
						array( 'capability' => $capability )
					);
				}
			}
		}

		// 4. Guards.
		$guarded = $this->guards->check( $transition->guards, $campaign_id, $context );

		if ( is_wp_error( $guarded ) ) {
			$this->record_denial( $campaign_id, $org_id, $from, $to, $guarded->get_error_code(), $guarded->get_error_message() );

			return $guarded;
		}

		// 5. Side effects that can fail — before anything is written.
		$applied = $this->run_failable_effects( $campaign_id, $transition, $context );

		if ( is_wp_error( $applied ) ) {
			$this->record_denial( $campaign_id, $org_id, $from, $to, $applied->get_error_code(), $applied->get_error_message() );

			return $applied;
		}

		// 6. The status write.
		++self::$applying;

		try {
			$written = $this->campaigns->update_status( $campaign_id, $to );
		} finally {
			--self::$applying;
		}

		if ( ! $written ) {
			return $this->deny(
				$campaign_id,
				$org_id,
				$from,
				$to,
				'aggr_status_write_failed',
				__( 'The campaign could not be updated.', 'aggressive-ads' )
			);
		}

		// 7. The transition's own meta.
		$this->apply_meta_effects( $campaign_id, $transition, $context );

		// 8. Audit.
		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.transitioned',
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $org_id,
				from_state: $from,
				to_state: $to,
				message: sprintf( 'Campaign moved from %1$s to %2$s.', $from, $to ),
				context: array( 'transition' => $transition->id() ),
				// The clock moved it, not whoever's request it ran in: approval
				// settles a started campaign live in the reviewer's request.
				actor_user_id: $as_system ? 0 : get_current_user_id()
			)
		);

		// 9. The domain event.
		do_action( 'aggr_campaign_transitioned', $campaign_id, $from, $to, $context );

		// 10. Notifications, whose failure must never reverse a business fact
		// that has already happened. Held while apply() settles the campaign,
		// so a transition and the clock steps it sets off send one notice.
		if ( isset( $this->held[ $campaign_id ] ) ) {
			$this->held[ $campaign_id ][] = array( $from, $to, $context );
		} else {
			$this->notify( $campaign_id, $from, $to, $context );
		}

		return true;
	}

	/**
	 * Records a campaign status change that did not come from apply().
	 *
	 * This cannot prevent the write — transition_post_status has no veto — but
	 * it makes the divergence visible in the audit log instead of surfacing
	 * months later as a state nobody can explain. Cheap defence against a bulk
	 * edit, a WP-CLI script, or a future us reaching for wp_update_post().
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Previous status.
	 * @param \WP_Post $post       The post.
	 * @return void
	 */
	public function note_foreign_status_change( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( self::$applying > 0 || $new_status === $old_status ) {
			return;
		}

		if ( ! $this->campaigns->exists( (int) $post->ID ) ) {
			return;
		}

		// A brand new campaign arriving in draft is ordinary creation, not a
		// transition somebody smuggled past the state machine.
		if ( 'new' === $old_status || 'auto-draft' === $old_status ) {
			return;
		}

		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.status_changed_outside_workflow',
				outcome: Audit_Event::OUTCOME_DENIED,
				object_type: 'campaign',
				object_id: (int) $post->ID,
				org_id: $this->campaigns->org_id( (int) $post->ID ),
				from_state: $old_status,
				to_state: $new_status,
				message: 'A campaign status was written without the state machine.',
				actor_user_id: get_current_user_id()
			)
		);
	}

	/**
	 * Runs the effects that talk to the outside world.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param Campaign_Transition  $transition  The transition being applied.
	 * @param array<string, mixed> $context     What the caller sent with it.
	 * @return true|WP_Error
	 */
	private function run_failable_effects( int $campaign_id, Campaign_Transition $transition, array $context ) {
		foreach ( $transition->effects as $effect ) {
			if ( ! in_array( $effect, self::FAILABLE_EFFECTS, true ) ) {
				continue;
			}

			if ( ! isset( $this->effects[ $effect ] ) ) {
				// Fails closed, exactly like an unimplemented guard: an
				// approval that skipped publishing would mark a campaign live
				// with no ads behind it, which is the failure this whole
				// ordering exists to prevent.
				return new WP_Error(
					'aggr_effect_unavailable',
					__( 'This action cannot be completed yet.', 'aggressive-ads' ),
					array( 'effect' => $effect )
				);
			}

			$result = ( $this->effects[ $effect ] )( $campaign_id, $transition, $context );

			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		return true;
	}

	/**
	 * Writes the meta a transition owns.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param Campaign_Transition  $transition  The transition being applied.
	 * @param array<string, mixed> $context     Caller-supplied context.
	 * @return void
	 */
	private function apply_meta_effects( int $campaign_id, Campaign_Transition $transition, array $context ): void {
		$was_submitted = $this->campaigns->submitted_at( $campaign_id ) > 0;

		if ( $transition->has_effect( Transition_Table::EFFECT_STAMP_SUBMITTED ) ) {
			$this->campaigns->set_submitted_at( $campaign_id, time() );
		}

		if (
			$transition->has_effect( Transition_Table::EFFECT_INCREMENT_REVISION )
			|| ( $was_submitted && $transition->has_effect( Transition_Table::EFFECT_STAMP_SUBMITTED ) )
		) {
			$this->campaigns->increment_revision( $campaign_id );
		}

		if ( $transition->has_effect( Transition_Table::EFFECT_STAMP_FIRST_LIVE ) ) {
			$this->campaigns->stamp_first_live( $campaign_id, time() );
		}

		if ( $transition->has_effect( Transition_Table::EFFECT_CLAIM_REVIEWER ) ) {
			$this->campaigns->set_reviewed_by( $campaign_id, get_current_user_id() );
		}

		if ( $transition->has_effect( Transition_Table::EFFECT_RELEASE_REVIEWER ) ) {
			$this->campaigns->set_reviewed_by( $campaign_id, 0 );
		}

		if ( $transition->has_guard( Transition_Table::GUARD_REVIEW_NOTES ) && isset( $context['review_notes'] ) && is_string( $context['review_notes'] ) ) {
			$this->messages->record_feedback( $campaign_id, $context['review_notes'] );
		}
	}

	/**
	 * Dispatches notifications, swallowing anything they throw.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param string               $from        Previous status.
	 * @param string               $to          New status.
	 * @param array<string, mixed> $context     Caller-supplied context.
	 * @return void
	 */
	private function notify( int $campaign_id, string $from, string $to, array $context ): void {
		try {
			do_action( 'aggr_notify_campaign_transitioned', $campaign_id, $from, $to, $context );
		} catch ( Throwable $e ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'campaign.notification_failed',
					outcome: Audit_Event::OUTCOME_FAILED,
					object_type: 'campaign',
					object_id: $campaign_id,
					org_id: $this->campaigns->org_id( $campaign_id ),
					message: $e->getMessage()
				)
			);
		}
	}

	/**
	 * Records a denial and returns it.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param int                  $org_id      Owning organization.
	 * @param string               $from        Current status.
	 * @param string               $to          Attempted status.
	 * @param string               $code        Error code.
	 * @param string               $message     Error message.
	 * @param array<string, mixed> $context     Extra audit context.
	 * @return WP_Error
	 */
	private function deny( int $campaign_id, int $org_id, string $from, string $to, string $code, string $message, array $context = array() ): WP_Error {
		$this->record_denial( $campaign_id, $org_id, $from, $to, $code, $message, $context );

		return new WP_Error( $code, $message );
	}

	/**
	 * Writes a denied audit row.
	 *
	 * Denials are the interesting records: a log that only holds successes
	 * cannot show an attack, only fail to show one.
	 *
	 * @param int                  $campaign_id Campaign post id.
	 * @param int                  $org_id      Owning organization.
	 * @param string               $from        Current status.
	 * @param string               $to          Attempted status.
	 * @param int|string           $code        Error code. WP_Error permits integer codes, so third-party ones arrive here as int.
	 * @param string               $message     Error message.
	 * @param array<string, mixed> $context     Extra audit context.
	 * @return void
	 */
	private function record_denial( int $campaign_id, int $org_id, string $from, string $to, int|string $code, string $message, array $context = array() ): void {
		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.transition_denied',
				outcome: Audit_Event::OUTCOME_DENIED,
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $org_id,
				from_state: $from,
				to_state: $to,
				message: $message,
				context: array_merge( array( 'code' => (string) $code ), $context ),
				actor_user_id: get_current_user_id()
			)
		);
	}
}
