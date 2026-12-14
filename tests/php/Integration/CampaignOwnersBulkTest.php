<?php
/**
 * Account owners and the review queue's bulk actions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Bulk_Actions;
use Aggressive\Ads\Workflow\Campaign_Messages;
use Aggressive\Ads\Workflow\Campaign_Owners;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * See docs/platform-p20-publisher-workflow.md.
 */
final class CampaignOwnersBulkTest extends WP_UnitTestCase {

	/**
	 * The owner workflow.
	 *
	 * @var Campaign_Owners
	 */
	private Campaign_Owners $owners;

	/**
	 * The bulk workflow.
	 *
	 * @var Campaign_Bulk_Actions
	 */
	private Campaign_Bulk_Actions $bulk;

	/**
	 * Campaign persistence.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * The reviewer acting.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * A second reviewer, to own campaigns.
	 *
	 * @var int
	 */
	private int $colleague;

	/**
	 * The advertiser.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * The advertiser's organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Every wp_mail call.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $mail = array();

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$container       = Plugin::instance()->container();
		$this->owners    = $container->get( Campaign_Owners::class );
		$this->bulk      = $container->get( Campaign_Bulk_Actions::class );
		$this->campaigns = $container->get( Campaign_Repository::class );

		$this->reviewer   = self::factory()->user->create(
			array(
				'role'       => Roles::REVIEWER,
				'user_email' => 'reviewer@example.test',
			)
		);
		$this->colleague  = self::factory()->user->create(
			array(
				'role'         => Roles::REVIEWER,
				'user_email'   => 'colleague@example.test',
				'display_name' => 'Casey Colleague',
			)
		);
		$this->advertiser = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_email' => 'advertiser@example.test',
			)
		);

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Bright Angle Media',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );

		$container->get( Ownership::class )->flush_cache();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );

		parent::tear_down();
	}

	/**
	 * Records a mail instead of sending it.
	 *
	 * @param null|bool            $short_circuit Unused.
	 * @param array<string, mixed> $mail          The mail.
	 * @return bool
	 */
	public function capture_mail( null|bool $short_circuit, array $mail ): bool {
		$this->mail[] = $mail;

		return true;
	}

