<?php
/**
 * Starting a campaign from the dashboard, and the first step it opens on.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Portal\Campaign_Nonces;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Router;
use Aggressive\Ads\Portal\Routes;
use Aggressive\Ads\Portal\View_Data;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use DOMDocument;
use DOMXPath;
use WP_UnitTestCase;

/**
 * Renders the real templates, because where a card sits and what is folded
 * are decisions only the markup carries.
 */
final class QuickerStartScreensTest extends WP_UnitTestCase {

	/**
	 * The caller's organization.
	 *
	 * @var int
	 */
	private int $org_id;

	/**
	 * Active placement id.
	 *
	 * @var int
	 */
	private int $placement_id;

	/**
	 * Active 30-day package id.
	 *
	 * @var int
	 */
	private int $package_id;

	/**
	 * One advertiser, one placement, two packages.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$advertiser         = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->org_id       = $this->make_org( $advertiser );
		$this->placement_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_title'  => 'Homepage Leaderboard',
			)
		);

		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $this->placement_id, Placement_Repository::META_SIZE, '728x90' );

		$this->package_id = $this->make_package( 'Launch package', 30 );
		$this->make_package( 'Skyline package', 14 );

		Plugin::instance()->container()->get( Org_Repository::class )->flush_cache();
		Plugin::instance()->container()->get( Ownership::class )->flush_cache();

		wp_set_current_user( $advertiser );
	}

	/**
	 * Clears the request a test made.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_GET['step'], $_GET['aggr_notice'], $_GET['aggr_error'] );
		$this->set_permalink_structure( '' );

		parent::tear_down();
	}

	/**
	 * With nothing running the cards come before the counts and the reports,
	 * and they are drawn once. A finished campaign and one waiting for review
	 * are not running.
	 *
	 * @return void
	 */
	public function test_with_nothing_running_starting_a_campaign_comes_first(): void {
		$this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'Summer guide' );
		$this->make_campaign( $this->org_id, Post_Statuses::SUBMITTED, 'In the queue' );
		$this->make_campaign( $this->make_org( self::factory()->user->create() ), Post_Statuses::LIVE, 'Running for somebody else' );

		$xpath = $this->dashboard();

		foreach ( array( 'aggr-start-heading', 'aggr-again-heading' ) as $heading ) {
			$this->assertSame( 1, $xpath->query( '//*[@id="' . $heading . '"]' )->length, $heading );
			$this->assertSame( 1, $xpath->query( '//ul[@class="aggr-pipeline"]/preceding::*[@id="' . $heading . '"]' )->length, $heading );
		}

