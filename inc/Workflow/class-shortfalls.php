<?php
/**
 * Staff decisions on under-delivered flights.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * Resolves a shortfall (P20).
 *
 * Each resolution is a conditional update from `underdelivered`, so two
 * staff deciding at once resolve it once. Waiving needs `aggr_publish`: it is
 * a delivery decision, like a make-good. Nothing here changes an invoice,
 * ledger entry, order or delivery record.
 */
final class Shortfalls {

	/** Longest reason kept. */
	public const MAX_REASON = 500;

	/**
	 * Constructor.
	 *
	 * @param Shortfall_Repository $shortfalls Shortfall rows.
	 * @param Audit_Repository     $audit      Audit log.
	 */
	public function __construct(
		private readonly Shortfall_Repository $shortfalls,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Closes a shortfall without compensation.
	 *
	 * @param int    $id     Shortfall.
	 * @param string $reason Why, shown to staff later.
	 * @return true|WP_Error
	 */
	public function waive( int $id, string $reason ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::PUBLISH ) ) {
			return self::error( 'aggr_forbidden', __( 'You are not allowed to resolve under-delivery.', 'aggressive-ads' ), 403 );
		}

		$reason = trim( sanitize_textarea_field( $reason ) );

		if ( '' === $reason ) {
			return self::error( 'aggr_shortfall_reason_required', __( 'Say why this shortfall needs no make-good or credit.', 'aggressive-ads' ), 400 );
		}

		$shortfall = $this->shortfalls->find( $id );

		if ( null === $shortfall ) {
			return self::error( 'aggr_shortfall_not_found', __( 'Under-delivery record not found.', 'aggressive-ads' ), 404 );
		}

		$reason = mb_substr( $reason, 0, self::MAX_REASON );

		if ( ! $this->shortfalls->waive( $id, get_current_user_id(), $reason, time() ) ) {
			return self::error( 'aggr_shortfall_not_open', __( 'This shortfall has already been resolved, or is not finished yet.', 'aggressive-ads' ), 409 );
		}

		$this->audit->insert(
			new Audit_Event(
				event: 'shortfall.waived',
				object_type: 'campaign',
				object_id: $shortfall['campaign_id'],
				org_id: $shortfall['org_id'],
				message: 'Under-delivery waived.',
				context: array(
					'shortfall_id' => $id,
					'reason'       => $reason,
				),
				actor_user_id: get_current_user_id()
			)
		);

		return true;
	}

	/**
	 * A refusal with its HTTP status.
	 *
	 * @param string $code    Error code.
	 * @param string $message What the person reads.
	 * @param int    $status  HTTP status.
	 * @return WP_Error
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
