<?php
/**
 * Staff proposals: drafting, discount approval, sending, revising and expiry.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Install\Proposal_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Proposals;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Real workflow, repository and REST routes against the test database.
 */
final class ProposalsTest extends WP_UnitTestCase {

	/**
	 * Workflow under test.
	 *
	 * @var Proposals
	 */
	private Proposals $proposals;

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
	 * An administrator, who manages billing.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * The organization's owner.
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
	 * A 30-day USD package listed at 500.00.
	 *
	 * @var int
	 */
	private int $package_id;

	/**
	 * The same in EUR.
	 *
	 * @var int
	 */
	private int $euro_package;

	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->reviewer   = self::factory()->user->create( array( 'role' => Roles::REVIEWER ) );
		$this->admin      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->advertiser = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );

		$this->org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Proposal Org',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );

		$placement = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $placement, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $placement, Placement_Repository::META_SIZE, '728x90' );

		$this->package_id   = $this->package( $placement, 50000, 'USD' );
		$this->euro_package = $this->package( $placement, 30000, 'EUR' );

		$container       = Plugin::instance()->container();
		$this->proposals = $container->get( Proposals::class );
		$this->rows      = $container->get( Proposal_Repository::class );
		$this->rows->install_table();

		$container->get( Org_Repository::class )->flush_cache();
		$container->get( Ownership::class )->flush_cache();

		do_action( 'rest_api_init', rest_get_server() );
	}

	public function test_the_tables_have_the_declared_shape(): void {
		global $wpdb;

		foreach ( Proposal_Schema::columns() as $table => $columns ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion.
			$live = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . $table ) );
			sort( $live );
			sort( $columns );
			$this->assertSame( $columns, $live, $table );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion; the unique keys are "one version number" and "one campaign per line".
			$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $wpdb->prefix . $table ), ARRAY_A );
			$this->assertSame( Proposal_Schema::index_names()[ $table ], array_values( array_unique( array_column( is_array( $keys ) ? $keys : array(), 'Key_name' ) ) ), $table );
		}
	}

	public function test_staff_draft_and_send_at_list_price(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000, 'impressions', 100000 ) ), 'Spring push' );

		$this->assertIsArray( $saved );
		$view = $this->proposals->view( $id );
		$this->assertIsArray( $view );
		$this->assertSame( 'USD', $view['version']['currency'] );
		$this->assertSame( 50000, $view['version']['total_minor'] );
		$this->assertSame( 50000, $view['version']['lines'][0]['list_price_minor'] );
		$this->assertFalse( $view['needs_discount_approval'] );

		$this->assertTrue( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) );

		$after = $this->proposals->view( $id );
		$this->assertIsArray( $after );
		$this->assertSame( Proposal_Rules::SENT, $after['proposal']['state'] );
		$this->assertEqualsWithDelta( time() + 14 * DAY_IN_SECONDS, $after['version']['expires_at_ts'], 5 );
		$this->assertSame( 1, $this->line_rows( $id, 1 ), 'Sending writes the line rows conversion reads.' );
		$this->assertSame( 1, $this->audits( 'proposal.sent', $id ) );
	}

	public function test_a_fixed_package_sets_the_end_date_itself(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$line  = $this->line( 50000 );
		$saved = $this->save( $id, array( array( 'end_ts' => $line['start_ts'] + 400 * DAY_IN_SECONDS ) + $line ) );

		$this->assertIsArray( $saved );
		$view = $this->proposals->view( $id );
		$this->assertIsArray( $view );
		$lines = $view['version']['lines'];
		$this->assertSame( $line['start_ts'] + 30 * DAY_IN_SECONDS - 1, $lines[0]['end_ts'], 'A 30-day package ends 30 local days after it starts.' );
	}

	public function test_a_discount_needs_a_billing_manager_for_exactly_those_terms(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 40000 ) ) );
		$this->assertIsArray( $saved );

		$refused = $this->proposals->send( $id, 1, $saved['terms_hash'], 14 );
		$this->assertWPError( $refused );
		$this->assertSame( 'aggr_proposal_discount_unapproved', $refused->get_error_code() );

		$this->assertSame( 'aggr_forbidden', $this->code( $this->proposals->approve_discount( $id, 1, $saved['terms_hash'], 'Loyal customer' ) ), 'Reviewers do not approve discounts.' );

		wp_set_current_user( $this->admin );
		$this->assertSame( 'aggr_proposal_reason_required', $this->code( $this->proposals->approve_discount( $id, 1, $saved['terms_hash'], '  ' ) ) );
		$this->assertTrue( $this->proposals->approve_discount( $id, 1, $saved['terms_hash'], 'Loyal customer' ) );
		$this->assertSame( 1, $this->audits( 'proposal.discount_approved', $id ) );

		// Changing the terms after approval needs approving again.
		wp_set_current_user( $this->reviewer );
		$changed = $this->save( $id, array( $this->line( 35000 ) ), '', $saved['terms_hash'] );
		$this->assertIsArray( $changed );
		$this->assertSame( 'aggr_proposal_discount_unapproved', $this->code( $this->proposals->send( $id, 1, $changed['terms_hash'], 14 ) ) );

		wp_set_current_user( $this->admin );
		$this->assertTrue( $this->proposals->approve_discount( $id, 1, $changed['terms_hash'], 'Matched a competing offer' ) );

		wp_set_current_user( $this->reviewer );
		$this->assertTrue( $this->proposals->send( $id, 1, $changed['terms_hash'], 7 ) );
	}

	public function test_an_approval_does_not_survive_a_list_price_rise(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 40000 ) ) );
		$this->assertIsArray( $saved );

		wp_set_current_user( $this->admin );
		$this->assertTrue( $this->proposals->approve_discount( $id, 1, $saved['terms_hash'], 'Intro rate' ) );

		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 90000 );

		wp_set_current_user( $this->reviewer );
		$refused = $this->proposals->send( $id, 1, $saved['terms_hash'], 14 );
		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $refused ), 'The list price changed; the line must be saved again.' );

		$resaved = $this->save( $id, array( $this->line( 40000 ) ), '', $saved['terms_hash'] );
		$this->assertIsArray( $resaved );
		$this->assertNotSame( $saved['terms_hash'], $resaved['terms_hash'] );
		$this->assertSame( 'aggr_proposal_discount_unapproved', $this->code( $this->proposals->send( $id, 1, $resaved['terms_hash'], 14 ) ), 'A wider discount is not covered by the old approval.' );
	}

	public function test_a_stale_editor_is_refused(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$empty = $this->hash( $id );
		$first = $this->save( $id, array( $this->line( 50000 ) ), '', $empty );
		$this->assertIsArray( $first );

		$second = $this->save( $id, array( $this->line( 60000 ) ), '', $empty );
		$this->assertSame( 'aggr_proposal_stale', $this->code( $second ) );
		$this->assertSame( 'aggr_proposal_stale', $this->code( $this->proposals->send( $id, 1, $empty, 14 ) ) );

		$view = $this->proposals->view( $id );
		$this->assertIsArray( $view );
		$this->assertSame( 50000, $view['version']['total_minor'], 'The first save stands.' );
	}

	public function test_the_database_refuses_a_write_that_lost_a_race(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$empty = $this->hash( $id );
		$saved = $this->save( $id, array( $this->line( 50000 ) ), '', $empty );
		$this->assertIsArray( $saved );

		$version = $this->rows->version( $id, 1 );
		$this->assertIsArray( $version );

		// A second editor read the empty draft before the first save landed.
		$this->assertFalse( $this->rows->save_draft( $version['id'], $empty, 'USD', array(), '', Proposal_Rules::terms_hash( array(), 'USD', '' ) ) );
		$this->assertFalse( $this->rows->approve_discount( $version['id'], $empty, $this->admin, 'Stale', time() ) );
		$this->assertFalse( $this->rows->mark_sent( $version['id'], $empty, $this->reviewer, time(), time() + DAY_IN_SECONDS ) );

		$after = $this->rows->version( $id, 1 );
		$this->assertIsArray( $after );
		$this->assertSame( $saved['terms_hash'], $after['terms_hash'] );
		$this->assertSame( 0, $after['sent_at_ts'] );
		$this->assertSame( 0, $after['discount_approved_by'] );

		$this->assertTrue( $this->rows->mark_sent( $version['id'], $saved['terms_hash'], $this->reviewer, time(), time() + DAY_IN_SECONDS ) );
		$this->assertFalse( $this->rows->mark_sent( $version['id'], $saved['terms_hash'], $this->admin, time() + 60, time() + 2 * DAY_IN_SECONDS ), 'A version is sent once.' );
		$this->assertFalse( $this->rows->save_draft( $version['id'], $saved['terms_hash'], 'USD', array(), 'Edited', Proposal_Rules::terms_hash( array(), 'USD', 'Edited' ) ), 'A sent version is never edited.' );
	}

	public function test_a_sent_version_is_revised_never_edited(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000 ) ), 'First offer' );
		$this->assertIsArray( $saved );
		$this->assertTrue( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) );

		$revised = $this->save( $id, array( $this->line( 55000 ) ), 'Second offer', $saved['terms_hash'], 1 );
		$this->assertIsArray( $revised );
		$this->assertSame( 2, $revised['version'] );

		$view = $this->proposals->view( $id );
		$this->assertIsArray( $view );
		$this->assertSame( Proposal_Rules::DRAFT, $view['proposal']['state'], 'The revision withdraws the sent offer from acceptance.' );

		$first = $this->rows->version( $id, 1 );
		$this->assertIsArray( $first );
		$this->assertSame( $saved['terms_hash'], $first['terms_hash'] );
		$this->assertSame( 'First offer', $first['note'] );
		$this->assertSame( 50000, $first['lines'][0]['price_minor'] );
	}

	public function test_lines_are_validated(): void {
		wp_set_current_user( $this->reviewer );

		$id = $this->create();

		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $this->save( $id, array( $this->line( 50000 ), array( 'package_id' => $this->euro_package ) + $this->line( 30000 ) ) ) ), 'One currency per proposal.' );
		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $this->save( $id, array( array( 'start_ts' => strtotime( '-3 days' ) ) + $this->line( 50000 ) ) ) ), 'No flights in the past.' );
		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $this->save( $id, array( $this->line( 50000, 'conversions', 10 ) ) ) ) );
		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $this->save( $id, array( $this->line( 50000, 'clicks', 0 ) ) ) ) );
		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $this->save( $id, array( array( 'package_id' => 999999 ) + $this->line( 50000 ) ) ) ) );
		$this->assertSame( 'aggr_proposal_line_invalid', $this->code( $this->save( $id, array( $this->line( -1 ) ) ) ) );
		$this->assertSame( 'aggr_proposal_too_many_lines', $this->code( $this->save( $id, array_fill( 0, Proposal_Rules::MAX_LINES + 1, $this->line( 50000 ) ) ) ) );

		$this->assertIsArray( $this->save( $id, array_fill( 0, Proposal_Rules::MAX_LINES, $this->line( 50000 ) ) ) );
		$this->assertSame( 'aggr_proposal_empty', $this->code( $this->emptied_send( $id ) ) );
	}

	public function test_only_staff_manage_proposals(): void {
		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->proposals->create( $this->org_id ) ) );

		wp_set_current_user( $this->reviewer );
		$id = $this->create();

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->proposals->view( $id ) ) );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->proposals->withdraw( $id ) ) );

		foreach ( array( array( 'GET', '/aggr/v1/proposals' ), array( 'GET', '/aggr/v1/proposals/' . $id ), array( 'POST', '/aggr/v1/proposals/' . $id . '/withdraw' ) ) as [ $method, $path ] ) {
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( $method, $path ) )->get_status(), $path );
		}

		wp_set_current_user( $this->reviewer );
		$this->assertSame( 'aggr_proposal_owner_invalid', $this->code( $this->proposals->create( $this->org_id, $this->advertiser ) ), 'An advertiser cannot own a proposal.' );
		$this->assertSame( 'aggr_proposal_org_invalid', $this->code( $this->proposals->create( 999999 ) ) );
	}

	public function test_withdrawn_proposals_are_closed(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );

		$this->assertTrue( $this->proposals->withdraw( $id ) );
		$this->assertSame( 'aggr_proposal_closed', $this->code( $this->proposals->withdraw( $id ) ) );
		$this->assertSame( 'aggr_proposal_closed', $this->code( $this->save( $id, array( $this->line( 50000 ) ), '', $saved['terms_hash'] ) ) );
		$this->assertSame( 'aggr_proposal_not_draft', $this->code( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) ) );
		$this->assertSame( 1, $this->audits( 'proposal.withdrawn', $id ) );
	}

	public function test_lapsed_offers_expire_once(): void {
		global $wpdb;

		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );
		$this->assertTrue( $this->proposals->send( $id, 1, $saved['terms_hash'], 1 ) );

		$this->assertSame( 0, $this->proposals->expire_due(), 'Not yet.' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Moving the expiry into the past.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at_ts = %d WHERE proposal_id = %d', $this->rows->versions_table(), time() - 1, $id ) );

		$this->assertSame( 1, $this->proposals->expire_due() );
		$this->assertSame( 0, $this->proposals->expire_due() );

		$view = $this->proposals->view( $id );
		$this->assertIsArray( $view );
		$this->assertSame( Proposal_Rules::EXPIRED, $view['proposal']['state'] );
		$this->assertSame( 1, $this->audits( 'proposal.expired', $id ) );
		$this->assertSame( $this->org_id, $this->audit_org( 'proposal.expired', $id ), 'The expiry is filed under its organization.' );

		// An expired offer can be re-sent as a new version.
		$revised = $this->save( $id, array( $this->line( 50000 ) ), '', $saved['terms_hash'], 1 );
		$this->assertIsArray( $revised );
		$this->assertSame( 2, $revised['version'] );
		$this->assertTrue( $this->proposals->send( $id, 2, $revised['terms_hash'], 14 ) );
	}

	public function test_an_interrupted_send_is_finished_by_sending_again(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );
		$version = $this->rows->version( $id, 1 );
		$this->assertIsArray( $version );

		// The earlier attempt froze the version and stopped there.
		$this->assertTrue( $this->rows->mark_sent( $version['id'], $saved['terms_hash'], $this->reviewer, time(), time() + 7 * DAY_IN_SECONDS ) );
		$this->assertSame( Proposal_Rules::DRAFT, $this->rows->find( $id )['state'] ?? '' );
		$this->assertSame( 0, $this->line_rows( $id, 1 ) );

		$this->assertTrue( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) );
		$this->assertSame( Proposal_Rules::SENT, $this->rows->find( $id )['state'] ?? '' );
		$this->assertSame( 1, $this->line_rows( $id, 1 ), 'Finishing writes the line rows.' );
		$this->assertSame( 1, $this->audits( 'proposal.sent', $id ) );
		$this->assertSame( 'aggr_proposal_not_draft', $this->code( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) ), 'Sent once.' );

		// A send whose line rows could not be written stays a draft and is
		// finished by trying again.
		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );
		$fail = static fn ( string $query ): string => str_contains( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, 'aggr_proposal_lines' ) ? 'SELECT broken FROM nowhere_at_all' : $query;
		add_filter( 'query', $fail );
		$this->assertSame( 'aggr_proposal_not_sent', $this->code( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) ) );
		remove_filter( 'query', $fail );
		$this->assertSame( Proposal_Rules::DRAFT, $this->rows->find( $id )['state'] ?? '' );
		$this->assertSame( 0, $this->audits( 'proposal.sent', $id ) );
		$this->assertTrue( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) );
		$this->assertSame( 1, $this->line_rows( $id, 1 ) );

		// One that stopped so long ago that its offer lapsed is revised instead.
		$id    = $this->create();
		$saved = $this->save( $id, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );
		$version = $this->rows->version( $id, 1 );
		$this->assertIsArray( $version );
		$this->assertTrue( $this->rows->mark_sent( $version['id'], $saved['terms_hash'], $this->reviewer, time() - 2 * DAY_IN_SECONDS, time() - DAY_IN_SECONDS ) );
		$this->assertSame( 'aggr_proposal_not_draft', $this->code( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) ) );
		$this->assertSame( 0, $this->line_rows( $id, 1 ) );
	}

	public function test_the_staff_list_is_staff_only_and_filtered_by_state(): void {
		wp_set_current_user( $this->reviewer );

		$draft = $this->create();
		$sent  = $this->create();
		$saved = $this->save( $sent, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );
		$this->assertTrue( $this->proposals->send( $sent, 1, $saved['terms_hash'], 14 ) );

		$page = $this->proposals->page( Proposal_Rules::SENT, 1, 25 );
		$this->assertIsArray( $page );
		$this->assertSame( array( $sent ), array_column( $page['rows'], 'id' ) );
		$this->assertSame( 1, $page['total'] );

		$all = $this->proposals->page( '', 1, 25 );
		$this->assertIsArray( $all );
		$this->assertEqualsCanonicalizing( array( $draft, $sent ), array_column( $all['rows'], 'id' ) );

		$this->assertSame( 'aggr_proposal_state_invalid', $this->code( $this->proposals->page( 'bogus', 1, 25 ) ) );

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 'aggr_forbidden', $this->code( $this->proposals->page( '', 1, 25 ) ) );
	}

	public function test_staff_find_a_proposal_by_organization_or_number(): void {
		wp_set_current_user( $this->reviewer );

		$first  = $this->create();
		$other  = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				// As WordPress stores it for somebody who may not post raw HTML.
				'post_title'  => 'Arts &amp; Culture 100%',
			)
		);
		$second = $this->proposals->create( $other );
		$this->assertIsInt( $second );
		$saved = $this->save( $first, array( $this->line( 50000 ) ) );
		$this->assertIsArray( $saved );
		$this->assertTrue( $this->proposals->send( $first, 1, $saved['terms_hash'], 14 ) );

		$found = function ( string $search, string $state = '' ): array {
			$response = rest_do_request(
				$this->rest(
					'GET',
					'/aggr/v1/proposals',
					array(
						'search' => $search,
						'state'  => $state,
					)
				)
			);
			$this->assertSame( 200, $response->get_status(), $search );
			$this->assertSame( count( $response->get_data()['rows'] ), $response->get_data()['total'] );

			return array_column( $response->get_data()['rows'], 'id' );
		};

		$this->assertSame( array( $first ), $found( 'proposal o' ) );
		$this->assertSame( array( $second ), $found( 'Arts & Cul' ), 'Found however its ampersand was stored.' );
		$this->assertSame( array( $second ), $found( '100%' ) );
		$this->assertSame( array(), $found( 'P%l' ), 'A typed % is a percent sign, not anything at all.' );
		$this->assertSame( array( $second ), $found( '#' . $second ) );
		$this->assertContains( $first, $found( (string) $first ) );
		$this->assertSame( array(), $found( 'nobody' ) );
		$this->assertCount( 2, $found( ' ' ) );

		// Together with a state, both hold.
		$this->assertSame( array( $first ), $found( 'proposal o', Proposal_Rules::SENT ) );
		$this->assertSame( array(), $found( 'Arts', Proposal_Rules::SENT ) );

		$this->assertSame( 400, rest_do_request( $this->rest( 'GET', '/aggr/v1/proposals', array( 'search' => str_repeat( 'a', 101 ) ) ) )->get_status() );

		wp_set_current_user( $this->advertiser );
		$this->assertSame( 403, rest_do_request( $this->rest( 'GET', '/aggr/v1/proposals', array( 'search' => 'proposal' ) ) )->get_status() );
	}

	/** What "Send again" does: the same lines saved as a new version, then sent. */
	public function test_an_offer_that_ran_out_can_be_sent_again_unchanged(): void {
		wp_set_current_user( $this->reviewer );

		$id    = $this->create();
		$lines = array( $this->line( 50000 ) );
		$saved = $this->save( $id, $lines );
		$this->assertIsArray( $saved );
		$this->assertTrue( $this->proposals->send( $id, 1, $saved['terms_hash'], 14 ) );
		$this->assertTrue( $this->rows->transition( $id, array( Proposal_Rules::SENT ), Proposal_Rules::EXPIRED, time() ) );

		$again = $this->save( $id, $lines );
		$this->assertIsArray( $again );
		$this->assertSame( 2, $again['version'] );
		$this->assertSame( $saved['terms_hash'], $again['terms_hash'], 'The terms changed on the way.' );
		$this->assertTrue( $this->proposals->send( $id, 2, $again['terms_hash'], 7 ) );

		$proposal = $this->rows->find( $id );
		$this->assertIsArray( $proposal );
		$this->assertSame( Proposal_Rules::SENT, $proposal['state'] );
		$this->assertSame( 2, $proposal['sent_version'] );
	}

	public function test_rest_dates_are_read_in_the_site_timezone(): void {
		update_option( 'timezone_string', 'America/Denver' );
		wp_set_current_user( $this->reviewer );

		$created = rest_do_request( $this->rest( 'POST', '/aggr/v1/proposals', array( 'org_id' => $this->org_id ) ) );
		$this->assertSame( 201, $created->get_status() );
		$data = $created->get_data();
		$id   = (int) $data['proposal']['id'];

		$start = ( new \DateTimeImmutable( '+10 days', wp_timezone() ) )->format( 'Y-m-d' );
		$saved = rest_do_request(
			$this->rest(
				'PUT',
				'/aggr/v1/proposals/' . $id . '/draft',
				array(
					'version'    => 1,
					'terms_hash' => $data['version']['terms_hash'],
					'note'       => '<b>Hi</b>',
					'lines'      => array(
						array(
							'package_id'  => $this->package_id,
							'start_date'  => $start,
							'price_minor' => 50000,
						),
					),
				)
			)
		);
		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$body = $saved->get_data();

		$this->assertSame( ( new \DateTimeImmutable( $start . ' 00:00:00', wp_timezone() ) )->getTimestamp(), $body['version']['lines'][0]['start_ts'] );
		$this->assertSame( $start, $body['version']['lines'][0]['start_date'] );
		$this->assertSame( 'Hi', $body['version']['note'], 'Markup is stripped from the note.' );

		$this->assertSame(
			400,
			rest_do_request(
				$this->rest(
					'POST',
					'/aggr/v1/proposals/' . $id . '/send',
					array(
						'version'      => 1,
						'terms_hash'   => $body['version']['terms_hash'],
						'expires_days' => 91,
					)
				)
			)->get_status()
		);
		$this->assertSame(
			200,
			rest_do_request(
				$this->rest(
					'POST',
					'/aggr/v1/proposals/' . $id . '/send',
					array(
						'version'      => 1,
						'terms_hash'   => $body['version']['terms_hash'],
						'expires_days' => 30,
					)
				)
			)->get_status()
		);

		$this->assertSame(
			403,
			rest_do_request(
				$this->rest(
					'POST',
					'/aggr/v1/proposals/' . $id . '/discount-approval',
					array(
						'version'    => 1,
						'terms_hash' => $body['version']['terms_hash'],
						'reason'     => 'x',
					)
				)
			)->get_status(),
			'Reviewers cannot reach the approval route.'
		);

		$list = rest_do_request( $this->rest( 'GET', '/aggr/v1/proposals', array( 'state' => 'sent' ) ) );
		$this->assertSame( array( $id ), array_column( $list->get_data()['rows'], 'id' ) );
	}

	/**
	 * A package fixture.
	 *
	 * @param int    $placement Placement it includes.
	 * @param int    $price     List price, minor units.
	 * @param string $currency  Currency.
	 * @return int
	 */
	private function package( int $placement, int $price, string $currency ): int {
		$id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
			)
		);
		add_post_meta( $id, Package_Repository::META_PLACEMENT_ID, $placement );
		update_post_meta( $id, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $id, Package_Repository::META_PRICE_CENTS, $price );
		update_post_meta( $id, Package_Repository::META_CURRENCY, $currency );
		update_post_meta( $id, Package_Repository::META_IS_ACTIVE, 1 );

		return $id;
	}

	/** Creates a proposal as the current user, failing the test if refused. */
	private function create(): int {
		$id = $this->proposals->create( $this->org_id );
		$this->assertIsInt( $id );

		return $id;
	}

	/**
	 * One line on the default package, starting at a site-local midnight ten days out.
	 *
	 * @param int    $price  Agreed price.
	 * @param string $goal   Goal type.
	 * @param int    $amount Goal quantity.
	 * @return array<string, int|string>
	 */
	private function line( int $price, string $goal = '', int $amount = 0 ): array {
		return array(
			'package_id'  => $this->package_id,
			'start_ts'    => ( new \DateTimeImmutable( 'today +10 days', wp_timezone() ) )->getTimestamp(),
			'end_ts'      => 0,
			'price_minor' => $price,
			'goal_type'   => $goal,
			'goal_amount' => $amount,
		);
	}

	/**
	 * Saves lines against the hash and version given, or the current ones.
	 *
	 * @param int                              $id      Proposal.
	 * @param list<array<string, int|string>> $lines   Lines.
	 * @param string                           $note    Note.
	 * @param string|null                      $hash    Hash the editor read.
	 * @param int|null                         $version Version the editor read.
	 * @return array{version: int, terms_hash: string}|WP_Error
	 */
	private function save( int $id, array $lines, string $note = '', ?string $hash = null, ?int $version = null ): array|WP_Error {
		$proposal = $this->rows->find( $id );
		$this->assertIsArray( $proposal );

		return $this->proposals->save( $id, $version ?? $proposal['current_version'], $hash ?? $this->hash( $id ), $lines, $note );
	}

	/** The current version's terms hash. */
	private function hash( int $id ): string {
		$proposal = $this->rows->find( $id );
		$this->assertIsArray( $proposal );
		$version = $this->rows->version( $id, $proposal['current_version'] );
		$this->assertIsArray( $version );

		return $version['terms_hash'];
	}

	/**
	 * Empties the draft, then tries to send it.
	 *
	 * @param int $id Proposal.
	 * @return true|WP_Error
	 */
	private function emptied_send( int $id ): bool|WP_Error {
		$emptied = $this->save( $id, array() );
		$this->assertIsArray( $emptied );

		return $this->proposals->send( $id, 1, $emptied['terms_hash'], 14 );
	}

	/**
	 * A REST request with JSON-ish params.
	 *
	 * @param string               $method Method.
	 * @param string               $path   Route.
	 * @param array<string, mixed> $params Parameters.
	 * @return WP_REST_Request
	 */
	private function rest( string $method, string $path, array $params ): WP_REST_Request {
		$request = new WP_REST_Request( $method, $path );

		if ( 'GET' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}

		return $request;
	}

	/** Line rows written for one version. */
	private function line_rows( int $id, int $version ): int {
		global $wpdb;

		$row = $this->rows->version( $id, $version );
		$this->assertIsArray( $row );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE version_id = %d', $this->rows->lines_table(), $row['id'] ) );
	}

	/** Audit rows of one event for one proposal. */
	private function audits( string $event, int $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}aggr_audit_log WHERE event = %s AND object_type = 'proposal' AND object_id = %d", $event, $id ) );
	}

	/** The organization an audit event was filed under. */
	private function audit_org( string $event, int $id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test assertion.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT org_id FROM {$wpdb->prefix}aggr_audit_log WHERE event = %s AND object_type = 'proposal' AND object_id = %d", $event, $id ) );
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
