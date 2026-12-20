<?php
/**
 * Staff organization suspension screen.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * Delivers suspension controls without exposing the generic organization editor.
 */
final class Organization_Screen implements Service {

	public const MENU_SLUG = 'aggr-organizations';

	/**
	 * Constructor.
	 *
	 * @param Organization_Data $data    Screen read model.
	 * @param Billing_Screen    $billing Whether there is a billing screen to link to.
	 */
	public function __construct(
		private readonly Organization_Data $data,
		private readonly Billing_Screen $billing
	) {
	}

	/**
	 * Attaches the menu and the screen's bundle.
	 *
	 * There are no admin-post handlers any more. State changes go to
	 * REST\Organizations_Controller, which calls the same workflow the handlers
	 * called — one authenticated path to suspension rather than two.
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * The screen's own hook suffix, captured at registration.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Loads the screen's bundle, on this screen only.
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

		$version = Shared_Assets::enqueue_bundle( 'aggr-organizations', 'organizations' );

		if ( '' === $version ) {
			return;
		}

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
			'aggr-organizations',
			AGGR_PLUGIN_URL . 'dist/admin/organizations.css',
			array( 'wp-components', Shared_Assets::DATAVIEWS ),
			$version
		);

		// The build emits organizations-rtl.css beside it; core swaps the file
		// wholesale rather than appending overrides.
		wp_style_add_data( 'aggr-organizations', 'rtl', 'replace' );
	}

	/**
	 * Registers a capability-owned submenu under Advertising.
	 */
	public function register_menu(): void {
		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Organizations', 'aggressive-ads' ),
			__( 'Organizations', 'aggressive-ads' ),
			Capabilities::MANAGE_ORGS,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/** Renders the authorized organization table. */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_ORGS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		$this->render_screen();
	}

	/**
	 * Prints the mount point and the roster it edits.
	 *
	 * @return void
	 */
	private function render_screen(): void {
		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/organizations.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Organizations', 'aggressive-ads' ),
				__( 'The organizations screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'advertisers' )
			);

			return;
		}

