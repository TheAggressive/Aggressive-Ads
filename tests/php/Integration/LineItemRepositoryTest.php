<?php
/**
 * Line-item persistence and migration.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use WP_UnitTestCase;

final class LineItemRepositoryTest extends WP_UnitTestCase {

	/**
	 * Campaign persistence.
	 *
	 * @var Campaign_Repository
	 */
	private Campaign_Repository $campaigns;

	/**
	 * Line-item persistence.
	 *
	 * @var Line_Item_Repository
	 */
	private Line_Item_Repository $line_items;

	public function set_up(): void {
		parent::set_up();
		$this->campaigns  = Plugin::instance()->container()->get( Campaign_Repository::class );
		$this->line_items = Plugin::instance()->container()->get( Line_Item_Repository::class );
		$this->line_items->install_table();
	}

	public function test_default_creation_is_idempotent_and_maps_campaign_fields(): void {
		$campaign = $this->campaign( 'Launch', Post_Statuses::LIVE, 42 );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, 1000 );
		update_post_meta( $campaign, Campaign_Repository::META_END_TS, 2000 );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 87500 );

		$first  = $this->line_items->ensure_default( $campaign );
		$second = $this->line_items->ensure_default( $campaign );

		$this->assertNotNull( $first );
		$this->assertSame( $first['id'], $second['id'] );
		$this->assertCount( 1, $this->line_items->for_campaign( $campaign ) );
		$this->assertSame( 42, $first['organization_id'] );
		$this->assertSame( 'Launch', $first['name'] );
		$this->assertSame( 'live', $first['status'] );
		$this->assertSame( 1000, $first['start_at_ts'] );
		$this->assertSame( 2000, $first['end_at_ts'] );
		$this->assertSame( 87500, $first['budget_cents'] );
		$this->assertTrue( $first['is_default'] );
	}

	public function test_legacy_titles_are_bounded_and_empty_titles_get_a_stable_name(): void {
		$long     = $this->campaign( str_repeat( 'É', 220 ), Post_Statuses::DRAFT, 42 );
		$untitled = $this->campaign( '', Post_Statuses::DRAFT, 42 );

		$long_row     = $this->line_items->ensure_default( $long );
		$untitled_row = $this->line_items->ensure_default( $untitled );

		$this->assertNotNull( $long_row );
		$this->assertNotNull( $untitled_row );
		$this->assertSame( 191, mb_strlen( $long_row['name'] ) );
		$this->assertSame( 'Campaign ' . $untitled, $untitled_row['name'] );
	}

	public function test_optimistic_update_allows_one_writer_and_rejects_stale_revision(): void {
		$campaign = $this->campaign( 'Concurrent', Post_Statuses::DRAFT, 7 );
		$row      = $this->line_items->ensure_default( $campaign );
		$this->assertNotNull( $row );

		$next = $this->line_items->update(
			(int) $row['id'],
			$campaign,
			array(
				'pacing_mode' => 'asap',
				'weight'      => 250,
			),
			1
		);
		$lost = $this->line_items->update( (int) $row['id'], $campaign, array( 'weight' => 999 ), 1 );
		$read = $this->line_items->default_for_campaign( $campaign );

		$this->assertSame( 2, $next );
		$this->assertFalse( $lost );
		$this->assertSame( 250, $read['weight'] );
		$this->assertSame( 'asap', $read['pacing_mode'] );
	}

	public function test_campaign_projection_updates_lifecycle_schedule_and_budget(): void {
		$campaign = $this->campaign( 'Projection', Post_Statuses::DRAFT, 9 );
		$this->line_items->ensure_default( $campaign );
		$this->campaigns->update_status( $campaign, Post_Statuses::SCHEDULED );
		update_post_meta( $campaign, Campaign_Repository::META_START_TS, 3000 );
		update_post_meta( $campaign, Campaign_Repository::META_BUDGET_CENTS, 12345 );

		$this->assertTrue( $this->line_items->sync_default_from_campaign( $campaign ) );
		$row = $this->line_items->default_for_campaign( $campaign );
		$this->assertSame( 'scheduled', $row['status'] );
		$this->assertSame( 3000, $row['start_at_ts'] );
		$this->assertSame( 12345, $row['budget_cents'] );
	}

	public function test_deleting_a_campaign_removes_its_line_items(): void {
		$campaign = $this->campaign( 'Delete me', Post_Statuses::DRAFT, 9 );
		$this->assertNotNull( $this->line_items->ensure_default( $campaign ) );

		wp_delete_post( $campaign, true );

		$this->assertSame( array(), $this->line_items->for_campaign( $campaign ) );
	}

	private function campaign( string $title, string $status, int $org_id ): int {
		$campaign = (int) self::factory()->post->create(
			array(
				'post_type'   => Post_Types::CAMPAIGN,
				'post_status' => $status,
				'post_title'  => $title,
			)
		);
		update_post_meta( $campaign, Campaign_Repository::META_ORG_ID, $org_id );

		return $campaign;
	}

	/**
	 * **A campaign renamed after its first detail view takes the name with it.**
	 *
	 * The bug this closes, in the sequence that produced it. The wizard creates
	 * a campaign under a placeholder title; the first detail view creates the
	 * default line item and freezes that placeholder into its name; the
	 * advertiser then names the campaign properly. Before the projection
	 * carried the name, the Delivery strategy panel showed "Untitled campaign"
	 * for the rest of the campaign's life, and the browser suite caught it.
	 *
	 * @return void
	 */
	public function test_a_default_line_item_follows_a_campaign_rename(): void {
		$campaign = $this->campaign( 'Untitled campaign', Post_Statuses::DRAFT, 4 );

		$this->line_items->ensure_default( $campaign );

		$this->assertSame(
			'Untitled campaign',
			$this->line_items->default_for_campaign( $campaign )['name'],
			'The fixture must start from the placeholder, or it is not testing the rename.'
		);

		wp_update_post(
			array(
				'ID'         => $campaign,
				'post_title' => 'Spring season launch',
			)
		);

		$this->assertTrue( $this->line_items->sync_default_from_campaign( $campaign ) );

		$row = $this->line_items->default_for_campaign( $campaign );

		$this->assertSame( 'Spring season launch', $row['name'] );
		$this->assertTrue( $row['name_is_derived'] );
	}

	/**
	 * **A publisher's own name is never overwritten by a later rename.**
	 *
	 * The other half, and the reason the flag exists rather than a comparison
	 * against the revision counter: any edit bumps the revision, so inferring
	 * provenance from it would freeze the name of every line item whose pacing
	 * somebody adjusted, and re-deriving unconditionally would throw away a
	 * deliberate rename.
	 *
	 * @return void
	 */
	public function test_a_renamed_line_item_stops_following_the_campaign(): void {
		$campaign = $this->campaign( 'Untitled campaign', Post_Statuses::DRAFT, 4 );
		$row      = $this->line_items->ensure_default( $campaign );

		$revision = $this->line_items->update(
			(int) $row['id'],
			$campaign,
			array( 'name' => 'Retargeting, week 2' ),
			(int) $row['revision']
		);

		$this->assertIsInt( $revision );
		$this->assertFalse( $this->line_items->default_for_campaign( $campaign )['name_is_derived'] );

		wp_update_post(
			array(
				'ID'         => $campaign,
				'post_title' => 'Spring season launch',
			)
		);

		$this->line_items->sync_default_from_campaign( $campaign );

		$after = $this->line_items->default_for_campaign( $campaign );

		$this->assertSame( 'Retargeting, week 2', $after['name'] );
		$this->assertFalse( $after['name_is_derived'] );
	}

	/**
	 * An unrelated edit does not stop the name following the campaign.
	 *
	 * Pins the distinction the revision counter could not make.
	 *
	 * @return void
	 */
	public function test_an_edit_that_is_not_a_rename_leaves_the_name_derived(): void {
		$campaign = $this->campaign( 'Untitled campaign', Post_Statuses::DRAFT, 4 );
		$row      = $this->line_items->ensure_default( $campaign );

		$this->line_items->update(
			(int) $row['id'],
			$campaign,
			array( 'pacing_mode' => 'asap' ),
			(int) $row['revision']
		);

		wp_update_post(
			array(
				'ID'         => $campaign,
				'post_title' => 'Spring season launch',
			)
		);

		$this->line_items->sync_default_from_campaign( $campaign );

		$after = $this->line_items->default_for_campaign( $campaign );

		$this->assertSame( 'asap', $after['pacing_mode'] );
		$this->assertSame( 'Spring season launch', $after['name'] );
		$this->assertTrue( $after['name_is_derived'] );
	}
}
