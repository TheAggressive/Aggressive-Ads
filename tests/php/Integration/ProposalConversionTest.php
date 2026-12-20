<?php
/**
 * Accepting a proposal: each line becomes a locked campaign draft.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Transition_Table;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Copier;
use Aggressive\Ads\Workflow\Campaign_Editor;
use Aggressive\Ads\Workflow\Campaign_Codes;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Line_Item_Editor;
use Aggressive\Ads\Workflow\Live_Package_Change;
use Aggressive\Ads\Workflow\Proposal_Conversion;
use Aggressive\Ads\Workflow\Proposal_Responses;
use Aggressive\Ads\Workflow\Proposal_Terms;
use Aggressive\Ads\Workflow\Proposals;
use Aggressive\Ads\Workflow\Transition_Guards;
use WP_Error;
use WP_UnitTestCase;

/**
 * Real workflows and repositories against the test database.
 */
final class ProposalConversionTest extends WP_UnitTestCase {

	/** List price of the package: 500.00. */
	private const LIST_PRICE = 50000;

	/** The agreed, discounted price: 450.00. */
	private const AGREED = 45000;

	/**
	 * Staff workflow.
	 *
	 * @var Proposals
	 */
	private Proposals $staff;

	/**
	 * Advertiser workflow.
	 *
	 * @var Proposal_Responses
	 */
	private Proposal_Responses $responses;

	/**
	 * Workflow under test.
	 *
	 * @var Proposal_Conversion
	 */
	private Proposal_Conversion $conversion;

	/**
	 * Proposal rows.
	 *
	 * @var Proposal_Repository
	 */
	private Proposal_Repository $rows;

	/**
	 * Campaign rows.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * The reviewer who sends, and so owns, every proposal.
	 *
	 * @var int
	 */
	private int $reviewer;

	/**
	 * The organization's owner, who accepts.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * Buying organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * The package's one placement.
	 *
	 * @var int
	 */
	private int $placement;

	/**
	 * A 30-day USD package listed at 500.00.
	 *
	 * @var int
	 */
	private int $package_id;

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->reviewer   = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->advertiser = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Proposal Org',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );

