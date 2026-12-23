<?php
/**
 * Staff package catalogue screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Admin\Currency_Options;
use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * Delivers package create/update without exposing generic package post editing.
 */
final class Package_Screen implements Service {

	public const MENU_SLUG = 'aggr-packages';

	/**
	 * Constructor.
	 *
	 * @param Package_Data $data    Screen read model.
	 */
	public function __construct( private readonly Package_Data $data ) {
	}

	/**
	 * The screen's own hook suffix, captured at registration.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Attaches the menu and the screen's bundle.
	 *
	 * There are no admin-post handlers any more. Catalogue writes go to
	 * REST\Packages_Controller, which is thin over the same Package_Manager the
	 * handlers called — one authenticated path to the catalogue rather than two
	 * that have to be kept in agreement.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Loads the screen's bundle, on this screen only.
	 *
	 * Enqueuing belongs on this hook rather than inside the render callback: a
	 * callback runs after the document head has been sent, so a stylesheet asked
	 * for there survives only because core prints late styles in the footer, and
	 * flashes an unstyled screen while it does.
	 *
	 * @param string $hook_suffix Current admin screen.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		$version = Shared_Assets::enqueue_bundle( 'aggr-packages', 'packages' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );

		// The catalogue's cards and the editor dialog's measure.
		wp_enqueue_style(
			'aggr-packages',
			AGGR_PLUGIN_URL . 'dist/admin/packages.css',
			array( 'wp-components' ),
			$version
		);
		wp_style_add_data( 'aggr-packages', 'rtl', 'replace' );
	}

	/**
	 * Registers a capability-owned submenu under Advertising.
	 */
	public function register_menu(): void {
		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Packages', 'aggressive-ads' ),
			__( 'Packages', 'aggressive-ads' ),
			Capabilities::MANAGE_PACKAGES,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Renders the authorized catalogue.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PACKAGES ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		$this->render_screen();
	}

	/**
	 * Prints the mount point and the catalogue it edits.
	 *
	 * @return void
	 */
	private function render_screen(): void {
		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/packages.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Packages', 'aggressive-ads' ),
				__( 'The packages screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'inventory' )
			);

			return;
		}

		/*
		 * The currencies this site already prices in lead the list, and are the
		 * default when there is only one — the same catalogue the conversions
		 * screen offers, because a package priced in one currency and a
		 * conversion valued in another is a total nobody can add up.
		 */
		$priced = $this->data->currencies_in_use();

