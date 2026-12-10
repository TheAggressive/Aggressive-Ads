<?php
/**
 * An organization's billing terms.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Commercial_Account_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * Reads and changes whether an organization prepays or is invoiced.
 *
 * Every organization starts on prepay; staff who manage billing may give one
 * invoice terms. A change applies to orders created afterwards: each order
 * keeps the terms it was sold under (`Orders`).
 */
final class Commercial_Accounts {

	/**
	 * Constructor.
	 *
	 * @param Commercial_Account_Repository $accounts      Account persistence.
	 * @param Org_Repository                $organizations Organization persistence.
	 * @param Audit_Repository              $audit         Audit persistence.
	 */
	public function __construct(
		private readonly Commercial_Account_Repository $accounts,
		private readonly Org_Repository $organizations,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * An organization's current terms; prepay when none were set.
	 *
	 * @param int $org_id Organization.
	 * @return array{terms: string, net_days: int, revision: int}
	 */
	public function terms_for( int $org_id ): array {
		$row = $this->accounts->find( $org_id );

		if ( null === $row || array() !== Billing_Terms::problems( $row['terms'], $row['net_days'] ) ) {
			return array(
				'terms'    => Billing_Terms::PREPAY,
				'net_days' => 0,
				'revision' => null === $row ? 0 : $row['revision'],
			);
		}

		return array(
			'terms'    => $row['terms'],
			'net_days' => $row['net_days'],
			'revision' => $row['revision'],
		);
	}

	/**
	 * Changes an organization's terms.
	 *
	 * @param int    $org_id            Organization.
	 * @param string $terms             `Billing_Terms::ALL`.
	 * @param int    $net_days          Days until an invoice is due; 0 for prepay.
	 * @param int    $expected_revision The revision the editor saw.
	 * @return array{terms: string, net_days: int, revision: int}|WP_Error
	 */
	public function set_terms( int $org_id, string $terms, int $net_days, int $expected_revision ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to change billing terms.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		if ( ! $this->organizations->exists( $org_id ) ) {
			return new WP_Error( 'aggr_org_not_found', __( 'Organization not found.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		if ( array() !== Billing_Terms::problems( $terms, $net_days ) ) {
			return new WP_Error(
				'aggr_billing_terms_invalid',
				sprintf(
					/* translators: %d: the longest invoice term in days, e.g. 90. */
					__( 'Choose prepay, or invoice terms of 1 to %d days.', 'aggressive-ads' ),
					Billing_Terms::MAX_NET_DAYS
				),
				array( 'status' => 422 )
			);
		}

		$before   = $this->terms_for( $org_id );
		$revision = $this->accounts->save_terms( $org_id, $terms, $net_days, $expected_revision, get_current_user_id() );

		if ( false === $revision ) {
			return new WP_Error( 'aggr_billing_terms_not_saved', __( 'The terms could not be saved. Please try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
		}

		if ( null === $revision ) {
			return new WP_Error( 'aggr_billing_terms_conflict', __( 'These terms were changed by someone else. Reload to see them.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$this->audit->insert(
			new Audit_Event(
				event: 'billing.terms_changed',
				object_type: 'organization',
				object_id: $org_id,
				org_id: $org_id,
				message: 'Billing terms changed.',
				context: array(
					'from'          => $before['terms'],
					'from_net_days' => $before['net_days'],
					'to'            => $terms,
					'to_net_days'   => $net_days,
				),
				actor_user_id: get_current_user_id()
			)
		);

		return array(
			'terms'    => $terms,
			'net_days' => $net_days,
			'revision' => $revision,
		);
	}
}