		$this->placement = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $this->placement, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $this->placement, Placement_Repository::META_SIZE, '728x90' );

		$this->package_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Leaderboard month',
			)
		);
		add_post_meta( $this->package_id, Package_Repository::META_PLACEMENT_ID, $this->placement );
		update_post_meta( $this->package_id, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, self::LIST_PRICE );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 1 );

		$container        = Plugin::instance()->container();
		$this->staff      = $container->get( Proposals::class );
		$this->responses  = $container->get( Proposal_Responses::class );
		$this->conversion = $container->get( Proposal_Conversion::class );
		$this->rows       = $container->get( Proposal_Repository::class );
		$this->campaigns  = $container->get( Campaign_Repository::class );
		$this->rows->install_table();

		$container->get( Org_Repository::class )->flush_cache();
		$container->get( Ownership::class )->flush_cache();

		delete_option( Proposal_Conversion::OPTION_CURSOR );
		add_filter( 'pre_wp_mail', '__return_true' );
	}

	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', '__return_true' );

		parent::tear_down();
	}

	public function test_accepting_turns_each_line_into_a_draft_on_the_agreed_terms(): void {
		$id    = $this->accepted( array( $this->line( self::AGREED, 10 ), $this->line( self::LIST_PRICE, 50, 'impressions', 120000 ) ) );
		$lines = $this->lines( $id );

		$this->assertCount( 2, $lines );

		foreach ( $lines as $index => $line ) {
			$campaign = $line['campaign_id'];

			$this->assertGreaterThan( 0, $campaign, 'Every line is linked to its campaign.' );
			$this->assertGreaterThan( 0, $line['converted_at_ts'], 'Every line is finished.' );
			$this->assertSame( Post_Statuses::DRAFT, $this->campaigns->status( $campaign ) );
			$this->assertSame( $this->org_id, $this->campaigns->org_id( $campaign ) );
			$this->assertSame( $this->advertiser, (int) get_post_field( 'post_author', $campaign ), 'The member who accepted is the author.' );
			$this->assertSame( $this->reviewer, $this->campaigns->account_owner( $campaign ), 'The proposal owner owns the account.' );
			$this->assertSame( $this->package_id, $this->campaigns->package_id( $campaign ) );
			$this->assertSame( array( $this->placement ), array_map( 'intval', $this->campaigns->placement_ids( $campaign ) ) );
			$this->assertSame( $line['price_minor'], $this->campaigns->budget_cents( $campaign ), 'The agreed price, not the list price.' );
			$this->assertSame( 'USD', $this->campaigns->currency( $campaign ) );
			$this->assertSame( $line['start_ts'], $this->campaigns->start_ts( $campaign ) );
			$this->assertSame( $line['end_ts'], $this->campaigns->end_ts( $campaign ) );
			$this->assertSame( 'creative', $this->campaigns->wizard_step( $campaign ), 'The draft opens where the advertiser still has work: the ads.' );
			$this->assertTrue( $this->terms()->matches( $campaign ), "Line {$index} matches its terms." );
		}

		$goal = $this->line_items()->default_for_campaign( $lines[1]['campaign_id'] );
		$this->assertIsArray( $goal );
		$this->assertSame( 'impressions', $goal['goal_type'] );
		$this->assertSame( 120000, (int) $goal['goal_amount'] );

		$this->assertSame( 2, $this->audits( 'proposal.line_converted', $id ) );

		$again = $this->conversion->convert( $id );
		$this->assertSame( array(), $again['converted'], 'Converting again creates nothing.' );
		$this->assertSame( 2, $this->drafts(), 'One campaign per line, however often it runs.' );
	}

	public function test_acceptance_without_agreement_evidence_never_creates_drafts(): void {
		global $wpdb;

		$id = $this->accepted( array( $this->line( self::AGREED ) ), false );

		// Model a proposal accepted by the previously split state/evidence write.
		$wpdb->update(
			$this->rows->versions_table(),
			array(
				'decided_by'    => 0,
				'decided_at_ts' => 0,
				'decision'      => '',
			),
			array( 'proposal_id' => $id )
		);

		$this->conversion->convert( $id );
		$this->assertSame( 0, $this->drafts() );
		$this->assertSame( 'critical', Plugin::instance()->container()->get( \Aggressive\Ads\Install\Publisher_Health::class )->proposals_test()['status'] );
	}

	public function test_each_piece_of_agreement_evidence_is_required_before_drafts(): void {
		global $wpdb;

		$partial = array(
			'no accepting member'  => array( 'decided_by' => 0 ),
			'a different decision' => array( 'decision' => 'declined' ),
		);

		foreach ( $partial as $label => $fields ) {
			$id = $this->accepted( array( $this->line( self::AGREED ) ), false );
			$wpdb->update( $this->rows->versions_table(), $fields, array( 'proposal_id' => $id ) );

			$this->conversion->convert( $id );
			$this->assertSame( 0, $this->drafts(), $label );
		}
	}

	public function test_a_conversion_in_progress_elsewhere_is_left_to_finish(): void {
		$id    = $this->accepted( array( $this->line( self::AGREED ) ), false );
		$lock  = 'aggr_proposal_' . get_current_blog_id() . '_' . $id;
		$other = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$this->assertSame( 1, (int) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) );

		try {
			$this->assertSame(
				array(
					'converted' => array(),
					'failed'    => array(),
				),
				$this->conversion->convert( $id )
			);
			$this->assertSame( 0, $this->drafts() );
		} finally {
			$other->query( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			$other->close();
		}

		$this->assertCount( 1, $this->conversion->convert( $id )['converted'] );
		$this->assertSame( 1, $this->drafts() );
	}

	public function test_an_interrupted_proposal_link_reuses_its_unowned_draft(): void {
		global $wpdb;

		$id    = $this->accepted( array( $this->line( self::AGREED ) ), false );
		$table = $this->rows->lines_table();
		$fail  = static fn ( string $query ): string => str_contains( $query, 'UPDATE' ) && str_contains( $query, $table ) && str_contains( $query, 'SET campaign_id' ) ? 'SELECT 1 FROM no_such_table_aggr' : $query;
		add_filter( 'query', $fail );
		$old   = $wpdb->suppress_errors( true );

		try {
			$result = $this->conversion->convert( $id );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $old );
		}

		$this->assertSame( array( 1 ), $result['failed'] );
		$slug  = 'aggr-proposal-' . $this->version_id( $id ) . '-1';
		$draft = $this->rows->conversion_draft( $slug, $this->advertiser );
		$this->assertIsInt( $draft );
		$this->assertGreaterThan( 0, $draft );
		$this->assertSame( 0, $this->campaigns->org_id( $draft ) );

		$this->assertSame( array( 1 ), $this->conversion->convert( $id )['converted'] );
		$this->assertSame( $draft, $this->lines( $id )[0]['campaign_id'] );
		$this->assertSame( $this->org_id, $this->campaigns->org_id( $draft ) );
		$this->assertSame( 1, $this->drafts() );
	}

	public function test_a_converter_that_loses_the_link_race_deletes_its_own_draft(): void {
		$id      = $this->accepted( array( $this->line( self::AGREED ) ), false );
		$version = $this->version_id( $id );
		$winner  = $this->campaigns->create_draft( $this->org_id, $this->advertiser, 'Linked elsewhere' );
		$this->assertIsInt( $winner );

		// Another converter links the line between this one's draft and its link.
		$race = function ( int $post_id, \WP_Post $post ) use ( $version, $winner ): void {
			if ( Post_Types::CAMPAIGN === $post->post_type && $post_id !== $winner ) {
				$this->rows->link_line( $version, 1, $winner );
			}
		};
		add_action( 'wp_insert_post', $race, 10, 2 );
		$this->conversion->convert( $id );
		remove_action( 'wp_insert_post', $race, 10 );

		$this->assertSame( $winner, $this->lines( $id )[0]['campaign_id'], 'The first link wins.' );
		$this->assertSame( 1, $this->drafts(), 'The loser deleted its empty draft.' );
		$this->assertFalse( $this->rows->link_line( $version, 1, $winner + 1 ), 'A linked line is never relinked.' );
	}

	public function test_a_line_that_cannot_convert_is_audited_once_and_retried_by_the_sweep(): void {
		$id = $this->accepted( array( $this->line( self::AGREED ), $this->line( self::AGREED, 50 ) ), false );
		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 0 );
		$this->conversion->convert( $id );

		$this->assertSame( 0, $this->drafts(), 'Nothing converts while the package is withdrawn.' );
		$first = $this->audits( 'proposal.line_not_converted', $id );
		$this->assertSame( 2, $first, 'Each failing line is audited.' );

		$this->conversion->sweep();
		$this->assertSame( 0, (int) get_option( Proposal_Conversion::OPTION_CURSOR ), 'A short batch starts the next run from the beginning, failures included.' );
		$this->conversion->sweep();
		$this->assertSame( $first, $this->audits( 'proposal.line_not_converted', $id ), 'The same failure is not audited every hour.' );

		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 1 );
		$this->assertSame( 2, $this->conversion->sweep(), 'The sweep finishes them once the package is back.' );
		$this->assertSame( 2, $this->drafts() );
		$this->assertSame( array(), $this->rows->unconverted( 0, 10 ) );
	}

	public function test_a_suspended_organization_gets_no_drafts(): void {
		$id = $this->accepted( array( $this->line( self::AGREED ) ), false );
		$this->assertTrue( ( new Org_Repository() )->set_state( $this->org_id, Org_Repository::STATE_SUSPENDED ) );
		Plugin::instance()->container()->get( Org_Repository::class )->flush_cache();

		$result = $this->conversion->convert( $id );

		$this->assertSame( array( 1 ), $result['failed'] );
		$this->assertSame( 0, $this->drafts() );
	}

	public function test_a_draft_the_advertiser_deleted_is_not_recreated(): void {
		$id       = $this->accepted( array( $this->line( self::AGREED ) ) );
		$campaign = $this->lines( $id )[0]['campaign_id'];
		wp_delete_post( $campaign, true );

		$this->conversion->convert( $id );

		$this->assertSame( 0, $this->drafts() );
	}

	public function test_a_linked_campaign_past_draft_is_never_rewritten(): void {
		$id       = $this->accepted( array( $this->line( self::AGREED ) ), false );
		$campaign = $this->campaigns->create_draft( $this->org_id, $this->advertiser, 'Already submitted' );
		$this->assertIsInt( $campaign );
		$this->assertTrue( $this->rows->link_line( $this->version_id( $id ), 1, $campaign ) );
		$this->assertTrue( $this->campaigns->update_status( $campaign, Post_Statuses::REVIEW ) );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 123 );

		$this->conversion->convert( $id );

		$this->assertSame( 123, $this->campaigns->budget_cents( $campaign ), 'A campaign in review is not re-priced behind the reviewer.' );
		$this->assertGreaterThan( 0, $this->lines( $id )[0]['converted_at_ts'], 'Nothing is left to do, so the line is finished.' );
	}

	public function test_a_package_now_sold_in_another_currency_does_not_convert(): void {
		$id = $this->accepted( array( $this->line( self::AGREED ) ), false );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, 'EUR' );

		$this->assertSame( array( 1 ), $this->conversion->convert( $id )['failed'] );
		$this->assertSame( 0, $this->drafts() );
	}

	public function test_an_owner_who_can_no_longer_review_is_not_given_the_account(): void {
		$id = $this->accepted( array( $this->line( self::AGREED ) ), false );
		( new \WP_User( $this->reviewer ) )->set_role( Roles::ADVERTISER );

		$this->conversion->convert( $id );

		$this->assertSame( 0, $this->campaigns->account_owner( $this->lines( $id )[0]['campaign_id'] ) );
	}

	public function test_the_accepted_offer_links_each_line_to_its_campaign(): void {
		$id       = $this->accepted( array( $this->line( self::AGREED ) ) );
		$campaign = $this->lines( $id )[0]['campaign_id'];
		$view     = Plugin::instance()->container()->get( \Aggressive\Ads\Portal\Proposals_View_Data::class );

		$offer = $view->offer( $id );
		$this->assertIsArray( $offer );
		$this->assertSame( \Aggressive\Ads\Portal\Routes::url( \Aggressive\Ads\Portal\Request::ROUTE_CAMPAIGNS, $campaign ), $offer['lines'][0]['url'] );

		wp_delete_post( $campaign, true );
		$offer = $view->offer( $id );
		$this->assertIsArray( $offer );
		$this->assertSame( '', $offer['lines'][0]['url'], 'No link to a campaign that is gone.' );
	}

	public function test_the_sweep_moves_past_a_stuck_proposal_and_wraps_around(): void {
		$id = $this->accepted( array( $this->line( self::AGREED ) ), false );
		update_option( Proposal_Conversion::OPTION_CURSOR, $id );

		$this->assertSame( 0, $this->conversion->sweep(), 'Nothing is after the cursor.' );
		$this->assertSame( 0, (int) get_option( Proposal_Conversion::OPTION_CURSOR ), 'A short batch wraps the cursor.' );
		$this->assertSame( 1, $this->conversion->sweep(), 'The next run starts from the beginning.' );
	}

	public function test_the_editor_keeps_the_agreed_terms(): void {
		$campaign = $this->converted();
		$editor   = Plugin::instance()->container()->get( Campaign_Editor::class );

		wp_set_current_user( $this->advertiser );
		$saved = $editor->save(
			$campaign,
			array(
				'title'      => 'Spring leaderboard',
				'package_id' => $this->package_id,
			),
			$this->campaigns->revision( $campaign )
		);
		$this->assertIsInt( $saved, 'Re-saving the agreed package with other changes is fine.' );
		$this->assertSame( self::AGREED, $this->campaigns->budget_cents( $campaign ), 'Re-saving the package does not re-price it at list.' );

		$moved = $editor->save( $campaign, array( 'start_ts' => $this->campaigns->start_ts( $campaign ) + DAY_IN_SECONDS ), $this->campaigns->revision( $campaign ) );
		$this->assertSame( 'aggr_campaign_terms_locked', $this->code( $moved ) );

		$placements = $editor->save( $campaign, array( 'placement_ids' => array() ), $this->campaigns->revision( $campaign ) );
		$this->assertSame( 'aggr_campaign_terms_locked', $this->code( $placements ) );
		$this->assertTrue( $this->terms()->matches( $campaign ) );
	}

	public function test_the_goal_and_budget_cannot_be_changed_or_added(): void {
		$campaign = $this->converted();
		$editor   = Plugin::instance()->container()->get( Line_Item_Editor::class );
		$row      = $this->line_items()->default_for_campaign( $campaign );
		$this->assertIsArray( $row );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::REVIEWER ) ) );
		$added = $editor->update(
			$campaign,
			(int) $row['id'],
			array(
				'goal_type'   => 'impressions',
				'goal_amount' => 500000,
			),
			(int) $row['revision']
		);
		$this->assertSame( 'aggr_campaign_terms_locked', $this->code( $added ), 'A goal nobody sold would earn a make-good on under-delivery.' );

		$budget = $editor->update( $campaign, (int) $row['id'], array( 'budget_cents' => 1 ), (int) $row['revision'] );
		$this->assertSame( 'aggr_campaign_terms_locked', $this->code( $budget ) );

		$pacing = $editor->update( $campaign, (int) $row['id'], array( 'pacing_mode' => 'asap' ), (int) $row['revision'] );
		$this->assertIsInt( $pacing, 'Delivery settings that are not terms stay editable.' );
	}

	public function test_a_change_request_cannot_move_the_terms(): void {
		$campaign = $this->converted();
		$change   = Plugin::instance()->container()->get( Live_Package_Change::class );

		$moved = $change->validate( array(), $campaign, array( 'start_ts' => $this->campaigns->start_ts( $campaign ) + DAY_IN_SECONDS ) );
		$this->assertTrue( $moved->has( 'live_edit_terms_locked' ) );

		$same = $change->validate( array(), $campaign, array( 'package_id' => $this->package_id ) );
		$this->assertFalse( $same->has( 'live_edit_terms_locked' ), 'Naming the agreed package again is no change.' );
	}

	public function test_approval_is_refused_once_the_terms_have_changed(): void {
		$campaign = $this->converted();
		$this->assertTrue( $this->campaigns->update_status( $campaign, Post_Statuses::REVIEW ) );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, self::AGREED - 1 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$refused = $this->machine()->apply( $campaign, Post_Statuses::APPROVED );
		$this->assertSame( 'aggr_proposal_terms_changed', $this->code( $refused ) );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, self::AGREED );
		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::APPROVED ), 'The agreed terms approve.' );
	}

	public function test_a_campaign_without_a_proposal_is_never_locked(): void {
		$plain = $this->campaigns->create_draft( $this->org_id, $this->advertiser, 'Plain' );
		$this->assertIsInt( $plain );

		$this->assertTrue( $this->terms()->matches( $plain ) );
		$this->assertSame( '', $this->terms()->touched( $plain, array( 'start_ts' => 1 ) ) );
		$this->assertSame( array( 'start_ts' => 1 ), $this->terms()->screen( $plain, array( 'start_ts' => 1 ) ) );
	}

	public function test_a_copy_is_charged_the_list_price_and_carries_no_lock(): void {
		$campaign = $this->converted();

		wp_set_current_user( $this->advertiser );
		$copy = Plugin::instance()->container()->get( Campaign_Copier::class )->copy( $campaign );

		$this->assertIsInt( $copy );
		$this->assertSame( self::LIST_PRICE, $this->campaigns->budget_cents( $copy ), 'A discount does not travel with a copy.' );
		$this->assertNull( $this->terms()->of( $copy ) );
	}

	public function test_billing_records_the_agreed_price_at_approval_and_no_proposal_action_writes_money(): void {
		$settings = Settings_Schema::merge( get_option( Settings::OPTION, null ) );

		$settings['modules'][ Settings_Schema::MODULE_BILLING ] = true;
		update_option( Settings::OPTION, $settings );

		$money = function (): array {
			global $wpdb;

			$container = Plugin::instance()->container();
			$count     = static fn ( string $table ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.

			return array(
				'orders'   => $count( $container->get( Order_Repository::class )->table_name() ),
				'invoices' => $count( $container->get( Invoice_Repository::class )->table_name() ),
				'ledger'   => $count( $container->get( Ledger_Repository::class )->transactions_table() ),
			);
		};

		$before = $money();

		// Drafted, discount-approved, sent, accepted and converted.
		$campaign = $this->converted();
		$this->assertSame( $before, $money(), 'A proposal action wrote an order, invoice or ledger row.' );

		$this->assertTrue( $this->campaigns->update_status( $campaign, Post_Statuses::REVIEW ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $this->machine()->apply( $campaign, Post_Statuses::APPROVED ) );

		$order = Plugin::instance()->container()->get( Order_Repository::class )->open_for_campaign( $campaign );
		$this->assertIsArray( $order, 'Approval recorded no sale.' );
		$this->assertSame( self::AGREED, $order['amount_minor'], 'Billed at the agreed price, not the list price.' );
		$this->assertSame( 'USD', $order['currency'] );

		delete_option( Settings::OPTION );
	}

	public function test_staff_can_retry_an_accepted_offer_that_did_not_convert(): void {
		$id = $this->accepted( array( $this->line( self::LIST_PRICE ) ), false );
		$this->assertSame( 0, $this->lines( $id )[0]['campaign_id'], 'Not converted yet.' );

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->conversion->retry( $id ) ), 'Only staff can retry.' );
		$this->assertSame( 0, $this->lines( $id )[0]['campaign_id'] );

		wp_set_current_user( $this->reviewer );
		$this->assertSame(
			array(
				'converted' => array( 1 ),
				'failed'    => array(),
			),
			$this->conversion->retry( $id )
		);
		$this->assertGreaterThan( 0, $this->lines( $id )[0]['campaign_id'] );

		$this->assertSame(
			array(
				'converted' => array(),
				'failed'    => array(),
			),
			$this->conversion->retry( $id ),
			'Retrying a converted offer changes nothing.'
		);
		$this->assertSame( 1, $this->drafts() );
	}

	public function test_retry_is_refused_for_an_offer_that_was_not_accepted(): void {
		wp_set_current_user( $this->reviewer );
		$id = $this->staff->create( $this->org_id );
		$this->assertIsInt( $id );

		$this->assertSame( 'aggr_proposal_not_accepted', $this->code( $this->conversion->retry( $id ) ) );
		$this->assertSame( 'aggr_not_found', $this->code( $this->conversion->retry( $id + 1000 ) ) );
		$this->assertSame( 0, $this->drafts() );
	}

	public function test_schema_51_adds_the_conversion_columns_to_a_site_installed_before_them(): void {
		global $wpdb;
		$table = $this->rows->lines_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Test fixture: a site installed at 50 before the columns existed.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN conversion_error, DROP COLUMN converted_at_ts', $table ) );

		\Aggressive\Ads\Install\Migration_Map::steps( Plugin::instance()->container() )[51]();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion on the live schema.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		$this->assertContains( 'converted_at_ts', $columns );
		$this->assertContains( 'conversion_error', $columns );
	}

	public function test_an_agreed_price_takes_no_discount_code(): void {
		$campaign = $this->converted();
		$codes    = Plugin::instance()->container()->get( Campaign_Codes::class );
		wp_set_current_user( $this->advertiser );

		$refused = $codes->enter( $campaign, 'ANYTHING', $this->campaigns->autosave_revision( $campaign ) );

		$this->assertSame( 'aggr_code_not_here', $this->code( $refused ) );
		$this->assertFalse( $codes->accepts_codes( $campaign ), 'Nor is the field offered.' );
		$this->assertSame( self::AGREED, $this->campaigns->budget_cents( $campaign ) );
	}

	/**
	 * A proposal sent by the reviewer and accepted by the advertiser.
	 *
	 * @param list<array<string, int|string>> $lines   Lines.
	 * @param bool                            $convert Whether acceptance converts, as it does in production.
	 * @return int Proposal id.
	 */
	private function accepted( array $lines, bool $convert = true ): int {
		if ( ! $convert ) {
			remove_action( 'aggr_proposal_answered', array( $this->conversion, 'on_answer' ), 10 );
		}

		wp_set_current_user( $this->reviewer );
		$id = $this->staff->create( $this->org_id );
		$this->assertIsInt( $id );
		$saved = $this->staff->save( $id, 1, $this->hash( $id ), $lines, 'Spring offer' );
		$this->assertIsArray( $saved );

		$below_list = array_filter( $lines, static fn ( array $line ): bool => (int) $line['price_minor'] < self::LIST_PRICE );
		if ( array() !== $below_list ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$this->assertTrue( $this->staff->approve_discount( $id, 1, $saved['terms_hash'], 'Launch rate' ) );
			wp_set_current_user( $this->reviewer );
		}

		$this->assertTrue( $this->staff->send( $id, 1, $saved['terms_hash'], 14 ) );

		wp_set_current_user( $this->advertiser );
		$offer = $this->responses->offer( $id );
		$this->assertIsArray( $offer );
		$this->assertTrue( $this->responses->accept( $id, $offer['version'], $offer['terms_token'] ) );

		if ( ! $convert ) {
			add_action( 'aggr_proposal_answered', array( $this->conversion, 'on_answer' ), 10, 2 );
		}

		return $id;
	}

	/** A converted draft at the agreed, discounted price. */
	private function converted(): int {
		$id       = $this->accepted( array( $this->line( self::AGREED ) ) );
		$campaign = $this->lines( $id )[0]['campaign_id'];
		$this->assertGreaterThan( 0, $campaign );

		return $campaign;
	}

	/**
	 * One line on the package, starting at a site-local midnight in the future.
	 *
	 * @param int    $price  Agreed price.
	 * @param int    $days   Days from today.
	 * @param string $goal   Goal type, or '' for none.
	 * @param int    $amount Goal amount.
	 * @return array<string, int|string>
	 */
	private function line( int $price, int $days = 10, string $goal = '', int $amount = 0 ): array {
		return array(
			'package_id'  => $this->package_id,
			'start_ts'    => ( new \DateTimeImmutable( "today +{$days} days", wp_timezone() ) )->getTimestamp(),
			'end_ts'      => 0,
			'price_minor' => $price,
			'goal_type'   => $goal,
			'goal_amount' => $amount,
		);
	}

	/**
	 * The accepted version's lines.
	 *
	 * @param int $id Proposal.
	 * @return list<array<string, mixed>>
	 */
	private function lines( int $id ): array {
		$version = $this->rows->version( $id, 1 );
		$this->assertIsArray( $version );

		return $version['lines'];
	}

	/** The accepted version's row id. */
	private function version_id( int $id ): int {
		$version = $this->rows->version( $id, 1 );
		$this->assertIsArray( $version );

		return $version['id'];
	}

	/** The draft version's terms hash. */
	private function hash( int $id ): string {
		$version = $this->rows->version( $id, 1 );
		$this->assertIsArray( $version );

		return $version['terms_hash'];
	}

	/** Campaign drafts in the organization. */
	private function drafts(): int {
		return count(
			get_posts(
				array(
					'post_type'      => Post_Types::CAMPAIGN,
					'post_status'    => Post_Statuses::DRAFT,
					'posts_per_page' => 50,
					'fields'         => 'ids',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Test assertion over a handful of rows.
					'meta_query'     => array(
						array(
							'key'   => Campaign_Repository::META_ORG_ID,
							'value' => $this->org_id,
						),
					),
				)
			)
		);
	}

	/** Audit rows of one event for one proposal. */
	private function audits( string $event, int $id ): int {
		$rows = ( new Audit_Repository() )->for_object( 'proposal', $id, $this->org_id );

		return count( array_filter( $rows, static fn ( array $row ): bool => $event === $row['event'] ) );
	}

	/** The error code of a result, or '' when it is not an error. */
	private function code( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}

	/** The lock. */
	private function terms(): Proposal_Terms {
		return Plugin::instance()->container()->get( Proposal_Terms::class );
	}

	/** Line items. */
	private function line_items(): Line_Item_Repository {
		return Plugin::instance()->container()->get( Line_Item_Repository::class );
	}

	/**
	 * The lifecycle with the real proposal-terms guard; readiness and the
	 * publication effects are stand-ins.
	 */
	private function machine(): Campaign_State_Machine {
		return new Campaign_State_Machine(
			$this->campaigns,
			new Audit_Repository(),
			new Transition_Guards(
				$this->campaigns,
				array(
					Transition_Table::GUARD_APPROVABLE     => static fn (): bool => true,
					Transition_Table::GUARD_PROPOSAL_TERMS => $this->terms()->as_guard(),
				)
			),
			Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Campaign_Messages::class ),
			array(
				Transition_Table::EFFECT_PUBLISH   => static fn (): bool => true,
				Transition_Table::EFFECT_SUPPRESS  => static fn (): bool => true,
				Transition_Table::EFFECT_RESUME    => static fn (): bool => true,
				Transition_Table::EFFECT_UNPUBLISH => static fn (): bool => true,
			)
		);
	}
}
