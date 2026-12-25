<?php
/**
 * The creatives a reviewer judges on the review screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Repository\Creative_Attachment_Repository;
use Aggressive\Ads\Repository\Creative_Decision_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Creative_Revision_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Workflow\Assigned_Creatives;
use Aggressive\Ads\Workflow\Creative_Approval;
use Aggressive\Ads\Workflow\Creative_Promoter;

/**
 * A campaign's creatives and pending replacements, as the review screen shows them.
 *
 * Like the rest of the review screen it has no gate of its own: the capability
 * is checked before `Review_Data` asks for these rows.
 */
final class Review_Creatives {

	/**
	 * Constructor.
	 *
	 * @param Creative_Repository            $creatives   Creative persistence.
	 * @param Creative_Attachment_Repository $attachments Media Library copy of the artwork.
	 * @param Creative_Revision_Repository   $revisions   Revision chain persistence.
	 * @param Assigned_Creatives             $assigned    What is assigned where.
	 * @param Placement_Repository           $placements  Placement names.
	 * @param Creative_Approval              $approvals   Creatives awaiting publication.
	 * @param Creative_Decision_Repository   $decisions   What a reviewer decided about each revision.
	 * @param Creative_Promoter              $promoter    Whether a creative has artwork to publish.
	 */
	public function __construct(
		private readonly Creative_Repository $creatives,
		private readonly Creative_Attachment_Repository $attachments,
		private readonly Creative_Revision_Repository $revisions,
		private readonly Assigned_Creatives $assigned,
		private readonly Placement_Repository $placements,
		private readonly Creative_Approval $approvals,
		private readonly Creative_Decision_Repository $decisions,
		private readonly Creative_Promoter $promoter
	) {
	}

	/**
	 * Pending creative revisions awaiting a staff decision.
	 *
	 * @param int $campaign_id Campaign id.
	 * @return array<int, array<string, mixed>>
	 */
	public function replacements( int $campaign_id ): array {
		$rows = array();

		foreach ( $this->revisions->replacements_for_campaign( $campaign_id, array( Creative_Repository::CHANGE_PENDING ) ) as $creative ) {
			$current_id = $this->creatives->replacement_target_id( $creative['id'] );
			$current    = $this->creatives->details( $current_id );

			if ( null === $current ) {
				continue;
			}

			$rows[] = array(
				'id'            => $creative['id'],
				'current_id'    => $current_id,
				'placement'     => $this->placements->name( $creative['placement_id'] ),
				'size'          => $creative['size'],
				'dimensions'    => $creative['width'] . '×' . $creative['height'],
				'click_url'     => $creative['click_url'],
				'alt_text'      => $creative['alt_text'],
				'current_url'   => $current['click_url'],
				'current_alt'   => $current['alt_text'],
				'requested_at'  => $this->revisions->requested_at( $creative['id'] ),

				/*
				 * Derived from the two checksums, never from the request that
				 * created the revision. A reviewer seeing "artwork unchanged"
				 * is being told something the server verified, which is the
				 * whole basis for approving it at a glance.
				 */
				'text_only'     => $this->revisions->is_text_only_revision( (int) $creative['id'] ),
				'preview'       => $this->creative_preview( (int) $creative['id'] ),
				'preview_frame' => $this->creative_preview_frame( (int) $creative['id'] ),
				'file_missing'  => ! $this->promoter->has_artwork( (int) $creative['id'] ),
			);
		}

		return $rows;
	}

