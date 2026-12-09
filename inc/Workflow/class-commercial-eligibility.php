<?php
/**
 * Whether a sold campaign may go live: the projection and its guard.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use WP_Error;

/**
 * Keeps `aggr_commercial_eligibility` in step with orders, and answers the
 * go-live guard from it.
 *
 * **One place reacts to an approval.** Recording the sale and deciding what
 * it does to the campaign happen here, in that order, so a held campaign never
 * reaches the clock edge without its row. The approval itself is never
 * refused; holding is the guard's job on the way to live.
 *
 * **Off means off.** With billing off nothing is written and the guard passes
 * without a query, so a site that never turns billing on pays nothing for it.
 *
 * **Turning billing on grandfathers what was already sold.** Every campaign
 * approved, scheduled, live or paused at that moment is released for good, in
 * one statement; only approvals after it are held for payment.
 */
final class Commercial_Eligibility implements Service {

	/**
	 * Statuses a campaign has once it has been sold.
	 */
	private const SOLD = array(
		Post_Statuses::APPROVED,
		Post_Statuses::SCHEDULED,
		Post_Statuses::LIVE,
		Post_Statuses::PAUSED,
	);

	/**
	 * Constructor.
	 *
	 * @param Commercial_Eligibility_Repository $rows       The projection.
	 * @param Orders                            $orders     Sale recording.
	 * @param Order_Repository                  $order_rows Order persistence.
	 * @param Settings                          $settings   The billing switch.
	 */
	public function __construct(
		private readonly Commercial_Eligibility_Repository $rows,
		private readonly Orders $orders,
		private readonly Order_Repository $order_rows,
		private readonly Settings $settings
	) {
	}

	/** Listens for approvals and for billing being switched on. */
	public function init(): void {
		add_action( 'aggr_campaign_transitioned', array( $this, 'on_transition' ), 20, 3 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_updated' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( $this, 'on_settings_added' ), 10, 2 );
	}

	/**
	 * The transition listener.
	 *
	 * Optional arguments: the hook is also fired with only a campaign id, and
	 * a listener that required more would fatal every such caller.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $from        Previous status.
	 * @param string $to          New status.
	 */
	public function on_transition( int $campaign_id, string $from = '', string $to = '' ): void {
		if ( Post_Statuses::APPROVED !== $to || ! $this->billing_on() ) {
			return;
		}

		// Sold before billing: re-approving it does not start billing it.
		if ( Commercial_Standing::BASIS_GRANDFATHERED === ( $this->rows->find( $campaign_id )['basis'] ?? '' ) ) {
			return;
		}

		$this->orders->record_sale( $campaign_id );
		$this->recompute( $campaign_id );
	}

	/**
	 * Rewrites a campaign's row from its order.
	 *
	 * The payment slice calls this when an invoice is paid; approval calls it
	 * after recording the sale.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function recompute( int $campaign_id ): void {
		if ( ! $this->billing_on() ) {
			return;
		}

		$order = $this->order_rows->open_for_campaign( $campaign_id );

		if ( null !== $order ) {
			$standing = Commercial_Standing::of_order( $order['terms'], Order_Repository::PAID === $order['state'] );

			$this->rows->save_standing( $campaign_id, $standing['state'], $standing['basis'] );

			return;
		}

		if ( $this->orders->billed( $campaign_id ) ) {
			$this->rows->save_standing( $campaign_id, Commercial_Standing::HELD, Commercial_Standing::BASIS_UNRECORDED );

			return;
		}

		$this->rows->forget( $campaign_id );
	}

	/**
	 * The standing that counts now.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{state: string, basis: string}
	 */
	public function standing( int $campaign_id ): array {
		if ( ! $this->billing_on() ) {
			return Commercial_Standing::effective( false, null, false, time() );
		}

		$row = $this->rows->find( $campaign_id );

		// Only a missing row needs the price; the row is the answer otherwise.
		return Commercial_Standing::effective( true, $row, null === $row && $this->orders->billed( $campaign_id ), time() );
	}

	/**
	 * The guard on every edge into live: the clock's and staff resuming.
	 *
	 * @return callable(int, array<string, mixed>): (true|WP_Error)
	 */
	public function as_guard(): callable {
		return function ( int $campaign_id ): true|WP_Error {
			if ( Commercial_Standing::ELIGIBLE === $this->standing( $campaign_id )['state'] ) {
				return true;
			}

			return new WP_Error(
				'aggr_commercially_held',
				__( 'This campaign is awaiting payment, so it cannot go live yet.', 'aggressive-ads' )
			);
		};
	}

	/**
	 * Grandfathers what was already sold when billing is switched on.
	 *
	 * @param mixed $before The stored settings before the save.
	 * @param mixed $after  The stored settings after it.
	 */
	public function on_settings_updated( mixed $before, mixed $after ): void {
		if ( ! self::billing_in( $before ) && self::billing_in( $after ) ) {
			$this->rows->grandfather( self::SOLD );
		}
	}

	/**
	 * The same, for the first save a site ever makes.
	 *
	 * @param string $option The option name.
	 * @param mixed  $value  The stored settings.
	 */
	public function on_settings_added( string $option, mixed $value ): void {
		$this->on_settings_updated( null, $value );
	}

	/** Whether the billing module is on now. */
	private function billing_on(): bool {
		return $this->settings->module_enabled( Settings_Schema::MODULE_BILLING );
	}

	/**
	 * Whether a stored settings document has billing on.
	 *
	 * @param mixed $stored The raw option value.
	 */
	private static function billing_in( mixed $stored ): bool {
		return ! empty( Settings_Schema::merge( $stored )['modules'][ Settings_Schema::MODULE_BILLING ] );
	}
}
