<?php
/**
 * The staff Proposals screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Currency;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Notification\Proposal_Mailer;
use Aggressive\Ads\Portal\Proposals_View_Data;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * Every proposal, one proposal's editor, and an accepted one's insertion order.
 *
 * In the sidebar for `aggr_review_campaigns`, at the slug the staff emails
 * link to (`?proposal=ID` opens that proposal). Approving a discount is offered
 * only to `aggr_manage_billing`; every route checks again, so hiding a button
 * is courtesy, not the control.
 */
final class Proposal_Screen implements Service {

	/** Admin page slug: the one Proposal_Mailer's staff links use. */
	public const MENU_SLUG = Proposal_Mailer::STAFF_PAGE;

	/** How long a sent offer stays open unless staff choose otherwise. */
	private const DEFAULT_EXPIRY_DAYS = 14;

	/**
	 * The page hook, once registered.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Wires the screen.
	 *
	 * @param Proposal_Data       $data   The list, organizations and packages.
	 * @param Proposals_View_Data $orders The insertion order, as the portal prints it.
	 */
	public function __construct(
		private readonly Proposal_Data $data,
		private readonly Proposals_View_Data $orders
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
			__( 'Proposals', 'aggressive-ads' ),
			__( 'Proposals', 'aggressive-ads' ),
			Capabilities::REVIEW_CAMPAIGNS,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads the bundle on this screen only.
	 *
	 * The stylesheet also carries the insertion order's print rules, so it is
	 * loaded for that view too; the script is not needed there.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		Shared_Assets::register();

		$version = Shared_Assets::enqueue_bundle( 'aggr-proposals', 'proposals' );

		if ( '' === $version ) {
			return;
		}

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style(
			'aggr-proposals',
			AGGR_PLUGIN_URL . 'dist/admin/proposals.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);
		wp_style_add_data( 'aggr-proposals', 'rtl', 'replace' );
	}

	/** Prints the screen, or an accepted proposal's insertion order. */
	public function render(): void {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view selection; the capability is checked above.
		$order = isset( $_GET['insertion_order'] ) ? absint( wp_unslash( $_GET['insertion_order'] ) ) : 0;

		if ( $order > 0 ) {
			$this->render_order( $order );

			return;
		}

		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/proposals.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Proposals', 'aggressive-ads' ),
				__( 'The proposals screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'campaigns' )
			);

			return;
		}

		Screen_Shell::mount(
			__( 'Proposals', 'aggressive-ads' ),
			__( 'Offers to advertisers: draft the lines, send them, and see what each accepted one became.', 'aggressive-ads' ),
			'aggr-proposals-root',
			'data-aggr-proposals',
			$this->payload(),
			__( 'The proposals screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'campaigns' )
		);
	}

	/** Screen URL. */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
	}

	/**
	 * The screen with its new-proposal form set to one organization.
	 *
	 * @param int $org_id Organization.
	 */
	public static function new_url( int $org_id ): string {
		return add_query_arg( 'organization', $org_id, self::url() );
	}

	/**
	 * The printable insertion order, the same document the advertiser sees.
	 *
	 * Not found for anything that is not an accepted proposal, so the address
	 * says nothing about proposals that were never agreed.
	 *
	 * @param int $id Proposal.
	 */
	private function render_order( int $id ): void {
		$aggr_order = $this->orders->insertion_order( $id );

		if ( null === $aggr_order ) {
			wp_die(
				esc_html__( 'There is no insertion order for that proposal.', 'aggressive-ads' ),
				'',
				array( 'response' => 404 )
			);
		}

		/* translators: %d: proposal number. */
		Screen_Shell::open( sprintf( __( 'Insertion order #%d', 'aggressive-ads' ), $id ), '', Screen_Shell::section( 'campaigns' ) );
		?>
		<p class="aggr-no-print">
			<a href="<?php echo esc_url( add_query_arg( 'proposal', $id, self::url() ) ); ?>">
				<?php
				/* translators: %d: proposal number. */
				echo esc_html( sprintf( __( 'Back to proposal #%d', 'aggressive-ads' ), $id ) );
				?>
			</a>
		</p>
		<p class="description aggr-no-print"><?php esc_html_e( 'Print this page, or save it as a PDF, from your browser’s print menu.', 'aggressive-ads' ); ?></p>
		<?php
		$aggr_order_heading = 'h2';
		require AGGR_PLUGIN_DIR . 'templates/partials/insertion-order.php';
		Screen_Shell::close();
	}