		$payload = array(

			/*
			 * The first page only. The bootstrap exists so the table has
			 * something to paint before the first fetch resolves, not so the
			 * browser holds the whole directory.
			 */
			'view'             => $this->data->view(),
			'restPath'         => '/' . Api::NAMESPACE . '/organizations',
			'canManageBilling' => current_user_can( Capabilities::MANAGE_BILLING ),
			'maxNetDays'       => Billing_Terms::MAX_NET_DAYS,
			'campaignsUrl'     => current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ? Review_Screen::queue_url( Review_Data::ALL ) : '',
			'proposalsUrl'     => current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ? Proposal_Screen::url() : '',
			'billingUrl'       => current_user_can( Capabilities::MANAGE_BILLING ) && $this->billing->available() ? Billing_Screen::url() : '',
			'i18n'             => array(
				'billingTerms'    => __( 'Billing terms', 'aggressive-ads' ),
				'termsPrepay'     => __( 'Prepay: an approved campaign waits for payment before it goes live', 'aggressive-ads' ),
				'termsInvoice'    => __( 'Invoice: an approved campaign goes live on its dates and is paid by invoice', 'aggressive-ads' ),
				'netDays'         => __( 'Days to pay an invoice', 'aggressive-ads' ),
				'termsHelp'       => __( 'Applies to campaigns approved from now on. Orders already recorded keep the terms they were sold on.', 'aggressive-ads' ),
				'termsSave'       => __( 'Save terms', 'aggressive-ads' ),
				'termsSaved'      => __( 'Billing terms saved.', 'aggressive-ads' ),
				'empty'           => __( 'No organizations match this search.', 'aggressive-ads' ),
				'stateActive'     => __( 'Active', 'aggressive-ads' ),
				'stateSuspended'  => __( 'Suspended', 'aggressive-ads' ),
				'suspend'         => __( 'Suspend', 'aggressive-ads' ),
				'membersSection'  => __( 'Members', 'aggressive-ads' ),
				'onlyOwner'       => __( 'The owner is the only member. Ownership can only move to another member, so invite someone first.', 'aggressive-ads' ),
				'nobodyYet'       => __( 'Nobody has joined yet. The first person to accept an invitation becomes the owner.', 'aggressive-ads' ),
				/* translators: %s: organization name. */
				'membersOf'       => __( 'Members of %s', 'aggressive-ads' ),
				/* translators: %s: organization name. */
				'termsFor'        => __( 'Billing terms for %s', 'aggressive-ads' ),
				'name'            => __( 'Organization name', 'aggressive-ads' ),
				'rename'          => __( 'Rename', 'aggressive-ads' ),
				'renamed'         => __( 'Organization renamed.', 'aggressive-ads' ),
				'ownerTag'        => __( 'owner', 'aggressive-ads' ),
				'makeOwner'       => __( 'Make owner', 'aggressive-ads' ),
				'ownerChanged'    => __( 'Ownership transferred.', 'aggressive-ads' ),
				'removeMember'    => __( 'Remove', 'aggressive-ads' ),
				'memberRemoved'   => __( 'Member removed.', 'aggressive-ads' ),
				'inviteMember'    => __( 'Invite someone to this organization', 'aggressive-ads' ),
				'inviteHelp'      => __( 'Email address. To move somebody between organizations, remove them here and invite them there — they keep no access in between.', 'aggressive-ads' ),
				'invite'          => __( 'Send invitation', 'aggressive-ads' ),
				'invited'         => __( 'Invitation sent.', 'aggressive-ads' ),
				'reactivate'      => __( 'Reactivate', 'aggressive-ads' ),
				'suspended'       => __( 'Organization suspended.', 'aggressive-ads' ),
				'reactivated'     => __( 'Organization reactivated.', 'aggressive-ads' ),
				/* translators: %s: organization name. */
				'confirmSuspend'  => __( 'Suspend %s? Every campaign it is running stops serving immediately.', 'aggressive-ads' ),
				/* translators: %d: number of members. */
				'memberOne'       => __( '%d member', 'aggressive-ads' ),
				/* translators: %d: number of members. */
				'memberMany'      => __( '%d members', 'aggressive-ads' ),
				/* translators: %d: number of campaigns. */
				'campaignOne'     => __( '%d campaign', 'aggressive-ads' ),
				/* translators: %d: number of campaigns. */
				'campaignMany'    => __( '%d campaigns', 'aggressive-ads' ),
				'saveFailed'      => __( 'That organization could not be updated.', 'aggressive-ads' ),
				'retry'           => __( 'Try again', 'aggressive-ads' ),
				'ownerColumn'     => __( 'Owner', 'aggressive-ads' ),
				'noOwnerYet'      => __( 'No owner yet', 'aggressive-ads' ),
				'campaignsColumn' => __( 'Campaigns', 'aggressive-ads' ),

				/*
				 * Context, because "State" is ambiguous in English and the
				 * ambiguity is not academic. Machine translation rendered this
				 * bare string into German as "Bundesland" — a federal state —
				 * over a column showing Active and Suspended. A human
				 * translator working from a string list has exactly the same
				 * problem, so the fix belongs here rather than in a review.
				 */
				'stateColumn'     => _x( 'State', 'organization status column heading', 'aggressive-ads' ),
				'manageMembers'   => __( 'Manage members', 'aggressive-ads' ),
				'cancel'          => __( 'Cancel', 'aggressive-ads' ),
				'newOrganization' => __( 'New organization', 'aggressive-ads' ),
				'contactEmail'    => __( 'Contact email (optional)', 'aggressive-ads' ),
				'contactHelp'     => __( 'They are emailed an invitation to sign in and see their campaigns. Leave it blank to invite someone later, from Manage members.', 'aggressive-ads' ),
				'create'          => __( 'Create organization', 'aggressive-ads' ),
				'created'         => __( 'Organization created.', 'aggressive-ads' ),
				'createdInvited'  => __( 'Organization created and invitation sent.', 'aggressive-ads' ),
				/* translators: %s: why the invitation was not sent. */
				'notInvited'      => __( 'The organization was created, but the invitation was not sent: %s You can send it again from Manage members.', 'aggressive-ads' ),
				'seeCampaigns'    => __( 'See campaigns', 'aggressive-ads' ),
				'newProposal'     => __( 'New proposal', 'aggressive-ads' ),
				'seeInvoices'     => __( 'See invoices', 'aggressive-ads' ),
				'loadFailed'      => __( 'That list could not be loaded.', 'aggressive-ads' ),
				'searchLabel'     => __( 'Search organizations', 'aggressive-ads' ),
			),
		);

		Screen_Shell::mount(
			__( 'Organizations', 'aggressive-ads' ),
			__( 'Advertiser accounts, who belongs to each one, and whether it may run campaigns.', 'aggressive-ads' ),
			'aggr-organizations-root',
			'data-aggr-organizations',
			$payload,
			__( 'The organizations screen needs JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'advertisers' ),
			actions: true
		);
	}

	/** Screen URL. */
	public static function url(): string {
		return add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) );
	}
}
