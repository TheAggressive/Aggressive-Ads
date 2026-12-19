<?php
/**
 * Whether billing is connected and keeping up.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Billing\Stripe_Credentials;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Repository\Order_Repository;
use Aggressive\Ads\Repository\Provider_Event_Repository;
use Aggressive\Ads\Workflow\Stripe_Events;

/**
 * Billing's state for an operator: in Site Health, and on the Settings screen.
 *
 * Billing fails quietly. An invoice Stripe refuses, an event that could not be
 * processed or a webhook nobody set up all look, from a campaign's page, like
 * an advertiser who has not paid yet. This names each.
 *
 * **Critical only for money that may be wrong**: a ledger that does not
 * balance, or Stripe events given up on (a payment may be among them).
 * Incomplete setup and a backlog are recommendations.
 *
 * Says nothing about keys but whether they are set: no key, email or link.
 */
final class Billing_Health implements Service {

	/** A reconciliation older than this is reported as not running. */
	public const STALE_AFTER = 2 * DAY_IN_SECONDS;

	/** A scheduled reconciliation this late means WordPress cron is not running. */
	public const OVERDUE_AFTER = DAY_IN_SECONDS;

	/**
	 * Constructor.
	 *
	 * @param Settings                  $settings    The billing switch.
	 * @param Stripe_Credentials        $credentials The keys.
	 * @param Provider_Event_Repository $events      The inbox.
	 * @param Invoice_Repository        $invoices    Invoices.
	 * @param Ledger_Repository         $ledger      The ledger.
	 * @param Order_Repository          $orders      Package-change credits.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Stripe_Credentials $credentials,
		private readonly Provider_Event_Repository $events,
		private readonly Invoice_Repository $invoices,
		private readonly Ledger_Repository $ledger,
		private readonly Order_Repository $orders
	) {
	}

	/** Registers the direct test. */
	public function init(): void {
		add_filter( 'site_status_tests', array( $this, 'register_test' ) );
	}

	/**
	 * Adds the test to Site Health.
	 *
	 * @param array<string, mixed> $tests Registered tests.
	 * @return array<string, mixed>
	 */
	public function register_test( array $tests ): array {
		if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
			$tests['direct'] = array();
		}

		$tests['direct']['aggr_billing'] = array(
			'label' => __( 'Advertising billing is connected to Stripe', 'aggressive-ads' ),
			'test'  => array( $this, 'run_test' ),
		);