	/**
	 * The first page and everything the bundle needs to draw it.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which proposal to open; the REST read checks access.
		$initial = isset( $_GET['proposal'] ) ? absint( wp_unslash( $_GET['proposal'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which organization the new-proposal form starts on; nothing is written, and creating one checks it again.
		$org  = isset( $_GET['organization'] ) ? absint( wp_unslash( $_GET['organization'] ) ) : 0;
		$view = $this->data->view( '', 1 );

		return array(
			'view'               => is_wp_error( $view ) ? array(
				'rows'    => array(),
				'total'   => 0,
				'page'    => 1,
				'perPage' => Proposal_Data::PER_PAGE,
			) : $view,
			'restPath'           => '/' . Api::NAMESPACE . '/proposals',
			'orderUrl'           => self::url(),
			'organizations'      => $this->data->organizations(),
			'packages'           => $this->data->packages(),
			'canApproveDiscount' => current_user_can( Capabilities::MANAGE_BILLING ),
			'maxLines'           => Proposal_Rules::MAX_LINES,
			'maxNote'            => Proposal_Rules::MAX_NOTE,
			'maxReason'          => Proposal_Rules::MAX_REASON,
			'minExpiry'          => Proposal_Rules::MIN_EXPIRY_DAYS,
			'maxExpiry'          => Proposal_Rules::MAX_EXPIRY_DAYS,
			'defaultExpiry'      => self::DEFAULT_EXPIRY_DAYS,
			'currencyExponents'  => Currency::exponents( array_keys( Currency_Options::names() ) ),
			'initialId'          => $initial,
			'initialOrg'         => $org,
			'i18n'               => $this->strings(),
		);
	}

	/**
	 * Every string the bundle shows. `wp i18n make-pot` does not read .tsx.
	 *
	 * @return array<string, string>
	 */
	private function strings(): array {
		return array(
			// List.
			'organization'        => __( 'Organization', 'aggressive-ads' ),
			'numberColumn'        => _x( 'Proposal', 'proposals list column heading', 'aggressive-ads' ),
			/* translators: 1: proposal number, 2: version number. */
			'numberValue'         => __( '#%1$d, version %2$d', 'aggressive-ads' ),
			'total'               => __( 'Total', 'aggressive-ads' ),
			'owner'               => __( 'Owner', 'aggressive-ads' ),
			'unowned'             => __( 'No owner', 'aggressive-ads' ),
			'updated'             => __( 'Updated', 'aggressive-ads' ),
			'openUntil'           => __( 'Open until', 'aggressive-ads' ),
			'searchLabel'         => __( 'Search by organization or proposal number', 'aggressive-ads' ),
			'noMatch'             => __( 'No proposal matches.', 'aggressive-ads' ),
			// Context: "State" alone was once machine-translated as a federal state.
			'stateColumn'         => _x( 'State', 'proposal status column heading', 'aggressive-ads' ),
			'stateRequested'      => __( 'Quote requested', 'aggressive-ads' ),
			'stateDraft'          => _x( 'Draft', 'proposal state', 'aggressive-ads' ),
			'stateSent'           => _x( 'Sent', 'proposal state', 'aggressive-ads' ),
			'stateChanges'        => __( 'Changes requested', 'aggressive-ads' ),
			'stateAccepted'       => _x( 'Accepted', 'proposal state', 'aggressive-ads' ),
			'stateDeclined'       => _x( 'Declined', 'proposal state', 'aggressive-ads' ),
			'stateExpired'        => _x( 'Expired', 'proposal state', 'aggressive-ads' ),
			'stateWithdrawn'      => _x( 'Withdrawn', 'proposal state', 'aggressive-ads' ),
			'open'                => __( 'Open', 'aggressive-ads' ),
			'empty'               => __( 'No proposals yet. Start one for an organization above, or wait for an advertiser to ask for a quote.', 'aggressive-ads' ),
			'loadFailed'          => __( 'The proposal could not be loaded.', 'aggressive-ads' ),
			// New.
			'newHeading'          => __( 'New proposal', 'aggressive-ads' ),
			'chooseOrganization'  => __( 'Choose an organization', 'aggressive-ads' ),
			'create'              => __( 'Start proposal', 'aggressive-ads' ),
			// Editor.
			'back'                => __( '← All proposals', 'aggressive-ads' ),
			/* translators: 1: proposal number, 2: organization name. */
			'detailHeading'       => __( 'Proposal #%1$d for %2$s', 'aggressive-ads' ),
			/* translators: %d: version number. */
			'versionLabel'        => __( 'Version %d', 'aggressive-ads' ),
			'insertionOrder'      => __( 'Insertion order', 'aggressive-ads' ),
			'askedFor'            => __( 'The advertiser asked for:', 'aggressive-ads' ),
			'revisingSent'        => __( 'This offer has been sent. Saving a change makes a new version, which has to be sent again; the advertiser keeps seeing the sent one until then.', 'aggressive-ads' ),
			/* translators: %d: line number. */
			'lineLegend'          => __( 'Line %d', 'aggressive-ads' ),
			'package'             => __( 'Package', 'aggressive-ads' ),
			'choosePackage'       => __( 'Choose a package', 'aggressive-ads' ),
			'startDate'           => __( 'Starts', 'aggressive-ads' ),
			'endDate'             => __( 'Ends', 'aggressive-ads' ),
			/* translators: %d: number of days. */
			'runsDays'            => __( 'Runs %d days', 'aggressive-ads' ),
			/* translators: %s: currency code. */
			'price'               => __( 'Price (%s)', 'aggressive-ads' ),
			/* translators: %s: an amount with its currency. */
			'listPrice'           => __( 'List price %s', 'aggressive-ads' ),
			'goal'                => __( 'Goal', 'aggressive-ads' ),
			'goalPackage'         => __( 'As the package runs', 'aggressive-ads' ),
			'goalImpressions'     => __( 'impressions', 'aggressive-ads' ),
			'goalClicks'          => __( 'clicks', 'aggressive-ads' ),
			'goalAmount'          => __( 'Goal amount', 'aggressive-ads' ),
			'belowList'           => __( 'Below list price', 'aggressive-ads' ),
			'lineIncomplete'      => __( 'Choose a package and a start date, and enter a price.', 'aggressive-ads' ),
			'removeLine'          => __( 'Remove line', 'aggressive-ads' ),
			'addLine'             => __( 'Add line', 'aggressive-ads' ),
			/* translators: %s: an amount with its currency. */
			'totalSoFar'          => __( 'Total %s', 'aggressive-ads' ),
			'leaveConfirm'        => __( 'Leave without saving? Your changes to this proposal will be lost.', 'aggressive-ads' ),
			'noteLabel'           => __( 'Note to the advertiser', 'aggressive-ads' ),
			'noteHelp'            => __( 'Shown with the offer. Optional.', 'aggressive-ads' ),
			'save'                => __( 'Save', 'aggressive-ads' ),
			'saved'               => __( 'Saved.', 'aggressive-ads' ),
			// Sent and accepted lines.
			'runs'                => __( 'Runs', 'aggressive-ads' ),
			'agreedPrice'         => __( 'Price', 'aggressive-ads' ),
			'campaign'            => __( 'Campaign', 'aggressive-ads' ),
			'openCampaign'        => __( 'Open campaign', 'aggressive-ads' ),
			'campaignGone'        => __( 'Campaign deleted', 'aggressive-ads' ),
			'notConverted'        => __( 'No campaign yet', 'aggressive-ads' ),
			/* translators: %s: an error code. */
			'notConvertedBecause' => __( 'No campaign yet (%s)', 'aggressive-ads' ),
			'retryIntro'          => __( 'Some accepted lines have no campaign yet. The hourly job tries again; you can also try now.', 'aggressive-ads' ),
			'retry'               => __( 'Retry conversion', 'aggressive-ads' ),
			'retried'             => __( 'Tried again. Any line still without a campaign shows why.', 'aggressive-ads' ),
			// Discount.
			'discountHeading'     => __( 'Discount approval', 'aggressive-ads' ),
			'discountNeeded'      => __( 'A line is priced below its package’s list price. Someone who manages billing has to approve it before it can be sent.', 'aggressive-ads' ),
			/* translators: %s: the reason given. */
			'discountApproved'    => __( 'Approved: %s', 'aggressive-ads' ),
			'discountReason'      => __( 'Reason for the discount', 'aggressive-ads' ),
			'approveDiscount'     => __( 'Approve discount', 'aggressive-ads' ),
			'discountDone'        => __( 'Discount approved.', 'aggressive-ads' ),
			// Send and withdraw.
			'sendHeading'         => __( 'Send to the advertiser', 'aggressive-ads' ),
			'approveFirst'        => __( 'The discount needs approval before this can be sent.', 'aggressive-ads' ),
			'saveForApproval'     => __( 'A line is below its list price. Save first; the discount is then approved here before this can be sent.', 'aggressive-ads' ),
			'lapsed'              => __( 'This offer ran out before it was accepted. Sending it again gives the advertiser the same terms with a new closing date.', 'aggressive-ads' ),
			'expiryLabel'         => __( 'Open for (days)', 'aggressive-ads' ),
			'send'                => __( 'Send offer', 'aggressive-ads' ),
			'saveAndSend'         => __( 'Save and send offer', 'aggressive-ads' ),
			'sendAgain'           => __( 'Send again', 'aggressive-ads' ),
			'sent'                => __( 'Sent. The advertiser has been emailed.', 'aggressive-ads' ),
			'withdraw'            => __( 'Withdraw', 'aggressive-ads' ),
			'withdrawConfirm'     => __( 'Withdraw this proposal? The advertiser can no longer accept it.', 'aggressive-ads' ),
			'withdrawn'           => __( 'Withdrawn.', 'aggressive-ads' ),
		);
	}
}
