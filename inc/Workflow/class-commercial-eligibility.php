<?php
/**
 * Whether a sold campaign may go live: the projection and its guard.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Commercial_Standing;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Commercial_Eligibility_Repository;
use Aggressive\Ads\Repository\Make_Good_Repository;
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
 * **Off means off.** With billing off nothing is recorded and the guard passes
 * without a query. The one exception is cleaning up: an order left from when
 * billing was on is still voided when its campaign ends without running.
 *
 * **Turning billing on grandfathers what was already sold.** Every campaign
 * approved, scheduled, live or paused at that moment is released for good;
 * only approvals after it are held for payment. It runs before the switch is
 * stored, and a switch it could not finish is stored off: billing on without
 * it would hold every campaign already sold.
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
	 * Statuses a campaign waits to go live in, the only ones billing holds.
	 * A running campaign is not stopped for money.
	 */
	public const WAITING = array(
		Post_Statuses::APPROVED,
		Post_Statuses::SCHEDULED,
		Post_Statuses::PAUSED,
	);

	/**
	 * Whether the filter has already grandfathered for the save in progress.
	 *
	 * `update_option()` on an option that does not exist yet runs the filter
	 * and then adds the option, which fires the add hook too; this stops the
	 * second run.
	 *
	 * @var bool
	 */
	private bool $grandfathered_for_save = false;

	/**
	 * Constructor.
	 *
	 * @param Commercial_Eligibility_Repository $rows       The projection.
	 * @param Orders                            $orders     Sale recording.
	 * @param Order_Repository                  $order_rows Order persistence.
	 * @param Settings                          $settings   The billing switch.
	 * @param Audit_Repository                  $audit      Audit persistence.
	 * @param Campaign_Repository               $campaigns  Campaign persistence.
	 * @param Make_Good_Repository              $make_goods Which campaigns are owed, not sold.
	 * @param Campaign_Code_Repository          $codes      Which campaigns were paid for already.
	 */
	public function __construct(
		private readonly Commercial_Eligibility_Repository $rows,
		private readonly Orders $orders,
		private readonly Order_Repository $order_rows,
		private readonly Settings $settings,
		private readonly Audit_Repository $audit,
		private readonly Campaign_Repository $campaigns,
		private readonly Make_Good_Repository $make_goods,
		private readonly Campaign_Code_Repository $codes
	) {
	}

	/**
	 * Listens for approvals and for billing being switched on.
	 *
	 * The switch is watched on the option itself, so it holds for any writer:
	 * `update_option()` reaches the filter even when it adds the option, and
	 * only a direct `add_option()` needs the second hook.
	 */
	public function init(): void {
		add_action( 'aggr_campaign_transitioned', array( $this, 'on_transition' ), 20, 3 );
		add_filter( 'pre_update_option_' . Settings::OPTION, array( $this, 'before_settings_saved' ), 10, 2 );
		add_action( 'add_option_' . Settings::OPTION, array( $this, 'on_settings_added' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_updated' ) );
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
		if ( Post_Statuses::COMPLETE === $to || Post_Statuses::CANCELLED === $to ) {
			$this->orders->settle_unrun( $campaign_id );

			return;
		}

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
	 * @param int $expected_sale Expected current sale when projecting an invoice.
	 */
	public function recompute( int $campaign_id, int $expected_sale = 0 ): bool {
		if ( ! $this->billing_on() ) {
			return true;
		}

		// Recorded as eligible on its own basis, so a held list or an audit
		// reads "make-good" rather than an unexplained absence of a sale.
		if ( $this->make_goods->is_make_good( $campaign_id ) ) {
			return $this->store( $campaign_id, Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_MAKE_GOOD );
		}

		// A failed read falls through, and the campaign is held as unrecorded.
		if ( true === $this->codes->is_prepaid( $campaign_id ) ) {
			return $this->store( $campaign_id, Commercial_Standing::ELIGIBLE, Commercial_Standing::BASIS_PREPAID );
		}

		$order = $this->order_rows->open_for_campaign( $campaign_id );

		if ( $expected_sale > 0 && ( $order['id'] ?? 0 ) !== $expected_sale ) {
			return false;
		}

		if ( null !== $order ) {
			$standing = Commercial_Standing::of_order( $order['terms'], Order_Repository::PAID === $order['state'] );

			return $this->store( $campaign_id, $standing['state'], $standing['basis'] );
		}

		if ( $this->orders->billed( $campaign_id ) ) {
			return $this->store( $campaign_id, Commercial_Standing::HELD, Commercial_Standing::BASIS_UNRECORDED );
		}

		return $this->rows->forget( $campaign_id );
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
	 * A held or released campaign's standing with its override, for staff.
	 *
	 * Null when billing has nothing to say about it: billing off, eligible on
	 * its own account, or not waiting to go live.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $status      Its status.
	 * @return array{held: bool, basis: string, override_until: int, override_reason: string}|null
	 */
	public function hold( int $campaign_id, string $status ): ?array {
		if ( ! in_array( $status, self::WAITING, true ) || ! $this->billing_on() ) {
			return null;
		}

		$row      = $this->rows->find( $campaign_id );
		$standing = Commercial_Standing::effective( true, $row, null === $row && $this->orders->billed( $campaign_id ), time() );
		$held     = Commercial_Standing::HELD === $standing['state'];

		if ( ! $held && Commercial_Standing::BASIS_OVERRIDE !== $standing['basis'] ) {
			return null;
		}

		// Released: the stored basis says what it was released from.
		return array(
			'held'            => $held,
			'basis'           => $held ? $standing['basis'] : (string) ( $row['basis'] ?? '' ),
			'override_until'  => $held ? 0 : (int) ( $row['override_until'] ?? 0 ),
			'override_reason' => $held ? '' : (string) ( $row['override_reason'] ?? '' ),
		);
	}

	/**
	 * The guard on the clock's two edges into live, the only ways in.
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
	 * Grandfathers what was already sold before billing is stored on.
	 *
	 * @param mixed $value The settings about to be stored.
	 * @param mixed $old   The settings stored now.
	 * @return mixed What to store: the same, or with billing off when
	 *               grandfathering failed.
	 */
	public function before_settings_saved( mixed $value, mixed $old ): mixed {
		$this->grandfathered_for_save = false;

		if ( self::billing_in( $old ) || ! self::billing_in( $value ) ) {
			return $value;
		}

		if ( $this->grandfather_sold() ) {
			$this->grandfathered_for_save = true;

			return $value;
		}

		return self::without_billing( $value );
	}

	/** An update of an existing option is finished; nothing is pending. */
	public function on_settings_updated(): void {
		$this->grandfathered_for_save = false;
	}

	/**
	 * The same, for an option added directly rather than through
	 * `update_option()`. It is stored by then, so a failure switches it off.
	 *
	 * @param string $option The option name.
	 * @param mixed  $value  The stored settings.
	 */
	public function on_settings_added( string $option, mixed $value ): void {
		if ( $this->grandfathered_for_save ) {
			$this->grandfathered_for_save = false;

			return;
		}

		if ( self::billing_in( $value ) && ! $this->grandfather_sold() ) {
			update_option( $option, self::without_billing( $value ), true );
		}
	}

	/**
	 * Saves a campaign's stored standing, failing towards held.
	 *
	 * A row left as it was could release a campaign that is now owed, so a
	 * failed save drops it: with no row, a priced campaign is held as
	 * unrecorded until it is recomputed or released. Either way the failure is
	 * audited, since nothing else would show it.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $state       ELIGIBLE or HELD.
	 * @param string $basis       Why.
	 */
	private function store( int $campaign_id, string $state, string $basis ): bool {
		if ( $this->rows->save_standing( $campaign_id, $state, $basis ) ) {
			return true;
		}

		$this->rows->forget( $campaign_id );

		$this->audit->insert(
			new Audit_Event(
				event: 'billing.standing_not_saved',
				outcome: Audit_Event::OUTCOME_FAILED,
				object_type: 'campaign',
				object_id: $campaign_id,
				org_id: $this->campaigns->org_id( $campaign_id ),
				message: 'A campaign\'s billing standing could not be saved; it is held until it is recomputed or released.',
				context: array( 'basis' => $basis )
			)
		);

		return false;
	}

	/**
	 * Grandfathers every campaign already sold, and records either outcome.
	 *
	 * @return bool Whether every campaign was reached.
	 */
	private function grandfather_sold(): bool {
		$count = $this->rows->grandfather( self::SOLD );
		$ok    = null !== $count;

		$this->audit->insert(
			new Audit_Event(
				event: $ok ? 'billing.grandfathered' : 'billing.grandfather_failed',
				outcome: $ok ? Audit_Event::OUTCOME_OK : Audit_Event::OUTCOME_FAILED,
				object_type: 'plugin',
				message: $ok
					? 'Campaigns already sold were grandfathered as billing was switched on.'
					: 'Billing stayed off: campaigns already sold could not all be grandfathered.',
				context: $ok ? array( 'campaigns' => $count ) : array()
			)
		);

		return $ok;
	}

	/**
	 * A stored settings document with billing switched off.
	 *
	 * @param mixed $stored The raw option value.
	 * @return mixed
	 */
	private static function without_billing( mixed $stored ): mixed {
		if ( is_array( $stored ) && is_array( $stored['modules'] ?? null ) ) {
			$stored['modules'][ Settings_Schema::MODULE_BILLING ] = false;
		}

		return $stored;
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
