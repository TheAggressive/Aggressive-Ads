<?php
/**
 * Copy a campaign into a new draft.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Storage\Private_Storage;
use WP_Error;

/**
 * Renew and duplicate are this copy, not a transition backwards.
 */
final class Campaign_Copier {

	/** A duplicate the advertiser edits. */
	public const AS_COPY = 'copy';

	/** The next flight of a campaign, accepted from a renewal offer. */
	public const AS_RENEWAL = 'renewal';

	/** A free flight owed for a shortfall, made by staff. */
	public const AS_MAKE_GOOD = 'make_good';

	/**
	 * Constructor.
	 *
	 * @param Campaign_Editor           $editor    Draft allocation.
	 * @param Campaign_Repository       $campaigns Campaign persistence.
	 * @param Creative_Repository       $creatives Creative persistence.
	 * @param Creative_Source           $sources   Where each creative's bytes are read from.
	 * @param Private_Storage           $storage   Private file storage.
	 * @param Audit_Repository          $audit     Audit persistence.
	 * @param Package_Repository        $packages  The package's current price.
	 * @param Line_Item_Repository|null $line_items Line-item compatibility persistence.
	 * @param Package_Terms|null        $terms      Delivery terms the package presets.
	 * @param Make_Good_Repository|null $make_goods Which campaigns may not be copied.
	 */
	public function __construct(
		private readonly Campaign_Editor $editor,
		private readonly Campaign_Repository $campaigns,
		private readonly Creative_Repository $creatives,
		private readonly Creative_Source $sources,
		private readonly Private_Storage $storage,
		private readonly Audit_Repository $audit,
		private readonly Package_Repository $packages,
		private readonly ?Line_Item_Repository $line_items = null,
		private readonly ?Package_Terms $terms = null,
		private readonly ?Make_Good_Repository $make_goods = null
	) {
	}