		$this->assertSame( 0, $xpath->query( '//aside' )->length, 'An empty column was left beside the campaign list.' );
	}

	/**
	 * The negative half: with a campaign running, the figures lead and the
	 * cards keep their place beside the list.
	 *
	 * @return void
	 */
	public function test_with_a_campaign_running_the_figures_come_first(): void {
		$this->make_campaign( $this->org_id, Post_Statuses::LIVE, 'Running now' );

		$xpath = $this->dashboard();

		$this->assertSame( 1, $xpath->query( '//*[@id="aggr-start-heading"]' )->length );
		$this->assertSame( 1, $xpath->query( '//aside//*[@id="aggr-start-heading"]' )->length );
		$this->assertSame( 0, $xpath->query( '//ul[@class="aggr-pipeline"]/preceding::*[@id="aggr-start-heading"]' )->length );
	}

	/**
	 * Past campaigns: the newest three that can be copied, each in a form
	 * whose nonce names it. Not a make-good, which the copier refuses; not one
	 * still running or cancelled; and nothing of another organization's.
	 *
	 * @return void
	 */
	public function test_only_copyable_finished_campaigns_are_offered_again(): void {
		$oldest = $this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'Oldest', '2026-01-01 10:00:00' );
		$first  = $this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'First', '2026-02-01 10:00:00' );
		$second = $this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'Second', '2026-03-01 10:00:00' );
		$third  = $this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'Third', '2026-04-01 10:00:00' );
		$owed   = $this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'Owed delivery', '2026-05-01 10:00:00' );
		$theirs = $this->make_campaign( $this->make_org( self::factory()->user->create() ), Post_Statuses::COMPLETE, 'Not theirs to run', '2026-05-02 10:00:00' );

		$this->make_campaign( $this->org_id, Post_Statuses::CANCELLED, 'Cancelled' );
		$this->assertTrue( Plugin::instance()->container()->get( Make_Good_Repository::class )->mark( $owed, $oldest ) );
		update_post_meta( $third, Campaign_Repository::META_PACKAGE_ID, $this->package_id );

		$finished = Plugin::instance()->container()->get( View_Data::class )->finished();

		$this->assertSame( array( $third, $second, $first ), array_column( $finished, 'id' ) );
		$this->assertSame( 'Launch package', $finished[0]['package'] );
		$this->assertSame( '', $finished[1]['package'] );

		$xpath = $this->dashboard();
		$forms = $xpath->query( '//section[@aria-labelledby="aggr-again-heading"]//form' );

		$this->assertSame( 3, $forms->length );

		foreach ( $forms as $index => $form ) {
			$id = (int) $xpath->evaluate( 'string(.//input[@name="campaign_id"]/@value)', $form );

			$this->assertSame( $finished[ $index ]['id'], $id );
			$this->assertNotSame( $theirs, $id );
			$this->assertSame( Campaign_Actions::COPY_ACTION, $xpath->evaluate( 'string(.//input[@name="action"]/@value)', $form ) );
			$this->assertSame( 1, wp_verify_nonce( $xpath->evaluate( 'string(.//input[@name="_wpnonce"]/@value)', $form ), Campaign_Nonces::copy_nonce_action( $id ) ) );
		}
	}

	/**
	 * Somebody who may look but not buy is offered neither card.
	 *
	 * @return void
	 */
	public function test_a_viewer_who_cannot_submit_is_offered_nothing_to_start(): void {
		$this->make_campaign( $this->org_id, Post_Statuses::COMPLETE, 'Summer guide' );
		wp_get_current_user()->add_cap( \Aggressive\Ads\Security\Capabilities::SUBMIT_CAMPAIGN, false );

		$xpath = $this->dashboard();

		$this->assertSame( 0, $xpath->query( '//*[@id="aggr-start-heading" or @id="aggr-again-heading"]' )->length );
	}

	/**
	 * A package already chosen is one line, closed, with every card behind it
	 * and the saved one still what the form posts.
	 *
	 * @return void
	 */
	public function test_a_chosen_package_is_folded_to_one_line(): void {
		$xpath = $this->plan( $this->draft( $this->package_id ), array( 'aggr_notice' => 'created' ) );
		$fold  = $xpath->query( '//fieldset[@id="aggr-packages"]/details' );

		$this->assertSame( 1, $fold->length );
		$this->assertFalse( $fold->item( 0 )->hasAttribute( 'open' ) );
		$this->assertSame( 'Launch package', trim( $xpath->evaluate( 'string(//summary/*[@data-aggr-chosen="name"])' ) ) );
		$this->assertSame( '30 days · 1 size', trim( $xpath->evaluate( 'string(//summary/*[@data-aggr-chosen="meta"])' ) ) );
		$this->assertSame( 2, $xpath->query( '//details//input[@name="package_id"]' )->length );
		$this->assertSame( (string) $this->package_id, $xpath->evaluate( 'string(//details//input[@name="package_id"][@checked]/@value)' ) );
		$this->assertStringContainsString( 'Now choose when it should run.', $xpath->document->textContent );
		$this->assertStringNotContainsString( 'Choose a package and when it should run.', $xpath->document->textContent );
	}

	/**
	 * The choice stays open when it is still to be made: no package yet, one
	 * no longer sold, and one the server has just refused.
	 *
	 * @return void
	 */
	public function test_the_cards_stay_open_while_the_package_is_undecided(): void {
		$bare = $this->plan( $this->draft( 0 ), array( 'aggr_notice' => 'created' ) );

		$this->assertSame( 0, $bare->query( '//fieldset[@id="aggr-packages"]/details' )->length );
		$this->assertSame( 2, $bare->query( '//fieldset[@id="aggr-packages"]//input[@name="package_id"]' )->length );
		$this->assertStringContainsString( 'Choose a package and when it should run.', $bare->document->textContent );

		$chosen  = $this->draft( $this->package_id );
		$refused = $this->plan(
			$chosen,
			array(
				'aggr_notice' => 'error',
				'aggr_error'  => 'aggr_package_misconfigured',
			)
		);

		$this->assertSame( 0, $refused->query( '//fieldset[@id="aggr-packages"]/details' )->length );
		$this->assertSame( 'true', $refused->evaluate( 'string(//fieldset[@id="aggr-packages"]/@aria-invalid)' ) );

		update_post_meta( $this->package_id, Package_Repository::META_IS_ACTIVE, 0 );

		$retired = $this->plan( $chosen );

		$this->assertSame( 0, $retired->query( '//fieldset[@id="aggr-packages"]/details' )->length );
		$this->assertSame( 1, $retired->query( '//fieldset[@id="aggr-packages"]//input[@name="package_id"]' )->length );
	}

	/**
	 * Review says each thing once: the check lists what was chosen, and the
	 * total follows it, ahead of the preview. The earlier steps, which have no
	 * check, keep the full summary.
	 *
	 * @return void
	 */
	public function test_review_puts_the_total_after_the_check_and_repeats_nothing(): void {
		$campaign_id = $this->draft( $this->package_id );
		$review      = $this->plan( $campaign_id, array( 'step' => 'review' ) );

		$this->assertSame( 0, $review->query( '//*[contains(@class,"aggr-summary__rows")]' )->length );
		$this->assertSame( 1, $review->query( '//*[@class="aggr-summary__total"]' )->length );
		$this->assertStringContainsString( '450.00', $review->evaluate( 'string(//*[@class="aggr-summary__total"])' ) );
		$this->assertStringContainsString( 'Launch package', $review->evaluate( 'string(//ul[@class="aggr-check"])' ) );
		$this->assertSame( 1, $review->query( '//*[@class="aggr-summary__total"]/preceding::ul[@class="aggr-check"]' )->length );
		$this->assertSame( 1, $review->query( '//*[@class="aggr-summary__total"]/following::*[@id="aggr-review-preview-heading"]' )->length );

		foreach ( array( 'details', 'creative' ) as $step ) {
			$other = $this->plan( $campaign_id, array( 'step' => $step ) );

			$this->assertSame( 1, $other->query( '//*[contains(@class,"aggr-summary__rows")]' )->length, $step );
			$this->assertSame( 0, $other->query( '//*[@id="aggr-review-preview-heading"]' )->length, $step );
		}
	}

	/**
	 * Notes are folded until there is one, and are posted by the submit form
	 * either way.
	 *
	 * @return void
	 */
	public function test_notes_are_folded_until_there_is_one(): void {
		$empty   = $this->review_rest( '' );
		$written = $this->review_rest( 'Evenings, please.' );

		$this->assertSame( 1, $empty->query( '//form[@id="aggr-submit-form"]//details[not(@open)]//textarea[@name="advertiser_notes"]' )->length );
		$this->assertSame( 1, $written->query( '//form[@id="aggr-submit-form"]//details[@open]//textarea[@name="advertiser_notes"]' )->length );
		$this->assertSame( 'Evenings, please.', $written->evaluate( 'string(//textarea)' ) );
	}

	/**
	 * The end of the review step, for a campaign ready to submit.
	 *
	 * @param string $notes Stored notes.
	 * @return DOMXPath
	 */
	private function review_rest( string $notes ): DOMXPath {
		$aggr_campaign     = array(
			'id'               => 7,
			'autosave_rev'     => 1,
			'advertiser_notes' => $notes,
			'budget_cents'     => 45000,
			'currency'         => 'USD',
		);
		$aggr_cta          = array( 'labels' => array( array( 'text' => 'Submit for review' ) ) );
		$aggr_creatives    = array();
		$aggr_slots        = array();
		$aggr_review_ready = true;
		$aggr_campaign_url = 'https://example.test/campaign/7';

		ob_start();
		require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-review-rest.php';

		return $this->document( (string) ob_get_clean() );
	}

	/**
	 * The dashboard, rendered.
	 *
	 * @return DOMXPath
	 */
	private function dashboard(): DOMXPath {
		ob_start();
		require AGGR_PLUGIN_DIR . 'templates/portal/screens/dashboard.php';

		return $this->document( (string) ob_get_clean() );
	}

	/**
	 * A campaign's setup, rendered through its route: the first step unless told otherwise.
	 *
	 * @param int                   $campaign_id Campaign post id.
	 * @param array<string, string> $args        Display state carried by the redirect.
	 * @return DOMXPath
	 */
	private function plan( int $campaign_id, array $args = array() ): DOMXPath {
		$this->set_permalink_structure( '/%postname%/' );
		Plugin::instance()->container()->get( Router::class )->register_rules();
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Test setup: the rules have to exist before go_to() can resolve one.
		flush_rewrite_rules( false );

		$this->go_to( add_query_arg( $args + array( 'step' => 'details' ), Routes::url( Request::ROUTE_CAMPAIGNS, $campaign_id ) ) );

		ob_start();
		require AGGR_PLUGIN_DIR . 'templates/portal/campaigns-detail.php';

		return $this->document( (string) ob_get_clean() );
	}

	/**
	 * Markup as a queryable document.
	 *
	 * @param string $html Rendered markup.
	 * @return DOMXPath
	 */
	private function document( string $html ): DOMXPath {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );

		$document->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return new DOMXPath( $document );
	}

	/**
	 * A draft made through the editor, with a package when one is given.
	 *
	 * @param int $package_id Package post id, or zero for none.
	 * @return int
	 */
	private function draft( int $package_id ): int {
		$actions     = Plugin::instance()->container()->get( Campaign_Actions::class );
		$campaign_id = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Campaign_Editor::class )->create( 'Draft' );

		$this->assertIsInt( $campaign_id );

		if ( $package_id > 0 ) {
			$this->assertSame( 1, $actions->process_choose_package( $campaign_id, $package_id ) );
		}

		return $campaign_id;
	}

	/**
	 * An organization owned by one user.
	 *
	 * @param int $owner Owning user id.
	 * @return int
	 */
	private function make_org( int $owner ): int {
		$org_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
			)
		);

		update_post_meta( $org_id, Org_Repository::META_OWNER_USER, $owner );

		return $org_id;
	}

	/**
	 * A campaign in a given state.
	 *
	 * @param int    $org_id Owning organization.
	 * @param string $status Post status.
	 * @param string $title  Title.
	 * @param string $date   Post date, or '' for now.
	 * @return int
	 */
	private function make_campaign( int $org_id, string $status, string $title, string $date = '' ): int {
		$campaign_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => $title,
			) + ( '' === $date ? array() : array( 'post_date' => $date ) )
		);

		update_post_meta( $campaign_id, Campaign_Repository::META_ORG_ID, $org_id );

		return $campaign_id;
	}

	/**
	 * An active fixed-length package over the fixture placement.
	 *
	 * @param string $name Package name.
	 * @param int    $days Duration in days.
	 * @return int
	 */
	private function make_package( string $name, int $days ): int {
		$package_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);

		add_post_meta( $package_id, Package_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $package_id, Package_Repository::META_DURATION_DAYS, $days );
		update_post_meta( $package_id, Package_Repository::META_PRICE_CENTS, 45000 );
		update_post_meta( $package_id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $package_id, Package_Repository::META_IS_ACTIVE, 1 );

		return $package_id;
	}
}
