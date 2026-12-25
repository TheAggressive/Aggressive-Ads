<?php
/**
 * Advertising → Opportunities.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * What staff could follow up, why, and where to do it (#284).
 *
 * The screen acts on nothing itself: each row links to the screen that owns
 * the work, and the one change made here is setting a row aside.
 */
final class Sales_Opportunity_Screen implements Service {

	/** Admin page slug. */
	public const MENU_SLUG = 'aggr-opportunities';

	/**
	 * The page hook, once registered.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Wires the screen.
	 *
	 * @param Sales_Opportunity_Data $data The rows.
	 */
	public function __construct( private readonly Sales_Opportunity_Data $data ) {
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
			self::title(),
			self::title(),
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

		$version = Shared_Assets::enqueue_bundle( 'aggr-opportunities', 'opportunities' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'aggr-opportunities',
			AGGR_PLUGIN_URL . 'dist/admin/opportunities.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);
		wp_style_add_data( 'aggr-opportunities', 'rtl', 'replace' );
	}

	/** The screen's address. */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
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

		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/opportunities.asset.php' ) ) {
			Screen_Shell::unbuilt(
				self::title(),
				__( 'The opportunities screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'campaigns' )
			);

			return;
		}

		Screen_Shell::mount(
			self::title(),
			__( 'Campaigns and advertisers worth following up, with the facts behind each. Nothing here is sent, renewed or charged for you.', 'aggressive-ads' ),
			'aggr-opportunities-root',
			'data-aggr-opportunities',
			$this->payload(),
			__( 'The opportunities screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'campaigns' )
		);
	}

	/** The screen's name, which a translator meets out of any sentence. */
	private static function title(): string {
		return _x( 'Opportunities', 'sales follow-ups admin screen', 'aggressive-ads' );
	}

	/**
	 * The first page and everything the bundle needs to draw it.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$view = $this->data->view( '', 1 );

		return array(
			// The bundle reads the list again on load, and shows the failure.
			'view'      => is_wp_error( $view ) ? array(
				'rows'    => array(),
				'total'   => 0,
				'page'    => 1,
				'perPage' => Sales_Opportunity_Data::PER_PAGE,
			) : $view,
			'restPath'  => '/' . Api::NAMESPACE . '/sales/opportunities',
			'reasonMax' => Sales_Opportunity_Rules::MAX_REASON,
			'i18n'      => array(
				'campaignColumn'     => __( 'Campaign', 'aggressive-ads' ),
				'orgColumn'          => __( 'Organization', 'aggressive-ads' ),
				'kindColumn'         => _x( 'Follow up', 'opportunities column: what kind of follow-up this is', 'aggressive-ads' ),
				'whyColumn'          => _x( 'Why', 'opportunities column: the facts behind a suggestion', 'aggressive-ads' ),
				'kindUnderDelivered' => __( 'Under-delivered', 'aggressive-ads' ),
				'kindBehindPace'     => __( 'Behind pace', 'aggressive-ads' ),
				'kindEndingSoon'     => _x( 'Ending soon', 'a campaign worth renewing', 'aggressive-ads' ),
				'kindClickRateFell'  => _x( 'Fewer clicks', 'an ad whose click rate fell', 'aggressive-ads' ),
				'kindLargerPackage'  => _x( 'Larger package', 'an advertiser who could be offered more', 'aggressive-ads' ),
				'kindLapsed'         => _x( 'Not rebooked', 'an advertiser with nothing booked since their last campaign', 'aggressive-ads' ),
				'dismiss'            => _x( 'Dismiss', 'set a suggestion aside', 'aggressive-ads' ),
				'dismissIntro'       => __( 'Hides this suggestion for all staff until the facts behind it change. It decides nothing about the campaign, and the advertiser is not told.', 'aggressive-ads' ),
				'dismissConfirm'     => __( 'Dismiss suggestion', 'aggressive-ads' ),
				'dismissDone'        => __( 'Suggestion dismissed.', 'aggressive-ads' ),
				'reasonLabel'        => __( 'Reason', 'aggressive-ads' ),
				'reasonHelp'         => __( 'Kept in the audit log. The advertiser does not see it.', 'aggressive-ads' ),
				'cancel'             => __( 'Cancel', 'aggressive-ads' ),
				'loadFailed'         => __( 'The list could not be loaded.', 'aggressive-ads' ),
				'saveFailed'         => __( 'That could not be done.', 'aggressive-ads' ),
				'empty'              => __( 'Nothing to follow up. Campaigns ending soon, under-delivery, ads losing clicks and advertisers to contact again appear here.', 'aggressive-ads' ),
			),
		);
	}
}
