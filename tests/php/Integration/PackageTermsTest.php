<?php
/**
 * Delivery terms a package presets, against real WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Line_Item_Rules;
use Aggressive\Ads\Install\Installer;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Security\Ownership;
use Aggressive\Ads\Security\Roles;
use Aggressive\Ads\Workflow\Campaign_Copier;
use Aggressive\Ads\Workflow\Campaign_Editor;
use Aggressive\Ads\Workflow\Package_Manager;
use WP_Error;
use WP_UnitTestCase;

/**
 * A package presets a line item's strategy, and the campaign keeps what it got (#281).
 *
 * The negatives carry most of the weight: an unchanged re-save must not undo
 * somebody's edit, a package that never had terms must not touch a legacy
 * line item, and terms a line item would refuse must never reach one.
 */
final class PackageTermsTest extends WP_UnitTestCase {

	/**
	 * Advertiser who owns the organization.
	 *
	 * @var int
	 */
	private int $advertiser;

	/**
	 * Administrator who manages the catalogue.
	 *
	 * @var int
	 */
	private int $administrator;

	/**
	 * Active placement.
	 *
	 * @var int
	 */
	private int $placement_id;

	/**
	 * Package catalogue.
	 *
	 * @var Package_Repository
	 */
	private Package_Repository $packages;

	/**
	 * Line items.
	 *
	 * @var Line_Item_Repository
	 */
	private Line_Item_Repository $line_items;

	/**
	 * Draft workflow.
	 *
	 * @var Campaign_Editor
	 */
	private Campaign_Editor $editor;

