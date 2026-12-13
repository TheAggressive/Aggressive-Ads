<?php
/**
 * What is assigned where, for the screens that show a campaign.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Domain\Assignment_Rules;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Asset_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Creative_Attachment_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Creative_Revision_Repository;
use Aggressive\Ads\Repository\Image_Projection_Repository;
use Aggressive\Ads\Repository\Image_Resource_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;

/**
 * Structure from the assignment; values from the revision.
 *
 * The assignment's denormalized `click_url` and `alt_text` are a snapshot taken
 * at approval, correct only while the source is immutable. That holds for
 * serving. It does not hold for editing surfaces, where a draft creative is
 * still edited in place — reading the snapshot there would show an advertiser
 * their own edit ignored. The distinction goes away when every edit creates a
 * revision.
 *
 * Missing rows heal on the way past, so a creative is assigned the first time
 * an authorized reader looks at its campaign.
 */
final class Assigned_Creatives {

	/**
	 * Builds the reader.
	 *
	 * @param Creative_Assignment_Repository $assignments Assignment persistence.
	 * @param Creative_Repository            $creatives   Creative persistence.
	 * @param Creative_Attachment_Repository $attachments Promoted attachments.
	 * @param Creative_Asset_Repository      $assets      One asset per artwork.
	 * @param Line_Item_Repository           $line_items  The default line item.
	 * @param Campaign_Repository            $campaigns   Campaign status.
	 * @param Creative_Revision_Repository   $revisions   Revision chains.
	 */
	public function __construct(
		private readonly Creative_Assignment_Repository $assignments,
		private readonly Creative_Repository $creatives,
		private readonly Creative_Attachment_Repository $attachments,
		private readonly Creative_Asset_Repository $assets,
		private readonly Line_Item_Repository $line_items,
		private readonly Campaign_Repository $campaigns,
		private readonly Creative_Revision_Repository $revisions
	) {
	}

	/**
	 * Revision ids assigned to a campaign, healing anything missing.
	 *
	 * Adds no gate of its own: the caller must have authorized the campaign
	 * already. Healing writes, and a write on an unauthorized read is a
	 * denial-of-service vector.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<int, int> Creative (revision) ids, in assignment order.
	 */
	public function revision_ids( int $campaign_id ): array {
		if ( $campaign_id <= 0 ) {
			return array();
		}

		$rows = $this->heal( $campaign_id );

		$ids = array();

		foreach ( $rows as $row ) {
			$revision_id = (int) ( $row['revision_id'] ?? 0 );

			if ( $revision_id > 0 && ! in_array( $revision_id, $ids, true ) ) {
				$ids[] = $revision_id;
			}
		}

		return $ids;
	}

	/**
	 * Creates whichever assignments a campaign is missing.
	 *
	 * Per creative, not all-or-nothing: a campaign can have some of its
	 * creatives assigned and not the rest.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<int, array<string, mixed>>
	 */
	private function heal( int $campaign_id ): array {
		$rows     = $this->assignments->for_campaign( $campaign_id );
		$assigned = array();

		foreach ( $rows as $row ) {
			$assigned[ (int) ( $row['revision_id'] ?? 0 ) ] = true;
		}

		$created = false;

		foreach ( $this->creatives->for_campaign( $campaign_id ) as $creative ) {
			$creative_id = (int) $creative['id'];

			if ( isset( $assigned[ $creative_id ] ) ) {
				continue;
			}

			$this->assign( $creative_id );
			$created = true;
		}

		return $created ? $this->assignments->for_campaign( $campaign_id ) : $rows;
	}

	/**
	 * Gives one creative its asset and assignment.
	 *
	 * Public for the seeders and tests that need a creative assigned without
	 * reading its campaign; the caller must have authorized it.
	 *
	 * @param int $creative_id Creative post id.
	 * @return array<string, mixed>|null The assignment row, or null when the
	 *                                   creative has nowhere to be assigned.
	 */
	public function assign( int $creative_id ): ?array {
		$details = $this->creatives->details( $creative_id );

		if ( null === $details ) {
			return null;
		}

		$campaign_id  = (int) ( $details['campaign_id'] ?? 0 );
		$placement_id = (int) ( $details['placement_id'] ?? 0 );

		if ( $campaign_id <= 0 || $placement_id <= 0 ) {
			return null;
		}

		$line_item = $this->line_items->ensure_default( $campaign_id );

		if ( null === $line_item ) {
			return null;
		}

		$root  = $this->revisions->chain_root( $creative_id );
		$asset = $this->assets->ensure_for_root(
			$root,
			(int) ( $details['org_id'] ?? 0 ),
			$this->creatives->title( $root )
		);

		$image_fields = ( new Image_Projection_Repository() )->available() ? ( new Image_Resource_Repository() )->projection( $creative_id ) : array();
		return $this->assignments->ensure(
			array_merge(
				$image_fields,
				array(
					'line_item_id'    => (int) $line_item['id'],
					'campaign_id'     => $campaign_id,
					'organization_id' => (int) ( $details['org_id'] ?? 0 ),
					'asset_id'        => $asset,
					'revision_id'     => $creative_id,
					'placement_id'    => $placement_id,
					'status'          => Assignment_Rules::status_for_campaign( $this->campaigns->status( $campaign_id ) ),
					'click_url'       => (string) ( $details['click_url'] ?? '' ),
					'alt_text'        => (string) ( $details['alt_text'] ?? '' ),
					'width'           => (int) ( $details['width'] ?? 0 ),
					'height'          => (int) ( $details['height'] ?? 0 ),
					// `details()` does not carry this; the repository has its own accessor.
					'attachment_id'   => $this->attachments->attachment_id( $creative_id ),
				)
			)
		);
	}
}
