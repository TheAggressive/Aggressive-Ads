<?php
/**
 * The advertiser's side of proposals: reading, answering, asking for a quote
 * and the emails each sends.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Menu;
use Aggressive\Ads\Admin\Proposal_Data;
use Aggressive\Ads\Admin\Proposal_Screen;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Notification\Proposal_Mailer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Proposals_View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Proposal_Responses;
use Aggressive\Ads\Workflow\Proposals;
use WP_Error;
use WP_UnitTestCase;

/**
 * Real workflows, repository and mailer against the test database.
 */
final class ProposalResponsesTest extends WP_UnitTestCase {

	/**
	 * Staff workflow.
	 *
	 * @var Proposals
	 */
	private Proposals $staff;

	/**
	 * Advertiser workflow under test.
	 *
	 * @var Proposal_Responses
	 */
	private Proposal_Responses $responses;

	/**
	 * Proposal rows.
	 *
	 * @var Proposal_Repository
	 */
	private Proposal_Repository $rows;

	/**
	 * A reviewer.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * The organization's owner.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * The owner of another organization.
	 *
	 * @var int
	 */
	private int $outsider;

	/**
	 * Buying organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * A 30-day USD package listed at 500.00.
	 *
	 * @var int
	 */
	private int $package_id;

	/**
	 * Emails captured by pre_wp_mail.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $mail = array();

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->reviewer   = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->advertiser = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->outsider   = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );

		$this->org_id = $this->org( 'Proposal Org', $this->advertiser );
		$this->org( 'Other Org', $this->outsider );

		$placement = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $placement, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $placement, Placement_Repository::META_SIZE, '728x90' );

		$this->package_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Leaderboard month',
			)
		);
		add_post_meta( $this->package_id, Package_Repository::META_PLACEMENT_ID, $placement );
		update_post_meta( $this->package_id, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 50000 );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 1 );

		$container       = Plugin::instance()->container();
		$this->staff     = $container->get( Proposals::class );
		$this->responses = $container->get( Proposal_Responses::class );
		$this->rows      = $container->get( Proposal_Repository::class );
		$this->rows->install_table();

		$container->get( Org_Repository::class )->flush_cache();
		$container->get( Ownership::class )->flush_cache();

		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );

		parent::tear_down();
	}

	/**
	 * Records an email instead of sending it.
	 *
	 * @param null|bool            $short Short-circuit value.
	 * @param array<string, mixed> $atts  wp_mail() arguments.
	 * @return bool
	 */
	public function capture_mail( $short, array $atts ): bool {
		unset( $short );
		$this->mail[] = $atts;

		return true;
	}

	public function test_a_member_reads_the_sent_offer_without_staff_only_terms(): void {
		$id = $this->sent_offer( 45000 );

		wp_set_current_user( $this->advertiser );
		$offer = $this->responses->offer( $id );

		$this->assertIsArray( $offer );
		$this->assertSame( Proposal_Rules::SENT, $offer['state'] );
		$this->assertSame( 45000, $offer['total_minor'] );
		$this->assertTrue( $offer['can_answer'] );
		$this->assertArrayNotHasKey( 'list_price_minor', $offer['lines'][0], 'A member never sees the list price a discount was judged against.' );

		foreach ( array( 'owner_id', 'discount_reason', 'discount_approved_by', 'discount_hash', 'sent_by' ) as $staff_only ) {
			$this->assertArrayNotHasKey( $staff_only, $offer );
		}

		$view = Plugin::instance()->container()->get( Proposals_View_Data::class )->offer( $id );
		$this->assertIsArray( $view );
		$this->assertStringNotContainsString( '500.00', (string) wp_json_encode( $view ), 'The portal page carries the agreed price only.' );
		$this->assertSame( 'Leaderboard month', $view['lines'][0]['package'] );
	}

