<?php
/**
 * The campaign message log: who may write, who may read, and what leaves the site.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Campaign_Notes_Carrier;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Migration_Map;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Notification\Message_Mailer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Messages;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use RuntimeException;
use WP_Error;
use WP_UnitTestCase;

/**
 * See docs/platform-p20-publisher-workflow.md.
 */
final class CampaignMessagesTest extends WP_UnitTestCase {
	use MessageFixtures;

	/**
	 * The message workflow.
	 *
	 * @var Campaign_Messages
	 */
	private Campaign_Messages $workflow;

	/**
	 * The message store.
	 *
	 * @var Campaign_Message_Repository
	 */
	private Campaign_Message_Repository $messages;

	/**
	 * A reviewer.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * A member of the campaign's organization.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * A member of another organization.
	 *
	 * @var int
	 */
	private int $stranger;

	/**
	 * The campaign's organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Another organization.
	 *
	 * @var int
	 */
	private int $other_org;

	/**
	 * The campaign under test.
	 *
	 * @var int
	 */
	private int $campaign;

	/**
	 * Every wp_mail call.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $mail = array();

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->messages = Plugin::instance()->container()->get( Campaign_Message_Repository::class );
		$this->workflow = Plugin::instance()->container()->get( Campaign_Messages::class );

		$this->reviewer   = self::factory()->user->create(
			array(
				'role'       => Roles::REVIEWER,
				'user_email' => 'reviewer@example.test',
			)
		);
		$this->advertiser = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_email' => 'advertiser@example.test',
			)
		);
		$this->stranger   = self::factory()->user->create(
			array(
				'role'       => Roles::ADVERTISER,
				'user_email' => 'stranger@example.test',
			)
		);
		$this->org_id     = $this->org( 'Bright Angle Media', $this->advertiser );
		$this->other_org  = $this->org( 'Someone Else', $this->stranger );
		$this->campaign   = $this->campaign_in( $this->org_id );

		Plugin::instance()->container()->get( Ownership::class )->flush_cache();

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

	public function test_the_table_has_the_declared_shape(): void {
		global $wpdb;

		$table = $this->messages->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion.
		$live    = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$columns = Publisher_Schema::messages_columns();

		sort( $live );
		sort( $columns );

		$this->assertSame( $columns, $live );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion; the origin key is the idempotency guard.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );

		$this->assertSame( Publisher_Schema::messages_index_names(), array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ) );
	}

	public function test_staff_write_either_kind_and_an_advertiser_only_what_staff_and_they_both_see(): void {
		wp_set_current_user( $this->reviewer );

		$this->assertIsInt( $this->workflow->post( $this->campaign, Campaign_Message_Repository::INTERNAL, 'Slow payer.' ) );
		$this->assertIsInt( $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Your artwork is in.' ) );

		wp_set_current_user( $this->advertiser );

		$this->assertIsInt( $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Thanks!' ) );
		$this->assert_refused( 'aggr_forbidden', $this->workflow->post( $this->campaign, Campaign_Message_Repository::INTERNAL, 'Let me in.' ) );

		$rows = $this->messages->for_staff( $this->campaign )['items'];

		$this->assertSame( array( 'Slow payer.', 'Your artwork is in.', 'Thanks!' ), array_column( $rows, 'body' ) );
		$this->assertSame( array( 'staff', 'staff', 'advertiser' ), array_column( $rows, 'author_kind' ) );
	}

	public function test_another_organization_cannot_write_or_read(): void {
		wp_set_current_user( $this->reviewer );
		$this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'For Bright Angle only.' );

		wp_set_current_user( $this->stranger );

		$this->assert_refused( 'aggr_forbidden', $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Hello?' ) );
		$this->assertSame( array(), $this->messages->for_advertiser( $this->campaign, $this->other_org )['items'], 'The query, not the caller, keeps another tenant out.' );
	}

	public function test_an_advertiser_never_reads_an_internal_message(): void {
		wp_set_current_user( $this->reviewer );
		$this->workflow->post( $this->campaign, Campaign_Message_Repository::INTERNAL, 'Do not take bookings from them again.' );
		$this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Looks good.' );

		$this->assertSame( array( 'Looks good.' ), array_column( $this->messages->for_advertiser( $this->campaign, $this->org_id )['items'], 'body' ) );

		wp_set_current_user( $this->advertiser );

		$view = Plugin::instance()->container()->get( View_Data::class )->campaign( $this->campaign );

		$this->assertIsArray( $view );
		$this->assertSame( array( 'Looks good.' ), array_column( $view['messages']['items'], 'body' ) );
		$this->assertSame( 'Review team', $view['messages']['items'][0]['author'], 'A staff member is named as the team, not by name.' );

		$aggr_campaign = $view;

		ob_start();
		require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-messages.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Looks good.', $html );
		$this->assertStringNotContainsString( 'Do not take bookings', $html );
	}

	public function test_an_internal_message_is_never_emailed(): void {
		wp_set_current_user( $this->reviewer );

		$this->workflow->post( $this->campaign, Campaign_Message_Repository::INTERNAL, 'Third time this agency has done this.' );

		$this->assertSame( array(), $this->mail );
	}

	public function test_a_staff_message_is_emailed_to_the_organization_and_an_advertisers_to_staff(): void {
		wp_set_current_user( $this->reviewer );
		$this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Please resend the 300x250.' );

		$this->assertSame( array( 'advertiser@example.test' ), array_column( $this->mail, 'to' ) );
		$this->assertStringContainsString( 'Please resend the 300x250.', (string) $this->mail[0]['message'] );

		$this->mail = array();

		wp_set_current_user( $this->advertiser );
		$this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Sent it.' );

		$this->assertContains( 'reviewer@example.test', array_column( $this->mail, 'to' ) );
		$this->assertNotContains( 'advertiser@example.test', array_column( $this->mail, 'to' ), 'The author is not sent their own message.' );
		$this->assertNotContains( 'stranger@example.test', array_column( $this->mail, 'to' ) );
	}

	public function test_a_message_removed_before_its_retry_is_not_emailed(): void {
		wp_set_current_user( $this->reviewer );

		$fail    = static fn (): bool => false;
		add_filter( 'pre_wp_mail', $fail, 20 );
		$removed = $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Your card ends 4242.' );
		$kept    = $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, 'Please resend the 300x250.' );
		remove_filter( 'pre_wp_mail', $fail, 20 );

		$this->assertIsInt( $removed );
		$this->assertIsInt( $kept );
		$this->assertTrue( $this->workflow->redact( $this->campaign, $removed, 'A card number.' ) );

		$this->mail = array();
		do_action( Message_Mailer::RETRY_HOOK, $removed, 1 );
		do_action( Message_Mailer::RETRY_HOOK, $kept, 1 );

		$sent = implode( "\n", array_map( 'strval', array_column( $this->mail, 'message' ) ) );

		$this->assertStringContainsString( 'Please resend the 300x250.', $sent, 'A retry delivers a message whose first send failed.' );
		$this->assertStringNotContainsString( '4242', $sent, 'A message removed before its retry was emailed.' );
		$this->assertCount( 1, $this->mail, 'A message removed before its retry was still emailed, even blank.' );
	}

	public function test_sending_back_records_feedback_the_advertiser_reads(): void {
		wp_set_current_user( $this->reviewer );

		$campaign = $this->campaign_in( $this->org_id, Post_Statuses::REVIEW );
		$machine  = Plugin::instance()->container()->get( Campaign_State_Machine::class );

		$this->assertTrue( $machine->apply( $campaign, Post_Statuses::CHANGES, array( 'review_notes' => 'The leaderboard must be 728x90.' ) ) );

		$this->assertSame( 'The leaderboard must be 728x90.', $this->messages->latest_feedback( $campaign ) );

		$row = $this->messages->for_advertiser( $campaign, $this->org_id )['items'][0];

		$this->assertSame( Campaign_Message_Repository::KIND_FEEDBACK, $row['kind'] );
		$this->assertSame( $this->reviewer, $row['author_id'] );
	}

	public function test_redaction_blanks_once_keeps_the_row_and_audits_without_the_text(): void {
		wp_set_current_user( $this->reviewer );

		$feedback = $this->leave_feedback( $this->campaign, 'Call me on 555-0100.' );

		$this->assertTrue( $this->workflow->redact( $this->campaign, $feedback, 'A phone number.' ) );
		$this->assert_refused( 'aggr_message_already_redacted', $this->workflow->redact( $this->campaign, $feedback, 'Again.' ) );

		$row = $this->messages->find( $feedback );

		$this->assertNotNull( $row );
		$this->assertTrue( $row['redacted'] );
		$this->assertSame( '', $row['body'] );
		$this->assertSame( '', $this->messages->latest_feedback( $this->campaign ), 'Removed feedback is not shown as the current feedback.' );

		$events = ( new Audit_Repository() )->for_object( 'campaign', $this->campaign, $this->org_id );
		$audit  = (string) wp_json_encode( $events );

		$this->assertSame( 'message.redacted', $events[0]['event'] );
		$this->assertStringNotContainsString( '555-0100', $audit, 'The removed text was copied into the audit log.' );
	}

	public function test_only_staff_redact_and_only_on_the_messages_own_campaign(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->leave_internal_note( $this->campaign, 'Internal.' );
		$other = $this->campaign_in( $this->org_id );

		$this->assert_refused( 'aggr_message_not_found', $this->workflow->redact( $other, $id, 'Wrong campaign.' ) );
		$this->assert_refused( 'aggr_redaction_reason_required', $this->workflow->redact( $this->campaign, $id, '   ' ) );

		wp_set_current_user( $this->advertiser );

		$this->assert_refused( 'aggr_forbidden', $this->workflow->redact( $this->campaign, $id, 'Mine now.' ) );
		$this->assertFalse( (bool) $this->messages->find( $id )['redacted'] );
	}

	public function test_bodies_are_required_and_bounded(): void {
		wp_set_current_user( $this->advertiser );

		$this->assert_refused( 'aggr_message_required', $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, "  \n " ) );
		$this->assert_refused( 'aggr_message_long', $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, str_repeat( 'é', Campaign_Message_Repository::MAX_BODY + 1 ) ) );
		$this->assertIsInt( $this->workflow->post( $this->campaign, Campaign_Message_Repository::ADVERTISER, str_repeat( 'é', Campaign_Message_Repository::MAX_BODY ) ) );
	}

	public function test_a_deleted_campaign_takes_its_messages(): void {
		$this->leave_internal_note( $this->campaign, 'Gone with it.' );

		wp_delete_post( $this->campaign, true );

		$this->assertSame( array(), $this->messages->for_staff( $this->campaign )['items'] );
	}

	public function test_the_notes_fields_are_carried_once_and_then_removed(): void {
		$sent_back = $this->campaign_in( $this->org_id, Post_Statuses::CHANGES );

		update_post_meta( $sent_back, Campaign_Notes_Carrier::META_REVIEW, 'Resize the leaderboard.' );
		update_post_meta( $sent_back, Campaign_Notes_Carrier::META_INTERNAL, 'Agency is slow to pay.' );
		update_post_meta( $this->campaign, Campaign_Notes_Carrier::META_INTERNAL, '' );

		$carrier = new Campaign_Notes_Carrier( $this->messages, Plugin::instance()->container()->get( Campaign_Repository::class ) );

		$this->assertSame( 2, $carrier->run() );
		$this->assertSame( 0, $carrier->run(), 'A second run found something left to carry.' );

		$this->assertSame( 'Resize the leaderboard.', $this->messages->latest_feedback( $sent_back ) );
		$this->assertSame( array( 'Agency is slow to pay.' ), $this->internal_notes_of( $sent_back ) );
		$this->assertSame( array( 'Resize the leaderboard.' ), array_column( $this->messages->for_advertiser( $sent_back, $this->org_id )['items'], 'body' ), 'The internal note became visible to the advertiser.' );

		foreach ( array( $sent_back, $this->campaign ) as $campaign ) {
			$this->assertSame( '', get_post_meta( $campaign, Campaign_Notes_Carrier::META_REVIEW, true ) );
			$this->assertFalse( metadata_exists( 'post', $campaign, Campaign_Notes_Carrier::META_INTERNAL ) );
		}
	}

	public function test_a_note_already_carried_is_not_carried_twice(): void {
		update_post_meta( $this->campaign, Campaign_Notes_Carrier::META_INTERNAL, 'Carried before an interruption.' );

		// The step stopped after writing the message and before deleting the meta.
		$this->messages->insert(
			array(
				'campaign_id' => $this->campaign,
				'org_id'      => $this->org_id,
				'visibility'  => Campaign_Message_Repository::INTERNAL,
				'author_id'   => 0,
				'author_kind' => Campaign_Message_Repository::AUTHOR_SYSTEM,
				'body'        => 'Carried before an interruption.',
				'origin'      => 'notes:internal:' . $this->campaign,
			)
		);

		( new Campaign_Notes_Carrier( $this->messages, Plugin::instance()->container()->get( Campaign_Repository::class ) ) )->run();

		$this->assertSame( array( 'Carried before an interruption.' ), $this->internal_notes_of( $this->campaign ) );
		$this->assertFalse( metadata_exists( 'post', $this->campaign, Campaign_Notes_Carrier::META_INTERNAL ) );
	}

	public function test_a_note_that_cannot_be_stored_is_kept_and_the_step_fails(): void {
		update_post_meta( $this->campaign, Campaign_Notes_Carrier::META_INTERNAL, 'Must survive a failed write.' );

		$fail = static function ( string $query ): string {
			return str_contains( $query, Campaign_Message_Repository::TABLE ) && str_starts_with( ltrim( $query ), 'INSERT' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		};

		add_filter( 'query', $fail );

		try {
			( new Campaign_Notes_Carrier( $this->messages, Plugin::instance()->container()->get( Campaign_Repository::class ) ) )->run();
			$this->fail( 'The step reported success without storing the note.' );
		} catch ( RuntimeException ) {
			$this->assertSame( 'Must survive a failed write.', get_post_meta( $this->campaign, Campaign_Notes_Carrier::META_INTERNAL, true ) );
		} finally {
			remove_filter( 'query', $fail );
		}
	}

	public function test_step_47_installs_the_table_and_carries_the_notes(): void {
		$this->assertArrayHasKey( 47, Migration_Map::steps( Plugin::instance()->container() ) );

		update_post_meta( $this->campaign, Campaign_Notes_Carrier::META_REVIEW, 'From before the upgrade.' );

		Migration_Map::steps( Plugin::instance()->container() )[47]();

		$this->assertSame( 'From before the upgrade.', $this->messages->latest_feedback( $this->campaign ) );
	}

	/**
	 * Asserts a refusal with a code.
	 *
	 * @param string    $code   Expected code.
	 * @param mixed     $result The result.
	 * @return void
	 */
	private function assert_refused( string $code, mixed $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * An organization with an owner.
	 *
	 * @param string $name  Name.
	 * @param int    $owner Owner user.
	 * @return int
	 */
	private function org( string $name, int $owner ): int {
		$org = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);

		update_post_meta( $org, Org_Repository::META_OWNER_USER, $owner );

		return $org;
	}

	/**
	 * A campaign in an organization.
	 *
	 * @param int    $org_id Organization.
	 * @param string $status Status.
	 * @return int
	 */
	private function campaign_in( int $org_id, string $status = Post_Statuses::LIVE ): int {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => 'Fall guide',
			)
		);

		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $org_id );

		return $campaign;
	}
}
