<?php
/**
 * Turning billing on and off.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * The billing switch: who may flip it, and whether it took.
 *
 * **Its own act, not a setting.** Billing decides whether an approved
 * campaign waits for payment before going live, so it is kept off the
 * autosaved settings document (`Settings::save()` keeps it as stored) and
 * changed here, by someone holding `aggr_manage_billing`, one deliberate
 * request at a time.
 *
 * **Switching on can fail.** Commercial_Eligibility grandfathers every
 * campaign already sold before the switch is stored, and stores billing off
 * when it cannot finish. This reads the switch back, so a refusal reaches the
 * person who asked instead of looking like success.
 */
final class Billing_Switch {

	/**
	 * Constructor.
	 *
	 * @param Settings         $settings The stored switch.
	 * @param Audit_Repository $audit    Audit persistence.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Audit_Repository $audit
	) {
	}

	/** Whether billing is on now. */
	public function is_on(): bool {
		return $this->settings->module_enabled( Settings_Schema::MODULE_BILLING );
	}

	/**
	 * Turns billing on or off.
	 *
	 * Asking for the state it is already in changes nothing and records
	 * nothing.
	 *
	 * @param bool $on Whether billing should be on.
	 * @return array{enabled: bool}|WP_Error
	 */
	public function set( bool $on ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to turn billing on or off.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		if ( $this->is_on() === $on ) {
			return array( 'enabled' => $on );
		}

		$this->settings->set_billing( $on );

		if ( $this->is_on() !== $on ) {
			return new WP_Error(
				'aggr_billing_not_switched',
				__( 'Billing was not turned on: the campaigns already approved could not all be exempted from it, so nothing changed. Try again.', 'aggressive-ads' ),
				array( 'status' => 500 )
			);
		}

		$this->audit->insert(
			new Audit_Event(
				event: $on ? 'billing.switched_on' : 'billing.switched_off',
				object_type: 'plugin',
				message: $on ? 'Billing was turned on.' : 'Billing was turned off.',
				actor_user_id: get_current_user_id()
			)
		);

		return array( 'enabled' => $on );
	}
}
