<?php
/**
 * Deciding a waiting campaign without a separate claim.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Storage\Private_Storage;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Creative_Uploader;
use Aggressive\Ads\Workflow\Direct_Decision;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * The real validator, publication and state machine, over the REST route the
 * review screen calls. One press replaces two here, so what two presses
 * guaranteed has to be shown: the campaign was held, the version decided is
 * the one that was read, and nobody without the right can do it.
 */
final class DirectDecisionTest extends WP_UnitTestCase {

	use RunningCampaignFixtures;
	use CreativeFixtures;

	/**
	 * Campaigns.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * A reviewer.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * A submitted campaign with its artwork stored, ready to approve.
	 *
	 * @var int
	 */
	private int $ready;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_running_campaign();

		$this->campaigns = Plugin::instance()->container()->get( Campaign_Repository::class );
		$this->reviewer  = (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->ready     = $this->submitted();

		do_action( 'rest_api_init', rest_get_server() );
		wp_set_current_user( $this->reviewer );
	}

	public function tear_down(): void {
		$this->remove_creative_files( $this->ready );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * A campaign submitted through the workflow, with a file for its ad.
	 *
	 * @return int
	 */
	private function submitted(): int {
		wp_set_current_user( $this->advertiser );

		$campaign_id = $this->complete_campaign( 'Spring flight' );
		$creatives   = Plugin::instance()->container()->get( Creative_Repository::class );
		$accepted    = ( new Creative_Uploader( Plugin::instance()->container()->get( Private_Storage::class ) ) )->accept( $this->image_file( 728, 90, 1 ), Upload_Rules::CEILING_MAX_BYTES );

		$this->assertIsArray( $accepted );
		$creatives->record_upload( $creatives->ids_for_campaign( $campaign_id )[0], $accepted );
		$this->assertTrue( $this->machine()->apply( $campaign_id, Post_Statuses::SUBMITTED ) );

		return $campaign_id;
	}

	/**
	 * The lifecycle.
	 *
	 * @return Campaign_State_Machine
	 */
	private function machine(): Campaign_State_Machine {
		return Plugin::instance()->container()->get( Campaign_State_Machine::class );
	}

	/**
	 * Sends a decision the way the screen does.
	 *
	 * @param string   $to          Target status.
	 * @param string   $notes       Reason.
	 * @param int|null $revision    Version on screen; the current one when null.
	 * @param int      $campaign_id Campaign; the ready one when 0.
	 * @return WP_REST_Response
	 */
	private function decide( string $to, string $notes = '', ?int $revision = null, int $campaign_id = 0 ): WP_REST_Response {
		$campaign_id = 0 === $campaign_id ? $this->ready : $campaign_id;
		$request     = new WP_REST_Request( 'POST', '/aggr/v1/review/campaigns/' . $campaign_id . '/decision' );

		$request->set_header( 'content-type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'to'           => $to,
					'revision'     => $revision ?? $this->campaigns->revision( $campaign_id ),
					'review_notes' => $notes,
				)
			)
		);

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The statuses a campaign has moved through, in order.
	 *
	 * @return list<string>
	 */
	private function moves(): array {
		$moves = array();

		foreach ( ( new Audit_Repository() )->for_object( 'campaign', $this->ready, $this->org_id ) as $event ) {
			if ( 'campaign.transitioned' === $event['event'] ) {
				$moves[] = $event['to_state'];
			}
		}

		return $moves;
	}

	/**
	 * One press approves, and the record shows the claim and the approval.
	 */
	public function test_approving_a_waiting_campaign_claims_it_and_publishes_it(): void {
		$response = $this->decide( Post_Statuses::APPROVED );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( Post_Statuses::SCHEDULED, $this->campaigns->status( $this->ready ) );
		$this->assertSame( Post_Statuses::SCHEDULED, $response->get_data()['campaign']['status'] );
		$this->assertSame( $this->reviewer, $this->campaigns->reviewed_by( $this->ready ) );
		$this->assertContains( Post_Statuses::REVIEW, $this->moves() );
		$this->assertContains( Post_Statuses::APPROVED, $this->moves() );
	}

	/**
	 * Rejecting needs a reason, and without one the campaign never moves.
	 */
	public function test_rejecting_needs_a_reason_and_sends_it(): void {
		$before  = $this->moves();
		$refused = $this->decide( Post_Statuses::REJECTED, '  ' );

		$this->assertSame( 422, $refused->get_status() );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
		$this->assertSame( $before, $this->moves(), 'Asked before the claim, so the advertiser sees nothing.' );

		$this->assertSame( 200, $this->decide( Post_Statuses::REJECTED, 'Not a fit for this section.' )->get_status() );
		$this->assertSame( Post_Statuses::REJECTED, $this->campaigns->status( $this->ready ) );
		$this->assertSame( 'Not a fit for this section.', ( new Campaign_Message_Repository() )->latest_feedback( $this->ready ) );
	}

