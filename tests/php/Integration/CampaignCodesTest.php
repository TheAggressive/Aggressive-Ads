<?php
/**
 * Discount codes on campaigns, from the form to the ledger's price.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Admin\Campaign_Code_Data;
use Aggressive\Ads\Admin\Review_Data;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Domain\Transition_Table;
use Aggressive\Ads\Install\Campaign_Code_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Code_View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Rate_Limiter;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Code_Manager;
use Aggressive\Ads\Workflow\Campaign_Codes;
use Aggressive\Ads\Workflow\Campaign_Copier;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Draft_Price;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A code lowers the campaign's one stored price, counts when the campaign is
 * submitted, and comes back when it ends without running. The fixture package
 * costs USD 450.00.
 */
final class CampaignCodesTest extends WP_UnitTestCase {

	use RunningCampaignFixtures;

	/**
	 * The workflow.
	 *
	 * @var Campaign_Codes
	 */
	private Campaign_Codes $codes;

	/**
	 * Persistence.
	 *
	 * @var Campaign_Code_Repository
	 */
	private Campaign_Code_Repository $rows;

	/**
	 * Campaigns.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_running_campaign();

		$container       = Plugin::instance()->container();
		$this->codes     = $container->get( Campaign_Codes::class );
		$this->rows      = $container->get( Campaign_Code_Repository::class );
		$this->campaigns = $container->get( Campaign_Repository::class );
		$container->get( Renewal_Repository::class )->install_table();

		wp_set_current_user( $this->advertiser );
	}

	public function tear_down(): void {
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Stores a 20 percent code open now, with some terms changed.
	 *
	 * @param array<string, mixed> $over Differences.
	 * @return int Its id.
	 */
	private function code( array $over = array() ): int {
		$id = $this->rows->create(
			$over + array(
				'code'         => 'SPRING20',
				'percent'      => 20,
				'amount_minor' => 0,
				'currency'     => '',
				'package_ids'  => array(),
				'first_only'   => false,
				'starts_at'    => 0,
				'ends_at'      => time() + self::DAY,
				'max_uses'     => 0,
				'max_per_org'  => 0,
				'note'         => '',
			),
			1,
			time()
		);

		$this->assertGreaterThan( 0, $id );

		return $id;
	}

	/**
	 * Enters a code on a campaign from an up-to-date page.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $typed       Code.
	 * @return int|WP_Error
	 */
	private function enter( int $campaign_id, string $typed = 'SPRING20' ): int|WP_Error {
		return $this->codes->enter( $campaign_id, $typed, $this->campaigns->autosave_revision( $campaign_id ) );
	}

	/**
	 * Moves a campaign as someone.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $to          Status.
	 * @param int    $user        Who; the advertiser when 0.
	 * @param string $notes       Review notes, where a move needs them.
	 * @return true|WP_Error
	 */
	private function move( int $campaign_id, string $to, int $user = 0, string $notes = '' ): bool|WP_Error {
		wp_set_current_user( $user > 0 ? $user : $this->advertiser );
		$moved = Plugin::instance()->container()->get( Campaign_State_Machine::class )->apply( $campaign_id, $to, '' === $notes ? array() : array( 'review_notes' => $notes ) );
		wp_set_current_user( $this->advertiser );

		return $moved;
	}

	/**
	 * A user with a role.
	 *
	 * @param string $role Role.
	 */
	private function user( string $role ): int {
		return (int) self::factory()->user->create( array( 'role' => $role ) );
	}

	/**
	 * The state of a campaign's use, or empty.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function state( int $campaign_id ): string {
		$used = $this->rows->use_for( $campaign_id );

		return is_array( $used ) ? $used['state'] : '';
	}

	/**
	 * A refusal's code.
	 *
	 * @param mixed $result Result.
	 */
	private function refusal( mixed $result ): string {
		return $result instanceof WP_Error ? (string) $result->get_error_code() : '';
	}

	/**
	 * Makes the fixtures' advertiser someone from a new organization.
	 *
	 * @return int The organization.
	 */
	private function switch_advertiser(): int {
		$this->advertiser = $this->user( Roles::ADVERTISER );
		$this->org_id     = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);
		update_post_meta( $this->org_id, Org_Repository::META_OWNER_USER, $this->advertiser );
		Plugin::instance()->container()->get( Org_Repository::class )->flush_cache();
		Plugin::instance()->container()->get( Ownership::class )->flush_cache();
		wp_set_current_user( $this->advertiser );

