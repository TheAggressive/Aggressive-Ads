<?php
/**
 * Carries the two retired notes fields into the campaign message log.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Repository\Campaign_Message_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use RuntimeException;

/**
 * Schema 47's data step.
 *
 * Each campaign's staff-only notes become one internal message, and its
 * review feedback one advertiser-visible feedback message, authored by the
 * plugin. A message's `origin` names the field and campaign it came from, so a
 * retried step writes nothing twice; the old meta is deleted only once the
 * message that replaces it is stored. The advertiser's own notes for the
 * reviewer stay a campaign field: they are part of what was submitted, with
 * its revision, not a message in a conversation.
 *
 * Delete this class with the step when the baseline next moves past 47.
 */
final class Campaign_Notes_Carrier {

	/** Staff-only notes, retired. */
	public const META_INTERNAL = '_aggr_internal_notes';

	/** Advertiser-visible review feedback, retired. */
	public const META_REVIEW = '_aggr_review_notes';

	/** Rows read at a time. */
	private const BATCH = 200;

	/**
	 * Constructor.
	 *
	 * @param Campaign_Message_Repository $messages  Message persistence.
	 * @param Campaign_Repository         $campaigns Campaign persistence.
	 */
	public function __construct(
		private readonly Campaign_Message_Repository $messages,
		private readonly Campaign_Repository $campaigns
	) {
	}

	/**
	 * Carries every remaining note and removes the old fields.
	 *
	 * @return int How many notes were carried.
	 * @throws RuntimeException When a note could not be stored; nothing is deleted for it, and the step is retried.
	 */
	public function run(): int {
		$carried = 0;
		$seen    = 0;
		$full    = false;

		do {
			$rows = $this->messages->retired_notes_after( array( self::META_INTERNAL, self::META_REVIEW ), $seen, self::BATCH );
			$full = self::BATCH === count( $rows );

			foreach ( $rows as $row ) {
				$seen        = $row['meta_id'];
				$campaign_id = $row['campaign_id'];
				$is_internal = self::META_INTERNAL === $row['key'];
				$body        = trim( $row['value'] );

				if ( '' !== $body ) {
					$origin = ( $is_internal ? 'notes:internal:' : 'notes:review:' ) . $campaign_id;

					$this->messages->insert(
						array(
							'campaign_id' => $campaign_id,
							'org_id'      => $this->campaigns->org_id( $campaign_id ),
							'visibility'  => $is_internal ? Campaign_Message_Repository::INTERNAL : Campaign_Message_Repository::ADVERTISER,
							'kind'        => $is_internal ? Campaign_Message_Repository::KIND_MESSAGE : Campaign_Message_Repository::KIND_FEEDBACK,
							'author_id'   => 0,
							'author_kind' => Campaign_Message_Repository::AUTHOR_SYSTEM,
							'body'        => $body,
							'origin'      => $origin,
						)
					);

					if ( ! $this->messages->has_origin( $origin ) ) {
						throw new RuntimeException( sprintf( 'Campaign %d\'s notes could not be carried into its messages.', $campaign_id ) );
					}

					++$carried;
				}

				$this->messages->delete_retired_note( $row['meta_id'] );
			}
		} while ( $full );

		return $carried;
	}
}