	/**
	 * **A version the reviewer never saw is not approved.**
	 *
	 * The advertiser takes the campaign back, and sends in another, while the
	 * first is on the reviewer's screen.
	 */
	public function test_a_version_sent_in_since_is_not_decided(): void {
		$seen = $this->campaigns->revision( $this->ready );

		wp_set_current_user( $this->advertiser );
		$this->assertTrue( $this->machine()->apply( $this->ready, Post_Statuses::DRAFT ) );
		$this->assertTrue( $this->machine()->apply( $this->ready, Post_Statuses::SUBMITTED ) );
		wp_set_current_user( $this->reviewer );

		$response = $this->decide( Post_Statuses::APPROVED, '', $seen );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'aggr_campaign_changed', $response->get_data()['code'] );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
		$this->assertNotContains( Post_Statuses::REVIEW, $this->moves(), 'A version nobody read is not claimed either.' );
	}

	/**
	 * The same, sent in between the check and the claim.
	 */
	public function test_a_version_sent_in_during_the_claim_is_given_back(): void {
		$swap = function ( int $campaign_id, string $from, string $to ): void {
			if ( Post_Statuses::REVIEW === $to ) {
				$this->campaigns->increment_revision( $campaign_id );
			}
		};

		add_action( 'aggr_campaign_transitioned', $swap, 10, 3 );
		$response = $this->decide( Post_Statuses::APPROVED );
		remove_action( 'aggr_campaign_transitioned', $swap, 10 );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
		$this->assertSame( 0, $this->campaigns->reviewed_by( $this->ready ) );
	}

	/**
	 * Another reviewer's campaign is theirs.
	 */
	public function test_a_campaign_somebody_claimed_is_left_to_them(): void {
		$other = (int) self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );

		wp_set_current_user( $other );
		$this->assertTrue( $this->machine()->apply( $this->ready, Post_Statuses::REVIEW ) );
		wp_set_current_user( $this->reviewer );

		$response = $this->decide( Post_Statuses::APPROVED );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( Post_Statuses::REVIEW, $this->campaigns->status( $this->ready ) );
		$this->assertSame( $other, $this->campaigns->reviewed_by( $this->ready ) );
	}

	/**
	 * What blocks approval blocks it here, before anything is claimed.
	 */
	public function test_a_campaign_that_is_not_ready_is_refused_and_never_claimed(): void {
		update_post_meta( $this->ready, Campaign_Repository::META_END_TS, time() - 60 );

		$before   = $this->moves();
		$response = $this->decide( Post_Statuses::APPROVED );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
		$this->assertSame( $before, $this->moves() );
	}

	/**
	 * An ad that cannot be published leaves the campaign as it was found.
	 *
	 * The file is there, so the checks before the claim pass; only reading it
	 * for publication finds that it is not the artwork that was stored.
	 */
	public function test_a_failed_publication_gives_the_campaign_back(): void {
		$container = Plugin::instance()->container();
		$creatives = $container->get( Creative_Repository::class );
		$stored    = $creatives->storage_details( $creatives->ids_for_campaign( $this->ready )[0] );

		$this->assertNotNull( $stored );
		file_put_contents( $container->get( Private_Storage::class )->resolve( $stored['path'] ), 'damaged' );

		$response = $this->decide( Post_Statuses::APPROVED );

		$this->assertSame( 422, $response->get_status() );
		$this->assertContains( Post_Statuses::REVIEW, $this->moves(), 'The claim is what has to be undone, so it must have happened.' );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
		$this->assertSame( 0, $this->campaigns->reviewed_by( $this->ready ) );
	}

	/**
	 * Approval needs the right to publish as well as to review.
	 */
	public function test_permissions_are_the_ones_the_two_steps_need(): void {
		$withhold = static function ( array $caps ): array {
			unset( $caps[ Capabilities::PUBLISH ] );

			return $caps;
		};

		add_filter( 'user_has_cap', $withhold );
		$offered = $this->offered();
		$refused = $this->decide( Post_Statuses::APPROVED );
		remove_filter( 'user_has_cap', $withhold );

		$this->assertNotContains( Post_Statuses::APPROVED, $offered );
		$this->assertContains( Post_Statuses::REJECTED, $offered );
		$this->assertSame( 403, $refused->get_status() );

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 403, $this->decide( Post_Statuses::APPROVED )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->decide( Post_Statuses::APPROVED )->get_status() );

		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
		$this->assertNotContains( Post_Statuses::REVIEW, $this->moves(), 'Nobody claims what they cannot decide.' );
	}

	/**
	 * The workflow refuses on its own, whatever called it.
	 */
	public function test_the_workflow_refuses_without_the_route(): void {
		$decisions = Plugin::instance()->container()->get( Direct_Decision::class );
		$revision  = $this->campaigns->revision( $this->ready );
		$other     = $decisions->decide( $this->ready, Post_Statuses::CHANGES, $revision, 'A smaller logo, please.' );

		$this->assertWPError( $other );
		$this->assertSame( 'aggr_forbidden', $other->get_error_code() );

		wp_set_current_user( $this->advertiser );
		$denied = $decisions->decide( $this->ready, Post_Statuses::APPROVED, $revision, '' );

		$this->assertWPError( $denied );
		$this->assertSame( array( 'status' => 403 ), $denied->get_error_data() );
		$this->assertNotContains( Post_Statuses::REVIEW, $this->moves() );
	}

	/**
	 * Decisions count against the limit every transition counts against.
	 */
	public function test_decisions_are_rate_limited(): void {
		$limiter = Plugin::instance()->container()->get( Rate_Limiter::class );

		while ( ! is_wp_error( $limiter->attempt( Rate_Limiter::ACTION_TRANSITION, $this->reviewer ) ) ) {
			continue;
		}

		$this->assertSame( 429, $this->decide( Post_Statuses::APPROVED )->get_status() );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
	}

	/**
	 * Only the two decisions: every other move has its own route.
	 */
	public function test_no_other_status_can_be_asked_for(): void {
		$this->assertSame( 400, $this->decide( Post_Statuses::LIVE )->get_status() );
		$this->assertSame( 400, $this->decide( Post_Statuses::CANCELLED )->get_status() );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $this->ready ) );
	}

	/**
	 * The screen offers both, beside the claim that was always there.
	 */
	public function test_the_screen_offers_them_beside_the_claim(): void {
		$actions = array_column( $this->review( $this->ready )['actions'], 'direct', 'to' );

		$this->assertSame(
			array(
				Post_Statuses::REVIEW   => false,
				Post_Statuses::CHANGES  => false,
				Post_Statuses::REJECTED => true,
				Post_Statuses::APPROVED => true,
			),
			$actions
		);
	}

	/**
	 * The next campaign is one nobody has claimed, and skipping moves on.
	 */
	public function test_the_next_waiting_campaign_follows_the_queue(): void {
		$this->assertNull( $this->review( $this->ready )['next'], 'Nothing else is waiting.' );

		$second = $this->waiting( 'Second', Post_Statuses::SUBMITTED, 60 );
		$third  = $this->waiting( 'Third', Post_Statuses::SUBMITTED, 120 );
		$this->waiting( 'Claimed', Post_Statuses::REVIEW, 30 );

		$next = $this->review( $this->ready )['next'];

		$this->assertSame(
			array(
				'id'      => $second,
				'title'   => 'Second',
				'waiting' => 2,
			),
			$next
		);
		$this->assertSame( $third, $this->review( $second )['next']['id'] );
		$this->assertSame( $this->ready, $this->review( $third )['next']['id'], 'After the last, the one that has waited longest.' );

		// Once decided, it is no longer in the line it is counted against.
		$response = $this->decide( Post_Statuses::APPROVED );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( $second, $this->review( $this->ready )['next']['id'] );
		$this->assertSame( 2, $this->review( $this->ready )['next']['waiting'] );
	}

	/**
	 * One campaign as the review screen receives it.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array<string, mixed>
	 */
	private function review( int $campaign_id ): array {
		$row = Plugin::instance()->container()->get( Review_Data::class )->campaign( $campaign_id );
		$this->assertIsArray( $row );

		return $row;
	}

	/**
	 * Statuses the screen offers on the ready campaign.
	 *
	 * @return list<string>
	 */
	private function offered(): array {
		return array_values( array_column( $this->review( $this->ready )['actions'], 'to' ) );
	}

	/**
	 * Another campaign in the queue, last touched some seconds after now.
	 *
	 * @param string $title  Title.
	 * @param string $status Status.
	 * @param int    $later  Seconds.
	 * @return int
	 */
	private function waiting( string $title, string $status, int $later ): int {
		$campaign_id = (int) self::factory()->post->create(
			array(
				'post_type'     => \Aggressive\Ads\Core\Post_Types::CAMPAIGN,
				'post_status'   => $status,
				'post_title'    => $title,
				'post_date'     => wp_date( 'Y-m-d H:i:s', time() + $later ),
				'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + $later ),
			)
		);

		update_post_meta( $campaign_id, Campaign_Repository::META_ORG_ID, $this->org_id );

		return $campaign_id;
	}
}
