<?php
/**
 * The staff Billing screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\REST\Billing_Invoices_Controller;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Credit_Notes;

/**
 * Invoices across organizations, with the credit and refund action.
 *
 * In the sidebar for `aggr_manage_billing` while billing is on, and after it
 * is switched off for as long as invoices exist, so money taken while it was
 * on can still be given back. The invoice itself is Stripe's page, linked;
 * nothing here is labelled an invoice or a receipt of the plugin's own.
 */
final class Billing_Screen implements Service {

	/** Admin page slug. */
	public const MENU_SLUG = 'aggr-billing';

	/**
	 * The page hook, once registered.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Wires the screen.
	 *
	 * @param Billing_Data       $data     The rows.
	 * @param Invoice_Repository $invoices Whether any invoice exists.
	 * @param Settings           $settings Whether billing is on.
	 */
	public function __construct(
		private readonly Billing_Data $data,
		private readonly Invoice_Repository $invoices,
		private readonly Settings $settings
	) {
	}

	/** Hooks the menu and assets. */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/** Adds the submenu while there is billing to manage. */
	public function register_menu(): void {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) || ! $this->available() ) {
			return;
		}

		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Billing', 'aggressive-ads' ),
			__( 'Billing', 'aggressive-ads' ),
			Capabilities::MANAGE_BILLING,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads the bundle on this screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		Shared_Assets::register();

		$version = Shared_Assets::enqueue_bundle( 'aggr-billing', 'billing' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'aggr-billing',
			AGGR_PLUGIN_URL . 'dist/admin/billing.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);
		wp_style_add_data( 'aggr-billing', 'rtl', 'replace' );
	}

	/** Prints the screen. */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/billing.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Billing', 'aggressive-ads' ),
				__( 'The billing screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'advertisers' )
			);

			return;
		}

		Screen_Shell::mount(
			__( 'Billing', 'aggressive-ads' ),
			__( 'Invoices sent through Stripe, what has been paid, and credits or refunds given back.', 'aggressive-ads' ),
			'aggr-billing-root',
			'data-aggr-billing',
			$this->payload(),
			__( 'The billing screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'advertisers' )
		);
	}

	/** Screen URL. */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
	}

	/** Whether billing is on, or was and left invoices behind. */
	public function available(): bool {
		return $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) || $this->invoices->any();
	}

	/**
	 * What a link asked the list to be searched for, such as one organization's
	 * name from its row on the Organizations screen.
	 */
	private function request_search(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search text, as the list's own search box sends; the screen's capability is checked before this runs.
		return isset( $_GET['search'] ) && is_string( $_GET['search'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_GET['search'] ) ), 0, Billing_Invoices_Controller::MAX_SEARCH ) : '';
	}

	/**
	 * The first page and everything the bundle needs to draw it.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$search = $this->request_search();

		return array(
			'view'              => $this->data->view( search: $search ),
			'search'            => $search,
			'restPath'          => '/' . Api::NAMESPACE . '/billing/invoices',
			'billingOn'         => $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ),
			'reasonMax'         => Credit_Notes::REASON_MAX,
			'currencyExponents' => Currency::exponents( array_keys( Currency_Options::names() ) ),
			'i18n'              => array(
				'invoiceColumn'      => __( 'Invoice', 'aggressive-ads' ),
				'orgColumn'          => __( 'Organization', 'aggressive-ads' ),
				'campaignColumn'     => __( 'Campaign', 'aggressive-ads' ),
				'amountColumn'       => __( 'Amount', 'aggressive-ads' ),
				'paidColumn'         => _x( 'Paid', 'amount paid column heading', 'aggressive-ads' ),
				'dueColumn'          => __( 'Due', 'aggressive-ads' ),
				// Context: "State" alone was once machine-translated as a federal state.
				'stateColumn'        => _x( 'State', 'invoice status column heading', 'aggressive-ads' ),
				'statePending'       => __( 'Being created', 'aggressive-ads' ),
				'stateOpen'          => _x( 'Open', 'invoice state', 'aggressive-ads' ),
				'statePaid'          => _x( 'Paid', 'invoice state', 'aggressive-ads' ),
				'stateUncollectible' => __( 'Uncollectible', 'aggressive-ads' ),
				'stateVoid'          => _x( 'Void', 'invoice state', 'aggressive-ads' ),
				'stateCancelled'     => _x( 'Cancelled', 'invoice state', 'aggressive-ads' ),
				'stateOverdue'       => _x( 'Overdue', 'invoice state', 'aggressive-ads' ),
				'packageChange'      => __( 'Package change', 'aggressive-ads' ),
				'notIssued'          => __( 'Not issued yet', 'aggressive-ads' ),
				'openInStripe'       => __( '(opens Stripe in a new tab)', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'creditedNote'       => __( '%s credited', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'refundedNote'       => __( '%s refunded', 'aggressive-ads' ),
				'creditOrRefund'     => __( 'Credit or refund', 'aggressive-ads' ),
				'kindLabel'          => __( 'How to give it back', 'aggressive-ads' ),
				'kindCredit'         => __( 'Account credit: Stripe takes it off this organization’s next invoice', 'aggressive-ads' ),
				'kindRefund'         => __( 'Refund to the card that paid', 'aggressive-ads' ),
				/* translators: %s: currency code, such as USD. */
				'amountLabel'        => __( 'Amount (%s)', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'amountHelp'         => __( 'Up to %s: what was paid, less what was already credited or refunded. Stripe checks this too.', 'aggressive-ads' ),
				'amountAll'          => __( 'All of it', 'aggressive-ads' ),
				'searchLabel'        => __( 'Search by invoice, organization or campaign', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'amountInvalid'      => __( 'Enter an amount above zero and no more than %s.', 'aggressive-ads' ),
				'reasonLabel'        => __( 'Reason', 'aggressive-ads' ),
				'reasonHelp'         => __( 'Kept in the audit log. The advertiser does not see it.', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'giveCredit'         => __( 'Credit %s', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'giveRefund'         => __( 'Refund %s', 'aggressive-ads' ),
				'creditDone'         => __( 'Credit given. Stripe takes it off the organization’s next invoice.', 'aggressive-ads' ),
				'refundDone'         => __( 'Refund sent. It is recorded once the card network confirms it.', 'aggressive-ads' ),
				'nothingLeft'        => __( 'Everything paid on this invoice has already been credited or refunded.', 'aggressive-ads' ),
				'writeOff'           => __( 'Write off', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'writeOffIntro'      => __( 'Stripe marks this invoice uncollectible and stops asking the advertiser for %s, and that amount is written off. If the advertiser pays it after all, the write-off is reversed.', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'writeOffConfirm'    => __( 'Write off %s', 'aggressive-ads' ),
				'writeOffDone'       => __( 'Written off. Stripe has marked the invoice uncollectible.', 'aggressive-ads' ),
				'cancel'             => __( 'Cancel', 'aggressive-ads' ),
				'loadFailed'         => __( 'The invoices could not be loaded.', 'aggressive-ads' ),
				'saveFailed'         => __( 'That could not be done.', 'aggressive-ads' ),
				'retry'              => __( 'Try again', 'aggressive-ads' ),
				'empty'              => __( 'No invoices match. Invoices appear here once billing is on and a priced campaign is approved.', 'aggressive-ads' ),
				'billingOff'         => __( 'Billing is off, so no new invoices are created. These are the invoices issued while it was on; credits, refunds and write-offs still work.', 'aggressive-ads' ),
			),
		);
	}
}