	public function test_accepting_records_the_answer_once(): void {
		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );

		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );
		$this->assertSame( 'aggr_proposal_closed', $this->code( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) ), 'A second accept is refused.' );

		$proposal = $this->rows->find( $id );
		$version  = $this->rows->version( $id, 1 );
		$this->assertIsArray( $proposal );
		$this->assertIsArray( $version );
		$this->assertSame( Proposal_Rules::ACCEPTED, $proposal['state'] );
		$this->assertSame( Proposal_Rules::ACCEPTED, $version['decision'] );
		$this->assertSame( $this->advertiser, $version['decided_by'] );
		$this->assertSame( 1, $this->audits( 'proposal.accepted', $id ) );
	}

	public function test_the_database_records_only_one_answer_under_a_race(): void {
		$id  = $this->sent_offer();
		$now = time();

		$this->assertTrue( $this->rows->decide( $id, 1, $this->hash( $id, 1 ), Proposal_Rules::ACCEPTED, $this->advertiser, '', $now ) );
		$this->assertFalse( $this->rows->decide( $id, 1, $this->hash( $id, 1 ), Proposal_Rules::DECLINED, $this->advertiser, 'no', $now ), 'The losing answer changes nothing.' );
		$this->assertSame( Proposal_Rules::ACCEPTED, $this->rows->find( $id )['state'] ?? '' );

		$other = $this->sent_offer();
		$hash  = $this->hash( $other, 1 );
		$this->assertFalse( $this->rows->decide( $other, 1, $hash, Proposal_Rules::ACCEPTED, $this->advertiser, '', $now + 15 * DAY_IN_SECONDS ), 'A lapsed offer cannot be accepted, even before the sweep.' );
		$this->assertFalse( $this->rows->decide( $other, 1, str_repeat( 'a', 64 ), Proposal_Rules::ACCEPTED, $this->advertiser, '', $now ), 'Only the terms shown can be accepted.' );

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $this->staff->withdraw( $other ) );
		$this->assertFalse( $this->rows->decide( $other, 1, $hash, Proposal_Rules::ACCEPTED, $this->advertiser, '', $now ), 'A withdrawn offer cannot be accepted, whatever reached the database.' );
		$this->assertSame( Proposal_Rules::WITHDRAWN, $this->rows->find( $other )['state'] ?? '' );
	}

	public function test_an_answer_is_refused_for_anything_but_the_open_offer_shown(): void {
		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );

		$this->assertSame( 'aggr_proposal_stale', $this->code( $this->responses->accept( $id, $offer['version'], str_repeat( 'b', 64 ) ) ) );
		$this->assertSame( 'aggr_proposal_stale', $this->code( $this->responses->accept( $id, 2, $offer['terms_token'] ) ) );
		$this->assertSame( 'aggr_proposal_stale', $this->code( $this->responses->accept( $id, $offer['version'], $this->hash( $id, 1 ) ) ), 'The unkeyed terms hash is never an answer.' );

		// Another organization's member, and staff looking on, are told it does not exist.
		wp_set_current_user( $this->outsider );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) ) );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->offer( $id ) ) );
		wp_set_current_user( $this->reviewer );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) ), 'Staff read an offer but never answer it.' );

		// Lapsed but not yet swept.
		$this->expire_now( $id );
		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_proposal_expired', $this->code( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) ) );
		$this->assertSame( Proposal_Rules::EXPIRED, $this->member_offer( $id )['state'] );

		// Withdrawn.
		$withdrawn = $this->sent_offer();
		$shown     = $this->member_offer( $withdrawn );
		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $this->staff->withdraw( $withdrawn ) );
		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_proposal_closed', $this->code( $this->responses->accept( $withdrawn, $shown['version'], $shown['terms_token'] ) ) );
		$this->assertSame( 0, $this->audits( 'proposal.accepted', $withdrawn ) );
	}

	public function test_members_never_receive_the_terms_hash(): void {
		$id    = $this->sent_offer();
		$other = $this->sent_offer();
		$offer = $this->member_offer( $id );
		$hash  = $this->hash( $id, 1 );

		$this->assertArrayNotHasKey( 'terms_hash', $offer );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $offer['terms_token'] );
		$this->assertNotSame( $hash, $offer['terms_token'] );

		wp_set_current_user( $this->advertiser );
		$listed = $this->responses->for_org( $this->org_id );
		$this->assertIsArray( $listed );
		foreach ( $listed as $row ) {
			$this->assertArrayNotHasKey( 'terms_hash', $row );
			$this->assertStringNotContainsString( $hash, (string) wp_json_encode( $row ) );
		}

		// A token answers only the proposal it was issued for.
		$this->assertSame( 'aggr_proposal_stale', $this->code( $this->responses->accept( $other, 1, $offer['terms_token'] ) ) );
		$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $other )['state'] ?? '' );

		// It is keyed with a site secret, so it cannot be computed from the terms.
		$rotate  = static fn ( string $salt, string $scheme ): string => 'aggr_proposal' === $scheme ? 'rotated' : $salt;
		add_filter( 'salt', $rotate, 10, 2 );
		$rekeyed = $this->member_offer( $id )['terms_token'];
		remove_filter( 'salt', $rotate, 10 );
		$this->assertNotSame( $offer['terms_token'], $rekeyed );
	}

	public function test_a_revision_in_progress_closes_the_offer_shown(): void {
		$id    = $this->sent_offer();
		$shown = $this->member_offer( $id );

		wp_set_current_user( $this->reviewer );
		$this->assertIsArray( $this->staff->save( $id, 1, $this->hash( $id, 1 ), array( $this->line( 40000 ) ), '' ) );

		$offer = $this->member_offer( $id );
		$this->assertSame( Proposal_Responses::SHOWN_REVISING, $offer['state'] );
		$this->assertSame( 1, $offer['version'], 'Members keep seeing the version they were sent, never the draft.' );
		$this->assertFalse( $offer['can_answer'] );
		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_proposal_closed', $this->code( $this->responses->accept( $id, $shown['version'], $shown['terms_token'] ) ) );

		$listed = $this->responses->for_org( $this->org_id );
		$this->assertIsArray( $listed );
		$this->assertSame( 1, $listed[0]['version'], 'The list also shows the version sent, not the draft.' );
		$this->assertSame( 50000, $listed[0]['total_minor'] );
	}

	public function test_asking_for_changes_needs_a_message_and_returns_the_offer_to_staff(): void {
		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );

		$this->assertSame( 'aggr_proposal_message_required', $this->code( $this->responses->request_changes( $id, $offer['version'], $offer['terms_token'], "  \n" ) ) );
		$this->assertTrue( $this->responses->request_changes( $id, $offer['version'], $offer['terms_token'], 'Can line 1 start a week later? <b>Thanks</b>' ) );

		$after = $this->member_offer( $id );
		$this->assertSame( Proposal_Rules::CHANGES_REQUESTED, $after['state'] );
		$this->assertSame( 'Can line 1 start a week later? Thanks', $after['decision_note'], 'Stored as plain text.' );

		// Staff revise it into version 2 and send it again; the member answers that.
		wp_set_current_user( $this->reviewer );
		$saved = $this->staff->save( $id, 1, $this->hash( $id, 1 ), array( $this->line( 50000, 17 ) ), '' );
		$this->assertIsArray( $saved );
		$this->assertTrue( $this->staff->send( $id, 2, $saved['terms_hash'], 14 ) );

		$second = $this->member_offer( $id );
		$this->assertSame( 2, $second['version'] );
		wp_set_current_user( $this->advertiser );
		$this->assertTrue( $this->responses->decline( $id, 2, $second['terms_token'], 'Budget moved.' ) );
		$this->assertSame( Proposal_Rules::DECLINED, $this->rows->find( $id )['state'] ?? '' );
		$this->assertSame( 'Budget moved.', $this->rows->version( $id, 2 )['decision_note'] ?? '' );
	}

	public function test_a_member_sees_only_their_organizations_sent_or_requested_proposals(): void {
		$sent = $this->sent_offer();

		wp_set_current_user( $this->reviewer );
		$draft = $this->staff->create( $this->org_id );
		$this->assertIsInt( $draft );

		wp_set_current_user( $this->advertiser );
		$listed = $this->responses->for_org( $this->org_id );
		$this->assertIsArray( $listed );
		$this->assertSame( array( $sent ), array_column( $listed, 'id' ), 'A staff draft is not shown until it is sent.' );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->offer( $draft ) ) );

		wp_set_current_user( $this->outsider );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->responses->for_org( $this->org_id ) ) );
	}

	public function test_a_quote_request_starts_at_list_price_for_the_callers_own_organization(): void {
		wp_set_current_user( $this->advertiser );
		$start = ( new \DateTimeImmutable( 'today +10 days', wp_timezone() ) )->getTimestamp();

		$id = $this->responses->request_quote( $this->package_id, $start, 0, 'Two flights in spring?' );
		$this->assertIsInt( $id );

		$proposal = $this->rows->find( $id );
		$version  = $this->rows->version( $id, 1 );
		$this->assertIsArray( $proposal );
		$this->assertIsArray( $version );
		$this->assertSame( $this->org_id, $proposal['org_id'] );
		$this->assertSame( Proposal_Rules::REQUESTED, $proposal['state'] );
		$this->assertSame( $this->advertiser, $proposal['requested_by'] );
		$this->assertSame( 0, $proposal['owner_id'] );
		$this->assertSame( 'Two flights in spring?', $proposal['request_note'] );
		$this->assertSame( 50000, $version['lines'][0]['price_minor'], 'A request cannot set a price.' );
		$this->assertSame( 0, $version['sent_at_ts'] );
		$this->assertSame( Proposal_Responses::SHOWN_REQUESTED, $this->member_offer( $id )['state'] );
		$this->assertSame( 1, $this->audits( 'proposal.requested', $id ) );

		// Staff pick it up, price it and send it as usual.
		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $this->staff->send( $id, 1, $version['terms_hash'], 7 ) );
		$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $id )['state'] ?? '' );
	}

	public function test_the_first_staff_member_to_save_a_request_owns_it(): void {
		wp_set_current_user( $this->advertiser );
		$start = ( new \DateTimeImmutable( 'today +10 days', wp_timezone() ) )->getTimestamp();
		$id    = $this->responses->request_quote( $this->package_id, $start, 0, '' );
		$this->assertIsInt( $id );

		wp_set_current_user( $this->reviewer );
		$saved = $this->staff->save( $id, 1, $this->hash( $id, 1 ), array( $this->line( 45000 ) ), 'Our offer' );
		$this->assertIsArray( $saved );

		$proposal = $this->rows->find( $id );
		$this->assertIsArray( $proposal );
		$this->assertSame( Proposal_Rules::DRAFT, $proposal['state'] );
		$this->assertSame( $this->reviewer, $proposal['owner_id'] );

		// Someone else saving the draft afterwards does not take it over.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertIsArray( $this->staff->save( $id, 1, $saved['terms_hash'], array( $this->line( 46000 ) ), 'Our offer' ) );
		$this->assertSame( $this->reviewer, $this->rows->find( $id )['owner_id'] ?? 0 );
	}

	public function test_the_list_reads_the_same_number_of_queries_however_many_offers(): void {
		global $wpdb;

		$this->sent_offer();
		$this->sent_offer();

		$count = function () use ( $wpdb ): int {
			$before = $wpdb->num_queries;
			$listed = $this->responses->for_org( $this->org_id );
			$this->assertIsArray( $listed );

			return $wpdb->num_queries - $before;
		};

		// The caller's memberships are read once per request; warm them first.
		$count();
		$two = $count();

		foreach ( range( 1, 4 ) as $unused ) {
			$this->sent_offer();
		}

		$this->assertCount( 6, $this->responses->for_org( $this->org_id ) );
		$this->assertSame( $two, $count(), 'Each offer must not cost its own query.' );
	}

	public function test_a_quote_request_is_refused_without_a_membership_or_a_valid_plan(): void {
		$loner = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		wp_set_current_user( $loner );
		$start = ( new \DateTimeImmutable( 'today +10 days', wp_timezone() ) )->getTimestamp();
		$this->assertSame( 'aggr_forbidden', $this->code( $this->responses->request_quote( $this->package_id, $start, 0, '' ) ) );

		wp_set_current_user( $this->reviewer );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->responses->request_quote( $this->package_id, $start, 0, '' ) ), 'Staff have no organization to ask for.' );

		wp_set_current_user( $this->advertiser );
		$past = ( new \DateTimeImmutable( 'today -3 days', wp_timezone() ) )->getTimestamp();
		$this->assertSame( 'aggr_inventory_window_invalid', $this->code( $this->responses->request_quote( $this->package_id, $past, 0, '' ) ) );
		$this->assertSame( array(), $this->responses->for_org( $this->org_id ), 'A refused request leaves nothing behind.' );
	}

	public function test_quote_requests_share_the_campaign_request_budget(): void {
		wp_set_current_user( $this->advertiser );
		$start = ( new \DateTimeImmutable( 'today +10 days', wp_timezone() ) )->getTimestamp();

		for ( $i = 0; $i < 20; $i++ ) {
			$this->assertIsInt( $this->responses->request_quote( $this->package_id, $start, 0, '' ) );
		}

		$this->assertSame( 'aggr_rate_limited', $this->code( $this->responses->request_quote( $this->package_id, $start, 0, '' ) ) );
	}

	public function test_emails_carry_links_and_reach_the_right_people(): void {
		$id = $this->sent_offer( 45000 );

		$to_members = $this->mail_to( $this->advertiser );
		$this->assertCount( 1, $to_members, 'Sending tells the organization.' );
		$this->assertStringContainsString( '/proposals/' . $id, (string) $to_members[0]['message'] );
		$this->assertStringNotContainsString( '450.00', (string) $to_members[0]['message'], 'Emails carry a link, never the terms.' );

		$this->mail = array();
		$offer      = $this->member_offer( $id );
		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );

		$to_owner = $this->mail_to( $this->reviewer );
		$this->assertCount( 1, $to_owner, 'The answer goes to the proposal owner.' );
		$this->assertStringContainsString( 'accepted proposal #' . $id, (string) $to_owner[0]['subject'] );
		$this->assertSame( array(), $this->mail_to( $this->advertiser ), 'The member who answered is not emailed about it.' );

		$this->mail = array();
		$start      = ( new \DateTimeImmutable( 'today +10 days', wp_timezone() ) )->getTimestamp();
		$this->assertIsInt( $this->responses->request_quote( $this->package_id, $start, 0, 'Spring' ) );
		$this->assertCount( 1, $this->mail_to( $this->reviewer ), 'A quote request reaches the reviewers.' );
		$this->assertStringNotContainsString( 'Spring', (string) $this->mail_to( $this->reviewer )[0]['message'] );
	}

	public function test_a_failed_email_never_changes_a_proposal(): void {
		// Every message fails to send, after capture_mail has seen it.
		$fail = static fn (): bool => false;
		add_filter( 'pre_wp_mail', $fail, 20 );

		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );
		$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $id )['state'] ?? '', 'Sending held back by its email.' );

		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );
		$this->assertSame( Proposal_Rules::ACCEPTED, $this->rows->find( $id )['state'] ?? '' );
		$this->assertNotEmpty( $this->mail, 'The emails were attempted.' );

		remove_filter( 'pre_wp_mail', $fail, 20 );
	}

	public function test_the_insertion_order_exists_only_once_accepted_and_only_for_its_parties(): void {
		$id    = $this->sent_offer( 45000 );
		$offer = $this->member_offer( $id );

		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->insertion_order( $id ) ), 'An open offer has no insertion order.' );

		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );

		$order = $this->responses->insertion_order( $id );
		$this->assertIsArray( $order );
		$this->assertSame( 45000, $order['total_minor'] );
		$this->assertSame( $this->advertiser, $order['decided_by'] );
		$this->assertSame( array( 'package_id', 'price_minor', 'start_ts', 'end_ts', 'goal_type', 'goal_amount' ), array_keys( $order['lines'][0] ) );

		$json = (string) wp_json_encode( $order );
		$this->assertStringNotContainsString( 'Launch rate', $json, 'The discount reason stays with staff.' );
		$this->assertStringNotContainsString( '50000', $json, 'The list price stays with staff.' );

		wp_set_current_user( $this->reviewer );
		$this->assertIsArray( $this->responses->insertion_order( $id ), 'Staff read it too.' );

		wp_set_current_user( $this->outsider );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->insertion_order( $id ) ), 'Another organization sees nothing.' );
		$this->assertNull( Plugin::instance()->container()->get( Proposals_View_Data::class )->insertion_order( $id ) );

		wp_set_current_user( $this->advertiser );
		$view = Plugin::instance()->container()->get( Proposals_View_Data::class )->insertion_order( $id );
		$this->assertIsArray( $view );
		$this->assertSame( $id, $view['number'] );
		$this->assertSame( 'Proposal Org', $view['organization'] );
		$this->assertSame( (string) get_userdata( $this->advertiser )->display_name, $view['accepted_by'] );
		$this->assertSame( 'Leaderboard month', $view['lines'][0]['package'] );
		$this->assertStringContainsString( '450.00', $view['total'] );
	}

	public function test_an_answer_with_failed_evidence_write_can_be_retried(): void {
		global $wpdb;

		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );

		$versions = $this->rows->versions_table();
		$fail     = static fn ( string $query ): string => str_contains( $query, $versions ) && str_contains( $query, 'SET' ) && str_contains( $query, 'decided_by =' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors( true );

		try {
			$this->assertWPError( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $fail );
		}

		$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $id )['state'] ?? '' );
		$this->assertSame( '', $this->rows->version( $id, 1 )['decision'] ?? 'missing' );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->insertion_order( $id ) ) );
		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );
		$this->assertIsArray( $this->responses->insertion_order( $id ) );
	}

	public function test_suspended_organization_cannot_accept_an_offer(): void {
		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );
		$this->assertTrue( ( new Org_Repository() )->set_state( $this->org_id, Org_Repository::STATE_SUSPENDED ) );
		$this->assertWPError( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );
		$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $id )['state'] );
	}

	public function test_access_withdrawn_just_before_the_decision_is_written_refuses_it(): void {
		$withdraw = array(
			'organization suspended' => fn (): bool => ( new Org_Repository() )->set_state( $this->org_id, Org_Repository::STATE_SUSPENDED ),
			'membership revoked'     => fn (): bool => delete_post_meta( $this->org_id, Org_Repository::META_OWNER_USER ),
		);

		foreach ( $withdraw as $label => $change ) {
			$id    = $this->sent_offer();
			$offer = $this->member_offer( $id );
			$fired = false;
			$table = $this->rows->proposals_table();

			// Another request withdraws access after every read-time check and before the guarded write.
			$race = static function ( string $query ) use ( &$fired, $change, $table ): string {
				if ( ! $fired && str_starts_with( ltrim( $query ), 'UPDATE' ) && str_contains( $query, $table ) && str_contains( $query, 'EXISTS' ) ) {
					$fired = true;
					$change();
				}

				return $query;
			};

			wp_set_current_user( $this->advertiser );
			add_filter( 'query', $race );

			try {
				$result = $this->responses->accept( $id, $offer['version'], $offer['terms_token'] );
			} finally {
				remove_filter( 'query', $race );
			}

			$this->assertTrue( $fired, $label . ': the decision was never written.' );
			$this->assertWPError( $result, $label );
			$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $id )['state'], $label );
			$this->assertSame( 0, $this->rows->version( $id, $offer['version'] )['decided_at_ts'], $label );

			( new Org_Repository() )->set_state( $this->org_id, Org_Repository::STATE_ACTIVE );
			update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );
			Plugin::instance()->container()->get( Ownership::class )->flush_cache();
		}
	}

	public function test_a_declined_offer_has_no_insertion_order(): void {
		$id    = $this->sent_offer();
		$offer = $this->member_offer( $id );

		$this->assertTrue( $this->responses->decline( $id, $offer['version'], $offer['terms_token'], '' ) );
		$this->assertSame( 'aggr_proposal_not_found', $this->code( $this->responses->insertion_order( $id ) ) );
	}

	public function test_the_staff_list_shows_each_proposal_at_its_current_version(): void {
		$sent  = $this->sent_offer();
		$draft = $this->staff_draft();

		wp_set_current_user( $this->reviewer );
		$data = Plugin::instance()->container()->get( Proposal_Data::class );
		$view = $data->view( '', 1 );
		$this->assertIsArray( $view );
		$this->assertSame( 2, $view['total'] );
		$this->assertSame( Proposal_Data::PER_PAGE, $view['perPage'] );

		$rows = array_column( $view['rows'], null, 'id' );
		$this->assertSame( 'Proposal Org', $rows[ $sent ]['organization'] );
		$this->assertSame( Proposal_Rules::SENT, $rows[ $sent ]['state'] );
		$this->assertStringContainsString( '500.00', $rows[ $sent ]['total'] );
		$this->assertSame( 1, $rows[ $sent ]['lines'] );
		$this->assertSame( (string) get_userdata( $this->reviewer )->display_name, $rows[ $sent ]['owner'] );
		$this->assertSame( Proposal_Rules::DRAFT, $rows[ $draft ]['state'] );
		$this->assertSame( '', $rows[ $draft ]['total'], 'A draft with no lines has no total yet.' );

		$filtered = $data->view( Proposal_Rules::DRAFT, 1 );
		$this->assertIsArray( $filtered );
		$this->assertSame( array( $draft ), array_column( $filtered['rows'], 'id' ) );

		$this->assertContains( 'Proposal Org', array_column( $data->organizations(), 'name' ) );
		$this->assertSame(
			array(
				'id'         => $this->package_id,
				'name'       => 'Leaderboard month',
				'priceMinor' => 50000,
				'currency'   => 'USD',
				'days'       => 30,
			),
			$data->packages()[0]
		);

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_forbidden', $this->code( $data->view( '', 1 ) ), 'Advertisers never see the staff list.' );
	}

	public function test_the_staff_screen_costs_the_same_queries_however_many_organizations(): void {
		global $wpdb;

		$this->sent_offer();
		wp_set_current_user( $this->reviewer );
		$data = Plugin::instance()->container()->get( Proposal_Data::class );

		// Each measured from a cold cache, apart: what a page load pays, and
		// so the list's loading cannot hide the option lists' own reads.
		$cold    = static function ( callable $read ) use ( $wpdb ): int {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$read();

			return $wpdb->num_queries - $before;
		};
		$list    = fn (): int => $cold( fn () => $this->assertIsArray( $data->view( '', 1 ) ) );
		$options = fn (): int => $cold(
			static function () use ( $data ): void {
				$data->organizations();
				$data->packages();
			}
		);

		$list_few    = $list();
		$options_few = $options();

		foreach ( range( 1, 5 ) as $n ) {
			$org = $this->org( "Bulk Org {$n}", self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
			$this->assertIsInt( $this->staff->create( $org ) );
			$this->org( "Quiet Org {$n}", self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );
			$this->package( "Extra package {$n}" );
		}

		$this->assertCount( 6, (array) ( $data->view( '', 1 )['rows'] ?? array() ) );
		$this->assertCount( 12, $data->organizations() );
		$this->assertCount( 6, $data->packages() );
		$this->assertSame( $list_few, $list(), 'Each row must not cost its own query.' );
		$this->assertSame( $options_few, $options(), 'Each organization or package must not cost its own query.' );
	}

	public function test_the_rest_list_and_detail_carry_what_the_screen_draws(): void {
		$id = $this->sent_offer();
		wp_set_current_user( $this->reviewer );

		$list = rest_do_request( new \WP_REST_Request( 'GET', '/aggr/v1/proposals' ) );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( array( 'rows', 'total', 'page', 'perPage' ), array_keys( $list->get_data() ) );
		$this->assertSame( $id, $list->get_data()['rows'][0]['id'] );

		$detail = rest_do_request( new \WP_REST_Request( 'GET', "/aggr/v1/proposals/{$id}" ) );
		$this->assertSame( 200, $detail->get_status() );
		$line = $detail->get_data()['version']['lines'][0];
		$this->assertSame( '', $line['campaign_url'], 'Not accepted, so no campaign.' );
		$this->assertSame( '', $line['conversion_error'] );

		$retry = rest_do_request( new \WP_REST_Request( 'POST', "/aggr/v1/proposals/{$id}/convert" ) );
		$this->assertSame( 409, $retry->get_status(), 'Only an accepted offer converts.' );

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', '/aggr/v1/proposals' ) )->get_status() );
		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'POST', "/aggr/v1/proposals/{$id}/convert" ) )->get_status() );
	}

	public function test_staff_print_the_insertion_order_only_for_an_accepted_offer(): void {
		$id     = $this->sent_offer( 45000 );
		$screen = Plugin::instance()->container()->get( Proposal_Screen::class );

		wp_set_current_user( $this->reviewer );
		$_GET['insertion_order'] = (string) $id;

		try {
			$screen->render();
			$this->fail( 'An open offer has no insertion order to print.' );
		} catch ( \WPDieException $e ) {
			$this->assertStringContainsString( 'no insertion order', $e->getMessage() );
		}

		$offer = $this->member_offer( $id );
		wp_set_current_user( $this->advertiser );
		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );

		wp_set_current_user( $this->reviewer );
		ob_start();
		$screen->render();
		$html = (string) ob_get_clean();
		unset( $_GET['insertion_order'] );

		$this->assertStringContainsString( sprintf( 'Insertion order #%d', $id ), $html );
		$this->assertStringContainsString( 'Leaderboard month', $html );
		$this->assertStringContainsString( '450.00', $html );
		$this->assertStringNotContainsString( 'Launch rate', $html, 'The discount reason is not on the order.' );
		$this->assertStringContainsString( 'page=aggr-proposals&#038;proposal=' . $id, $html, 'It links back to the proposal.' );
	}

	public function test_the_proposals_screen_is_listed_for_reviewers_only(): void {
		$listed = static function (): bool {
			global $submenu;

			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh sidebar per check.
			Plugin::instance()->container()->get( Proposal_Screen::class )->register_menu();

			return in_array( Proposal_Screen::MENU_SLUG, array_column( (array) ( $submenu[ Menu::PARENT_SLUG ] ?? array() ), 2 ), true );
		};

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $listed() );
		$this->assertSame( Proposal_Mailer::STAFF_PAGE, Proposal_Screen::MENU_SLUG, 'The staff emails link here.' );

		wp_set_current_user( $this->advertiser );
		$this->assertFalse( $listed() );
	}

	/**
	 * Another active 30-day USD package.
	 *
	 * @param string $title Name.
	 * @return int
	 */
	private function package( string $title ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		update_post_meta( $id, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $id, Package_Repository::META_PRICE_CENTS, 10000 );
		update_post_meta( $id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $id, Package_Repository::META_IS_ACTIVE, 1 );

		return $id;
	}

	/**
	 * A proposal the reviewer started and has not filled in.
	 *
	 * @return int
	 */
	private function staff_draft(): int {
		wp_set_current_user( $this->reviewer );
		$id = $this->staff->create( $this->org_id );
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * An organization fixture.
	 *
	 * @param string $title Name.
	 * @param int    $owner Owning user.
	 * @return int
	 */
	private function org( string $title, int $owner ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => $title,
			)
		);
		update_post_meta( $id, Org_Repository::META_OWNER_USER, $owner );

		return $id;
	}

	/**
	 * A one-line offer sent by the reviewer at the given price, approved by an
	 * administrator when below list. Leaves the advertiser signed in.
	 *
	 * @param int $price Agreed price.
	 * @return int Proposal id.
	 */
	private function sent_offer( int $price = 50000 ): int {
		wp_set_current_user( $this->reviewer );

		$id = $this->staff->create( $this->org_id );
		$this->assertIsInt( $id );
		$saved = $this->staff->save( $id, 1, $this->hash( $id, 1 ), array( $this->line( $price ) ), 'Spring offer' );
		$this->assertIsArray( $saved );

		if ( $price < 50000 ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$this->assertTrue( $this->staff->approve_discount( $id, 1, $saved['terms_hash'], 'Launch rate' ) );
			wp_set_current_user( $this->reviewer );
		}

		$this->assertTrue( $this->staff->send( $id, 1, $saved['terms_hash'], 14 ) );
		wp_set_current_user( $this->advertiser );

		return $id;
	}

	/**
	 * One line on the package, starting at a site-local midnight in the future.
	 *
	 * @param int $price Agreed price.
	 * @param int $days  Days from today.
	 * @return array<string, int|string>
	 */
	private function line( int $price, int $days = 10 ): array {
		return array(
			'package_id'  => $this->package_id,
			'start_ts'    => ( new \DateTimeImmutable( "today +{$days} days", wp_timezone() ) )->getTimestamp(),
			'end_ts'      => 0,
			'price_minor' => $price,
			'goal_type'   => '',
			'goal_amount' => 0,
		);
	}

	/**
	 * The offer as the advertiser sees it, failing the test if refused.
	 *
	 * @param int $id Proposal.
	 * @return array<string, mixed>
	 */
	private function offer_or_fail( int $id ): array {
		$offer = $this->responses->offer( $id );
		$this->assertIsArray( $offer );

		return $offer;
	}

	/**
	 * The offer as the advertiser sees it.
	 *
	 * @param int $id Proposal.
	 * @return array<string, mixed>
	 */
	private function member_offer( int $id ): array {
		$previous = get_current_user_id();
		wp_set_current_user( $this->advertiser );
		$offer = $this->offer_or_fail( $id );
		wp_set_current_user( $previous );

		return $offer;
	}

	/** One version's terms hash. */
	private function hash( int $id, int $version ): string {
		$row = $this->rows->version( $id, $version );
		$this->assertIsArray( $row );

		return $row['terms_hash'];
	}

	/** Moves an offer's expiry into the past without the sweep running. */
	private function expire_now( int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture: the offer lapsed a minute ago.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at_ts = %d WHERE proposal_id = %d', $this->rows->versions_table(), time() - 60, $id ) );
	}

	/**
	 * Captured emails to one user.
	 *
	 * @param int $user_id User.
	 * @return list<array<string, mixed>>
	 */
	private function mail_to( int $user_id ): array {
		$email = (string) get_userdata( $user_id )->user_email;

		return array_values( array_filter( $this->mail, static fn ( array $mail ): bool => $email === $mail['to'] ) );
	}

	/** Audit rows of one event for one proposal. */
	private function audits( string $event, int $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}aggr_audit_log WHERE event = %s AND object_type = 'proposal' AND object_id = %d", $event, $id ) );
	}

	/**
	 * The error code of a result, or '' when it succeeded.
	 *
	 * @param mixed $result Result.
	 * @return string
	 */
	private function code( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}
}