		$payload = array(
			'view'              => $this->data->view(),
			'restPath'          => '/' . Api::NAMESPACE . '/packages',
			'currencies'        => Currency_Options::options(
				$priced,
				__( 'Choose a currency', 'aggressive-ads' )
			),
			'defaultCurrency'   => Currency_Options::default_for( $priced ),
			// Prices are typed in the unit and stored in the minor unit; yen has none.
			'currencyExponents' => Currency::exponents( array_keys( Currency_Options::names() ) ),
			'goalLabels'        => Line_Item_Labels::goal_labels(),
			'i18n'              => Targeting_Copy::strings() + array(
				'newPackage'               => __( 'New package', 'aggressive-ads' ),
				'editPackage'              => __( 'Edit package', 'aggressive-ads' ),
				'edit'                     => __( 'Edit', 'aggressive-ads' ),
				'activate'                 => __( 'Activate', 'aggressive-ads' ),
				'deactivate'               => __( 'Deactivate', 'aggressive-ads' ),
				'makeDefault'              => __( 'Make default', 'aggressive-ads' ),
				'duplicate'                => __( 'Duplicate', 'aggressive-ads' ),
				'cancel'                   => __( 'Cancel', 'aggressive-ads' ),
				/* translators: %s: package name. */
				'activateDone'             => __( 'Advertisers can choose %s now.', 'aggressive-ads' ),
				/* translators: %s: package name. */
				'deactivateDone'           => __( '%s is hidden from advertisers.', 'aggressive-ads' ),
				/* translators: %s: package name. */
				'deactivateDefaultDone'    => __( '%s is hidden from advertisers. No package is the default now.', 'aggressive-ads' ),
				/* translators: %s: package name. */
				'makeDefaultDone'          => __( '%s is the default package now.', 'aggressive-ads' ),
				/* translators: %s: name of the package being copied. */
				'copyName'                 => __( '%s (copy)', 'aggressive-ads' ),
				'defaultBadge'             => _x( 'Default', 'package badge: pre-selected in the wizard', 'aggressive-ads' ),
				'inactiveBadge'            => _x( 'Inactive', 'package badge: hidden from advertisers', 'aggressive-ads' ),
				/* translators: %d: run length in days (one day). */
				'dayOne'                   => __( '%d day', 'aggressive-ads' ),
				/* translators: %d: run length in days (more than one). */
				'dayMany'                  => __( '%d days', 'aggressive-ads' ),
				'noPlacementsChosen'       => __( 'No placements chosen yet.', 'aggressive-ads' ),
				'emptyCatalogue'           => __( 'Advertisers choose from these in the campaign wizard. Create one to open the catalogue.', 'aggressive-ads' ),
				'create'                   => __( 'Create package', 'aggressive-ads' ),
				'save'                     => __( 'Save package', 'aggressive-ads' ),
				'created'                  => __( 'Package created.', 'aggressive-ads' ),
				'saved'                    => __( 'Package saved.', 'aggressive-ads' ),
				'name'                     => __( 'Name', 'aggressive-ads' ),
				'placements'               => __( 'Placements', 'aggressive-ads' ),
				'noPlacements'             => __( 'No placements exist yet. Create one under Placements first.', 'aggressive-ads' ),
				'inactive'                 => __( 'inactive', 'aggressive-ads' ),
				'customDuration'           => __( 'Advertiser chooses the dates', 'aggressive-ads' ),
				'customDurationHelp'       => __( 'Leave off to sell a fixed run length.', 'aggressive-ads' ),
				'durationDays'             => __( 'Duration (days)', 'aggressive-ads' ),
				'price'                    => __( 'Price', 'aggressive-ads' ),
				'priceHelp'                => __( 'In the currency itself: 450.00 for dollars or euros, 50000 for yen or won, which have no decimals.', 'aggressive-ads' ),
				'currency'                 => __( 'Currency', 'aggressive-ads' ),
				'active'                   => __( 'Active', 'aggressive-ads' ),
				'activeHelp'               => __( 'Inactive packages are hidden from advertisers.', 'aggressive-ads' ),
				'isDefault'                => __( 'Catalogue default', 'aggressive-ads' ),
				'isDefaultHelp'            => __( 'Pre-selected in the campaign wizard. Only one package can be the default.', 'aggressive-ads' ),
				'defaultTag'               => __( 'default', 'aggressive-ads' ),
				'statusPending'            => __( 'Not saved yet…', 'aggressive-ads' ),
				'statusSaving'             => __( 'Saving…', 'aggressive-ads' ),
				'statusSaved'              => __( 'Saved.', 'aggressive-ads' ),
				'statusError'              => __( 'Not saved.', 'aggressive-ads' ),
				'saveFailed'               => __( 'That package could not be saved.', 'aggressive-ads' ),
				'retry'                    => __( 'Try again', 'aggressive-ads' ),
				'deliveryDefaults'         => __( 'Delivery defaults', 'aggressive-ads' ),
				'deliveryDefaultsOn'       => __( 'Set delivery defaults', 'aggressive-ads' ),
				'deliveryDefaultsHelp'     => __( 'Campaigns sold from this package start with these settings. Each campaign can still be changed on its review page.', 'aggressive-ads' ),
				'priority'                 => __( 'Priority', 'aggressive-ads' ),
				'priorityHelp'             => __( 'When more than one campaign fits, the smaller number is served first.', 'aggressive-ads' ),
				'pacingMode'               => __( 'Pacing', 'aggressive-ads' ),
				'pacingEven'               => __( 'Spread across the schedule', 'aggressive-ads' ),
				'pacingAsap'               => __( 'As fast as the caps allow', 'aggressive-ads' ),
				'pacingHelp'               => __( 'Spreading the schedule holds impressions back so a cap is not spent on the first day. As fast as the caps allow serves until a cap is reached.', 'aggressive-ads' ),
				'dailyCap'                 => __( 'Daily impression limit', 'aggressive-ads' ),
				'lifetimeCap'              => __( 'Lifetime impression limit', 'aggressive-ads' ),
				'capHelp'                  => __( '0 means no limit. A day starts at midnight UTC. The daily limit cannot be higher than the lifetime limit.', 'aggressive-ads' ),
				'goalType'                 => __( 'Delivery goal', 'aggressive-ads' ),
				'goalHelp'                 => __( 'What the campaign is sold to deliver. Its reports show progress and pacing against this goal.', 'aggressive-ads' ),
				'goalAmount'               => __( 'Goal amount', 'aggressive-ads' ),
				/* translators: 1: a goal amount, e.g. 100,000. 2: what it counts, e.g. Impressions. */
				'goalSummary'              => __( '%2$s goal: %1$s', 'aggressive-ads' ),
				'startFrom'                => __( 'Start from', 'aggressive-ads' ),
				'startFromHelp'            => __( 'Fills in the run length and delivery defaults. Choose the placements and price yourself.', 'aggressive-ads' ),
				'startBlank'               => __( 'A blank package', 'aggressive-ads' ),
				'presetTakeover'           => __( 'Homepage takeover', 'aggressive-ads' ),
				'presetSidebar'            => __( 'Sidebar campaign', 'aggressive-ads' ),
				'presetArticleSponsorship' => __( 'Article sponsorship', 'aggressive-ads' ),
				'presetFixedImpressions'   => __( 'Fixed-impression package', 'aggressive-ads' ),
				'presetLocalMonthly'       => __( 'Monthly local-business package', 'aggressive-ads' ),
				'presetMultiPlacement'     => __( 'Multi-placement sponsorship', 'aggressive-ads' ),
			),
		);

		Screen_Shell::mount(
			__( 'Packages', 'aggressive-ads' ),
			__( 'What advertisers can buy in the campaign wizard, and at what price.', 'aggressive-ads' ),
			'aggr-packages-root',
			'data-aggr-packages',
			$payload,
			__( 'The packages screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'inventory' ),
			actions: true
		);
	}

	/**
	 * Screen URL.
	 */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
	}
}
