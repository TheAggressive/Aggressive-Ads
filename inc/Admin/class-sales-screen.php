<?php
/**
 * The staff sales dashboard.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Security\Capabilities;

/**
 * *Advertising → Sales*: what was sold, invoiced and collected, by month, and
 * what needs selling next (#283).
 *
 * Gated on `MANAGE_BILLING`, the capability that already sees every
 * organization's invoices, and listed exactly when the Billing screen is:
 * while billing is on, or invoices are left from when it was. Before that
 * there is nothing it could count.
 *
 * Read-only, with no route: the page carries every figure it shows, and the
 * screens it links to do the work.
 */
final class Sales_Screen implements Service {

	/** Submenu slug. */
	public const MENU_SLUG = 'aggr-sales';

	/**
	 * The screen's own hook suffix, captured at registration.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Reads what the screen shows, and whether billing has anything to show.
	 *
	 * @param Sales_Data     $data    Dashboard assembler.
	 * @param Billing_Screen $billing Whether billing is on or left invoices.
	 */
	public function __construct(
		private readonly Sales_Data $data,
		private readonly Billing_Screen $billing
	) {
	}

	/** Attaches the menu and the screen's bundle. */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/** Registers the submenu for billing staff while billing has records. */
	public function register_menu(): void {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) || ! $this->billing->available() ) {
			return;
		}

		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Sales', 'aggressive-ads' ),
			__( 'Sales', 'aggressive-ads' ),
			Capabilities::MANAGE_BILLING,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads the screen's bundle, on this screen only.
	 *
	 * @param string $hook_suffix Current admin screen.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		Shared_Assets::register();

		$version = Shared_Assets::enqueue_bundle( 'aggr-sales', 'sales' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'aggr-sales',
			AGGR_PLUGIN_URL . 'dist/admin/sales.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);
		wp_style_add_data( 'aggr-sales', 'rtl', 'replace' );
	}

	/** Renders the dashboard to an authorized reader. */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/sales.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Sales', 'aggressive-ads' ),
				__( 'The sales screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'advertisers' )
			);

			return;
		}

		$view = $this->data->view( time(), self::sections() );

		if ( is_wp_error( $view ) ) {
			Screen_Shell::open( __( 'Sales', 'aggressive-ads' ), '', Screen_Shell::section( 'advertisers' ) );
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $view->get_error_message() ) );
			Screen_Shell::close();

			return;
		}

		Screen_Shell::mount(
			__( 'Sales', 'aggressive-ads' ),
			__( 'What was sold, invoiced and collected each month, who bought it, and what is ending soon.', 'aggressive-ads' ),
			'aggr-sales-root',
			'data-aggr-sales',
			$this->payload( $view ),
			__( 'The sales screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'advertisers' )
		);
	}

	/**
	 * Which optional parts the current user may see: each needs the capability
	 * of the screen it summarises.
	 *
	 * @return array{renewals: bool, shortfalls: bool, inventory: bool}
	 */
	public static function sections(): array {
		return array(
			'renewals'   => current_user_can( Capabilities::REVIEW_CAMPAIGNS ),
			'shortfalls' => current_user_can( Capabilities::REVIEW_CAMPAIGNS ),
			'inventory'  => current_user_can( Capabilities::MANAGE_PLACEMENTS ),
		);
	}

	/** The screen's address. */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
	}

	/**
	 * How many shortfalls can only be made good or waived, as a sentence.
	 *
	 * @param array<string, mixed>|null $shortfalls The under-delivery summary, if shown.
	 */
	private function uninvoiced( ?array $shortfalls ): string {
		$count = (int) ( $shortfalls['uninvoiced'] ?? 0 );

		return 0 === $count ? '' : sprintf(
			/* translators: %s: number of campaigns. */
			_n( '%s has no invoice to credit, so it can only be made good or waived.', '%s have no invoice to credit, so they can only be made good or waived.', $count, 'aggressive-ads' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * How much of the catalogue the forecast cannot speak for, as a sentence.
	 *
	 * @param array<string, mixed>|null $inventory The Outlook's totals, if shown.
	 */
	private function unforecast( ?array $inventory ): string {
		$count = (int) ( $inventory['totals']['unforecast'] ?? 0 );

		return 0 === $count ? '' : sprintf(
			/* translators: %s: number of placements. */
			_n( '%s placement is not forecast yet and is not counted.', '%s placements are not forecast yet and are not counted.', $count, 'aggressive-ads' ),
			number_format_i18n( $count )
		);
	}

	/**
	 * Everything the bundle draws from.
	 *
	 * @param array<string, mixed> $view The assembled figures.
	 * @return array<string, mixed>
	 */
	private function payload( array $view ): array {
		$currencies = array_merge(
			array_column( $view['months'], 'currency' ),
			array_keys( $view['owed'] ),
			array_column( $view['advertisers'], 'currency' ),
			array_column( $view['packages'], 'currency' )
		);

		return array(
			'view'              => $view,
			'currencyExponents' => Currency::exponents( array_values( array_unique( array_merge( $currencies, array_keys( Currency_Options::names() ) ) ) ) ),
			'billingUrl'        => Billing_Screen::url(),
			'opportunitiesUrl'  => current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ? Sales_Opportunity_Screen::url() : '',
			'shortfallsUrl'     => current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ? Shortfall_Screen::url() : '',
			'outlookUrl'        => current_user_can( Capabilities::MANAGE_PLACEMENTS ) ? Forecast_Screen::url() : '',
			'i18n'              => array(
				'soldThisMonth'      => __( 'Sold this month', 'aggressive-ads' ),
				'collectedThisMonth' => __( 'Collected this month', 'aggressive-ads' ),
				'owedNow'            => __( 'Owed now', 'aggressive-ads' ),
				'overdue'            => 0 === $view['overdue']
					? __( 'Nothing overdue', 'aggressive-ads' )
					/* translators: %s: number of invoices. */
					: sprintf( _n( '%s invoice overdue', '%s invoices overdue', $view['overdue'], 'aggressive-ads' ), number_format_i18n( $view['overdue'] ) ),
				'openBilling'        => __( 'Open billing', 'aggressive-ads' ),
				'nothing'            => __( 'None yet', 'aggressive-ads' ),

				'monthsHeading'      => __( 'By month', 'aggressive-ads' ),
				'monthsIntro'        => __( 'Sold counts orders recorded at approval, less downgrades, and campaigns paid directly with a prepaid code. The other columns are what went through Stripe, from the billing ledger.', 'aggressive-ads' ),
				'month'              => __( 'Month', 'aggressive-ads' ),
				'currency'           => __( 'Currency', 'aggressive-ads' ),
				'sold'               => _x( 'Sold', 'sales figure', 'aggressive-ads' ),
				'paidDirectly'       => __( 'Paid directly', 'aggressive-ads' ),
				'invoiced'           => _x( 'Invoiced', 'sales figure', 'aggressive-ads' ),
				'collected'          => _x( 'Collected', 'sales figure', 'aggressive-ads' ),
				'refunded'           => _x( 'Refunded', 'sales figure', 'aggressive-ads' ),
				'credited'           => _x( 'Credited', 'sales figure', 'aggressive-ads' ),
				'writtenOff'         => _x( 'Written off', 'sales figure', 'aggressive-ads' ),
				'monthsRegion'       => __( 'Sales by month', 'aggressive-ads' ),
				'monthsEmpty'        => __( 'Nothing has been sold or invoiced in the last twelve months.', 'aggressive-ads' ),

				'advertisersHeading' => __( 'Top advertisers', 'aggressive-ads' ),
				'packagesHeading'    => __( 'Top packages', 'aggressive-ads' ),
				'lastTwelve'         => __( 'By what they bought in the last twelve months.', 'aggressive-ads' ),
				'organization'       => __( 'Organization', 'aggressive-ads' ),
				'package'            => __( 'Package', 'aggressive-ads' ),
				'campaigns'          => __( 'Campaigns', 'aggressive-ads' ),
				'owed'               => _x( 'Owes now', 'sales figure', 'aggressive-ads' ),
				'advertisersRegion'  => __( 'Top advertisers', 'aggressive-ads' ),
				'packagesRegion'     => __( 'Top packages', 'aggressive-ads' ),
				'advertisersEmpty'   => __( 'No organization has bought anything in the last twelve months.', 'aggressive-ads' ),
				'packagesEmpty'      => __( 'No package has sold in the last twelve months.', 'aggressive-ads' ),

				'renewalsHeading'    => __( 'Ending in the next 30 days', 'aggressive-ads' ),
				'renewalsIntro'      => __( 'Running campaigns that end soon, by what has happened to their renewal, with what they were sold for.', 'aggressive-ads' ),
				'renewed'            => _x( 'Renewed', 'renewal outcome', 'aggressive-ads' ),
				'offered'            => __( 'Offered, no answer yet', 'aggressive-ads' ),
				'declined'           => __( 'Declined or expired', 'aggressive-ads' ),
				'notOffered'         => __( 'Not offered yet', 'aggressive-ads' ),
				'openOpportunities'  => __( 'Open opportunities', 'aggressive-ads' ),

				'shortfallsHeading'  => __( 'Under-delivery', 'aggressive-ads' ),
				'shortfallsIntro'    => __( 'Campaigns that finished short of their goal and are waiting for a decision, and those behind pace now.', 'aggressive-ads' ),
				'short'              => __( 'Finished short', 'aggressive-ads' ),
				'behind'             => __( 'Behind pace', 'aggressive-ads' ),
				'creditAtMost'       => __( 'Credit at most', 'aggressive-ads' ),
				'uninvoiced'         => $this->uninvoiced( $view['shortfalls'] ),
				'openShortfalls'     => __( 'Open under-delivery', 'aggressive-ads' ),

				'inventoryHeading'   => __( 'Inventory to sell', 'aggressive-ads' ),
				/* translators: 1: first day, 2: last day. */
				'inventoryWindow'    => __( 'Page impressions from %1$s to %2$s (UTC), as the Outlook forecasts them.', 'aggressive-ads' ),
				'forecast'           => __( 'Forecast', 'aggressive-ads' ),
				'booked'             => __( 'Booked', 'aggressive-ads' ),
				'remaining'          => __( 'Left to sell', 'aggressive-ads' ),
				'oversold'           => __( 'Oversold placements', 'aggressive-ads' ),
				'unforecast'         => $this->unforecast( $view['inventory'] ),
				'openOutlook'        => __( 'Open the Outlook', 'aggressive-ads' ),
			),
		);
	}
}
