<?php
/**
 * Messages on a campaign, written the way the plugin writes them.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Campaign_Message_Repository;

/**
 * Review feedback and staff-only notes, for tests that need a campaign to
 * carry them. Written through the repository the workflow writes through, so
 * a test reads back the same rows a reviewer's decision would leave.
 */
trait MessageFixtures {

	/**
	 * The message repository from the container.
	 *
	 * @return Campaign_Message_Repository
	 */
	protected function message_repository(): Campaign_Message_Repository {
		return Plugin::instance()->container()->get( Campaign_Message_Repository::class );
	}

	/**
	 * Records the review team's feedback, as a decision would.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $text        Feedback.
	 * @return int Message id.
	 */
	protected function leave_feedback( int $campaign_id, string $text ): int {
		return $this->write_message( $campaign_id, Campaign_Message_Repository::ADVERTISER, Campaign_Message_Repository::KIND_FEEDBACK, $text );
	}

	/**
	 * Records a staff-only note.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $text        Note.
	 * @return int Message id.
	 */
	protected function leave_internal_note( int $campaign_id, string $text ): int {
		return $this->write_message( $campaign_id, Campaign_Message_Repository::INTERNAL, Campaign_Message_Repository::KIND_MESSAGE, $text );
	}

	/**
	 * The bodies of a campaign's staff-only messages, oldest first.
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<string>
	 */
	protected function internal_notes_of( int $campaign_id ): array {
		$bodies = array();

		foreach ( $this->message_repository()->for_staff( $campaign_id )['items'] as $message ) {
			if ( Campaign_Message_Repository::INTERNAL === $message['visibility'] ) {
				$bodies[] = (string) $message['body'];
			}
		}

		return $bodies;
	}

	/**
	 * Writes one message by a member of staff.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $visibility  Visibility.
	 * @param string $kind        Kind.
	 * @param string $text        Body.
	 * @return int Message id.
	 */
	private function write_message( int $campaign_id, string $visibility, string $kind, string $text ): int {
		return $this->message_repository()->insert(
			array(
				'campaign_id' => $campaign_id,
				'org_id'      => (int) get_post_meta( $campaign_id, '_aggr_org_id', true ),
				'visibility'  => $visibility,
				'kind'        => $kind,
				'author_id'   => get_current_user_id(),
				'author_kind' => Campaign_Message_Repository::AUTHOR_STAFF,
				'body'        => $text,
			)
		);
	}
}
