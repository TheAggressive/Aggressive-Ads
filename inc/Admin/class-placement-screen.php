<?php
/**
 * Staff placement catalogue screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * Delivers placement create/update without exposing generic placement editing.
 */
final class Placement_Screen implements Service {

	public const MENU_SLUG = 'aggr-placement-mapping';

	/**
	 * Constructor.
	 *
	 * @param Placement_Data $data     Screen read model.
	 * @param Settings       $settings Whether Reporting is switched on.
	 */
	public function __construct(
		private readonly Placement_Data $data,
		private readonly Settings $settings
	) {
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
	 * REST\Placements_Controller, which is thin over the same Placement_Manager
	 * the handlers called — one authenticated path to the catalogue rather than
	 * two that have to be kept in agreement.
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

		// The bundle's .asset.php names aggr-dataviews as a dependency, because
		// the build rewrote its @wordpress/dataviews import onto the shared
		// copy. Registering it here is what lets WordPress resolve that.
		Shared_Assets::register();

		$version = Shared_Assets::enqueue_bundle( 'aggr-inventory', 'inventory' );

		if ( '' === $version ) {
			return;
		}

		/*
		 * The media modal's own framework, which `MediaUpload` opens and does
		 * not load. Without this the house picker is a button that does
		 * nothing — and it fails silently, because the component renders fine
		 * and only the click has no `wp.media` to call.
		 */
		wp_enqueue_media();

		wp_enqueue_style( 'wp-components' );

		/*
		 * The shared DataViews stylesheet, named as a dependency rather than
		 * enqueued beside this one, so it always loads first: this screen's
		 * rules restyle DataViews components and would lose to them otherwise.
		 *
		 * A script dependency does not bring a stylesheet — WordPress resolves
		 * script and style handles separately — so this is the only thing that
		 * puts it on the page.
		 */
		wp_enqueue_style(
			'aggr-inventory',
			AGGR_PLUGIN_URL . 'dist/admin/inventory.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);

		// The build emits inventory-rtl.css beside it; core swaps the file
		// wholesale rather than appending overrides.
		wp_style_add_data( 'aggr-inventory', 'rtl', 'replace' );
	}

	/**
	 * Registers a capability-owned submenu under Advertising.
	 */
	public function register_menu(): void {
		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Placements', 'aggressive-ads' ),
			__( 'Placements', 'aggressive-ads' ),
			Capabilities::MANAGE_PLACEMENTS,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Renders the authorized catalogue.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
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
		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/inventory.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Placements', 'aggressive-ads' ),
				__( 'The placements screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'inventory' )
			);

			return;
		}

		$payload = array(
			'view'       => $this->data->view(),
			'restPath'   => '/' . Api::NAMESPACE . '/placements',

			// Same capability as this screen, so anybody here may open it.
			'outlookUrl' => add_query_arg( 'page', Forecast_Screen::MENU_SLUG, admin_url( 'admin.php' ) ),

			// Offered only to somebody the report will answer: its own
			// capability, and Reporting switched on.
			'reportsUrl' => current_user_can( Capabilities::VIEW_REPORTS ) && $this->settings->module_enabled( Settings_Schema::MODULE_REPORTING )
				? Reports_Screen::url()
				: '',
			'i18n'       => array(
				'seeReport'           => __( 'See report', 'aggressive-ads' ),
				'seeOutlook'          => __( 'Inventory outlook', 'aggressive-ads' ),
				'newPlacement'        => __( 'New placement', 'aggressive-ads' ),
				/* translators: %s: placement name. */
				'editNamed'           => __( 'Edit %s', 'aggressive-ads' ),
				'create'              => __( 'Create placement', 'aggressive-ads' ),
				'save'                => __( 'Save placement', 'aggressive-ads' ),
				'created'             => __( 'Placement created.', 'aggressive-ads' ),
				'saved'               => __( 'Placement saved.', 'aggressive-ads' ),
				'edit'                => __( 'Edit', 'aggressive-ads' ),
				'activate'            => __( 'Activate', 'aggressive-ads' ),
				'deactivate'          => __( 'Deactivate', 'aggressive-ads' ),
				/* translators: %s: placement name. */
				'confirmDeactivate'   => __( 'Advertisers will no longer be able to choose %s, and it stops showing ads, including for campaigns running on it now. Its settings and history are kept.', 'aggressive-ads' ),
				/* translators: %s: placement name. */
				'activated'           => __( '%s is active.', 'aggressive-ads' ),
				/* translators: %s: placement name. */
				'deactivated'         => __( '%s is inactive.', 'aggressive-ads' ),
				'duplicate'           => __( 'Duplicate', 'aggressive-ads' ),
				/* translators: %s: name of the placement being copied. */
				'copyName'            => __( '%s (copy)', 'aggressive-ads' ),
				'cancel'              => __( 'Cancel', 'aggressive-ads' ),
				'search'              => __( 'Search placements', 'aggressive-ads' ),
				'none'                => __( 'No placements yet.', 'aggressive-ads' ),
				'status'              => __( 'Status', 'aggressive-ads' ),
				'refreshOn'           => __( 'Allowed', 'aggressive-ads' ),
				'refreshOff'          => __( 'Off', 'aggressive-ads' ),
				'name'                => __( 'Name', 'aggressive-ads' ),
				'slug'                => __( 'Slot slug', 'aggressive-ads' ),
				'slugHelp'            => __( 'Used by the placement block to choose this slot. Lowercase letters, numbers and hyphens.', 'aggressive-ads' ),
				'slugNewHelp'         => __( 'Used by the placement block to choose this slot. Leave it blank to make one from the name.', 'aggressive-ads' ),
				'slugFromName'        => __( 'slug from the name', 'aggressive-ads' ),
				'slotDetails'         => __( 'Slug, order and file size', 'aggressive-ads' ),
				/* translators: 1: slot slug. 2: largest file in kilobytes. */
				'slotDetailsNow'      => __( '%1$s, up to %2$d KB', 'aggressive-ads' ),
				'size'                => __( 'Size', 'aggressive-ads' ),
				'chooseSize'          => __( 'Choose a size', 'aggressive-ads' ),
				'customSize'          => __( 'Custom size', 'aggressive-ads' ),
				'customWidth'         => __( 'Custom width (px)', 'aggressive-ads' ),
				'customHeight'        => __( 'Custom height (px)', 'aggressive-ads' ),
				'sortOrder'           => __( 'Sort order', 'aggressive-ads' ),
				'sortOrderHelp'       => __( 'Lower numbers appear first in the advertiser wizard.', 'aggressive-ads' ),
				'maxFileSize'         => __( 'Maximum file size (KB)', 'aggressive-ads' ),
				'maxFileSizeHelp'     => __( 'The largest ad creative an advertiser may upload for this placement. 150 KB suits most display advertising; raise it only where the artwork genuinely needs it, because every kilobyte here is paid for by every visitor to the page.', 'aggressive-ads' ),
				'maxFileSizeColumn'   => __( 'Max file', 'aggressive-ads' ),
				'active'              => __( 'Active', 'aggressive-ads' ),
				'activeHelp'          => __( 'Inactive placements are hidden from advertisers and stop being filled.', 'aggressive-ads' ),
				'inactive'            => __( 'inactive', 'aggressive-ads' ),
				'refresh'             => __( 'Refresh', 'aggressive-ads' ),
				'responsive'          => __( 'Responsive sizes', 'aggressive-ads' ),
				'responsiveOff'       => __( 'One size everywhere', 'aggressive-ads' ),
				/* translators: %d: number of screen widths a size is set for. */
				'responsiveOn'        => __( '%d screen widths', 'aggressive-ads' ),
				'responsiveHelp'      => __( 'Serve a different size at different screen widths. Leave empty to serve one size everywhere. Each row is the narrowest screen that gets that size, so the first row must start at 0.', 'aggressive-ads' ),
				'breakpointWidth'     => __( 'From screen width (px)', 'aggressive-ads' ),
				'breakpointSize'      => __( 'Serves size', 'aggressive-ads' ),
				'addBreakpoint'       => __( 'Add a size', 'aggressive-ads' ),
				'removeBreakpoint'    => __( 'Remove', 'aggressive-ads' ),
				'breakpointBaseNote'  => __( 'A responsive placement needs a row starting at 0, or it serves its single size everywhere.', 'aggressive-ads' ),
				'groups'              => __( 'Groups', 'aggressive-ads' ),
				'groupsLabel'         => __( 'Filed under', 'aggressive-ads' ),
				'noGroups'            => _x( 'None', 'a placement in no group', 'aggressive-ads' ),
				'groupsHelp'          => __( 'Your own filing, for finding placements and totalling them together. Groups do not change which advertisement is served, and an advertiser never sees them. Labels are simplified when saved.', 'aggressive-ads' ),
				'refreshEnabled'      => __( 'Allow refresh', 'aggressive-ads' ),
				'refreshEnabledHelp'  => __( 'When on, a slot on this placement may replace its advertisement on a timer. The block still has to ask. Off is the default: a new placement is not inventory somebody chose to multiply.', 'aggressive-ads' ),
				'refreshSeconds'      => __( 'Shortest interval (seconds)', 'aggressive-ads' ),
				'refreshSecondsHelp'  => __( 'A block asking to rotate faster than this gets this number. A slower request is honoured.', 'aggressive-ads' ),
				'refreshMax'          => __( 'Refreshes per page view', 'aggressive-ads' ),
				'refreshMaxHelp'      => __( 'How many times one slot may refresh after the first fill. Zero keeps refresh on but starts no timer.', 'aggressive-ads' ),
				'house'               => __( 'House advertisement', 'aggressive-ads' ),
				'houseOff'            => _x( 'None', 'no house advertisement', 'aggressive-ads' ),
				'houseOn'             => _x( 'Set', 'a house advertisement is chosen', 'aggressive-ads' ),
				'houseAttachment'     => __( 'House attachment ID', 'aggressive-ads' ),
				'houseAttachmentHelp' => __( 'Shown when no paid creative is live, if the Delivery house-ad policy allows it. Leave empty for none.', 'aggressive-ads' ),
				'houseMissing'        => __( 'With no house advertisement, this placement shows nothing when it is unsold — and nothing at all to visitors without JavaScript, whose slot is removed from the page rather than left as an empty box.', 'aggressive-ads' ),
				'houseUrl'            => __( 'House click URL', 'aggressive-ads' ),
				'houseAlt'            => __( 'House alt text', 'aggressive-ads' ),
				'houseChoose'         => __( 'Choose image', 'aggressive-ads' ),
				'houseReplace'        => __( 'Replace image', 'aggressive-ads' ),
				'houseRemove'         => __( 'Remove image', 'aggressive-ads' ),
				'housePreviewAlt'     => __( 'The house advertisement as it will be served', 'aggressive-ads' ),
				'houseAltRequired'    => __( 'Describe this advertisement. Until you do, screen readers hear only "Advertisement linking to" and the destination site.', 'aggressive-ads' ),
				'houseSameTab'        => __( 'Open in the same tab', 'aggressive-ads' ),
				'houseSameTabHelp'    => __( 'Advertisements open in a new tab so a click does not take the reader off your page. Turn this on when the house advertisement points somewhere on this site, where a new tab is the wrong behaviour.', 'aggressive-ads' ),
				'statusPending'       => __( 'Not saved yet…', 'aggressive-ads' ),
				'statusSaving'        => __( 'Saving…', 'aggressive-ads' ),
				'statusSaved'         => __( 'Saved.', 'aggressive-ads' ),
				'statusError'         => __( 'Not saved.', 'aggressive-ads' ),
				'saveFailed'          => __( 'That placement could not be saved.', 'aggressive-ads' ),
				'retry'               => __( 'Try again', 'aggressive-ads' ),
			),
		);

		Screen_Shell::mount(
			__( 'Placements', 'aggressive-ads' ),
			__( 'The slots a campaign can be bought into, and what each one shows when nothing is sold.', 'aggressive-ads' ),
			'aggr-inventory-root',
			'data-aggr-inventory',
			$payload,
			__( 'The placements screen needs JavaScript enabled.', 'aggressive-ads' ),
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