		return $tests;
	}

	/**
	 * The facts, for the Settings screen and the test.
	 *
	 * @return array{billing_on: bool, keys_ready: bool, keys_lost: bool, last_event_at: int, failed_events: int, failing_invoices: int, waiting_credits: int, reconciled_at: int, reconcile_failed: int, reconcile_overdue: bool, unbalanced: int, incomplete_ledger: bool}
	 */
	public function summary(): array {
		$lost = false;

		foreach ( array( Stripe_Credentials::SECRET_KEY, Stripe_Credentials::WEBHOOK_SECRET ) as $which ) {
			$status = $this->credentials->status( $which );
			$lost   = $lost || ( 'stored' === $status['source'] && ! $status['readable'] );
		}

		$reconciled = get_option( Stripe_Events::RECONCILED_OPTION, array() );
		$reconciled = is_array( $reconciled ) ? $reconciled : array();

		return array(
			'billing_on'        => $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ),
			'keys_ready'        => null !== $this->credentials->get( Stripe_Credentials::SECRET_KEY ) && null !== $this->credentials->get( Stripe_Credentials::WEBHOOK_SECRET ),
			'keys_lost'         => $lost,
			'last_event_at'     => $this->events->last_received(),
			'failed_events'     => $this->events->count_in( Provider_Event_Repository::FAILED ),
			'failing_invoices'  => $this->invoices->count_failing(),
			'waiting_credits'   => $this->orders->count_credits_waiting( time() - DAY_IN_SECONDS ),
			'reconciled_at'     => (int) ( $reconciled['at'] ?? 0 ),
			'reconcile_failed'  => (int) ( $reconciled['failed'] ?? 0 ),
			'reconcile_overdue' => self::reconcile_overdue( (int) ( $reconciled['at'] ?? 0 ) ),
			'unbalanced'        => $this->ledger->tables_exist() ? count( $this->ledger->unbalanced( 10 ) ) : 0,
			'incomplete_ledger' => $this->ledger->tables_exist() && $this->ledger->has_incomplete_header(),
		);
	}

	/**
	 * The Site Health answer.
	 *
	 * @return array<string, mixed>
	 */
	public function run_test(): array {
		$facts = $this->summary();

		if ( ! $facts['billing_on'] ) {
			return $this->result( 'good', __( 'Advertising billing is off', 'aggressive-ads' ), __( 'No campaign waits for payment. Turn billing on under Advertising → Settings when you are ready to invoice advertisers.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['incomplete_ledger'] ) {
			return $this->result( 'critical', __( 'A ledger transaction is incomplete', 'aggressive-ads' ), __( 'Restore database availability and retry invoice and credit reconciliation. If the transaction remains incomplete, investigate its provider reference before authorizing more compensation.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['unbalanced'] > 0 ) {
			return $this->result( 'critical', __( 'The advertising ledger does not balance', 'aggressive-ads' ), __( 'At least one ledger transaction does not sum to zero. Retry billing reconciliation and investigate the transaction if it remains unbalanced.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['keys_lost'] ) {
			return $this->result( 'critical', __( 'The saved Stripe keys need to be entered again', 'aggressive-ads' ), __( 'They are stored encrypted with the site\'s security keys in wp-config.php, and those were changed (some security plugins do this on a schedule), so they can no longer be opened. Until they are entered again no invoice is created and no payment is received. Paste them in again under Advertising → Settings → Billing → Stripe.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['failed_events'] > 0 ) {
			return $this->result( 'critical', __( 'Stripe events could not be processed', 'aggressive-ads' ), __( 'Stripe told this site about invoices it could not act on after every retry; a payment may be among them, so a paid campaign may still be held. Retry them under Advertising → Settings → Billing once Stripe is reachable.', 'aggressive-ads' ), $facts );
		}

		if ( ! $facts['keys_ready'] ) {
			return $this->result( 'recommended', __( 'Stripe is not fully connected', 'aggressive-ads' ), __( 'Billing is on, but a Stripe key or the webhook signing secret is missing or can no longer be read, so invoices are not created or payments are not received. Enter both under Advertising → Settings → Billing.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['failing_invoices'] > 0 ) {
			return $this->result( 'recommended', __( 'Invoices are waiting to be created in Stripe', 'aggressive-ads' ), __( 'Stripe refused or could not be reached for at least one invoice. Each is retried by itself; the campaign’s Awaiting payment panel names the reason.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['waiting_credits'] > 0 ) {
			return $this->result( 'recommended', __( 'Package change credits are waiting', 'aggressive-ads' ), __( 'At least one downgrade approved more than a day ago has not been credited in Stripe yet, usually because the campaign’s invoice is not created or Stripe could not be reached. Each is retried hourly; if it stays, check the campaign’s invoice and the audit log.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['reconcile_failed'] > 0 ) {
			return $this->result( 'critical', __( 'Billing reconciliation is incomplete', 'aggressive-ads' ), __( 'At least one invoice or money movement could not be reconciled. Check the billing audit log and retry reconciliation before issuing further compensation.', 'aggressive-ads' ), $facts );
		}

		if ( $facts['reconcile_overdue'] ) {
			return $this->result( 'recommended', __( 'Billing reconciliation has not run recently', 'aggressive-ads' ), __( 'The daily check of open invoices against Stripe has not completed in two days. Make sure WordPress cron is running.', 'aggressive-ads' ), $facts );
		}

		return $this->result( 'good', __( 'Advertising billing is connected to Stripe', 'aggressive-ads' ), __( 'Invoices are being created, Stripe events are being received and processed, and open invoices are checked against Stripe daily.', 'aggressive-ads' ), $facts );
	}

	/**
	 * Whether the daily reconciliation is late enough to say cron is not running.
	 *
	 * Not "has it ever run": on a site that has only just been connected the
	 * first run is simply still to come, and a warning then is the kind that
	 * teaches people to ignore Site Health. Late means its last run is older
	 * than STALE_AFTER, or, before the first, that the run WordPress has
	 * scheduled is more than OVERDUE_AFTER past its time.
	 *
	 * @param int $last When it last ran, or 0.
	 */
	private static function reconcile_overdue( int $last ): bool {
		if ( $last > 0 ) {
			return time() - $last > self::STALE_AFTER;
		}

		$next = wp_next_scheduled( Stripe_Events::RECONCILE_HOOK );

		return false !== $next && time() - $next > self::OVERDUE_AFTER;
	}

	/**
	 * A Site Health result with the facts beneath it.
	 *
	 * @param string                                                                                                                                                                                                                                                        $status      good, recommended or critical.
	 * @param string                                                                                                                                                                                                                                                        $label       Headline.
	 * @param string                                                                                                                                                                                                                                                        $description What to do.
	 * @param array{billing_on: bool, keys_ready: bool, keys_lost: bool, last_event_at: int, failed_events: int, failing_invoices: int, waiting_credits: int, reconciled_at: int, reconcile_failed: int, reconcile_overdue: bool, unbalanced: int, incomplete_ledger: bool} $facts       The summary.
	 * @return array<string, mixed>
	 */
	private function result( string $status, string $label, string $description, array $facts ): array {
		$when  = static fn ( int $at ): string => 0 === $at ? __( 'never', 'aggressive-ads' ) : (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $at );
		$lines = array(
			/* translators: %s: a date and time, or "never". */
			sprintf( __( 'Last Stripe event received: %s', 'aggressive-ads' ), $when( $facts['last_event_at'] ) ),
			/* translators: %s: a date and time, or "never". */
			sprintf( __( 'Last reconciliation: %s', 'aggressive-ads' ), $when( $facts['reconciled_at'] ) ),
			/* translators: %d: number of events. */
			sprintf( __( 'Stripe events given up on: %d', 'aggressive-ads' ), $facts['failed_events'] ),
			/* translators: %d: number of invoices. */
			sprintf( __( 'Invoices waiting to be created: %d', 'aggressive-ads' ), $facts['failing_invoices'] ),
			/* translators: %d: number of credits. */
			sprintf( __( 'Package change credits waiting over a day: %d', 'aggressive-ads' ), $facts['waiting_credits'] ),
		);

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Advertising', 'aggressive-ads' ),
				'color' => 'critical' === $status ? 'red' : 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $lines ) ) . '</li></ul>',
			'actions'     => '',
			'test'        => 'aggr_billing',
		);
	}
}