	/**
	 * Where to load a creative's image from.
	 *
	 * Approval promotes the artwork into the Media Library and deletes the
	 * private original, so the authenticated file route answers 404 for
	 * everything approved — correctly, because there is nothing left to stream.
	 * Pointing at it regardless meant every promoted creative on the review
	 * screen rendered as a broken image, and a reviewer opening an approved
	 * campaign saw a wall of them.
	 *
	 * This is the same fault `Portal\View_Data::creative_preview()` was fixed
	 * for, on the screen nobody checked afterwards. The two now answer the same
	 * way; `AdminReviewTest` asserts it, so a third screen cannot quietly
	 * reintroduce it.
	 *
	 * The attachment URL is public, which is not a leak: it is the same file
	 * the ad already serves to every visitor. Unpromoted artwork has no
	 * attachment and keeps the authenticated route.
	 *
	 * @param int $creative_id Creative post id.
	 * @return string
	 */
	private function creative_preview( int $creative_id ): string {
		$promoted = $this->attachments->attachment_url( $creative_id );

		if ( '' !== $promoted ) {
			return $promoted;
		}

		return add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'wp_rest' ),
			rest_url( Api::NAMESPACE . '/creatives/' . $creative_id . '/file' )
		);
	}

	/**
	 * What the device-preview frame loads.
	 *
	 * **A document, never the bytes.** Pointed at the artwork directly, a
	 * browser builds a viewer document around it with a script of its own,
	 * which the policy on those bytes correctly refuses — once per frame, in a
	 * console the next person to open has to read past. The preview route
	 * answers with one `img` under a policy that expects it, and picks the
	 * promoted or private source itself, so this does not branch on approval.
	 *
	 * @param int $creative_id Creative post id.
	 * @return string
	 */
	private function creative_preview_frame( int $creative_id ): string {
		return add_query_arg(
			'_wpnonce',
			wp_create_nonce( 'wp_rest' ),
			rest_url( Api::NAMESPACE . '/creatives/' . $creative_id . '/preview' )
		);
	}

	/**
	 * The campaign's creatives, as a reviewer needs to see them.
	 *
	 * The private path and the checksum stay out: a reviewer judges the
	 * artwork, not the filesystem, and the path is not something a browser
	 * needs to be told.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_campaign( int $campaign_id ): array {
		$rows = array();

		/*
		 * Which creatives still need a decision.
		 *
		 * Read once for the campaign rather than per row: the answer depends on
		 * the campaign's status, which does not change while this loop runs.
		 */
		$awaiting = $this->approvals->awaiting( $campaign_id );

		/*
		 * Structure from the assignment table, values from the revision. See
		 * `Assigned_Creatives` for why the denormalized columns are not read on
		 * a screen where the underlying creative is still editable.
		 */
		foreach ( $this->assigned->revision_ids( $campaign_id ) as $revision_id ) {
			$creative = $this->creatives->details( $revision_id );

			if ( null === $creative || ! $this->creatives->is_active( $revision_id ) ) {
				continue;
			}

			$rows[] = array(
				'id'            => $creative['id'],
				'placement'     => $this->placements->name( $creative['placement_id'] ),
				'size'          => $creative['size'],
				'dimensions'    => $creative['width'] > 0 && $creative['height'] > 0
					? $creative['width'] . '×' . $creative['height']
					: '',
				'click_url'     => $creative['click_url'],
				'alt_text'      => $creative['alt_text'],

				/*
				 * Whether this creative is still waiting to be published.
				 * Having an attachment is what "published" means — promotion
				 * creates one, and `_aggr_review_state` is maintained only on
				 * the replacement path, so it reads `pending` for creatives
				 * that have been serving for weeks.
				 */
				'awaiting'      => in_array( (int) $creative['id'], $awaiting, true ),
				'preview'       => $this->creative_preview( (int) $creative['id'] ),
				'preview_frame' => $this->creative_preview_frame( (int) $creative['id'] ),

				/*
				 * The file is gone, so there is nothing to preview and nothing
				 * approval could publish. The card says so instead of framing
				 * the preview route's refusal.
				 */
				'file_missing'  => ! $this->promoter->has_artwork( (int) $creative['id'] ),
				'decisions'     => $this->decision_rows( (int) $creative['id'] ),
			);
		}

		return $rows;
	}

	/**
	 * What reviewers decided about this revision, newest first.
	 *
	 * The advertiser's card shows the same decisions without the actor. Staff
	 * are the people who need to see who refused an ad; the portal payload
	 * deliberately does not.
	 *
	 * @param int $creative_id Creative id.
	 * @return array<int, array{decision: string, reason: string, at: int, at_text: string, actor: string}>
	 */
	private function decision_rows( int $creative_id ): array {
		$rows = array();

		foreach ( array_reverse( $this->decisions->for_revision( $creative_id ) ) as $row ) {
			$at = (int) $row['decided_at_ts'];

			$rows[] = array(
				'decision' => (string) $row['decision'],
				'reason'   => (string) $row['reason'],
				'at'       => $at,
				'at_text'  => Review_Format::date( $at, true ),
				'actor'    => Review_Format::user( (int) $row['actor_user_id'] ),
			);
		}

		return $rows;
	}
}
