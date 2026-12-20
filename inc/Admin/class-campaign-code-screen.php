<?php
/**
 * Advertising → Codes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * Codes: make one, see how often it was used, end it.
 */
final class Campaign_Code_Screen implements Service {

	/** Admin page slug. */
	public const MENU_SLUG = 'aggr-codes';

	/**
	 * The page hook, once registered.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Wires the screen.
	 *
	 * @param Campaign_Code_Data $data The rows.
	 */
	public function __construct( private readonly Campaign_Code_Data $data ) {
	}

	/** Hooks the menu and assets. */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/** Adds the submenu. */
	public function register_menu(): void {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return;
		}

		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			self::title(),
			self::title(),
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

		$version = Shared_Assets::enqueue_bundle( 'aggr-codes', 'codes' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'aggr-codes',
			AGGR_PLUGIN_URL . 'dist/admin/codes.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);
		wp_style_add_data( 'aggr-codes', 'rtl', 'replace' );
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

		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/codes.asset.php' ) ) {
			Screen_Shell::unbuilt(
				self::title(),
				__( 'The codes screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'advertisers' )
			);

			return;
		}

		Screen_Shell::mount(
			self::title(),
			__( 'Codes an advertiser can enter before submitting a campaign: to pay less for its package, or because they already paid you directly.', 'aggressive-ads' ),
			'aggr-codes-root',
			'data-aggr-codes',
			$this->payload(),
			__( 'The codes screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'advertisers' ),
			actions: true
		);
	}

	/** The screen's name, which a translator meets out of any sentence. */
	private static function title(): string {
		return _x( 'Codes', 'discount codes admin screen', 'aggressive-ads' );
	}

	/**
	 * The first page and everything the bundle needs to draw it.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		$view   = $this->data->view( 1 );
		$priced = array_values( array_unique( array_filter( array_column( $this->data->packages(), 'currency' ) ) ) );

		return array(
			// The bundle reads the list again on load, and shows the failure.
			'view'              => is_wp_error( $view ) ? array(
				'rows'    => array(),
				'total'   => 0,
				'page'    => 1,
				'perPage' => Campaign_Code_Data::PER_PAGE,
			) : $view,
			'restPath'          => '/' . Api::NAMESPACE . '/codes',
			'packages'          => $this->data->packages(),
			'organizations'     => $this->data->organizations(),
			'today'             => wp_date( 'Y-m-d' ),
			// Only currencies packages are priced in: an amount off in any other covers nothing.
			'currencies'        => $priced,
			'currencyExponents' => Currency::exponents( $priced ),
			'maxNote'           => Campaign_Code_Rules::MAX_NOTE,
			'maxCode'           => Campaign_Code_Rules::MAX_LENGTH,
			'maxReference'      => Campaign_Code_Rules::MAX_REFERENCE,
			'i18n'              => array(
				'codeColumn'        => __( 'Code', 'aggressive-ads' ),
				'discountColumn'    => _x( 'Worth', 'codes column: 20% off, or an amount already paid', 'aggressive-ads' ),
				'coversColumn'      => _x( 'Covers', 'codes column: the packages a code works on', 'aggressive-ads' ),
				'usesColumn'        => _x( 'Used', 'codes column: how many campaigns used it', 'aggressive-ads' ),
				'datesColumn'       => __( 'Dates', 'aggressive-ads' ),
				'standingColumn'    => __( 'Status', 'aggressive-ads' ),
				'standingActive'    => _x( 'Active', 'discount code', 'aggressive-ads' ),
				'standingScheduled' => _x( 'Not started', 'discount code', 'aggressive-ads' ),
				'standingExpired'   => _x( 'Expired', 'discount code', 'aggressive-ads' ),
				'standingUsedUp'    => _x( 'Used up', 'discount code', 'aggressive-ads' ),
				'standingEnded'     => _x( 'Ended', 'discount code', 'aggressive-ads' ),
				'add'               => __( 'Add discount code', 'aggressive-ads' ),
				'addTitle'          => __( 'Add a discount code', 'aggressive-ads' ),
				'codeLabel'         => __( 'Code', 'aggressive-ads' ),
				'codeHelp'          => __( '4 to 40 letters, numbers and hyphens. Advertisers can type it in any case.', 'aggressive-ads' ),
				'suggest'           => __( 'Suggest one', 'aggressive-ads' ),
				'more'              => __( 'More options', 'aggressive-ads' ),
				'moreHelp'          => __( 'Unless you change these, the code starts now and works on every package, once for each advertiser.', 'aggressive-ads' ),
				'again'             => __( 'Make another like this', 'aggressive-ads' ),
				'copyCode'          => __( 'Copy code', 'aggressive-ads' ),
				/* translators: %s: a discount code. */
				'codeCopied'        => __( '%s copied.', 'aggressive-ads' ),
				/* translators: %s: a discount code. */
				'codeNotCopied'     => __( 'Your browser would not copy it. Select the code and copy it yourself: %s', 'aggressive-ads' ),
				'searchLabel'       => __( 'Search by code, note, payment or organization', 'aggressive-ads' ),
				'noMatch'           => __( 'No codes match.', 'aggressive-ads' ),
				'kindLabel'         => __( 'Discount', 'aggressive-ads' ),
				'kindPercent'       => __( 'Percentage', 'aggressive-ads' ),
				'kindAmount'        => __( 'Fixed amount', 'aggressive-ads' ),
				'percentLabel'      => __( 'Percentage off', 'aggressive-ads' ),
				'percentHelp'       => __( 'From 1 to 99. A code cannot make a campaign free.', 'aggressive-ads' ),
				'amountLabel'       => __( 'Amount off', 'aggressive-ads' ),
				'amountHelp'        => __( 'Covers only packages priced above this, in the same currency.', 'aggressive-ads' ),
				'currencyLabel'     => __( 'Currency', 'aggressive-ads' ),
				'startLabel'        => __( 'First day', 'aggressive-ads' ),
				'startHelp'         => __( 'Leave empty to start now.', 'aggressive-ads' ),
				'endLabel'          => __( 'Last day', 'aggressive-ads' ),
				'maxUsesLabel'      => __( 'Campaigns in total', 'aggressive-ads' ),
				'maxPerOrgLabel'    => __( 'Campaigns per advertiser', 'aggressive-ads' ),
				'limitHelp'         => __( '0 for no limit.', 'aggressive-ads' ),
				'firstOnlyLabel'    => __( 'Only for an advertiser’s first campaign', 'aggressive-ads' ),
				'packagesLabel'     => __( 'Packages it covers', 'aggressive-ads' ),
				'packagesHelp'      => __( 'Select none to cover every package.', 'aggressive-ads' ),
				'noteLabel'         => __( 'Note', 'aggressive-ads' ),
				'noteHelp'          => __( 'For staff. Advertisers do not see it.', 'aggressive-ads' ),
				'save'              => __( 'Add code', 'aggressive-ads' ),
				'saveDone'          => __( 'Code added. Advertisers can use it from its first day.', 'aggressive-ads' ),
				'prepaidDone'       => __( 'Prepaid code added.', 'aggressive-ads' ),
				'end'               => _x( 'End', 'stop a discount code working', 'aggressive-ads' ),
				'endIntro'          => __( 'Nobody can enter this code again, and drafts that have it cannot be submitted until it is removed. Campaigns already submitted keep their price. An ended code cannot be restarted.', 'aggressive-ads' ),
				'endConfirm'        => __( 'End code', 'aggressive-ads' ),
				'endDone'           => __( 'Code ended.', 'aggressive-ads' ),
				'addPaid'           => __( 'Add prepaid code', 'aggressive-ads' ),
				'addPaidTitle'      => __( 'Add a prepaid code', 'aggressive-ads' ),
				'addPaidIntro'      => __( 'For an advertiser who has already paid you directly. Their campaign is not invoiced and does not wait for payment.', 'aggressive-ads' ),
				'packageLabel'      => __( 'Package', 'aggressive-ads' ),
				'packageChoose'     => __( 'Choose a package', 'aggressive-ads' ),
				'paidAmountLabel'   => __( 'Amount paid', 'aggressive-ads' ),
				'paidAmountHelp'    => __( 'The full amount you received. The campaign is sold for this, whatever the package costs.', 'aggressive-ads' ),
				'orgLabel'          => __( 'Organization', 'aggressive-ads' ),
				'orgAnyone'         => __( 'Anyone with the code', 'aggressive-ads' ),
				'orgHelp'           => __( 'If they have an account, choose it so that nobody else can use the code.', 'aggressive-ads' ),
				'paymentRefLabel'   => __( 'How it was paid', 'aggressive-ads' ),
				'paymentRefHelp'    => __( 'Such as “Check 1042” or a transfer reference. Only staff who manage billing see it.', 'aggressive-ads' ),
				'paidOnLabel'       => __( 'Day it was paid', 'aggressive-ads' ),
				'lastDayHelp'       => __( 'Codes are used once. After this day, make another if they still have not used it.', 'aggressive-ads' ),
				'secretTitle'       => __( 'Give this code to the advertiser', 'aggressive-ads' ),
				'secretIntro'       => __( 'Copy it now: it is not shown again. Anyone who has it can use it, so send it only to the advertiser who paid. They enter it under “Have a code?” before submitting the campaign.', 'aggressive-ads' ),
				'copy'              => _x( 'Copy', 'copy a code to the clipboard', 'aggressive-ads' ),
				'copied'            => _x( 'Copied', 'a code was copied to the clipboard', 'aggressive-ads' ),
				'secretDone'        => _x( 'Done', 'close the window showing a new code', 'aggressive-ads' ),
				'openCampaign'      => __( 'Open campaign', 'aggressive-ads' ),
				'endPaidIntro'      => __( 'The advertiser who paid can no longer use this code, and a draft that has it cannot be submitted until it is removed. A campaign already submitted stays paid. An ended code cannot be restarted.', 'aggressive-ads' ),
				'cancel'            => __( 'Cancel', 'aggressive-ads' ),
				'loadFailed'        => __( 'The codes could not be loaded.', 'aggressive-ads' ),
				'saveFailed'        => __( 'That could not be done.', 'aggressive-ads' ),
				'empty'             => __( 'No codes yet. Add one and give it to the advertisers it is for.', 'aggressive-ads' ),
			),
		);
	}
}