	/**
	 * Copies a readable campaign into a new draft owned by the same
	 * organization as the campaign it copies.
	 *
	 * The target org is the source campaign's, never the caller's. For an
	 * advertiser these are the same thing — they can only read their own
	 * organization's campaigns. For staff they are not: reading a client's
	 * campaign is allowed, so deriving the target from the caller would file
	 * the copy, its snapshot and its private creative bytes under whichever
	 * organization the staff member happened to belong to.
	 *
	 * A make-good flight is never a source. Its budget is a placeholder for
	 * delivery that was owed, so a copy of it would sell the original's price
	 * for a flight shaped by somebody else's shortfall.
	 *
	 * @param int    $source_id Source campaign post id.
	 * @param string $purpose   One of the AS_ constants, which names the copy.
	 * @return int|WP_Error
	 */
	public function copy( int $source_id, string $purpose = self::AS_COPY ): int|WP_Error {
		if ( ! current_user_can( Capabilities::SUBMIT_CAMPAIGN ) || ! current_user_can( 'create_aggr_campaigns' ) ) {
			return $this->denied( $source_id, __( 'You do not have permission to create a campaign.', 'aggressive-ads' ) );
		}

		if ( ! $this->campaigns->exists( $source_id ) || ! current_user_can( 'read_aggr_campaign', $source_id ) ) {
			return $this->denied( $source_id, __( 'You do not have permission to copy that campaign.', 'aggressive-ads' ) );
		}

		if ( $this->make_goods?->is_make_good( $source_id ) ) {
			return new WP_Error(
				'aggr_campaign_make_good_not_copyable',
				__( 'A make-good campaign cannot be copied or renewed.', 'aggressive-ads' ),
				array( 'status' => 409 )
			);
		}

		$title       = $this->copied_title( $source_id, $purpose );
		$source_org  = $this->campaigns->org_id( $source_id );
		$campaign_id = current_user_can( Capabilities::REVIEW_CAMPAIGNS )
			? $this->editor->create_for_org( $source_org, $title )
			: $this->editor->create( $title );

		if ( is_wp_error( $campaign_id ) ) {
			return $campaign_id;
		}

		$copied = $this->copy_snapshot( $source_id, $campaign_id, $purpose );

		if ( is_wp_error( $copied ) ) {
			$this->discard( $campaign_id );

			return $copied;
		}

		$creatives = $this->copy_creatives( $source_id, $campaign_id );

		if ( is_wp_error( $creatives ) ) {
			$this->discard( $campaign_id );

			return $creatives;
		}

		$wizard = $this->resume_step();
		$step   = $this->campaigns->update_draft( $campaign_id, array( 'wizard_step' => $wizard ) );

		if ( is_wp_error( $step ) ) {
			$this->discard( $campaign_id );

			return $this->failed( $campaign_id );
		}

		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.copied',
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				to_state: Post_Statuses::DRAFT,
				message: 'Campaign copied into a new draft.',
				context: array(
					'source_id'        => $source_id,
					'copied_creatives' => $creatives,
					'renewal'          => self::AS_RENEWAL === $purpose || ( self::AS_COPY === $purpose && Post_Statuses::COMPLETE === $this->campaigns->status( $source_id ) ),
					'make_good'        => self::AS_MAKE_GOOD === $purpose,
				),
				actor_user_id: get_current_user_id()
			)
		);

		if ( null !== $this->line_items ) {
			$this->line_items->sync_default_from_campaign( $campaign_id );
		}

		// A copy is a campaign made from the package, so it starts with the
		// package's current terms. Best effort: the copy is complete without
		// them, and the next package save applies them.
		$this->terms?->apply( $campaign_id, $this->campaigns->package_id( $campaign_id ) );

		return $campaign_id;
	}

	/**
	 * Copies what was bought onto the new draft.
	 *
	 * **A copy or a renewal is a new sale at the package's price today.** The
	 * source's snapshot is what it was sold for: an older price, or a price
	 * agreed in a proposal. Copying it would invoice the new campaign at that
	 * price, which for a renewal is not the price the advertiser was shown
	 * and accepted, and would let a negotiated discount be copied into any
	 * number of campaigns. A make-good flight is the exception: it is owed
	 * delivery on the original sale and is never invoiced, so it carries the
	 * source's own figure.
	 *
	 * @param int    $source_id   Campaign copied.
	 * @param int    $campaign_id New draft.
	 * @param string $purpose     One of the AS_* constants.
	 * @return true|WP_Error
	 */
	private function copy_snapshot( int $source_id, int $campaign_id, string $purpose ): bool|WP_Error {
		$package_id = $this->campaigns->package_id( $source_id );
		$current    = self::AS_MAKE_GOOD !== $purpose && $package_id > 0;

		$saved = $this->campaigns->update_draft(
			$campaign_id,
			array(
				'package_id'        => $package_id,
				'placement_ids'     => $this->campaigns->placement_ids( $source_id ),
				'budget_cents'      => $current ? $this->packages->price_cents( $package_id ) : $this->campaigns->budget_cents( $source_id ),
				'currency'          => $current ? $this->packages->currency( $package_id ) : $this->campaigns->currency( $source_id ),
				'advertiser_notes'  => $this->campaigns->advertiser_notes( $source_id ),
				'default_click_url' => $this->campaigns->default_click_url( $source_id ),
				'click_tracker'     => $this->campaigns->click_tracker( $source_id ),
			)
		);

		return true === $saved ? true : $this->failed( $campaign_id );
	}

	/**
	 * Copies active creatives. Skips a creative whose bytes cannot be resolved.
	 *
	 * @param int $source_id   Source campaign.
	 * @param int $campaign_id New draft.
	 * @return int|WP_Error Copied creative count.
	 */
	private function copy_creatives( int $source_id, int $campaign_id ): int|WP_Error {
		$copied = 0;
		$org_id = $this->campaigns->org_id( $campaign_id );

		foreach ( $this->creatives->for_campaign( $source_id ) as $creative ) {
			$file = $this->sources->resolve( $creative['id'] );

			if ( null === $file ) {
				continue;
			}

			try {
				$stored = $this->storage->store( $file['path'], $file['extension'] );
			} finally {
				// A decrypted copy of unapproved artwork, outside private
				// storage. It exists for one store() call and is removed
				// whether that call succeeded, failed or threw.
				if ( $file['temporary'] ) {
					wp_delete_file( $file['path'] );
				}
			}

			if ( is_wp_error( $stored ) ) {
				return $this->failed( $campaign_id );
			}

			if ( '' !== $file['sha256'] && ! hash_equals( $file['sha256'], $stored['sha256'] ) ) {
				$this->storage->delete( $stored['path'] );

				return $this->failed( $campaign_id );
			}

			$creative_id = $this->creatives->create(
				$campaign_id,
				$org_id,
				$creative['placement_id'],
				array(
					'kind'      => $creative['kind'],
					'click_url' => $creative['click_url'],
					'alt_text'  => $creative['alt_text'],
					'size'      => $creative['size'],
				)
			);

			if ( $creative_id <= 0 ) {
				$this->storage->delete( $stored['path'] );

				return $this->failed( $campaign_id );
			}

			$saved = $this->creatives->record_upload(
				$creative_id,
				array(
					'path'     => $stored['path'],
					'token'    => $stored['token'],
					'sha256'   => $stored['sha256'],
					'bytes'    => $stored['bytes'],
					'mime'     => $file['mime'],
					'width'    => $creative['width'],
					'height'   => $creative['height'],
					'name'     => $file['name'],
					'manifest' => $file['manifest'] ?? null,
					'html5'    => $file['html5'] ?? null,
					'video'    => $file['video'] ?? null,
				)
			);

			if ( ! $saved ) {
				$this->storage->delete( $stored['path'] );
				return $this->failed( $campaign_id );
			}
			++$copied;
		}

		return $copied;
	}

	/**
	 * Wizard resume point for the copy.
	 *
	 * Always details. A copy never carries the old dates, and the dates are
	 * asked for there now, beside the package — resuming on the creative step
	 * because the artwork came across would only send the advertiser back.
	 *
	 * @return string
	 */
	private function resume_step(): string {
		return 'details';
	}

	/**
	 * Title with a bounded suffix. A copy of a complete campaign is labelled as
	 * a renewal.
	 *
	 * @param int    $source_id Source campaign.
	 * @param string $purpose   One of the AS_ constants.
	 */
	private function copied_title( int $source_id, string $purpose ): string {
		$suffix = match ( true ) {
			self::AS_MAKE_GOOD === $purpose => ' ' . __( '(make-good)', 'aggressive-ads' ),
			self::AS_RENEWAL === $purpose, Post_Statuses::COMPLETE === $this->campaigns->status( $source_id ) => ' (renewal)',
			default => ' (copy)',
		};
		$base   = $this->campaigns->title( $source_id );
		$base   = '' === $base ? __( 'Untitled campaign', 'aggressive-ads' ) : $base;
		$budget = Campaign_Editor::MAX_TITLE_LENGTH - mb_strlen( $suffix );

		if ( $budget < 1 ) {
			return mb_substr( $suffix, 0, Campaign_Editor::MAX_TITLE_LENGTH );
		}

		return mb_substr( $base, 0, $budget ) . $suffix;
	}

	/**
	 * Deletes a failed copy so a retry does not leave an orphan draft.
	 *
	 * @param int $campaign_id New draft.
	 */
	public function discard( int $campaign_id ): void {
		foreach ( $this->creatives->for_campaign( $campaign_id ) as $creative ) {
			$stored = $this->creatives->storage_details( $creative['id'] );

			if ( null !== $stored && '' !== $stored['path'] ) {
				$this->storage->delete( $stored['path'] );
			}

			$this->creatives->delete( $creative['id'] );
		}

		$this->campaigns->delete( $campaign_id );
	}

	/**
	 * Authorization denial. Audited, never enumerated.
	 *
	 * @param int    $source_id Source campaign.
	 * @param string $message   User-facing message.
	 */
	private function denied( int $source_id, string $message ): WP_Error {
		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.copy_denied',
				outcome: Audit_Event::OUTCOME_DENIED,
				object_type: 'campaign',
				object_id: max( 0, $source_id ),
				message: 'Campaign copy denied.',
				actor_user_id: get_current_user_id()
			)
		);

		return new WP_Error( 'aggr_forbidden', $message, array( 'status' => 403 ) );
	}

	/**
	 * Persistence failure after a draft was allocated.
	 *
	 * @param int $campaign_id New draft.
	 */
	private function failed( int $campaign_id ): WP_Error {
		$this->audit->insert(
			new Audit_Event(
				event: 'campaign.copy_failed',
				outcome: Audit_Event::OUTCOME_FAILED,
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				message: 'Campaign copy failed.',
				actor_user_id: get_current_user_id()
			)
		);

		return new WP_Error(
			'aggr_campaign_not_copied',
			__( 'The campaign could not be copied. Please try again.', 'aggressive-ads' ),
			array( 'status' => 500 )
		);
	}
}
