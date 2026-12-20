<?php
/**
 * A draft whose package's price moved, from the wizard to the review queue.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Codes;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Workflow\Draft_Price;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Nobody is billed a price they were not shown. The fixture package costs
 * USD 450.00 when a draft chooses it.
 */
final class DraftPriceTest extends WP_UnitTestCase {

	use RunningCampaignFixtures;

	/**
	 * The rule.
	 *
	 * @var Draft_Price
	 */
	private Draft_Price $prices;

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
		$this->prices    = $container->get( Draft_Price::class );
		$this->campaigns = $container->get( Campaign_Repository::class );
		$container->get( Renewal_Repository::class )->install_table();

		wp_set_current_user( $this->advertiser );
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Reprices the fixture package.
	 *
	 * @param int    $price    Minor units.
	 * @param string $currency Currency.
	 */
	private function reprice( int $price, string $currency = 'USD' ): void {
		update_post_meta( $this->package_id, Package_Repository::META_PRICE_CENTS, $price );
		update_post_meta( $this->package_id, Package_Repository::META_CURRENCY, $currency );
	}

	/**
	 * Saves the same package again, as every save of the wizard's first step does.
	 *
	 * @param int $campaign_id Campaign.
	 */
	private function save_again( int $campaign_id ): void {
		$this->assertIsInt( $this->actions->process_save( $campaign_id, array( 'package_id' => $this->package_id ), $this->campaigns->autosave_revision( $campaign_id ) ) );
	}

