<?php
/**
 * The staff Under-delivery screen.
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
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Workflow\Shortfalls;

/**
 * Campaigns behind on their delivery goal, with the three ways to resolve one.
 *
 * In the sidebar for `aggr_review_campaigns`. The actions a viewer cannot take
 * are not offered: a make-good flight or a waiver needs `aggr_publish`, and a
 * credit needs `aggr_manage_billing` and an invoice to credit. Every route
 * checks again, so hiding a button is courtesy, not the control.
 */
final class Shortfall_Screen implements Service {

	/** Admin page slug. */
	public const MENU_SLUG = 'aggr-shortfalls';

	/**
	 * The page hook, once registered.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Wires the screen.
	 *
	 * @param Shortfall_Data     $data     The rows.
	 * @param Invoice_Repository $invoices Whether any invoice could be credited.
	 * @param Settings           $settings Whether billing is on.
	 */
	public function __construct(
		private readonly Shortfall_Data $data,
		private readonly Invoice_Repository $invoices,
		private readonly Settings $settings
	) {
	}

	/** Hooks the menu and assets. */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/** Adds the submenu. */
	public function register_menu(): void {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return;
		}

		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Under-delivery', 'aggressive-ads' ),
			__( 'Under-delivery', 'aggressive-ads' ),
			Capabilities::REVIEW_CAMPAIGNS,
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

		$version = Shared_Assets::enqueue_bundle( 'aggr-shortfalls', 'shortfalls' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'aggr-shortfalls',
			AGGR_PLUGIN_URL . 'dist/admin/shortfalls.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);
		wp_style_add_data( 'aggr-shortfalls', 'rtl', 'replace' );
	}

	/** Prints the screen. */
	public function render(): void {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/shortfalls.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Under-delivery', 'aggressive-ads' ),
				__( 'The under-delivery screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'campaigns' )
			);

			return;
		}

		Screen_Shell::mount(
			__( 'Under-delivery', 'aggressive-ads' ),
			__( 'Campaigns behind on their delivery goal, and those that finished short of it, to make good, credit or waive.', 'aggressive-ads' ),
			'aggr-shortfalls-root',
			'data-aggr-shortfalls',
			$this->payload(),
			__( 'The under-delivery screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'campaigns' )
		);
	}

	/** Screen URL. */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
	}

	/**
	 * Whether this viewer could credit a shortfall at all.
	 *
	 * Credit goes against an issued invoice, so it needs billing on, or
	 * invoices left from when it was.
	 */
	private function can_credit(): bool {
		return current_user_can( Capabilities::MANAGE_BILLING )
			&& ( $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ) || $this->invoices->any() );
	}

	/**
	 * The first page and everything the bundle needs to draw it.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		return array(
			'view'              => $this->data->view( '', 1 ),
			'restPath'          => '/' . Api::NAMESPACE . '/delivery/shortfalls',
			'canResolve'        => current_user_can( Capabilities::PUBLISH ),
			'canCredit'         => $this->can_credit(),
			'reasonMax'         => Shortfalls::MAX_REASON,
			'currencyExponents' => Currency::exponents( array_keys( Currency_Options::names() ) ),
			'i18n'              => array(
				'campaignColumn'    => __( 'Campaign', 'aggressive-ads' ),
				'orgColumn'         => __( 'Organization', 'aggressive-ads' ),
				'deliveryColumn'    => __( 'Delivered', 'aggressive-ads' ),
				'detectedColumn'    => __( 'Found', 'aggressive-ads' ),
				// Context: "State" alone was once machine-translated as a federal state.
				'stateColumn'       => _x( 'State', 'under-delivery status column heading', 'aggressive-ads' ),
				'stateAtRisk'       => __( 'Behind pace', 'aggressive-ads' ),
				'stateUnder'        => __( 'Under-delivered', 'aggressive-ads' ),
				'stateMet'          => __( 'Met its goal', 'aggressive-ads' ),
				'stateMadeGood'     => __( 'Made good', 'aggressive-ads' ),
				'stateCredited'     => _x( 'Credited', 'under-delivery state', 'aggressive-ads' ),
				'stateWaived'       => __( 'Waived', 'aggressive-ads' ),
				'metricImpressions' => __( 'impressions', 'aggressive-ads' ),
				'metricClicks'      => __( 'clicks', 'aggressive-ads' ),
				/* translators: 1: delivered count, 2: goal, 3: metric such as "impressions". */
				'deliveredOf'       => __( '%1$s of %2$s %3$s', 'aggressive-ads' ),
				/* translators: 1: count still owed, 2: metric such as "impressions". */
				'shortBy'           => __( '%1$s %2$s short', 'aggressive-ads' ),
				'openMakeGood'      => __( 'Open the make-good flight', 'aggressive-ads' ),
				'deletedCampaign'   => __( '(deleted campaign)', 'aggressive-ads' ),
				'makeGood'          => __( 'Make good', 'aggressive-ads' ),
				/* translators: 1: count still owed, 2: metric such as "impressions". */
				'makeGoodIntro'     => __( 'A free flight with the same ads and placements, aimed at the %1$s %2$s that were not delivered. It starts tomorrow, runs as long as the original, and waits in the review queue like any campaign. It is never invoiced.', 'aggressive-ads' ),
				'makeGoodConfirm'   => __( 'Create make-good flight', 'aggressive-ads' ),
				'makeGoodDone'      => __( 'Make-good flight created. It is waiting in the review queue.', 'aggressive-ads' ),
				'credit'            => _x( 'Credit', 'resolve under-delivery with account credit', 'aggressive-ads' ),
				'creditLoading'     => __( 'Working out the credit…', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'creditIntro'       => __( 'Stripe credits %s, the undelivered share of this campaign’s invoice, to the organization’s account. If the invoice has less left to credit, Stripe gives less, and the result says so.', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'creditConfirm'     => __( 'Credit %s', 'aggressive-ads' ),
				/* translators: %s: an amount with its currency. */
				'creditDone'        => __( '%s credited. Stripe takes it off the organization’s next invoice.', 'aggressive-ads' ),
				'waive'             => __( 'Waive', 'aggressive-ads' ),
				'waiveIntro'        => __( 'Close this shortfall with no make-good and no credit. Nothing changes for the advertiser.', 'aggressive-ads' ),
				'waiveConfirm'      => __( 'Waive shortfall', 'aggressive-ads' ),
				'waiveDone'         => __( 'Shortfall waived.', 'aggressive-ads' ),
				'reasonLabel'       => __( 'Reason', 'aggressive-ads' ),
				'reasonOptional'    => __( 'Kept in the audit log. The advertiser does not see it. Optional.', 'aggressive-ads' ),
				'reasonRequired'    => __( 'Kept in the audit log. The advertiser does not see it.', 'aggressive-ads' ),
				'cancel'            => __( 'Cancel', 'aggressive-ads' ),
				'loadFailed'        => __( 'The list could not be loaded.', 'aggressive-ads' ),
				'saveFailed'        => __( 'That could not be done.', 'aggressive-ads' ),
				'empty'             => __( 'Nothing needs attention. Campaigns with an impressions or clicks goal appear here when they fall behind or finish short.', 'aggressive-ads' ),
			),
		);
	}
}
