<?php
/**
 * Personal-data export and erasure through core's own registry.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Org_Access_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Personal_Data_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Repository\Report_Subscription_Repository;
use Aggressive\Ads\Repository\User_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Organization_Membership;
use Aggressive\Ads\Workflow\Personal_Data;
use WP_Error;
use WP_UnitTestCase;

/**
 * Rows are written by the plugin's own writers and read back through the
 * filters core uses, so a store that changes shape, or an exporter that is
 * never registered, fails here.
 */
final class PersonalDataTest extends WP_UnitTestCase {

	private const EMAIL = 'ana@example.com';

	/**
	 * The person the requests are about.
	 *
	 * @var int
	 */
	private int $user;

	/**
	 * Somebody else, holding the same kinds of record.
	 *
	 * @var int
	 */
	private int $other;

	/**
	 * Their organization.
	 *
	 * @var int
	 */
	private int $org;

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install();

		$this->user  = (int) self::factory()->user->create( array( 'user_email' => self::EMAIL ) );
		$this->other = (int) self::factory()->user->create( array( 'user_email' => 'ben@example.com' ) );
		$this->org   = (int) $this->orgs()->create_for_owner( 'Harbour Theatre', $this->user );
	}

	public function test_every_kind_of_record_is_exported_to_the_person_it_is_about(): void {
		$this->fill( $this->user, 'mine' );
		$this->fill( $this->other, 'theirs' );
		$this->access()->create_invite( $this->org, self::EMAIL, $this->other );
		$this->access()->create_invite( $this->org, 'ben@example.com', $this->user );

		$export = $this->export_all( self::EMAIL );

		$this->assertSame(
			array( 'account', 'access', 'reports', 'messages', 'quotes', 'proposals', 'activity' ),
			array_keys( array_filter( $export ) ),
			'A kind of record this person has was not exported.'
		);

		$text = (string) wp_json_encode( $export );

		foreach ( array( 'HARBOUR THEATRE', 'new-mine@example.com', self::EMAIL, 'weekly', 'message mine', 'quote mine', 'answer mine', 'test.mine' ) as $expected ) {
			$this->assertStringContainsString( $expected, $text );
		}

		foreach ( array( 'theirs', 'ben@example.com' ) as $foreign ) {
			$this->assertStringNotContainsString( $foreign, $text, 'Another person\'s record was exported.' );
		}
	}

	public function test_a_staff_only_note_is_not_exported(): void {
		$this->message( $this->user, 'about the advertiser', Campaign_Message_Repository::INTERNAL );

		$this->assertSame( array(), $this->export_all( self::EMAIL )['messages'] );
	}

	/**
	 * An invitation holds 0 where a request holds an account id, so looking up
	 * a person with no account must not match every invitation on the site.
	 */
	public function test_somebody_with_no_account_sees_only_their_own_invitation(): void {
		$this->access()->create_invite( $this->org, 'cleo@example.com', $this->user );
		$this->access()->create_invite( $this->org, 'dev@example.com', $this->user );

		$export = $this->export_all( 'cleo@example.com' );

		$this->assertCount( 1, $export['access'] );
		$this->assertStringNotContainsString( 'dev@example.com', (string) wp_json_encode( $export ) );

		$this->assertTrue( $this->erase( 'cleo@example.com' )['items_removed'] );
		$this->assertCount( 1, $this->access()->pending_for_org( $this->org ), 'Erasing one invitation took another person\'s with it.' );
	}

	public function test_erasure_removes_what_is_only_about_the_person(): void {
		$this->fill( $this->user, 'mine' );
		$this->fill( $this->other, 'theirs' );
		$this->access()->create_invite( $this->org, self::EMAIL, $this->other );

		$result = $this->erase( self::EMAIL );

		$this->assertTrue( $result['items_removed'] );
		$this->assertTrue( $result['done'] );

		$after = $this->export_all( self::EMAIL );

		$this->assertSame( array(), $after['access'] );
		$this->assertSame( array(), $after['reports'] );
		$this->assertNull( $this->users()->email_change( $this->user ) );

		$this->assertNotNull( $this->users()->email_change( $this->other ) );
		$this->assertIsArray( $this->subscriptions()->for_member( $this->org, $this->other ) );
	}

	/**
	 * A result that listed only the deletions would tell the administrator,
	 * and through them the person, that everything had gone.
	 */
	public function test_erasure_says_what_it_kept(): void {
		$this->fill( $this->user, 'mine' );

		$result = $this->erase( self::EMAIL );

		$this->assertTrue( $result['items_retained'] );
		$this->assertCount( 5, $result['messages'], 'Membership, messages, quotes, answers and activity are each kept and each explained.' );

		$after = $this->export_all( self::EMAIL );

		foreach ( array( 'account', 'messages', 'quotes', 'proposals', 'activity' ) as $kept ) {
			$this->assertNotSame( array(), $after[ $kept ], "Said {$kept} was kept, and it is gone." );
		}
	}

	public function test_a_person_with_no_records_gets_an_empty_answer(): void {
		self::factory()->user->create( array( 'user_email' => 'nobody@example.com' ) );

		$this->assertSame( array(), array_filter( $this->export_all( 'nobody@example.com' ) ) );
		$this->assertSame(
			array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			),
			$this->erase( 'nobody@example.com' )
		);
	}

	public function test_a_request_being_decided_is_kept_and_reported(): void {
		$id = $this->access()->create_request( $this->org, 'ben@example.com', $this->other );
		$this->assertIsInt( $id );
		$this->assertTrue( $this->access()->claim( $id ) );

		$result = $this->erase( 'ben@example.com' );

		$this->assertFalse( $result['items_removed'] );
		$this->assertTrue( $result['items_retained'] );
		$this->assertTrue( $this->access()->release_claim( $id ), 'The row was deleted under the person approving it.' );
	}

	/** The request deciding it died, so nobody is coming back to release it. */
	public function test_a_request_whose_decision_was_interrupted_can_still_be_erased(): void {
		$id = $this->abandoned_claim();

		$result = $this->erase( 'ben@example.com' );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertNull( $this->access()->pending( $id, $this->org, Org_Access_Repository::KIND_REQUEST ) );
	}

	public function test_an_interrupted_decision_can_be_made_again(): void {
		$id = $this->abandoned_claim();

		$this->assertNotNull( $this->access()->pending( $id, $this->org, Org_Access_Repository::KIND_REQUEST ), 'The request was stuck: never decided, and never offered again.' );
		$this->assertTrue( $this->access()->claim( $id ) );
		$this->assertNull( $this->access()->pending( $id, $this->org, Org_Access_Repository::KIND_REQUEST ), 'A decision being made now was reopened.' );
	}

	/** The invitation holds the address it was sent to, which the account no longer has. */
	public function test_an_accepted_invitation_is_found_after_the_person_changes_address(): void {
		$invite = $this->access()->create_invite( $this->org, 'ben@example.com', $this->user );
		$this->assertIsArray( $invite );
		$this->assertTrue( Plugin::instance()->container()->get( Organization_Membership::class )->accept_existing_invitation( $invite['token'], 'ben@example.com', $this->other ) );

		wp_update_user(
			array(
				'ID'         => $this->other,
				'user_email' => 'ben.new@example.com',
			)
		);

		$this->assertStringContainsString( 'ben@example.com', (string) wp_json_encode( $this->export_all( 'ben.new@example.com' )['access'] ) );
		$this->assertTrue( $this->erase( 'ben.new@example.com' )['items_removed'] );
		$this->assertSame( array(), $this->export_all( 'ben@example.com' )['access'], 'The old address is still stored.' );
	}

	/** Not exported, so the result is the only place the person can learn of them. */
	public function test_erasure_says_it_kept_staff_only_notes(): void {
		$this->message( $this->other, 'about the advertiser', Campaign_Message_Repository::INTERNAL );

		$result = $this->erase( 'ben@example.com' );

		$this->assertTrue( $result['items_retained'] );
		$this->assertStringContainsString( 'Staff-only campaign notes', implode( ' ', $result['messages'] ) );
	}

	public function test_a_long_history_is_paged_without_a_gap_or_a_repeat(): void {
		for ( $i = 0; $i <= Personal_Data_Repository::PER_PAGE; $i++ ) {
			$this->log( $this->user, "test.page{$i}" );
		}

		$first  = $this->exporter( 'activity' )( self::EMAIL, 1 );
		$second = $this->exporter( 'activity' )( self::EMAIL, 2 );

		$this->assertFalse( $first['done'] );
		$this->assertTrue( $second['done'] );

		$ids = array_merge( array_column( $first['data'], 'item_id' ), array_column( $second['data'], 'item_id' ) );

		$this->assertCount( count( $ids ), array_unique( $ids ) );
		$this->assertStringContainsString( 'test.page' . Personal_Data_Repository::PER_PAGE, (string) wp_json_encode( $second ) );
	}

	/**
	 * More than one batch: the first call must ask to be called again, and
	 * must not report on what was kept until the deleting is over.
	 */
	public function test_erasure_continues_until_every_row_is_gone(): void {
		for ( $i = 0; $i <= Personal_Data_Repository::PER_PAGE; $i++ ) {
			$this->assertIsArray( $this->access()->create_invite( 1000 + $i, self::EMAIL, $this->other ) );
		}

		$first = $this->erase( self::EMAIL );

		$this->assertFalse( $first['done'] );
		$this->assertTrue( $first['items_removed'] );
		$this->assertTrue( $this->erase( self::EMAIL )['done'] );
		$this->assertSame( array(), $this->export_all( self::EMAIL )['access'] );
	}

	/**
	 * "We hold nothing about you" must never be how a database fault reads.
	 */
	public function test_a_failed_query_is_an_error_and_not_an_empty_answer(): void {
		global $wpdb;

		$this->access()->create_invite( $this->org, self::EMAIL, $this->other );

		$break = static fn ( string $query ): string => str_contains( $query, 'aggr_org_access' ) ? 'SELECT broken FROM nowhere_at_all' : $query;

		add_filter( 'query', $break );
		$shown = $wpdb->suppress_errors( true );

		$export = $this->exporter( 'access' )( self::EMAIL, 1 );
		$erase  = $this->eraser()( self::EMAIL );

		$wpdb->suppress_errors( $shown );
		remove_filter( 'query', $break );

		$this->assertInstanceOf( WP_Error::class, $export );
		$this->assertInstanceOf( WP_Error::class, $erase );
		$this->assertCount( 1, $this->export_all( self::EMAIL )['access'] );
	}

	/**
	 * A column naming a person cannot be added without deciding what an export
	 * and an erasure do with it.
	 */
	public function test_every_store_that_names_a_person_is_in_the_inventory(): void {
		global $wpdb;

		$inventory = (string) file_get_contents( AGGR_PLUGIN_DIR . 'docs/personal-data.md' );
		$tables    = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'aggr_' ) . '%' ) );
		$people    = array();

		foreach ( $tables as $table ) {
			$columns = preg_grep( '/(^|_)(user_id|user|email|ip_hash|author_id|owner_id|by)$/', $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ) );

			if ( array() !== $columns ) {
				$people[ substr( $table, strlen( $wpdb->prefix ) ) ] = implode( ', ', $columns );
			}
		}

		foreach ( User_Repository::meta_keys() as $key ) {
			$people[ $key ] = 'an account';
		}

		$this->assertArrayHasKey( 'aggr_org_access', $people, 'The search missed a table known to hold addresses.' );
		$this->assertSame(
			array(),
			array_filter( $people, static fn ( string $store ): bool => ! str_contains( $inventory, "`{$store}`" ), ARRAY_FILTER_USE_KEY ),
			'These name a person and are missing from docs/personal-data.md, which says what to decide.'
		);
	}

	/** The policy text says how long records are kept, as Settings has it. */
	public function test_the_suggested_policy_states_the_retention_in_settings(): void {
		$settings                               = Plugin::instance()->container()->get( Settings::class );
		$document                               = $settings->get();
		$document['tracking']['retention_days'] = 45;
		$this->assertTrue( $settings->save( $document ) );

		$service = Plugin::instance()->container()->get( Personal_Data::class );
		$this->assertNotFalse( has_action( 'admin_init', array( $service, 'suggest_policy' ) ), 'The policy guide would never show it.' );

		// Core accepts the text only during this action; nothing else on it belongs here.
		remove_all_actions( 'admin_init' );
		add_action( 'admin_init', array( $service, 'suggest_policy' ) );
		set_current_screen( 'dashboard' );
		do_action( 'admin_init' );

		$texts = array_column( \WP_Privacy_Policy_Content::get_suggested_policy_text(), 'policy_text', 'plugin_name' );

		$this->assertStringContainsString( 'deleted after 45 days', $texts['Aggressive Ads'] ?? '' );
		$this->assertStringContainsString( 'Stripe', $texts['Aggressive Ads'] );
	}

	/**
	 * Writes one of each kind of record through the plugin's own writers.
	 *
	 * @param int    $user Who the records are about.
	 * @param string $mark Text to find them by.
	 */
	private function fill( int $user, string $mark ): void {
		global $wpdb;

		$this->assertTrue(
			$this->users()->store_email_change(
				$user,
				array(
					'token_hash' => str_repeat( 'a', 64 ),
					'new_email'  => "new-{$mark}@example.com",
					'expires_at' => time() + HOUR_IN_SECONDS,
				)
			)
		);
		$this->assertTrue( $this->subscriptions()->save( $this->org, $user, 'weekly', 'UTC', time() + DAY_IN_SECONDS ) );
		$this->message( $user, "message {$mark}", Campaign_Message_Repository::ADVERTISER );
		$this->log( $user, "test.{$mark}" );

		$proposals = Plugin::instance()->container()->get( Proposal_Repository::class );
		$proposal  = $proposals->create( $this->org, 0, Proposal_Rules::DRAFT, time(), $user, "quote {$mark}" );
		$this->assertGreaterThan( 0, $proposal );

		// The answer alone: accepting one for real needs a priced, sent offer.
		$this->assertSame(
			1,
			$wpdb->update(
				$proposals->versions_table(),
				array(
					'decided_by'    => $user,
					'decided_at_ts' => time(),
					'decision'      => Proposal_Rules::ACCEPTED,
					'decision_note' => "answer {$mark}",
				),
				array( 'proposal_id' => $proposal )
			)
		);
	}

	/**
	 * Writes one campaign message.
	 *
	 * @param int    $user       Author.
	 * @param string $body       Text.
	 * @param string $visibility Who may read it.
	 */
	private function message( int $user, string $body, string $visibility ): void {
		$this->assertGreaterThan(
			0,
			Plugin::instance()->container()->get( Campaign_Message_Repository::class )->insert(
				array(
					'campaign_id' => 1,
					'org_id'      => $this->org,
					'visibility'  => $visibility,
					'author_id'   => $user,
					'author_kind' => Campaign_Message_Repository::AUTHOR_ADVERTISER,
					'body'        => $body,
				)
			)
		);
	}

	/**
	 * Writes one activity log entry.
	 *
	 * @param int    $user  Actor.
	 * @param string $event Event name.
	 */
	private function log( int $user, string $event ): void {
		$this->assertGreaterThan( 0, ( new Audit_Repository() )->insert( new Audit_Event( event: $event, actor_user_id: $user ) ) );
	}

	/**
	 * Every group's rows for an address, following core's paging.
	 *
	 * @param string $email Address.
	 * @return array<string, list<array<string, mixed>>>
	 */
	private function export_all( string $email ): array {
		$all = array();

		foreach ( array( 'account', 'access', 'reports', 'messages', 'quotes', 'proposals', 'activity' ) as $group ) {
			$all[ $group ] = array();
			$page          = 0;

			do {
				$result = $this->exporter( $group )( $email, ++$page );
				$this->assertIsArray( $result );
				$all[ $group ] = array_merge( $all[ $group ], $result['data'] );
			} while ( ! $result['done'] && $page < 10 );
		}

		return $all;
	}

	/**
	 * An exporter, as core would find it.
	 *
	 * @param string $group Kind of record.
	 */
	private function exporter( string $group ): callable {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$this->assertArrayHasKey( 'aggressive-ads-' . $group, $exporters );

		return $exporters[ 'aggressive-ads-' . $group ]['callback'];
	}

	/** The eraser, as core would find it. */
	private function eraser(): callable {
		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$this->assertArrayHasKey( 'aggressive-ads', $erasers );

		return $erasers['aggressive-ads']['callback'];
	}

	/**
	 * One erasure call.
	 *
	 * @param string $email Address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	private function erase( string $email ): array {
		$result = $this->eraser()( $email, 1 );
		$this->assertIsArray( $result );

		return $result;
	}

	/** An access request whose decision started two hours ago and never finished. */
	private function abandoned_claim(): int {
		global $wpdb;

		$id = $this->access()->create_request( $this->org, 'ben@example.com', $this->other );
		$this->assertIsInt( $id );
		$this->assertTrue( $this->access()->claim( $id ) );
		$this->assertSame( 1, $wpdb->update( $this->access()->table_name(), array( 'resolved_at_ts' => time() - 2 * HOUR_IN_SECONDS ), array( 'id' => $id ) ) );

		return $id;
	}

	/** Access records. */
	private function access(): Org_Access_Repository {
		return Plugin::instance()->container()->get( Org_Access_Repository::class );
	}

	/** Organizations. */
	private function orgs(): Org_Repository {
		return Plugin::instance()->container()->get( Org_Repository::class );
	}

	/** Report preferences. */
	private function subscriptions(): Report_Subscription_Repository {
		return Plugin::instance()->container()->get( Report_Subscription_Repository::class );
	}

	/** Accounts. */
	private function users(): User_Repository {
		return Plugin::instance()->container()->get( User_Repository::class );
	}
}