	/**
	 * Puts a code on a campaign.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $terms       What it takes off.
	 */
	private function discount( int $campaign_id, array $terms ): void {
		$container = Plugin::instance()->container();
		$made      = $container->get( Campaign_Code_Repository::class )->create(
			$terms + array(
				'code'         => 'SPRING20',
				'percent'      => 0,
				'amount_minor' => 0,
				'currency'     => '',
				'package_ids'  => array(),
				'first_only'   => false,
				'starts_at'    => 0,
				'ends_at'      => time() + DAY_IN_SECONDS,
				'max_uses'     => 0,
				'max_per_org'  => 0,
				'note'         => '',
			),
			1,
			time()
		);

		$this->assertGreaterThan( 0, $made );
		$this->assertIsInt( $container->get( Campaign_Codes::class )->enter( $campaign_id, 'SPRING20', $this->campaigns->autosave_revision( $campaign_id ) ) );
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
	 * What a campaign costs now.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{int, string}
	 */
	private function price( int $campaign_id ): array {
		return array( $this->campaigns->budget_cents( $campaign_id ), $this->campaigns->currency( $campaign_id ) );
	}

	public function test_an_unchanged_price_submits_with_or_without_a_total(): void {
		$bare = $this->complete_campaign( 'Bare' );
		$this->assertNull( $this->prices->change( $bare ) );
		$this->assertTrue( $this->actions->process_submit( $bare ) );

		$shown = $this->complete_campaign( 'Shown' );
		$this->assertTrue( $this->actions->process_submit( $shown, null, -1, 45000, 'USD' ) );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $shown ) );
	}

	public function test_a_price_that_moved_is_refused_until_it_is_the_total_agreed_to(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->reprice( 60000 );

		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign ) ), 'No total was shown.' );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign, null, -1, 45000, 'USD' ) ), 'The old one was.' );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign, null, -1, 60000, 'EUR' ) ) );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign, null, -1, 60000 ) ) );
		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ), 'A refusal changes nothing.' );
		$this->assertSame( Post_Statuses::DRAFT, $this->campaigns->status( $campaign ) );

		$this->assertTrue( $this->actions->process_submit( $campaign, null, -1, 60000, 'USD' ) );
		$this->assertSame( array( 60000, 'USD' ), $this->price( $campaign ) );
		$this->assertSame( Post_Statuses::SUBMITTED, $this->campaigns->status( $campaign ) );

		$line = Plugin::instance()->container()->get( Line_Item_Repository::class )->default_for_campaign( $campaign );
		$this->assertSame( 60000, (int) ( $line['budget_cents'] ?? 0 ), 'What is billed and what is delivered agree.' );

		$accepted = array_values( array_filter( ( new Audit_Repository() )->for_object( 'campaign', $campaign, $this->org_id ), static fn ( array $row ): bool => 'campaign.price_accepted' === $row['event'] ) );
		$this->assertSame( array( $this->advertiser ), array_map( 'intval', array_column( $accepted, 'actor_user_id' ) ), 'Who agreed is on record, once.' );
	}

	public function test_a_total_that_was_never_the_price_is_refused(): void {
		$campaign = $this->complete_campaign( 'Spring' );

		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign, null, -1, 1, 'USD' ) ) );
		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ) );
	}

	public function test_a_submission_refused_for_another_reason_leaves_the_old_price(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->reprice( 60000 );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, 0 );

		$this->assertSame( 'aggr_campaign_invalid', $this->refusal( $this->actions->process_submit( $campaign, null, -1, 60000, 'USD' ) ) );
		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ) );
	}

	public function test_a_package_with_no_price_left_is_not_sold_at_either(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->reprice( 0 );

		$this->assertSame( 'aggr_package_unavailable', $this->refusal( $this->actions->process_submit( $campaign, null, -1, 0, 'USD' ) ) );
		$this->assertSame( 'aggr_package_unavailable', $this->refusal( $this->actions->process_submit( $campaign, null, -1, 45000, 'USD' ) ) );
		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ) );
	}

	public function test_a_rest_client_is_told_the_total_and_agrees_to_it(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->reprice( 60000 );
		$post = static function ( array $body ) use ( $campaign ): WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/aggr/v1/campaigns/' . $campaign . '/transitions' );
			$request->set_body_params( $body + array( 'to' => Post_Statuses::SUBMITTED ) );

			return rest_do_request( $request );
		};

		$refused = $post( array() );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertSame( Draft_Price::ERROR, $refused->get_data()['code'] );
		$this->assertSame( array( 60000, 'USD' ), array( $refused->get_data()['data']['total_minor'], $refused->get_data()['data']['total_currency'] ) );
		$this->assertSame( 400, $post( array( 'total_minor' => 'free' ) )->get_status() );
		$this->assertSame( 409, $post( array( 'total_minor' => 60000 ) )->get_status(), 'A total without its currency is not one.' );

		$agreed = $post(
			array(
				'total_minor'    => 60000,
				'total_currency' => 'USD',
			)
		);
		$this->assertSame( 200, $agreed->get_status() );
		$this->assertSame( array( 60000, 'USD' ), $this->price( $campaign ) );
	}

	public function test_no_route_into_review_skips_the_price(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$machine  = Plugin::instance()->container()->get( Campaign_State_Machine::class );
		$this->reprice( 30000 );

		$this->assertSame( Draft_Price::ERROR, $this->refusal( $machine->apply( $campaign, Post_Statuses::SUBMITTED ) ) );
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $machine->apply( $campaign, Post_Statuses::SUBMITTED ) ), 'Staff submit for an advertiser on the same terms.' );
	}

	public function test_saving_the_package_again_does_not_take_up_a_new_price(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->reprice( 60000 );
		$this->save_again( $campaign );

		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ) );
		$this->assertSame( 60000, $this->prices->change( $campaign )['price_minor'] ?? 0, 'The change is still there to be agreed.' );
	}

	public function test_a_campaign_sent_back_keeps_the_price_it_was_submitted_at(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$machine  = Plugin::instance()->container()->get( Campaign_State_Machine::class );
		$this->assertTrue( $this->actions->process_submit( $campaign ) );

		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertTrue( $machine->apply( $campaign, Post_Statuses::CHANGES, array( 'review_notes' => 'Use a sharper image.' ) ) );
		$this->reprice( 60000 );

		wp_set_current_user( $this->advertiser );
		$this->assertNull( $this->prices->change( $campaign ) );
		$this->save_again( $campaign );
		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign, null, -1, 60000, 'USD' ) ), 'Not the price it carries.' );
		$this->assertTrue( $this->actions->process_submit( $campaign, null, -1, 45000, 'USD' ) );
		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ) );
	}

	public function test_a_withdrawn_campaign_is_a_draft_again(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->assertTrue( $this->actions->process_submit( $campaign ) );
		$this->reprice( 60000 );
		$this->assertTrue( $this->actions->process_withdraw( $campaign ) );

		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign ) ) );
	}

	public function test_a_discount_is_worked_out_again_from_the_new_price(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->discount( $campaign, array( 'percent' => 20 ) );
		$this->reprice( 60000 );

		$row = Plugin::instance()->container()->get( View_Data::class )->campaign( $campaign );
		$this->assertSame( array( 'USD 120.00', 'USD 600.00' ), array( $row['code']['saving'] ?? '', $row['code']['list'] ?? '' ) );
		$this->assertSame( 'USD 480.00', $row['package_price'] ?? '' );
		$this->assertFalse( $row['price_change']['code_ends'] ?? null );

		$this->assertSame( Draft_Price::ERROR, $this->refusal( $this->actions->process_submit( $campaign, null, -1, 60000, 'USD' ) ) );
		$this->assertTrue( $this->actions->process_submit( $campaign, null, -1, 48000, 'USD' ), 'The code is counted at the price it gave.' );
		$this->assertSame( array( 48000, 'USD' ), $this->price( $campaign ) );
	}

	public function test_a_code_the_new_price_is_too_low_for_ends_with_it(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->discount(
			$campaign,
			array(
				'amount_minor' => 20000,
				'currency'     => 'USD',
			)
		);
		$this->reprice( 15000 );

		$change = $this->prices->change( $campaign );
		$this->assertSame( array( 25000, 15000, true ), array( $change['from_minor'] ?? 0, $change['price_minor'] ?? 0, $change['code_ends'] ?? null ) );
		$this->assertTrue( $this->actions->process_submit( $campaign, null, -1, 15000, 'USD' ) );

		$used = Plugin::instance()->container()->get( Campaign_Code_Repository::class )->use_for( $campaign );
		$this->assertSame( 'dropped', is_array( $used ) ? $used['state'] : '' );
	}

	public function test_a_price_agreed_elsewhere_is_never_the_packages_to_move(): void {
		global $wpdb;

		$make_good = $this->complete_campaign( 'Make-good' );
		$renewal   = $this->complete_campaign( 'Renewal' );
		$moved     = $this->complete_campaign( 'Ordinary' );
		update_post_meta( $make_good, Make_Good_Repository::META_SOURCE, 999 );
		$rows = Plugin::instance()->container()->get( Renewal_Repository::class );
		$rows->offer( 999, $this->org_id, time() + DAY_IN_SECONDS, time() );
		$wpdb->update( $rows->table_name(), array( 'renewal_campaign_id' => $renewal ), array( 'source_campaign_id' => 999 ) );
		$this->reprice( 60000 );

		$this->assertNotNull( $this->prices->change( $moved ) );
		$this->assertNull( $this->prices->change( $make_good ) );
		$this->assertNull( $this->prices->change( $renewal ) );
	}

	public function test_the_wizard_prices_a_draft_at_what_it_costs_now_and_says_what_it_was(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$data     = Plugin::instance()->container()->get( View_Data::class );

		$row = $data->campaign( $campaign );
		$this->assertNull( $row['price_change'] );
		$this->assertSame( 'USD 450.00', $row['package_price'] );

		$this->reprice( 60000 );
		$row = $data->campaign( $campaign );
		$this->assertSame( array( 'USD 600.00', 60000, 'USD' ), array( $row['package_price'], $row['budget_cents'], $row['currency'] ) );
		$this->assertSame( array( 'USD 450.00', 'USD 600.00', 'up' ), array( $row['price_change']['from'], $row['price_change']['to'], $row['price_change']['direction'] ) );

		$this->reprice( 30000 );
		$this->assertSame( 'down', $data->campaign( $campaign )['price_change']['direction'] );

		$this->reprice( 45000, 'EUR' );
		$this->assertSame( 'EUR 450.00', $data->campaign( $campaign )['price_change']['to'] ?? '', 'The same number in another currency is another price.' );

		$this->reprice( 60000, 'EUR' );
		$row = $data->campaign( $campaign );
		$this->assertSame( array( 'EUR 600.00', '' ), array( $row['price_change']['to'], $row['price_change']['direction'] ), 'Neither currency is called higher.' );
		$this->assertTrue( $this->actions->process_submit( $campaign, null, -1, $row['budget_cents'], $row['currency'] ) );
		$this->assertSame( array( 60000, 'EUR' ), $this->price( $campaign ) );
	}

	public function test_nobody_agrees_to_a_price_for_another_organization(): void {
		$campaign = $this->complete_campaign( 'Spring' );
		$this->reprice( 60000 );
		wp_set_current_user( (int) self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) ) );

		$this->assertSame( 'aggr_forbidden', $this->refusal( $this->actions->process_submit( $campaign, null, -1, 60000, 'USD' ) ) );
		$this->assertSame( array( 45000, 'USD' ), $this->price( $campaign ) );
	}
}
