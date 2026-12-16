<?php
/**
 * The clock-driven half of the lifecycle.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Transition_Table;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Clock;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Commercial_Eligibility;
use Aggressive\Ads\Workflow\Transition_Guards;
use WP_UnitTestCase;

/**
 * Campaign_Clock against real WordPress.
 *
 * The assertions that matter are the refusals. A reconciler that moves
 * everything forward is trivially "working" and would put an unstarted campaign
 * live; the value is that it moves a campaign at exactly the moment the clock
 * says so and not before.
 */
final class CampaignClockTest extends WP_UnitTestCase {

	/**
	 * The reconciler under test.
	 *
	 * @var Campaign_Clock
	 */
	private Campaign_Clock $clock;

	/**
	 * Campaign persistence.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * Owning organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Sets up roles and an active organization.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->clock     = Plugin::instance()->container()->get( Campaign_Clock::class );
		$this->campaigns = Plugin::instance()->container()->get( Campaign_Repository::class );

		$advertiser = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);

		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $advertiser );

		Plugin::instance()->container()->get( Ownership::class )->flush_cache();
	}

	/**
	 * Signs out the administrator an approval test signs in.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * A campaign in a given status and window.
	 *
	 * @param string $status    Campaign status.
	 * @param int    $start     Start timestamp.
	 * @param int    $end       End timestamp.
	 * @return int
	 */
	private function campaign( string $status, int $start, int $end ): int {
		$campaign_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
			)
		);

		update_post_meta( $campaign_id, Campaign_Repository::META_ORG_ID, $this->org_id );
		update_post_meta( $campaign_id, Campaign_Repository::META_START_TS, $start );
		update_post_meta( $campaign_id, Campaign_Repository::META_END_TS, $end );

		return $campaign_id;
	}

	/**
	 * An approved campaign whose window has not opened becomes scheduled.
	 *
	 * @return void
	 */
	public function test_an_approved_future_campaign_becomes_scheduled(): void {
		$campaign_id = $this->campaign(
			Post_Statuses::APPROVED,
			time() + WEEK_IN_SECONDS,
			time() + ( 2 * WEEK_IN_SECONDS )
		);

		$this->assertSame( 1, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * A scheduled campaign whose start has passed goes live.
	 *
	 * @return void
	 */
	public function test_a_scheduled_campaign_goes_live_once_it_starts(): void {
		$campaign_id = $this->campaign(
			Post_Statuses::SCHEDULED,
			time() - HOUR_IN_SECONDS,
			time() + WEEK_IN_SECONDS
		);

		$this->assertSame( 1, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * **A scheduled campaign that has not started stays scheduled.**
	 *
	 * The single most important refusal here: taking this edge early puts an
	 * advertisement in front of the public before the day it was sold for.
	 *
	 * @return void
	 */
	public function test_a_scheduled_campaign_does_not_go_live_early(): void {
		$campaign_id = $this->campaign(
			Post_Statuses::SCHEDULED,
			time() + DAY_IN_SECONDS,
			time() + WEEK_IN_SECONDS
		);

		$this->assertSame( 0, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * A live campaign past its end date completes.
	 *
	 * @return void
	 */
	public function test_a_live_campaign_completes_once_it_ends(): void {
		$campaign_id = $this->campaign(
			Post_Statuses::LIVE,
			time() - ( 2 * WEEK_IN_SECONDS ),
			time() - HOUR_IN_SECONDS
		);

		$this->assertSame( 1, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::COMPLETE, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * A live campaign still inside its window is left alone.
	 *
	 * @return void
	 */
	public function test_a_running_campaign_is_left_alone(): void {
		$campaign_id = $this->campaign(
			Post_Statuses::LIVE,
			time() - DAY_IN_SECONDS,
			time() + DAY_IN_SECONDS
		);

		$this->assertSame( 0, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * A campaign with no end date runs indefinitely rather than completing.
	 *
	 * An open-ended campaign stores 0, and a naive "end has passed" comparison
	 * reads 0 as 1970 and completes it on the first sweep — the failure that
	 * silently ends every open-ended campaign an hour after it goes live.
	 *
	 * @return void
	 */
	public function test_an_open_ended_campaign_does_not_complete(): void {
		$campaign_id = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, 0 );

		$this->assertSame( 0, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * A campaign approved after its own window closed crosses both edges at once.
	 *
	 * @return void
	 */
	public function test_a_late_approval_catches_up_in_one_sweep(): void {
		$campaign_id = $this->campaign(
			Post_Statuses::APPROVED,
			time() - ( 2 * WEEK_IN_SECONDS ),
			time() - DAY_IN_SECONDS
		);

		$this->assertSame( 1, $this->clock->reconcile() );
		$this->assertSame( Post_Statuses::COMPLETE, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * Statuses the clock has no business touching are not touched.
	 *
	 * @return void
	 */
	public function test_non_system_statuses_are_untouched(): void {
		$untouched = array();

		foreach ( array( Post_Statuses::DRAFT, Post_Statuses::SUBMITTED, Post_Statuses::REVIEW, Post_Statuses::PAUSED ) as $status ) {
			$untouched[ $status ] = $this->campaign( $status, time() - WEEK_IN_SECONDS, time() - DAY_IN_SECONDS );
		}

		$this->assertSame( 0, $this->clock->reconcile() );

		foreach ( $untouched as $status => $campaign_id ) {
			$this->assertSame( $status, $this->campaigns->status( $campaign_id ) );
		}
	}

	/**
	 * A second sweep changes nothing, so a doubled cron run is harmless.
	 *
	 * @return void
	 */
	public function test_reconciling_twice_is_idempotent(): void {
		$this->campaign( Post_Statuses::SCHEDULED, time() - HOUR_IN_SECONDS, time() + WEEK_IN_SECONDS );

		$this->assertSame( 1, $this->clock->reconcile() );
		$this->assertSame( 0, $this->clock->reconcile() );
	}

	/**
	 * A sweep that finds nothing due writes nothing.
	 *
	 * Every running campaign is "not ended" every hour. Recording each of those
	 * as a refused transition filled the audit log with rows that said nothing.
	 *
	 * @return void
	 */
	public function test_a_sweep_with_nothing_due_records_no_refusals(): void {
		$campaign_id = $this->campaign( Post_Statuses::LIVE, time() - DAY_IN_SECONDS, time() + WEEK_IN_SECONDS );
		$scheduled   = $this->campaign( Post_Statuses::SCHEDULED, time() + DAY_IN_SECONDS, time() + WEEK_IN_SECONDS );

		$this->assertSame( 0, $this->clock->reconcile() );

		$this->assertSame( 0, $this->audit_rows( $campaign_id, 'campaign.transition_denied' ) );
		$this->assertSame( 0, $this->audit_rows( $scheduled, 'campaign.transition_denied' ) );
	}

	/**
	 * Every transition the clock makes is recorded.
	 *
	 * "When did this go live" is a billing question, and a status written
	 * without an audit row is a status nobody can account for later.
	 *
	 * @return void
	 */
	public function test_a_clock_transition_is_audited(): void {
		$campaign_id = $this->campaign( Post_Statuses::SCHEDULED, time() - HOUR_IN_SECONDS, time() + WEEK_IN_SECONDS );

		$this->clock->reconcile();

		$events = Plugin::instance()->container()->get( Audit_Repository::class )
			->for_object( 'campaign', $campaign_id, $this->org_id );

		$transitions = array();

		foreach ( $events as $event ) {
			if ( Post_Statuses::SCHEDULED === $event['from_state'] && Post_Statuses::LIVE === $event['to_state'] ) {
				$transitions[] = $event;
			}
		}

		$this->assertCount( 1, $transitions, 'The clock must record going live exactly once.' );
		$this->assertSame( 0, $transitions[0]['actor_user_id'], 'A clock transition has no acting user.' );
	}

	/**
	 * The sweep covers every status the table gives the system an exit from.
	 *
	 * Derived from Transition_Table rather than listed, so a new system edge
	 * cannot be added without its source joining the sweep. Submitted is
	 * there for an unchanged renewal (P20), which normally approves itself
	 * the moment it is submitted.
	 *
	 * @return void
	 */
	public function test_the_sweep_covers_every_system_source(): void {
		$this->assertSame(
			array( Post_Statuses::SUBMITTED, Post_Statuses::APPROVED, Post_Statuses::SCHEDULED, Post_Statuses::LIVE ),
			Transition_Table::system_sources()
		);
	}

	/**
	 * The hourly event is scheduled, and scheduling it twice does not double it.
	 *
	 * @return void
	 */
	public function test_the_sweep_is_scheduled_exactly_once(): void {
		wp_clear_scheduled_hook( Campaign_Clock::HOOK );

		$this->clock->ensure_scheduled();
		$first = wp_next_scheduled( Campaign_Clock::HOOK );

		$this->assertIsInt( $first );

		$this->clock->ensure_scheduled();

		$this->assertSame( $first, wp_next_scheduled( Campaign_Clock::HOOK ) );
		$this->assertSame( Campaign_Clock::RECURRENCE, wp_get_schedule( Campaign_Clock::HOOK ) );
	}

	/**
	 * A sweep left on the wrong recurrence by an older release is repaired.
	 *
	 * Checking only that *something* is scheduled leaves a site upgraded from a
	 * release with a different interval sweeping on the old one forever, and a
	 * change to RECURRENCE that reached new installs only.
	 *
	 * @return void
	 */
	public function test_a_drifted_recurrence_is_repaired(): void {
		wp_clear_scheduled_hook( Campaign_Clock::HOOK );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Campaign_Clock::HOOK );

		$this->assertSame( 'daily', wp_get_schedule( Campaign_Clock::HOOK ) );

		$this->clock->ensure_scheduled();

		$this->assertSame( Campaign_Clock::RECURRENCE, wp_get_schedule( Campaign_Clock::HOOK ) );
	}

	/**
	 * Counts audit rows for a campaign and event.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $event       Event name.
	 * @return int
	 */
	private function audit_rows( int $campaign_id, string $event ): int {
		global $wpdb;

		$table = ( new Audit_Repository() )->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion over the audit table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the repository.
				"SELECT COUNT(*) FROM {$table} WHERE object_id = %d AND event = %s",
				$campaign_id,
				$event
			)
		);
	}

	/**
	 * Approves a campaign in review with the given window, as an administrator.
	 *
	 * Validation and publication are stand-ins: what is under test is what
	 * happens after approval succeeds.
	 *
	 * @param int $start Start timestamp.
	 * @param int $end   End timestamp.
	 * @return int The campaign.
	 */
	private function approve( int $start, int $end ): int {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$campaign_id = $this->campaign( Post_Statuses::REVIEW, $start, $end );

		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::APPROVED ) );

		return $campaign_id;
	}

	/**
	 * A state machine with the real time and billing guards and stand-in effects.
	 *
	 * @return Campaign_State_Machine
	 */
	private function machine(): Campaign_State_Machine {
		$done = static fn (): bool => true;

		return new Campaign_State_Machine(
			$this->campaigns,
			new Audit_Repository(),
			new Transition_Guards(
				$this->campaigns,
				array(
					Transition_Table::GUARD_APPROVABLE     => $done,
					Transition_Table::GUARD_PROPOSAL_TERMS => \Aggressive\Ads\Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Proposal_Terms::class )->as_guard(),
					Transition_Table::GUARD_COMMERCIALLY_ELIGIBLE => Plugin::instance()->container()->get( Commercial_Eligibility::class )->as_guard(),
				)
			),
			\Aggressive\Ads\Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Campaign_Messages::class ),
			array(
				Transition_Table::EFFECT_PUBLISH  => $done,
				Transition_Table::EFFECT_SUPPRESS => $done,
				Transition_Table::EFFECT_RESUME   => $done,
			)
		);
	}

	/**
	 * **Approving a campaign whose start date has arrived puts it live then.**
	 *
	 * Only live campaigns are served. Left for the hourly sweep, "Approve and
	 * publish" showed nothing on the site for up to an hour.
	 *
	 * @return void
	 */
	public function test_approving_a_started_campaign_puts_it_live_at_once(): void {
		$notices = array();
		$listen  = static function ( int $id, string $from, string $to, array $context ) use ( &$notices ): void {
			$notices[] = array( $from, $to, $context['passed_through'] ?? array() );
		};

		add_action( 'aggr_notify_campaign_transitioned', $listen, 1, 4 );
		$campaign_id = $this->approve( time() - HOUR_IN_SECONDS, time() + WEEK_IN_SECONDS );
		remove_action( 'aggr_notify_campaign_transitioned', $listen, 1 );

		$this->assertSame(
			array( array( Post_Statuses::REVIEW, Post_Statuses::LIVE, array( Post_Statuses::APPROVED ) ) ),
			$notices,
			'Approval and going live sent separate notices rather than one.'
		);

		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign_id ) );
		$this->assertSame( 2, $this->audit_rows( $campaign_id, 'campaign.transitioned' ), 'Approval and going live are two facts and both need a row.' );
		$this->assertSame( 0, $this->audit_rows( $campaign_id, 'campaign.transition_denied' ), 'Trying an edge that was not due recorded a refusal.' );
		$this->assertSame( array( get_current_user_id(), 0 ), $this->transition_actors( $campaign_id ), 'Going live was credited to the reviewer rather than the clock.' );
	}

	/**
	 * Who each recorded transition is credited to, oldest first.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<int, int>
	 */
	private function transition_actors( int $campaign_id ): array {
		global $wpdb;

		$table = ( new Audit_Repository() )->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion over the audit table.
		$actors = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from the repository.
				"SELECT actor_user_id FROM {$table} WHERE object_id = %d AND event = %s ORDER BY id",
				$campaign_id,
				'campaign.transitioned'
			)
		);

		return array_map( 'intval', $actors );
	}

	/**
	 * Approving a campaign that starts later schedules it, and no further.
	 *
	 * @return void
	 */
	public function test_approving_a_future_campaign_schedules_it(): void {
		$campaign_id = $this->approve( time() + DAY_IN_SECONDS, time() + WEEK_IN_SECONDS );

		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign_id ) );
		$this->assertSame( 0, $this->audit_rows( $campaign_id, 'campaign.transition_denied' ) );
	}

	/**
	 * Approving one whose whole window already passed completes it.
	 *
	 * @return void
	 */
	public function test_approving_a_finished_campaign_completes_it(): void {
		$campaign_id = $this->approve( time() - ( 2 * WEEK_IN_SECONDS ), time() - WEEK_IN_SECONDS );

		$this->assertSame( Post_Statuses::COMPLETE, $this->campaigns->status( $campaign_id ) );
	}

	/**
	 * **Resuming a campaign paused before its start date does not start it.**
	 *
	 * Resume went straight to live and skipped the start date, so pausing a
	 * scheduled campaign and resuming it put it on the site days early.
	 *
	 * @return void
	 */
	public function test_resuming_before_the_start_date_waits_for_it(): void {
		$campaign_id = $this->approve( time() + DAY_IN_SECONDS, time() + WEEK_IN_SECONDS );

		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::PAUSED ) );
		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::SCHEDULED ) );

		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $campaign_id ), 'Resuming put a campaign live before its start date.' );
		$this->assertSame( 0, $this->audit_rows( $campaign_id, 'campaign.transition_denied' ) );
		$this->assertNull( Transition_Table::find( Post_Statuses::PAUSED, Post_Statuses::LIVE ), 'A person can put a campaign live without the clock.' );
	}

	/**
	 * Resuming one whose start date has arrived puts it live in the same request.
	 *
	 * @return void
	 */
	public function test_resuming_a_started_campaign_puts_it_live_at_once(): void {
		$campaign_id = $this->approve( time() + DAY_IN_SECONDS, time() + WEEK_IN_SECONDS );
		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::PAUSED ) );

		// Its start date arrives while it is paused.
		update_post_meta( $campaign_id, Campaign_Repository::META_START_TS, time() - HOUR_IN_SECONDS );

		$notices = array();
		$listen  = static function ( int $id, string $from, string $to, array $context ) use ( &$notices ): void {
			$notices[] = array( $from, $to, $context['passed_through'] ?? array() );
		};

		add_action( 'aggr_notify_campaign_transitioned', $listen, 1, 4 );
		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::SCHEDULED ) );
		remove_action( 'aggr_notify_campaign_transitioned', $listen, 1 );

		$this->assertSame( Post_Statuses::LIVE, $this->campaigns->status( $campaign_id ) );
		$this->assertSame(
			array( array( Post_Statuses::PAUSED, Post_Statuses::LIVE, array( Post_Statuses::SCHEDULED ) ) ),
			$notices,
			'Resuming sent a notice per step rather than one.'
		);
	}
}