	/** One tenant, one active placement, the workflows under test. */
	public function set_up(): void {
		parent::set_up();

		( new Installer( new Audit_Repository(), new Roles() ) )->install_roles();

		$this->advertiser    = self::factory()->user->create( array( 'role' => Roles::ADVERTISER ) );
		$this->administrator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$org_id              = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::ORGANIZATION,
				'post_status' => 'publish',
				'post_title'  => 'Bright Angle Media',
			)
		);

		update_post_meta( $org_id, Org_Repository::META_OWNER_USER, $this->advertiser );

		$this->placement_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PLACEMENT,
				'post_status' => 'publish',
				'post_title'  => 'Homepage Leaderboard',
			)
		);

		update_post_meta( $this->placement_id, Placement_Repository::META_IS_ACTIVE, 1 );
		update_post_meta( $this->placement_id, Placement_Repository::META_SIZE, '728x90' );

		$container        = Plugin::instance()->container();
		$this->packages   = $container->get( Package_Repository::class );
		$this->line_items = $container->get( Line_Item_Repository::class );
		$this->editor     = $container->get( Campaign_Editor::class );

		$container->get( Org_Repository::class )->flush_cache();
		$container->get( Ownership::class )->flush_cache();
	}

	/**
	 * An active, complete package.
	 *
	 * @param string $name Title.
	 */
	private function package( string $name ): int {
		$package_id = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::PACKAGE,
				'post_status' => 'publish',
				'post_title'  => $name,
			)
		);

		add_post_meta( $package_id, Package_Repository::META_PLACEMENT_ID, $this->placement_id );
		update_post_meta( $package_id, Package_Repository::META_DURATION_DAYS, 30 );
		update_post_meta( $package_id, Package_Repository::META_PRICE_CENTS, 45000 );
		update_post_meta( $package_id, Package_Repository::META_CURRENCY, 'USD' );
		update_post_meta( $package_id, Package_Repository::META_IS_ACTIVE, 1 );

		return $package_id;
	}

	/**
	 * A package with stored terms, written the way the manager writes them.
	 *
	 * @param string               $name  Title.
	 * @param array<string, mixed> $terms Valid terms.
	 */
	private function package_with_terms( string $name, array $terms ): int {
		$package_id = $this->package( $name );
		$clean      = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Package_Terms::class )->clean( $terms );

		$this->assertIsArray( $clean );
		$this->assertIsInt( $this->packages->save_terms( $package_id, $clean ) );

		return $package_id;
	}

	/** A new draft, as the advertiser. */
	private function draft(): int {
		wp_set_current_user( $this->advertiser );

		$campaign_id = $this->editor->create( 'Spring guide' );

		$this->assertIsInt( $campaign_id );

		return $campaign_id;
	}

	/**
	 * Saves a package selection through the editor.
	 *
	 * @param int $campaign_id Campaign.
	 * @param int $package_id  Package.
	 */
	private function select( int $campaign_id, int $package_id ): int|WP_Error {
		$revision = Plugin::instance()->container()->get( Campaign_Repository::class )->autosave_revision( $campaign_id );

		return $this->editor->save( $campaign_id, array( 'package_id' => $package_id ), $revision );
	}

	/**
	 * The default line item's strategy fields.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array<string, mixed>
	 */
	private function strategy( int $campaign_id ): array {
		$row = $this->line_items->default_for_campaign( $campaign_id );

		$this->assertIsArray( $row );

		$strategy = array();

		foreach ( array_keys( Line_Item_Rules::STRATEGY_DEFAULTS ) as $field ) {
			// The row decodes policies; compare them as the JSON a line item stores.
			$value              = $row[ $field ];
			$strategy[ $field ] = is_array( $value ) ? (string) wp_json_encode( array() === $value ? new \stdClass() : $value ) : $value;
		}

		return $strategy;
	}

	/**
	 * Edits the default line item the way staff would.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $fields      Fields to write.
	 */
	private function edit_line_item( int $campaign_id, array $fields ): void {
		$row = $this->line_items->default_for_campaign( $campaign_id );

		$this->assertIsArray( $row );
		$this->assertIsInt( $this->line_items->update( (int) $row['id'], $campaign_id, $fields, (int) $row['revision'] ) );
	}

	public function test_a_new_line_item_starts_with_the_shared_defaults(): void {
		$this->assertSame( Line_Item_Rules::STRATEGY_DEFAULTS, $this->strategy( $this->draft() ) );
	}

	public function test_the_manager_versions_a_change_and_only_a_change(): void {
		wp_set_current_user( $this->administrator );

		$manager = Plugin::instance()->container()->get( Package_Manager::class );
		$fields  = array(
			'name'            => 'Homepage takeover',
			'placement_ids'   => array( $this->placement_id ),
			'duration_days'   => 7,
			'custom_duration' => false,
			'price_cents'     => 90000,
			'currency'        => 'USD',
			'is_active'       => true,
			'is_default'      => false,
			'line_item_terms' => array(
				'pacing_mode' => 'asap',
				'priority'    => 10,
			),
		);

		$package_id = $manager->create( $fields );

		$this->assertIsInt( $package_id );
		$this->assertSame( 1, $this->packages->terms_version( $package_id ) );
		$this->assertSame(
			array(
				'pacing_mode' => 'asap',
				'priority'    => 10,
			),
			$this->packages->line_item_terms( $package_id )
		);

		$this->assertTrue( $manager->update( $package_id, $fields ) );
		$this->assertSame( 1, $this->packages->terms_version( $package_id ), 'Saving the same terms again made every draft on the package look out of date.' );

		$without_terms = $fields;
		unset( $without_terms['line_item_terms'] );

		$this->assertTrue( $manager->update( $package_id, $without_terms ) );
		$this->assertSame( 1, $this->packages->terms_version( $package_id ), 'A client that does not send terms cleared them.' );
		$this->assertNotSame( array(), $this->packages->line_item_terms( $package_id ) );

		$this->assertTrue( $manager->update( $package_id, array_merge( $fields, array( 'line_item_terms' => array( 'priority' => 20 ) ) ) ) );
		$this->assertSame( 2, $this->packages->terms_version( $package_id ) );

		$this->assertTrue( $manager->update( $package_id, array_merge( $fields, array( 'line_item_terms' => array() ) ) ) );
		$this->assertSame( 3, $this->packages->terms_version( $package_id ), 'Clearing terms is a change.' );
		$this->assertSame( array(), $this->packages->line_item_terms( $package_id ) );
	}

	/**
	 * Terms a line item would refuse are refused at the package.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_terms(): array {
		return array(
			'not an object'                    => array( 'asap' ),
			'the campaign owns the budget'     => array( array( 'budget_cents' => 100 ) ),
			'the line item owns its name'      => array( array( 'name' => 'Takeover' ) ),
			'an unsupported pacing mode'       => array( array( 'pacing_mode' => 'burst' ) ),
			'a goal with no amount'            => array( array( 'goal_type' => 'impressions' ) ),
			'targeting the engine cannot read' => array( array( 'targeting_rules' => array( 'value' => 'local' ) ) ),
			'a daily cap above the lifetime'   => array(
				array(
					'daily_cap'    => 500,
					'lifetime_cap' => 100,
				),
			),
		);
	}

	/**
	 * Terms a line item would refuse are refused at the package.
	 *
	 * @dataProvider invalid_terms
	 *
	 * @param mixed $terms Candidate terms.
	 */
	public function test_terms_a_line_item_would_refuse_are_never_stored( mixed $terms ): void {
		wp_set_current_user( $this->administrator );

		$result = Plugin::instance()->container()->get( Package_Manager::class )->create(
			array(
				'name'            => 'Sidebar campaign',
				'placement_ids'   => array( $this->placement_id ),
				'duration_days'   => 30,
				'custom_duration' => false,
				'price_cents'     => 30000,
				'currency'        => 'USD',
				'is_active'       => true,
				'is_default'      => false,
				'line_item_terms' => $terms,
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame(
			array(),
			get_posts(
				array(
					'post_type' => Post_Types::PACKAGE,
					'title'     => 'Sidebar campaign',
					'fields'    => 'ids',
				)
			)
		);
	}

	public function test_choosing_a_package_writes_its_terms_onto_the_line_item(): void {
		$package_id  = $this->package_with_terms(
			'Fixed-impression package',
			array(
				'goal_type'    => 'impressions',
				'goal_amount'  => 50000,
				'pacing_mode'  => 'even',
				'lifetime_cap' => 50000,
			)
		);
		$campaign_id = $this->draft();

		$this->assertIsInt( $this->select( $campaign_id, $package_id ) );

		$strategy = $this->strategy( $campaign_id );

		$this->assertSame( 'impressions', $strategy['goal_type'] );
		$this->assertSame( 50000, $strategy['goal_amount'] );
		$this->assertSame( 50000, $strategy['lifetime_cap'] );
		$this->assertSame( Line_Item_Rules::STRATEGY_DEFAULTS['priority'], $strategy['priority'], 'A field the package leaves out is not the line item default.' );
		$this->assertSame( $package_id . ':1', get_post_meta( $campaign_id, Campaign_Repository::META_APPLIED_TERMS, true ) );
	}

	public function test_a_package_targeting_preset_reaches_the_line_item(): void {
		$rules       = array(
			'operator' => 'AND',
			'rules'    => array(
				array(
					'dimension' => 'categories',
					'operator'  => 'contains',
					'value'     => 'local',
				),
				array(
					'dimension' => 'size',
					'operator'  => 'eq',
					'value'     => '300x250',
				),
			),
		);
		$package_id  = $this->package_with_terms( 'Monthly local-business package', array( 'targeting_rules' => $rules ) );
		$campaign_id = $this->draft();

		$this->assertIsInt( $this->select( $campaign_id, $package_id ) );

		$this->assertSame( $rules, json_decode( $this->strategy( $campaign_id )['targeting_rules'], true ) );
	}

	public function test_saving_the_same_package_again_keeps_a_staff_edit(): void {
		$package_id  = $this->package_with_terms( 'Sidebar campaign', array( 'priority' => 50 ) );
		$campaign_id = $this->draft();

		$this->assertIsInt( $this->select( $campaign_id, $package_id ) );

		$this->edit_line_item( $campaign_id, array( 'priority' => 7 ) );

		$this->assertIsInt( $this->select( $campaign_id, $package_id ) );
		$this->assertSame( 7, $this->strategy( $campaign_id )['priority'], 'An unchanged package selection undid somebody\'s edit.' );
	}

	public function test_changed_terms_reach_a_draft_that_saves_the_package_again(): void {
		$package_id  = $this->package_with_terms( 'Article sponsorship', array( 'priority' => 50 ) );
		$campaign_id = $this->draft();

		$this->assertIsInt( $this->select( $campaign_id, $package_id ) );
		$this->assertIsInt( $this->packages->save_terms( $package_id, array( 'priority' => 60 ) ) );
		$this->assertIsInt( $this->select( $campaign_id, $package_id ) );

		$this->assertSame( 60, $this->strategy( $campaign_id )['priority'] );
	}

	public function test_moving_to_a_package_without_terms_resets_the_strategy(): void {
		$capped      = $this->package_with_terms(
			'Monthly local-business package',
			array(
				'daily_cap'    => 1000,
				'lifetime_cap' => 30000,
			)
		);
		$plain       = $this->package( 'Plain package' );
		$campaign_id = $this->draft();

		$this->assertIsInt( $this->select( $campaign_id, $capped ) );
		$this->assertSame( 1000, $this->strategy( $campaign_id )['daily_cap'] );

		$this->assertIsInt( $this->select( $campaign_id, $plain ) );
		$this->assertSame( Line_Item_Rules::STRATEGY_DEFAULTS, $this->strategy( $campaign_id ), 'The previous package\'s caps travelled with the campaign.' );
	}

	public function test_a_package_that_never_had_terms_leaves_a_line_item_alone(): void {
		$plain       = $this->package( 'Legacy package' );
		$campaign_id = $this->draft();

		$this->edit_line_item( $campaign_id, array( 'pacing_mode' => 'asap' ) );

		$this->assertIsInt( $this->select( $campaign_id, $plain ) );
		$this->assertSame( 'asap', $this->strategy( $campaign_id )['pacing_mode'], 'A package with no terms rewrote a line item that predates them.' );
	}

	public function test_stored_terms_that_no_longer_validate_refuse_the_selection(): void {
		$package_id  = $this->package( 'Tampered package' );
		$campaign_id = $this->draft();

		update_post_meta( $package_id, Package_Repository::META_LINE_ITEM_TERMS, wp_slash( (string) wp_json_encode( array( 'pacing_mode' => 'burst' ) ) ) );
		update_post_meta( $package_id, Package_Repository::META_TERMS_VERSION, 1 );

		$result = $this->select( $campaign_id, $package_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_package_misconfigured', $result->get_error_code() );
		$this->assertSame( 0, Plugin::instance()->container()->get( Campaign_Repository::class )->package_id( $campaign_id ), 'A refused selection was saved anyway.' );
		$this->assertSame( Line_Item_Rules::STRATEGY_DEFAULTS, $this->strategy( $campaign_id ) );
	}

	public function test_a_copy_starts_with_the_package_terms(): void {
		$package_id = $this->package_with_terms( 'Multi-placement sponsorship', array( 'priority' => 30 ) );
		$source_id  = $this->draft();

		$this->assertIsInt( $this->select( $source_id, $package_id ) );

		$copy_id = Plugin::instance()->container()->get( Campaign_Copier::class )->copy( $source_id );

		$this->assertIsInt( $copy_id );
		$this->assertSame( 30, $this->strategy( $copy_id )['priority'] );
	}
}
