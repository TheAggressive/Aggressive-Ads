<?php
/**
 * Staff creating an advertiser that has not signed up.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * Creates an advertiser organization on staff's word, optionally inviting its contact.
 *
 * Until now an organization existed only because somebody signed up for one,
 * so selling to a business that never had — and might never want — a portal
 * account meant asking them to register first. Staff can now create the
 * organization by name and run its campaigns themselves.
 *
 * **No owner until somebody joins.** The organization starts without one, and
 * the first person granted access becomes its owner
 * (`Organization_Membership` → `Org_Repository::claim_ownership()`). With a
 * contact email, that person is invited now through the ordinary invitation;
 * without one, staff invite somebody later from Organizations.
 *
 * **One business, one organization.** A name that matches an existing
 * organization exactly or unambiguously — the same test a signup gets — is
 * refused, naming the match so staff can choose it instead.
 */
final class Advertiser_Creation {

	/**
	 * Constructor.
	 *
	 * @param Org_Repository          $organizations Organization persistence.
	 * @param Organization_Membership $memberships   The ordinary invitation.
	 * @param Audit_Repository        $audit         Audit persistence.
	 */
	public function __construct(
		private readonly Org_Repository $organizations,
		private readonly Organization_Membership $memberships,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Creates the organization, then invites its contact when one is given.
	 *
	 * The invitation is not part of the creation's success: a refused or
	 * undelivered email leaves a usable advertiser, and says so.
	 *
	 * @param string $name  Business name.
	 * @param string $email Contact email, or empty to invite nobody yet.
	 * @return array{id: int, name: string, invited: bool, invite_error: string}|WP_Error
	 */
	public function create( string $name, string $email = '' ): array|WP_Error {
		$actor_id = get_current_user_id();

		if ( ! current_user_can( Capabilities::MANAGE_ORGS ) ) {
			$this->record( 0, Audit_Event::OUTCOME_DENIED, 'Advertiser creation denied.', $actor_id );

			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to create advertisers.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$name = Org_Repository::display_name( sanitize_text_field( $name ) );

		if ( '' === Org_Repository::canonical_name( $name ) || mb_strlen( $name ) > Org_Repository::MAX_NAME_LENGTH ) {
			return new WP_Error(
				'aggr_invalid_org_name',
				__( 'Enter the business name.', 'aggressive-ads' ),
				array(
					'status' => 422,
					'field'  => 'name',
				)
			);
		}

		$existing = $this->organizations->matching_org_id( $name );

		if ( $existing > 0 ) {
			return new WP_Error(
				'aggr_org_exists',
				sprintf(
					/* translators: %s: the existing advertiser's name. */
					__( '%s is already an advertiser. Choose it from the list instead.', 'aggressive-ads' ),
					$this->organizations->name( $existing )
				),
				array(
					'status' => 409,
					'field'  => 'name',
					'org_id' => $existing,
					'active' => $this->organizations->is_active( $existing ),
				)
			);
		}

		$org_id = $this->organizations->create_unowned( $name );

		if ( is_wp_error( $org_id ) ) {
			$this->record( 0, Audit_Event::OUTCOME_FAILED, 'Advertiser creation failed.', $actor_id );

			return new WP_Error( 'aggr_org_not_created', __( 'The advertiser could not be created. Please try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
		}

		$this->record( $org_id, Audit_Event::OUTCOME_OK, 'Staff created an advertiser with no owner yet.', $actor_id );

		$invite_error = '';
		$email        = trim( $email );

		if ( '' !== $email ) {
			$invited = $this->memberships->invite( $org_id, $email, $actor_id );

			if ( is_wp_error( $invited ) ) {
				$invite_error = $invited->get_error_message();
			}
		}

		return array(
			'id'           => $org_id,
			'name'         => $this->organizations->name( $org_id ),
			'invited'      => '' !== $email && '' === $invite_error,
			'invite_error' => $invite_error,
		);
	}

	/**
	 * Audits one attempt, without the submitted name or email.
	 *
	 * @param int    $org_id   Organization created, or zero.
	 * @param string $outcome  Audit outcome.
	 * @param string $message  Fixed summary.
	 * @param int    $actor_id Acting staff member.
	 */
	private function record( int $org_id, string $outcome, string $message, int $actor_id ): void {
		$this->audit->insert(
			new Audit_Event(
				event: 'organization.created_by_staff',
				outcome: $outcome,
				object_type: 'organization',
				object_id: $org_id,
				org_id: $org_id,
				message: $message,
				actor_user_id: $actor_id
			)
		);
	}
}