	public function test_staff_assign_change_and_clear_an_owner_and_each_change_is_audited_once(): void {
		wp_set_current_user( $this->reviewer );
		$campaign = $this->campaign();

		$this->assertTrue( $this->owners->assign( $campaign, $this->colleague ) );
		$this->assertTrue( $this->owners->assign( $campaign, $this->colleague ), 'Assigning the same owner again is not an error.' );
		$this->assertSame( $this->colleague, $this->campaigns->account_owner( $campaign ) );

		$this->assertTrue( $this->owners->assign( $campaign, 0 ) );
		$this->assertSame( 0, $this->campaigns->account_owner( $campaign ) );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The audit reader does not return context; this asserts what was stored.
		$contexts = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT context FROM %i WHERE event = %s AND object_id = %d ORDER BY id ASC',
				( new Audit_Repository() )->table_name(),
				'campaign.owner_changed',
				$campaign
			)
		);

		$this->assertCount( 2, $contexts, 'The repeated assignment changed nothing, so it is not audited.' );
		$this->assertSame(
			array(
				array(
					'from' => 0,
					'to'   => $this->colleague,
				),
				array(
					'from' => $this->colleague,
					'to'   => 0,
				),
			),
			array_map(
				static fn ( string $json ): array => array_intersect_key( (array) json_decode( $json, true ), array_flip( array( 'from', 'to' ) ) ),
				$contexts
			)
		);
	}

	public function test_only_staff_assign_and_only_someone_who_reviews_can_own(): void {
		$campaign = $this->campaign();

		wp_set_current_user( $this->advertiser );
		$this->assert_refused( 'aggr_forbidden', $this->owners->assign( $campaign, $this->reviewer ) );

		wp_set_current_user( $this->reviewer );
		$this->assert_refused( 'aggr_owner_not_staff', $this->owners->assign( $campaign, $this->advertiser ) );
		$this->assert_refused( 'aggr_owner_not_staff', $this->owners->assign( $campaign, 999999 ) );
		$this->assert_refused( 'aggr_campaign_not_found', $this->owners->assign( $this->org_id, $this->colleague ) );
		$this->assertSame( 0, $this->campaigns->account_owner( $campaign ) );
	}

	public function test_an_owner_who_left_the_staff_owns_nothing_and_the_review_screen_says_so(): void {
		wp_set_current_user( $this->reviewer );
		$campaign = $this->campaign();
		$this->owners->assign( $campaign, $this->colleague );

		$data = Plugin::instance()->container()->get( Review_Data::class );
		$this->assertSame( 'Casey Colleague', $data->campaign( $campaign )['owner'] ?? null );
		$this->assertContains( 'Casey Colleague', array_column( $data->owners(), 'name' ) );

		( new \WP_User( $this->colleague ) )->set_role( 'subscriber' );

		$this->assertSame( 0, $this->owners->effective_owner( $campaign ) );
		$this->assertSame( '', $data->campaign( $campaign )['owner'] ?? null );
		$this->assertNotContains( $this->colleague, array_column( $data->owners(), 'id' ) );
	}

	public function test_an_advertisers_message_goes_to_the_owner_or_to_every_reviewer_without_one(): void {
		wp_set_current_user( $this->reviewer );
		$campaign = $this->campaign();
		$this->owners->assign( $campaign, $this->colleague );

		$messages = Plugin::instance()->container()->get( Campaign_Messages::class );

		wp_set_current_user( $this->advertiser );
		$this->assertIsInt( $messages->post( $campaign, Campaign_Message_Repository::ADVERTISER, 'New artwork attached.' ) );
		$this->assertSame( array( 'colleague@example.test' ), array_column( $this->mail, 'to' ) );

		$this->mail = array();
		( new \WP_User( $this->colleague ) )->set_role( 'subscriber' );

		$this->assertIsInt( $messages->post( $campaign, Campaign_Message_Repository::ADVERTISER, 'Anyone there?' ) );
		$this->assertContains( 'reviewer@example.test', array_column( $this->mail, 'to' ), 'An owner who left falls back to every reviewer.' );
		$this->assertNotContains( 'colleague@example.test', array_column( $this->mail, 'to' ) );
	}

	public function test_claim_applies_to_waiting_campaigns_and_refuses_the_rest_without_stopping(): void {
		wp_set_current_user( $this->reviewer );
		$waiting = $this->campaign( Post_Statuses::SUBMITTED );
		$draft   = $this->campaign( Post_Statuses::DRAFT );

		$results = $this->bulk->run( Campaign_Bulk_Actions::ACTION_CLAIM, array( $waiting, $draft, $waiting, 999999 ) );

		$this->assertIsArray( $results );
		$this->assertSame(
			array(
				$waiting => Campaign_Bulk_Actions::DONE,
				$draft   => Campaign_Bulk_Actions::REFUSED,
				999999   => Campaign_Bulk_Actions::REFUSED,
			),
			array_column( $results, 'outcome', 'id' ),
			'Each campaign once, in order, with its own outcome.'
		);
		$this->assertSame( 'aggr_bulk_not_applicable', array_column( $results, 'code', 'id' )[ $draft ] );
		$this->assertSame( Post_Statuses::REVIEW, $this->campaigns->status( $waiting ) );
		$this->assertSame( $this->reviewer, $this->campaigns->reviewed_by( $waiting ) );
		$this->assertSame( Post_Statuses::DRAFT, $this->campaigns->status( $draft ), 'A draft was not moved by a claim.' );

		$released = $this->bulk->run( Campaign_Bulk_Actions::ACTION_RELEASE, array( $waiting ) );
		$this->assertIsArray( $released );
		$this->assertSame( Campaign_Bulk_Actions::DONE, $released[0]['outcome'] );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $waiting ) );
		$this->assertSame( 0, $this->campaigns->reviewed_by( $waiting ) );
	}

	public function test_pause_and_resume_only_running_and_paused_campaigns(): void {
		wp_set_current_user( $this->reviewer );
		$live      = $this->campaign( Post_Statuses::LIVE );
		$submitted = $this->campaign( Post_Statuses::SUBMITTED );

		$paused = $this->bulk->run( Campaign_Bulk_Actions::ACTION_PAUSE, array( $live, $submitted ) );
		$this->assertIsArray( $paused );
		$this->assertSame( array( Campaign_Bulk_Actions::DONE, Campaign_Bulk_Actions::REFUSED ), array_column( $paused, 'outcome' ) );
		$this->assertSame( Post_Statuses::PAUSED, $this->campaigns->status( $live ) );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $submitted ) );

		$resumed = $this->bulk->run( Campaign_Bulk_Actions::ACTION_RESUME, array( $live, $submitted ) );
		$this->assertIsArray( $resumed );
		$this->assertSame( array( Campaign_Bulk_Actions::DONE, Campaign_Bulk_Actions::REFUSED ), array_column( $resumed, 'outcome' ) );
		$this->assertNotSame( Post_Statuses::PAUSED, $this->campaigns->status( $live ) );
	}

	public function test_each_campaign_is_authorized_by_its_own_workflow(): void {
		wp_set_current_user( $this->reviewer );
		$allowed = $this->campaign();
		$denied  = $this->campaign();

		$deny = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $denied ): array {
			// WordPress maps the post type's own meta cap to edit_post before this filter runs.
			return in_array( $cap, array( 'edit_post', 'edit_aggr_campaign' ), true ) && (int) ( $args[0] ?? 0 ) === $denied ? array( 'do_not_allow' ) : $caps;
		};
		add_filter( 'map_meta_cap', $deny, 10, 4 );

		$results = $this->bulk->run( Campaign_Bulk_Actions::ACTION_ASSIGN_OWNER, array( $allowed, $denied ), $this->colleague );

		remove_filter( 'map_meta_cap', $deny, 10 );

		$this->assertIsArray( $results );
		$this->assertSame( array( Campaign_Bulk_Actions::DONE, Campaign_Bulk_Actions::REFUSED ), array_column( $results, 'outcome' ) );
		$this->assertSame( 'aggr_forbidden', $results[1]['code'] );
		$this->assertSame( $this->colleague, $this->campaigns->account_owner( $allowed ) );
		$this->assertSame( 0, $this->campaigns->account_owner( $denied ) );
	}

	public function test_one_campaign_failing_does_not_undo_or_stop_the_others(): void {
		wp_set_current_user( $this->reviewer );
		$first  = $this->campaign();
		$broken = $this->campaign();
		$last   = $this->campaign();

		$break = static function ( $check, int $object_id, string $key ) use ( $broken ) {
			if ( $object_id === $broken && Campaign_Repository::META_ACCOUNT_OWNER === $key ) {
				throw new RuntimeException( 'Simulated write failure.' );
			}

			return $check;
		};
		add_filter( 'update_post_metadata', $break, 10, 3 );

		$results = $this->bulk->run( Campaign_Bulk_Actions::ACTION_ASSIGN_OWNER, array( $first, $broken, $last ), $this->colleague );

		remove_filter( 'update_post_metadata', $break, 10 );

		$this->assertIsArray( $results );
		$this->assertSame( array( Campaign_Bulk_Actions::DONE, Campaign_Bulk_Actions::FAILED, Campaign_Bulk_Actions::DONE ), array_column( $results, 'outcome' ) );
		$this->assertSame( $this->colleague, $this->campaigns->account_owner( $first ) );
		$this->assertSame( $this->colleague, $this->campaigns->account_owner( $last ) );

		$events = array_column( ( new Audit_Repository() )->for_object( 'campaign', $broken, $this->org_id ), 'event' );
		$this->assertContains( 'campaign.bulk_failed', $events );
		$this->assertStringNotContainsString( 'Simulated', (string) wp_json_encode( $results ), 'An internal error message reached the response.' );
	}

	public function test_a_request_is_staff_only_named_bounded_and_rate_limited(): void {
		$campaign = $this->campaign();

		wp_set_current_user( $this->advertiser );
		$this->assert_refused( 'aggr_forbidden', $this->bulk->run( Campaign_Bulk_Actions::ACTION_CLAIM, array( $campaign ) ) );

		wp_set_current_user( $this->reviewer );
		$this->assert_refused( 'aggr_bulk_action_unknown', $this->bulk->run( 'approve', array( $campaign ) ) );
		$this->assert_refused( 'aggr_bulk_empty', $this->bulk->run( Campaign_Bulk_Actions::ACTION_CLAIM, array( 0, -3 ) ) );
		$this->assert_refused( 'aggr_bulk_too_many', $this->bulk->run( Campaign_Bulk_Actions::ACTION_CLAIM, range( 1, Campaign_Bulk_Actions::MAX_ITEMS + 1 ) ) );
		$this->assertIsArray( $this->bulk->run( Campaign_Bulk_Actions::ACTION_CLAIM, range( 1, Campaign_Bulk_Actions::MAX_ITEMS ) ), 'Exactly the cap is accepted.' );

		for ( $i = 1; $i < 20; $i++ ) {
			$this->bulk->run( Campaign_Bulk_Actions::ACTION_ASSIGN_OWNER, array( $campaign ), 0 );
		}

		$limited = $this->bulk->run( Campaign_Bulk_Actions::ACTION_ASSIGN_OWNER, array( $campaign ), 0 );
		$this->assertInstanceOf( WP_Error::class, $limited, 'The 21st request in an hour is refused.' );
	}

	public function test_the_route_reports_each_campaign_and_refuses_non_staff(): void {
		$campaign = $this->campaign( Post_Statuses::SUBMITTED );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/review/campaigns/bulk' );
		$request->set_body_params(
			array(
				'action'    => Campaign_Bulk_Actions::ACTION_CLAIM,
				'campaigns' => array( $campaign ),
			)
		);

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 403, rest_get_server()->dispatch( $request )->get_status() );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $campaign ) );

		wp_set_current_user( $this->reviewer );
		$response = rest_get_server()->dispatch( $request );
		$body     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertIsArray( $body );
		$this->assertSame( 1, $body['done'] );
		$this->assertSame( 0, $body['refused'] );
		$this->assertSame( Campaign_Bulk_Actions::DONE, $body['results'][0]['outcome'] );
		$this->assertSame( Post_Statuses::REVIEW, $this->campaigns->status( $campaign ) );
	}

	/**
	 * Asserts a refusal by code.
	 *
	 * @param string $code   Expected code.
	 * @param mixed  $result The result.
	 * @return void
	 */
	private function assert_refused( string $code, mixed $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * A campaign in the test organization.
	 *
	 * @param string $status Status.
	 * @return int
	 */
	private function campaign( string $status = Post_Statuses::SUBMITTED ): int {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => 'Fall guide',
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $this->org_id );

		return $campaign;
	}
}