		return $this->org_id;
	}

	/**
	 * A package on the fixture placement.
	 *
	 * @param int    $price    Minor units.
	 * @param string $currency Currency.
	 */
	private function package( int $price, string $currency = 'USD' ): int {
		$package = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => 'Other package',
			)
		);

		add_post_meta( $package, Package_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $package, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $package, Package_Repository::META_PRICE_CENTS, $price );
		update_post_meta( $package, Package_Repository::META_CURRENCY, $currency );
		update_post_meta( $package, Package_Repository::META_IS_ACTIVE, 1 );

		return $package;
	}

	public function test_both_tables_have_the_declared_shape(): void {
		global $wpdb;

		foreach ( Campaign_Code_Schema::columns() as $table => $columns ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion.
			$stored = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $wpdb->prefix . $table ) );
			// Columns added by an upgrade are last, so the order is not part of the shape.
			$this->assertEqualsCanonicalizing( $columns, $stored );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema assertion; the unique campaign key is "one code each".
			$keys = (array) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $wpdb->prefix . $table ), ARRAY_A );
			$this->assertEqualsCanonicalizing( Campaign_Code_Schema::index_names()[ $table ], array_values( array_unique( array_column( $keys, 'Key_name' ) ) ) );
		}
	}

	public function test_entering_a_code_lowers_the_price_everywhere_and_counts_nothing_yet(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$code     = $this->code( array( 'max_uses' => 1 ) );
		$before   = $this->campaigns->autosave_revision( $campaign );

		$this->assertSame( $before + 1, $this->enter( $campaign, ' spring 20 ' ) );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertSame( 36000, (int) ( Plugin::instance()->container()->get( Line_Item_Repository::class )->default_for_campaign( $campaign )['budget_cents'] ?? 0 ) );
		$this->assertSame( Campaign_Code_Rules::ENTERED, $this->state( $campaign ) );
		$this->assertSame( array( $code => 0 ), $this->rows->counts( array( $code ) ) );

		$this->assertSame(
			array(
				'accepts' => true,
				'code'    => 'SPRING20',
				'prepaid' => false,
				'dropped' => '',
				'list'    => 'USD 450.00',
				'saving'  => 'USD 90.00',
				'change'  => null,
			),
			Plugin::instance()->container()->get( Code_View_Data::class )->for_campaign( $campaign )
		);

		// The price and the code's id are on record; the code itself is not.
		$log = wp_json_encode( ( new Audit_Repository() )->for_object( 'campaign', $campaign, $this->org_id ) );
		$this->assertStringContainsString( 'campaign.code_entered', (string) $log );
		$this->assertStringNotContainsStringIgnoringCase( 'SPRING20', (string) $log );
	}

	public function test_saving_the_package_again_keeps_the_discount_and_the_price(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->code();
		$this->assertIsInt( $this->enter( $campaign ) );

		// Going back a step and pressing Continue posts the package again.
		$save = fn ( int $package ) => $this->editor->save( $campaign, array( 'package_id' => $package ), $this->campaigns->autosave_revision( $campaign ) );
		$this->assertIsInt( $save( $this->package_id ) );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $campaign ) );

		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, 50000 );
		$this->assertIsInt( $save( $this->package_id ) );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $campaign ), 'A price that moved waits to be agreed.' );

		$this->assertIsInt( $save( $this->package( 10000 ) ), 'A code for every package follows the draft to another.' );
		$this->assertSame( 8000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ), 'The price recorded is the price carried.' );
	}

	public function test_a_package_the_code_does_not_cover_ends_it_at_the_full_price(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->code( array( 'package_ids' => array( $this->package_id ) ) );
		$this->assertIsInt( $this->enter( $campaign ) );

		$this->assertIsInt( $this->editor->save( $campaign, array( 'package_id' => $this->package( 90000 ) ), $this->campaigns->autosave_revision( $campaign ) ) );
		$this->assertSame( 90000, $this->campaigns->budget_cents( $campaign ) );

		$panel = Plugin::instance()->container()->get( Code_View_Data::class )->for_campaign( $campaign );
		$this->assertSame( array( '', 'SPRING20' ), array( $panel['code'], $panel['dropped'] ), 'The advertiser is told which code went.' );

		// Back to the covered package: the code does not quietly return, and can be entered again.
		$this->assertIsInt( $this->editor->save( $campaign, array( 'package_id' => $this->package_id ), $this->campaigns->autosave_revision( $campaign ) ) );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertIsInt( $this->enter( $campaign ) );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $campaign ) );
	}

	public function test_every_code_that_will_not_work_gets_one_answer(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$other    = $this->package( 10000 );
		$amount   = array(
			'percent'      => 0,
			'amount_minor' => 45000,
			'currency'     => 'USD',
		);

		$ended = $this->code( array( 'code' => 'ENDED' ) );
		$this->assertTrue( $this->rows->end( $ended ) );
		$this->code(
			array(
				'code'      => 'EXPIRED',
				'starts_at' => time() - 100,
				'ends_at'   => time() - 1,
			)
		);
		$this->code(
			array(
				'code'      => 'FUTURE',
				'starts_at' => time() + 100,
			)
		);
		$this->code(
			array(
				'code'        => 'ELSEWHERE',
				'package_ids' => array( $other ),
			)
		);
		$this->code( array( 'code' => 'WHOLEPRICE' ) + $amount );
		$this->code(
			array(
				'code'     => 'EUROS',
				'currency' => 'EUR',
			) + array( 'amount_minor' => 100 ) + $amount
		);

		$answers = array();

		foreach ( array( 'NOSUCHCODE', '%', '', 'ENDED', 'EXPIRED', 'FUTURE', 'ELSEWHERE', 'WHOLEPRICE', 'EUROS' ) as $typed ) {
			$refused = $this->enter( $campaign, $typed );
			$this->assertInstanceOf( WP_Error::class, $refused, $typed );
			$answers[] = array( $refused->get_error_code(), $refused->get_error_message(), $refused->get_error_data() );
		}

		$this->assertSame( 'aggr_code_refused', $answers[0][0] );
		$this->assertCount( 1, array_unique( $answers, SORT_REGULAR ), 'Which reason it was is what a guesser wants to know.' );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertSame( '', $this->state( $campaign ) );
	}

	public function test_the_last_use_goes_to_whoever_submits_first(): void {
		$first = $this->complete_campaign( 'First' );
		$code  = $this->code( array( 'max_uses' => 1 ) );
		$this->assertIsInt( $this->enter( $first ) );
		$winner = $this->advertiser;

		$this->switch_advertiser();
		$second = $this->complete_campaign( 'Second' );
		$this->assertIsInt( $this->enter( $second ), 'A draft holds nothing, so both may have it.' );

		$this->assertTrue( $this->move( $first, Post_Statuses::SUBMITTED, $winner ) );
		$this->assertSame( array( $code => 1 ), $this->rows->counts( array( $code ) ) );

		$this->assertSame( 'aggr_code_gone', $this->refusal( $this->move( $second, Post_Statuses::SUBMITTED ) ) );
		$this->assertSame( Post_Statuses::DRAFT, $this->campaigns->status( $second ), 'The loser keeps the draft.' );

		// Without the code it submits, at the package's price.
		$this->assertIsInt( $this->codes->remove( $second, $this->campaigns->autosave_revision( $second ) ) );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $second ) );
		$this->assertTrue( $this->move( $second, Post_Statuses::SUBMITTED ) );

		$third = $this->complete_campaign( 'Third' );
		$this->assertSame( 'aggr_code_refused', $this->refusal( $this->enter( $third ) ), 'A code with none left cannot be entered.' );
	}

	public function test_counting_and_taking_happen_under_the_codes_own_lock(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->code( array( 'max_uses' => 1 ) );
		$this->assertIsInt( $this->enter( $campaign ) );

		$steps = array();
		$watch = function ( string $query ) use ( &$steps ): string {
			$step = match ( true ) {
				str_contains( $query, 'RELEASE_LOCK' ) && str_contains( $query, 'aggr_code_' ) => 'unlock',
				str_contains( $query, 'GET_LOCK' ) && str_contains( $query, 'aggr_code_' ) => 'lock',
				str_contains( $query, 'every_use' ) => 'count',
				str_starts_with( $query, 'UPDATE' ) && str_contains( $query, $this->rows->uses_table() ) => 'take',
				default => '',
			};

			if ( '' !== $step ) {
				$steps[] = $step;
			}

			return $query;
		};

		add_filter( 'query', $watch );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		remove_filter( 'query', $watch );

		$this->assertSame( array( 'lock', 'count', 'take', 'unlock' ), $steps );
	}

	public function test_a_use_that_cannot_be_counted_stops_the_submission(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->code( array( 'max_uses' => 1 ) );
		$this->assertIsInt( $this->enter( $campaign ) );

		foreach ( array( 'every_use', 'aggr_code_', 'FROM `' . $this->rows->uses_table() . '` WHERE campaign_id' ) as $broken ) {
			$break = static fn ( string $query ): string => str_contains( $query, $broken ) ? 'SELECT broken FROM nowhere_at_all' : $query;

			$GLOBALS['wpdb']->suppress_errors( true );
			add_filter( 'query', $break );
			$refused = $this->move( $campaign, Post_Statuses::SUBMITTED );
			remove_filter( 'query', $break );
			$GLOBALS['wpdb']->suppress_errors( false );

			$this->assertInstanceOf( WP_Error::class, $refused, $broken );
			$this->assertSame( Post_Statuses::DRAFT, $this->campaigns->status( $campaign ) );
			$this->assertSame( Campaign_Code_Rules::ENTERED, $this->state( $campaign ) );
		}
	}

	public function test_an_advertisers_own_limit_is_counted_apart_from_others(): void {
		$first = $this->complete_campaign( 'First' );
		$this->code( array( 'max_per_org' => 1 ) );
		$this->assertIsInt( $this->enter( $first ) );
		$this->assertTrue( $this->move( $first, Post_Statuses::SUBMITTED ) );

		$this->assertSame( 'aggr_code_refused', $this->refusal( $this->enter( $this->complete_campaign( 'Again' ) ) ) );

		$this->switch_advertiser();
		$this->assertIsInt( $this->enter( $this->complete_campaign( 'Someone else' ) ) );
	}

	public function test_a_first_campaign_code_is_for_the_first_campaign(): void {
		$one = $this->complete_campaign( 'One' );
		$two = $this->complete_campaign( 'Two' );
		$this->code( array( 'first_only' => true ) );

		// Neither has been bought, so either could be the first.
		$this->assertIsInt( $this->enter( $one ) );
		$this->assertIsInt( $this->enter( $two ) );
		$this->assertTrue( $this->move( $one, Post_Statuses::SUBMITTED ) );
		$this->assertSame( 'aggr_code_gone', $this->refusal( $this->move( $two, Post_Statuses::SUBMITTED ) ) );

		// A campaign that never ran was not a first campaign; one that did was.
		$this->assertTrue( $this->move( $one, Post_Statuses::DRAFT ) );
		$this->assertTrue( $this->move( $one, Post_Statuses::CANCELLED ) );
		$this->assertFalse( $this->rows->has_bought( $this->org_id, $two ) );
		update_post_meta( $one, Campaign_Repository::META_FIRST_LIVE_AT, time() );
		$this->assertTrue( $this->rows->has_bought( $this->org_id, $two ) );
		$this->assertSame( 'aggr_code_gone', $this->refusal( $this->move( $two, Post_Statuses::SUBMITTED ) ) );

		// A purchase history that cannot be read is not an empty one.
		delete_post_meta( $one, Campaign_Repository::META_FIRST_LIVE_AT );
		$this->assertFalse( $this->rows->has_bought( $this->org_id, $two ) );
		$break = static fn ( string $query ): string => str_contains( $query, 'ran.meta_value' ) ? 'SELECT broken FROM nowhere_at_all' : $query;
		$GLOBALS['wpdb']->suppress_errors( true );
		add_filter( 'query', $break );
		$bought = $this->rows->has_bought( $this->org_id, $two );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( false );
		$this->assertTrue( $bought );
	}

	public function test_a_code_ended_before_submission_refuses_and_one_already_held_is_honored(): void {
		$early = $this->complete_campaign( 'Early' );
		$late  = $this->complete_campaign( 'Late' );
		$code  = $this->code();
		$this->assertIsInt( $this->enter( $early ) );
		$this->assertIsInt( $this->enter( $late ) );

		$this->assertTrue( $this->move( $early, Post_Statuses::SUBMITTED ) );
		$this->assertTrue( $this->rows->end( $code ) );
		$this->assertSame( 'aggr_code_gone', $this->refusal( $this->move( $late, Post_Statuses::SUBMITTED ) ) );

		// Sent back for changes, the first was sold at this price already.
		$this->assertTrue( $this->move( $early, Post_Statuses::CHANGES, $this->user( Roles::REVIEWER ), 'A sharper image, please.' ) );
		$this->assertSame( Campaign_Code_Rules::HELD, $this->state( $early ) );
		$this->assertIsInt( $this->editor->save( $early, array( 'package_id' => $this->package_id ), $this->campaigns->autosave_revision( $early ) ) );
		$this->assertTrue( $this->move( $early, Post_Statuses::SUBMITTED ) );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $early ) );
		$this->assertSame( array( $code => 1 ), $this->rows->counts( array( $code ) ), 'Submitting twice is one use.' );
	}

	public function test_a_campaign_that_does_not_run_gives_its_use_back(): void {
		$reviewer = $this->user( Roles::REVIEWER );
		$code     = $this->code( array( 'max_uses' => 1 ) );
		$campaign = $this->complete_campaign( 'Spring' );
		$this->assertIsInt( $this->enter( $campaign ) );

		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::DRAFT ) );
		$this->assertSame( array( $code => 0 ), $this->rows->counts( array( $code ) ), 'Withdrawn.' );

		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ), 'The code is still on the draft, and taken again.' );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::REVIEW, $reviewer ) );
		$this->assertSame( array( $code => 1 ), $this->rows->counts( array( $code ) ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::REJECTED, $reviewer, 'Not for this site.' ) );
		$this->assertSame( array( $code => 0 ), $this->rows->counts( array( $code ) ), 'Rejected.' );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $campaign ) );
	}

	public function test_a_campaign_that_ran_keeps_its_use_when_it_is_cancelled(): void {
		$code = $this->code();
		$ran  = $this->complete_campaign( 'Ran' );
		$not  = $this->complete_campaign( 'Did not' );

		foreach ( array( $ran, $not ) as $campaign ) {
			$this->assertIsInt( $this->enter( $campaign ) );
			$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		}

		do_action( 'aggr_campaign_transitioned', $ran, Post_Statuses::SCHEDULED, Post_Statuses::LIVE, array() );
		$this->assertSame( Campaign_Code_Rules::USED, $this->state( $ran ) );

		foreach ( array( $ran, $not ) as $campaign ) {
			do_action( 'aggr_campaign_transitioned', $campaign, Post_Statuses::LIVE, Post_Statuses::CANCELLED, array() );
		}

		$this->assertSame( Campaign_Code_Rules::USED, $this->state( $ran ) );
		$this->assertSame( Campaign_Code_Rules::ENTERED, $this->state( $not ) );
		$this->assertSame( array( $code => 1 ), $this->rows->counts( array( $code ) ) );
	}

	public function test_a_use_stranded_by_a_failed_submission_is_found_when_it_matters(): void {
		global $wpdb;

		$this->code( array( 'max_uses' => 1 ) );
		$stranded = $this->complete_campaign( 'Stranded' );
		$wanting  = $this->complete_campaign( 'Wanting' );
		$this->assertIsInt( $this->enter( $stranded ) );
		$this->assertIsInt( $this->enter( $wanting ) );

		// Taken, and then the status write failed.
		$this->assertTrue( $this->codes->take( $stranded ) );
		$this->assertSame( 'aggr_code_gone', $this->refusal( $this->move( $wanting, Post_Statuses::SUBMITTED ) ), 'It may still be submitting.' );

		$wpdb->update( $this->rows->uses_table(), array( 'updated_at' => time() - Campaign_Code_Repository::STRANDED_AFTER - 1 ), array( 'campaign_id' => $stranded ) );
		$this->assertTrue( $this->move( $wanting, Post_Statuses::SUBMITTED ) );
		$this->assertSame( Campaign_Code_Rules::ENTERED, $this->state( $stranded ) );
	}

	public function test_a_price_that_does_not_match_its_code_is_refused(): void {
		$this->code();
		$campaign = $this->complete_campaign( 'Spring' );
		$this->assertIsInt( $this->enter( $campaign ) );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 1 );
		$this->assertSame( 'aggr_code_price_changed', $this->refusal( $this->codes->take( $campaign ) ) );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->move( $campaign, Post_Statuses::SUBMITTED ) ) );

		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 36000 );
		update_post_meta( $campaign, Campaign_Repository::META_PACKAGE_ID, $this->package( 90000 ) );
		$this->assertSame( 'aggr_code_price_changed', $this->refusal( $this->codes->take( $campaign ) ) );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->move( $campaign, Post_Statuses::SUBMITTED ) ) );

		// Removing it prices the package the campaign is really on.
		$this->assertIsInt( $this->codes->remove( $campaign, $this->campaigns->autosave_revision( $campaign ) ) );
		$this->assertSame( 90000, $this->campaigns->budget_cents( $campaign ) );
	}

	public function test_only_the_campaigns_own_people_may_use_a_code_and_only_before_submission(): void {
		$this->code();
		$campaign = $this->complete_campaign( 'Spring' );
		$owner    = $this->advertiser;
		$revision = $this->campaigns->autosave_revision( $campaign );

		$this->switch_advertiser();
		$this->assertSame( 'aggr_forbidden', $this->refusal( $this->codes->enter( $campaign, 'SPRING20', $revision ) ) );
		$this->assertSame( 'aggr_forbidden', $this->refusal( $this->codes->remove( $campaign, $revision ) ) );

		$this->advertiser = $owner;
		wp_set_current_user( $owner );
		$this->assertSame( 'aggr_edit_conflict', $this->refusal( $this->codes->enter( $campaign, 'SPRING20', $revision - 1 ) ) );
		$this->assertSame( 'aggr_edit_conflict', $this->refusal( $this->codes->enter( $campaign, 'SPRING20', -1 ) ) );
		$this->assertIsInt( $this->codes->enter( $campaign, 'SPRING20', $revision ) );
		$this->assertSame( 'aggr_edit_conflict', $this->refusal( $this->codes->remove( $campaign, $revision ) ), 'A page showing the old price changes nothing.' );
		$this->assertSame( 'aggr_edit_conflict', $this->refusal( $this->codes->remove( $campaign, 0 ) ), 'Nor does a page that names no revision.' );
		$this->assertSame( 'aggr_code_already', $this->refusal( $this->enter( $campaign ) ) );

		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		$this->assertSame( 'aggr_campaign_not_editable', $this->refusal( $this->enter( $campaign ) ) );
		$this->assertSame( 'aggr_campaign_not_editable', $this->refusal( $this->codes->remove( $campaign, $this->campaigns->autosave_revision( $campaign ) ) ) );
		$this->assertSame( 36000, $this->campaigns->budget_cents( $campaign ) );
	}

	public function test_a_price_already_agreed_takes_no_code(): void {
		global $wpdb;

		$this->code();
		$make_good = $this->complete_campaign( 'Make-good' );
		update_post_meta( $make_good, Make_Good_Repository::META_SOURCE, 999 );
		wp_set_current_user( $this->user( 'administrator' ) );
		$this->assertSame( 'aggr_code_not_here', $this->refusal( $this->enter( $make_good ) ) );

		wp_set_current_user( $this->advertiser );
		$renewal = $this->complete_campaign( 'Renewal' );
		$rows    = Plugin::instance()->container()->get( Renewal_Repository::class );
		$rows->offer( 999, $this->org_id, time() + self::DAY, time() );
		$wpdb->update( $rows->table_name(), array( 'renewal_campaign_id' => $renewal ), array( 'source_campaign_id' => 999 ) );
		$this->assertSame( 'aggr_code_not_here', $this->refusal( $this->enter( $renewal ) ) );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $renewal ) );
	}

	public function test_a_copy_starts_without_the_code_at_the_full_price(): void {
		$this->code();
		$campaign = $this->complete_campaign( 'Spring' );
		$this->assertIsInt( $this->enter( $campaign ) );

		$copy = Plugin::instance()->container()->get( Campaign_Copier::class )->copy( $campaign );
		$this->assertIsInt( $copy );
		$this->assertSame( 45000, $this->campaigns->budget_cents( $copy ) );
		$this->assertSame( '', $this->state( $copy ) );
	}

	public function test_guesses_are_limited_per_person_and_per_organization(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$limiter  = Plugin::instance()->container()->get( Rate_Limiter::class );

		for ( $guess = 0; $guess < 20; $guess++ ) {
			$this->assertSame( 'aggr_code_refused', $this->refusal( $this->enter( $campaign, 'GUESS' . $guess ) ) );
		}

		$this->code();
		$this->assertSame( 'aggr_rate_limited', $this->refusal( $this->enter( $campaign ) ) );
		$this->assertSame( 0, $limiter->remaining_for( Rate_Limiter::ACTION_CODE, 'org-' . $this->org_id ), 'A colleague has none left either.' );

		// Someone who may not touch the campaign spends none of its attempts.
		$org = $this->switch_advertiser();
		$own = $this->complete_campaign( 'Own' );
		wp_set_current_user( $this->user( Roles::ADVERTISER ) );
		$this->assertSame( 'aggr_forbidden', $this->refusal( $this->enter( $own ) ) );
		$this->assertSame( 20, $limiter->remaining_for( Rate_Limiter::ACTION_CODE, 'org-' . $org ) );
	}

	public function test_moving_a_running_campaign_to_another_package_ends_its_code_and_says_so(): void {
		$this->code();
		$campaign = $this->complete_campaign( 'Spring' );
		$this->assertIsInt( $this->enter( $campaign ) );
		$this->assertTrue( $this->move( $campaign, Post_Statuses::SUBMITTED ) );
		wp_update_post(
			array(
				'ID'          => $campaign,
				'post_status' => Post_Statuses::LIVE,
			)
		);
		do_action( 'aggr_campaign_transitioned', $campaign, Post_Statuses::SCHEDULED, Post_Statuses::LIVE, array() );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, time() - self::DAY );

		$this->allow( Settings_Schema::structural_edit_keys() );
		$this->assertIsArray( $this->changes->stage( $campaign, array( 'package_id' => $this->package( 90000 ) ) ) );
		$this->assertTrue( $this->changes->submit( $campaign ) );

		// The reviewer reads what was charged, and that the code ends.
		wp_set_current_user( $this->user( Roles::REVIEWER ) );
		$detail = Plugin::instance()->container()->get( Review_Data::class )->campaign( $campaign );
		$this->assertStringContainsString( 'USD 360.00 to USD 900.00', (string) ( $detail['pending_price'] ?? '' ) );
		$this->assertStringContainsString( 'SPRING20 ends with this change', (string) ( $detail['pending_price'] ?? '' ) );
		$this->assertSame( 'SPRING20 (USD 450.00 reduced to USD 360.00)', $detail['code'] ?? '' );

		$this->assertTrue( $this->changes->approve( $campaign ) );
		$this->assertSame( 90000, $this->campaigns->budget_cents( $campaign ) );
		$this->assertSame( Campaign_Code_Rules::DROPPED, $this->state( $campaign ) );
	}

	public function test_a_deleted_campaign_is_forgotten(): void {
		$this->code();
		$campaign = $this->complete_campaign( 'Spring' );
		$this->assertIsInt( $this->enter( $campaign ) );

		wp_delete_post( $campaign, true );
		$this->assertNull( $this->rows->use_for( $campaign ) );
	}

	public function test_every_submission_takes_the_code(): void {
		foreach ( Transition_Table::all() as $edge ) {
			// A reviewer handing a campaign back is not a submission: the use
			// is held already, and nobody could have entered one since.
			$submits = Post_Statuses::SUBMITTED === $edge->to && Post_Statuses::REVIEW !== $edge->from;

			$this->assertSame( $submits, $edge->has_effect( Transition_Table::EFFECT_TAKE_CODE ), $edge->id() );
		}
	}

	public function test_only_billing_staff_make_and_end_codes(): void {
		$manager = Plugin::instance()->container()->get( Campaign_Code_Manager::class );
		$terms   = array(
			'code'         => ' summer-25 ',
			'percent'      => 0,
			'amount_minor' => 2500,
			'currency'     => 'usd',
			'package_ids'  => array( $this->package_id, $this->package_id ),
			'first_only'   => false,
			'starts_at'    => 0,
			'ends_at'      => time() + self::DAY,
			'max_uses'     => 10,
			'max_per_org'  => 1,
			'note'         => 'For <b>the fair</b>',
		);

		foreach ( array( $this->advertiser, $this->user( Roles::REVIEWER ) ) as $user ) {
			wp_set_current_user( $user );
			$this->assertSame( 'aggr_forbidden', $this->refusal( $manager->create( $terms ) ) );
			$this->assertSame( 'aggr_forbidden', $this->refusal( $manager->end( 1 ) ) );

			// The list has no workflow behind it: the route is its only check.
			$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'GET', '/aggr/v1/codes' ) )->get_status() );
		}

		wp_set_current_user( $this->user( 'administrator' ) );
		$id = $manager->create( $terms );
		$this->assertIsInt( $id );

		$code = $this->rows->find( $id );
		$this->assertIsArray( $code );
		$this->assertSame(
			array( 'SUMMER-25', 'USD', array( $this->package_id ), 'For the fair' ),
			array( $code['code'], $code['currency'], $code['package_ids'], $code['note'] )
		);

		$this->assertSame( 'aggr_code_exists', $this->refusal( $manager->create( $terms ) ) );

		// Codes that could never work on what they name.
		foreach ( array( $this->package( 2500 ), $this->package( 90000, 'EUR' ), 999999 ) as $package ) {
			$refused = $manager->create(
				array(
					'code'        => 'ANOTHER',
					'package_ids' => array( $package ),
				) + $terms
			);
			$this->assertSame( 'package_ids', $refused instanceof WP_Error ? $refused->get_error_data()['field'] : '' );
		}

		$this->assertTrue( $manager->end( $id ) );
		$this->assertSame( 'aggr_code_not_active', $this->refusal( $manager->end( $id ) ) );
		$this->assertSame( 'aggr_code_exists', $this->refusal( $manager->create( $terms ) ), 'An ended code is never made again.' );

		$row = Plugin::instance()->container()->get( Campaign_Code_Data::class )->view( 1 )['rows'][0];
		$this->assertSame(
			array( 'SUMMER-25', 'USD 25.00 off', 'Launch package', '0 of 10', '1 per advertiser', 'ended', false ),
			array( $row['code'], $row['discount'], $row['covers'], $row['uses'], $row['perOrg'], $row['standing'], $row['canEnd'] )
		);
	}

	public function test_codes_are_found_by_what_staff_know_of_them(): void {
		$spring = $this->code( array( 'note' => 'For 50% of the fair' ) );
		$summer = $this->code(
			array(
				'code' => 'SUMMER-25',
				'note' => 'Nothing',
			)
		);

		wp_update_post(
			array(
				'ID'         => $this->org_id,
				'post_title' => 'Arts & Culture',
			)
		);
		$paid = $this->rows->create_prepaid(
			array(
				'package_id'   => $this->package_id,
				'amount_minor' => 40000,
				'currency'     => 'USD',
				'org_id'       => $this->org_id,
				'payment_ref'  => 'Check 1042',
				'paid_at'      => time() - self::DAY,
				'ends_at'      => time() + self::DAY,
				'note'         => '',
			),
			'****-7KQ4',
			str_repeat( 'a', 64 ),
			1,
			time()
		);
		$this->assertGreaterThan( 0, $paid );

		wp_set_current_user( $this->user( 'administrator' ) );

		$list  = static function ( string $search ): \WP_REST_Response {
			$request = new WP_REST_Request( 'GET', '/aggr/v1/codes' );
			$request->set_query_params( array( 'search' => $search ) );

			return rest_do_request( $request );
		};
		$found = static fn ( string $search ): array => array_column( $list( $search )->get_data()['rows'], 'id' );

		$this->assertSame( array( $paid, $summer, $spring ), $found( '' ) );
		$this->assertSame( array( $spring ), $found( 'spring' ) );
		$this->assertSame( array( $spring ), $found( '%' ), 'A percent sign is itself, not a wildcard.' );
		$this->assertSame( array( $paid ), $found( '1042' ) );
		$this->assertSame( array( $paid ), $found( '7kq4' ) );
		$this->assertSame( array( $paid ), $found( 'Arts & C' ) );
		$this->assertSame( array(), $found( 'nobody' ) );
		$this->assertSame( 1, $list( 'summer' )->get_data()['total'] );
		$this->assertSame( 400, $list( str_repeat( 'a', 101 ) )->get_status() );
	}

	public function test_a_code_can_be_repeated_with_every_package_it_named(): void {
		$gone = $this->package( 90000 );
		$this->code(
			array(
				'percent'      => 0,
				'amount_minor' => 2500,
				'currency'     => 'USD',
				'package_ids'  => array( $this->package_id, $gone ),
				'max_uses'     => 10,
				'max_per_org'  => 2,
			)
		);
		wp_delete_post( $gone, true );

		$data = Plugin::instance()->container()->get( Campaign_Code_Data::class );

		$this->assertSame(
			array(
				'percent'   => 0,
				'amount'    => 2500,
				'currency'  => 'USD',
				'maxUses'   => 10,
				'maxPerOrg' => 2,
				'firstOnly' => false,
				'packages'  => array(
					array(
						'id'   => $this->package_id,
						'name' => 'Launch package',
					),
					array(
						'id'   => $gone,
						'name' => 'A deleted package',
					),
				),
			),
			$data->view( 1 )['rows'][0]['terms']
		);
	}

	public function test_dates_typed_by_staff_are_whole_days_in_the_sites_timezone(): void {
		update_option( 'timezone_string', 'America/Los_Angeles' );
		wp_set_current_user( $this->user( 'administrator' ) );

		$request = new WP_REST_Request( 'POST', '/aggr/v1/codes' );
		$request->set_body_params(
			array(
				'code'       => 'JULY',
				'percent'    => 10,
				'start_date' => '2040-07-01',
				'end_date'   => '2040-07-31',
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$code = $this->rows->find_by_code( 'JULY' );
		$this->assertIsArray( $code );
		$this->assertSame(
			array( '2040-07-01 07:00:00', '2040-08-01 06:59:59' ),
			array( gmdate( 'Y-m-d H:i:s', $code['starts_at'] ), gmdate( 'Y-m-d H:i:s', $code['ends_at'] ) )
		);

		$request->set_param( 'end_date', '2040-02-31' );
		$this->assertSame( 422, rest_do_request( $request )->get_status() );
	}
}
