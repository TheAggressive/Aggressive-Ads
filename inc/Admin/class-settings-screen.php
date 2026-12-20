<?php
/**
 * Staff settings: modules and brand.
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
use Aggressive\Ads\Workflow\Reviewer_Access;
use Aggressive\Ads\Workflow\Stripe_Connection;

/**
 * The first surface that uses aggr_manage_settings.
 */
final class Settings_Screen implements Service {

	public const MENU_SLUG = 'aggr-settings';

	/**
	 * Constructor.
	 *
	 * @param Settings                               $settings Settings document.
	 * @param Reviewer_Access                        $access   Per-user review access.
	 * @param Stripe_Connection                      $stripe   What may be said about the Stripe keys.
	 * @param \Aggressive\Ads\Install\Billing_Health $health Billing's state for an operator.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Reviewer_Access $access,
		private readonly Stripe_Connection $stripe,
		private readonly \Aggressive\Ads\Install\Billing_Health $health
	) {
	}

	/**
	 * Attaches the menu.
	 *
	 * There is no admin-post handler any more. Every write this screen makes —
	 * the settings document and the review roster alike — goes to
	 * REST\Settings_Controller, so there is one authenticated path to each
	 * rather than two that have to be kept in agreement.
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
	 * The audit retention spans, labelled.
	 *
	 * Built here rather than in the schema because the schema is Domain code
	 * and may not call WordPress, translation included. The values are the
	 * schema's; only the words are added.
	 *
	 * @return array<int, array{value: int, label: string}>
	 */
	private static function audit_retention_choices(): array {
		$labels = array(
			0    => __( 'Keep forever', 'aggressive-ads' ),
			365  => __( '1 year', 'aggressive-ads' ),
			730  => __( '2 years', 'aggressive-ads' ),
			1095 => __( '3 years', 'aggressive-ads' ),
			2555 => __( '7 years', 'aggressive-ads' ),
		);

		$choices = array();

		foreach ( Settings_Schema::AUDIT_RETENTION_CHOICES as $days ) {
			$choices[] = array(
				'value' => $days,
				/* translators: %d: number of days. */
				'label' => $labels[ $days ] ?? sprintf( __( '%d days', 'aggressive-ads' ), $days ),
			);
		}

		return $choices;
	}

	/**
	 * Registers Settings under the Advertising parent.
	 */
	public function register_menu(): void {
		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Settings', 'aggressive-ads' ),
			__( 'Settings', 'aggressive-ads' ),
			Capabilities::MANAGE_SETTINGS,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads the screen's bundle, on this screen only.
	 *
	 * Enqueuing belongs here rather than inside the render callback. A callback
	 * runs after the document head has already been sent, so a stylesheet asked
	 * for there only survives because core prints late styles in the footer —
	 * which works, and flashes an unstyled screen while it does. This hook is
	 * also the thing an integration test can see; enqueuing during render is
	 * invisible to `has_action`, which is how the regression that prompted this
	 * comment went unnoticed.
	 *
	 * @param string $hook_suffix Current admin screen.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		$version = Shared_Assets::enqueue_bundle( 'aggr-settings', 'settings' );

		if ( '' === $version ) {
			return;
		}

		// The logo's button opens the media library, whose scripts only this
		// call loads. The library refuses anybody who may not upload, so
		// neither it nor the button is offered to them.
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}

		// The component library brings its own stylesheet, and it is registered
		// by core rather than shipped here.
		wp_enqueue_style( 'wp-components' );

		/*
		 * The screen's own layout: each section's explanation beside its
		 * controls, and the portal preview. `wp-components` first so these
		 * rules land after core's.
		 */
		wp_enqueue_style(
			'aggr-settings',
			AGGR_PLUGIN_URL . 'dist/admin/settings.css',
			array( 'wp-components' ),
			$version
		);
		wp_style_add_data( 'aggr-settings', 'rtl', 'replace' );
	}

	/**
	 * Renders modules and brand.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		$this->render_screen( $this->settings->get() );
	}

	/**
	 * Prints the React mount point and hands it the current document.
	 *
	 * Data travels in a data attribute rather than through wp_localize_script:
	 * it is a small, screen-specific payload, and an attribute keeps it beside
	 * the element that consumes it instead of on a global.
	 *
	 * @param array<string, mixed> $settings Settings document.
	 * @return void
	 */
	private function render_screen( array $settings ): void {
		$asset = AGGR_PLUGIN_DIR . 'dist/admin/settings.asset.php';

		/*
		 * A missing build is the one failure that would render a blank page with
		 * no explanation, and it is the likeliest one: `dist/` is not committed,
		 * so a checkout without `pnpm build` has no screen at all. Saying so
		 * beats an empty wrap the reader has to diagnose from the console.
		 */
		if ( ! is_file( $asset ) ) {
			Screen_Shell::unbuilt(
				__( 'Advertising settings', 'aggressive-ads' ),
				__( 'The settings screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'setup' )
			);

			return;
		}

		$toggle = static function ( string $key, string $label, bool $on, string $help = '' ): array {
			return array(
				'key'     => $key,
				'label'   => $label,
				'help'    => $help,
				'enabled' => $on,
			);
		};

		$payload = array(
			'modules'   => array(
				$toggle( Settings_Schema::MODULE_PUBLIC_SIGNUP, __( 'Public signup', 'aggressive-ads' ), ! empty( $settings['modules'][ Settings_Schema::MODULE_PUBLIC_SIGNUP ] ), __( 'WordPress “Anyone can register” must also be on.', 'aggressive-ads' ) ),

				/*
				 * Not a module toggle. Billing decides whether approved
				 * campaigns wait for payment, so it has its own section and
				 * route (`billing` below), and Settings::save() keeps it as
				 * stored rather than letting this autosaved list turn it off.
				 */
				$toggle( Settings_Schema::MODULE_REPORTING, __( 'Reporting', 'aggressive-ads' ), ! empty( $settings['modules'][ Settings_Schema::MODULE_REPORTING ] ), __( 'Native fill is always recording; this switch only shows the numbers.', 'aggressive-ads' ) ),
			),
			'liveEdits' => array(
				$toggle( Settings_Schema::EDIT_TITLE, __( 'Campaign name', 'aggressive-ads' ), ! empty( $settings['live_edits'][ Settings_Schema::EDIT_TITLE ] ) ),
				$toggle( Settings_Schema::EDIT_NOTES, __( 'Advertiser notes', 'aggressive-ads' ), ! empty( $settings['live_edits'][ Settings_Schema::EDIT_NOTES ] ) ),
				$toggle( Settings_Schema::EDIT_SCHEDULE, __( 'Start and end dates', 'aggressive-ads' ), ! empty( $settings['live_edits'][ Settings_Schema::EDIT_SCHEDULE ] ), __( 'A start date that has already passed cannot be moved.', 'aggressive-ads' ) ),
				$toggle( Settings_Schema::EDIT_DESTINATION, __( 'Destination URL', 'aggressive-ads' ), ! empty( $settings['live_edits'][ Settings_Schema::EDIT_DESTINATION ] ), __( 'Repoints the click without replacing the artwork, including an agency click tracker in front of the landing page.', 'aggressive-ads' ) ),
				$toggle( Settings_Schema::EDIT_PACKAGE, __( 'Package (structural)', 'aggressive-ads' ), ! empty( $settings['live_edits'][ Settings_Schema::EDIT_PACKAGE ] ), __( 'Advertisers move to another package on sale, upgrading or downgrading; its placements and ad sizes come with it. The campaign keeps running on its current package until the change is approved, and both prices are recorded for billing.', 'aggressive-ads' ) ),
			),
			'brand'     => array(
				'productName'  => (string) $settings['brand']['product_name'],
				'tagline'      => (string) $settings['brand']['tagline'],
				'supportEmail' => (string) ( $settings['brand']['support_email'] ?? '' ),
				'logoUrl'      => (string) $settings['brand']['logo_url'],
				'colours'      => array(
					array(
						'key'   => 'accent',
						'label' => __( 'Accent (selection, focus and highlights)', 'aggressive-ads' ),
						'value' => (string) $settings['brand']['accent'],
					),
					array(
						'key'   => 'accent_strong',
						'label' => __( 'Accent for links and accented text', 'aggressive-ads' ),
						'value' => (string) $settings['brand']['accent_strong'],
					),
					array(
						'key'   => 'canvas',
						'label' => __( 'Canvas', 'aggressive-ads' ),
						'value' => (string) $settings['brand']['canvas'],
					),
					array(
						'key'   => 'surface',
						'label' => __( 'Surface', 'aggressive-ads' ),
						'value' => (string) $settings['brand']['surface'],
					),
					array(
						'key'   => 'text',
						'label' => __( 'Text', 'aggressive-ads' ),
						'value' => (string) $settings['brand']['text'],
					),
				),
			),
			'delivery'  => array(
				'fillTtl'       => (int) $settings['delivery']['fill_ttl'],
				'shortfallPct'  => (int) $settings['delivery']['shortfall_threshold_pct'],
				'clickRateMin'  => (int) $settings['delivery']['click_rate_min_impressions'],
				'clickRateFall' => (int) $settings['delivery']['click_rate_fall_pct'],
				'housePolicy'   => (string) $settings['delivery']['house_policy'],
				'houseOptions'  => array(
					array(
						'value' => Settings_Schema::HOUSE_WHEN_EMPTY,
						'label' => __( 'When no paid creative is live', 'aggressive-ads' ),
					),
					array(
						'value' => Settings_Schema::HOUSE_NEVER,
						'label' => __( 'Never', 'aggressive-ads' ),
					),
				),
			),
			'tracking'  => array( 'retentionDays' => (int) $settings['tracking']['retention_days'] ),
			'creative'  => array( 'retentionDays' => (int) $settings['creative']['retention_days'] ),
			'audit'     => array(
				'retentionDays' => (int) $settings['audit']['retention_days'],
				'choices'       => self::audit_retention_choices(),
			),
			'canUpload' => current_user_can( 'upload_files' ),
			'roster'    => $this->access->roster(),

			/*
			 * Null for anyone who cannot switch billing, so the section is
			 * not drawn for them; the route refuses them either way.
			 */
			'billing'   => current_user_can( Capabilities::MANAGE_BILLING )
				? array(
					'enabled' => $this->settings->module_enabled( Settings_Schema::MODULE_BILLING ),
					'stripe'  => $this->stripe->status(),
					'health'  => $this->health->summary(),
				)
				: null,

			/*
			 * Strings hydrated from PHP rather than translated in JavaScript.
			 *
			 * `wp i18n make-pot` does not parse .tsx, so __() calls in the
			 * component compile and run correctly while producing no catalog
			 * entries at all — the code looks right and a translator never sees
			 * the string. Hydrating server-side is the same convention the
			 * portal's Interactivity stores already use, for a different reason
			 * but with the same result: every user-visible string is extracted
			 * from PHP, where the tooling can see it. See docs/i18n.md.
			 */

			/*
			 * The screen saves as it is changed, which a form POST cannot do
			 * without reloading the page, so writes go to a REST route instead.
			 *
			 * That route is deliberately thin. It shapes the body with
			 * Settings_Input and calls Settings::save(), which is the same pair
			 * of calls handle_save() makes — so the WCAG contrast gate in
			 * Settings_Schema::validate() is reached identically either way, and
			 * there is no second implementation of it to keep in step.
			 *
			 * apiFetch signs the request with core's REST nonce; there is no
			 * plugin nonce here because there is no plugin-owned handshake.
			 */
			'restPath'  => '/' . Api::NAMESPACE . '/settings',
			'i18n'      => array(
				'add'                        => __( 'Give access', 'aggressive-ads' ),
				'addReviewer'                => __( 'Give someone review access', 'aggressive-ads' ),
				'addReviewerHint'            => __( 'Username or email address. Advertiser accounts cannot be given review access — reviewing means reading every organization’s unpublished work.', 'aggressive-ads' ),
				'remove'                     => __( 'Remove', 'aggressive-ads' ),
				'statusPending'              => __( 'Not saved yet…', 'aggressive-ads' ),
				'statusSaving'               => __( 'Saving…', 'aggressive-ads' ),
				'statusSaved'                => __( 'Saved.', 'aggressive-ads' ),
				'statusError'                => __( 'Not saved.', 'aggressive-ads' ),
				'saveFailed'                 => __( 'Those settings could not be saved.', 'aggressive-ads' ),
				'retry'                      => __( 'Try again', 'aggressive-ads' ),
				'modules'                    => __( 'Modules', 'aggressive-ads' ),
				'modulesHelp'                => __( 'Off means the route, menu, or field is not registered.', 'aggressive-ads' ),
				'liveEdits'                  => __( 'Changes to running campaigns', 'aggressive-ads' ),
				'liveEditsHelp'              => __( 'What an advertiser may ask to change on a campaign that is already scheduled, live or paused. Every change still waits for staff approval.', 'aggressive-ads' ),
				'brand'                      => __( 'Brand', 'aggressive-ads' ),
				'brandHelp'                  => __( 'Advertiser-facing name and colours. The code prefix never changes.', 'aggressive-ads' ),
				'productName'                => __( 'Product name', 'aggressive-ads' ),
				'tagline'                    => __( 'Tagline', 'aggressive-ads' ),
				'taglineHelp'                => __( 'Shown under the name on the portal rail and sign-in screens.', 'aggressive-ads' ),
				'supportEmail'               => __( 'Support email', 'aggressive-ads' ),
				'supportHelp'                => __( 'Shown to advertisers on the Help screen. Empty uses the site administration email.', 'aggressive-ads' ),
				'logoUrl'                    => __( 'Logo URL', 'aggressive-ads' ),
				'logoUrlHelp'                => __( 'Shown in place of the product name. Leave it empty to show the name.', 'aggressive-ads' ),
				'logoChoose'                 => __( 'Choose from the Media Library', 'aggressive-ads' ),
				'logoRemove'                 => __( 'Remove logo', 'aggressive-ads' ),
				'logoPreview'                => __( 'The logo advertisers see', 'aggressive-ads' ),
				'sections'                   => __( 'Settings sections', 'aggressive-ads' ),
				'delivery'                   => __( 'Delivery and tracking', 'aggressive-ads' ),
				'deliveryHelp'               => __( 'Native fill cache and house-ad policy.', 'aggressive-ads' ),
				'fillTtl'                    => __( 'Fill cache TTL (seconds)', 'aggressive-ads' ),
				'shortfallPct'               => __( 'Under-delivery threshold (% of goal)', 'aggressive-ads' ),
				'shortfallPctHelp'           => sprintf(
					/* translators: 1: lowest allowed percent, 2: highest allowed percent. */
					__( 'A finished flight with an impressions or clicks goal that delivered less than this is listed for a make-good or credit. Between %1$d and %2$d.', 'aggressive-ads' ),
					\Aggressive\Ads\Domain\Shortfall_Rules::MIN_THRESHOLD_PCT,
					\Aggressive\Ads\Domain\Shortfall_Rules::MAX_THRESHOLD_PCT
				),
				'clickRateFall'              => __( 'Click-rate warning: fall (%)', 'aggressive-ads' ),
				'clickRateFallHelp'          => sprintf(
					/* translators: 1: lowest allowed percent, 2: highest allowed percent. */
					__( 'An ad in a running campaign is listed under Opportunities when its click rate falls this much from one week to the next, and by more than chance would explain. Between %1$d and %2$d.', 'aggressive-ads' ),
					\Aggressive\Ads\Domain\Click_Rate_Rules::LOWEST_FALL_PCT,
					\Aggressive\Ads\Domain\Click_Rate_Rules::HIGHEST_FALL_PCT
				),
				'clickRateMin'               => __( 'Click-rate warning: impressions needed each week', 'aggressive-ads' ),
				'clickRateMinHelp'           => sprintf(
					/* translators: 1: lowest allowed number, 2: highest allowed number. */
					__( 'An ad shown less than this in either week is not judged. Between %1$s and %2$s.', 'aggressive-ads' ),
					number_format_i18n( \Aggressive\Ads\Domain\Click_Rate_Rules::LOWEST_MIN_IMPRESSIONS ),
					number_format_i18n( \Aggressive\Ads\Domain\Click_Rate_Rules::HIGHEST_MIN_IMPRESSIONS )
				),
				'houseAds'                   => __( 'House ads', 'aggressive-ads' ),
				'retention'                  => __( 'Retention', 'aggressive-ads' ),
				'retentionHelp'              => __( 'How long delivery detail and unapproved artwork are kept. Reported totals are never affected.', 'aggressive-ads' ),
				'retentionDays'              => __( 'Delivery log retention (days)', 'aggressive-ads' ),
				'retentionDaysHelp'          => __( 'How long individual impression, click and conversion rows, and the quarter-hour detail behind site-timezone reports, are kept after they have been counted. Totals come from the daily rollups and survive this; older periods are reported by UTC day.', 'aggressive-ads' ),
				'auditDays'                  => __( 'Audit log retention', 'aggressive-ads' ),
				'auditDaysHelp'              => __( 'How long the record of who approved what is kept. Refused actions are never deleted, whatever this is set to, because those are the entries an investigation needs.', 'aggressive-ads' ),
				'creativeDays'               => __( 'Unapproved creative retention (days)', 'aggressive-ads' ),
				'creativeDaysHelp'           => __( 'How long a finished campaign keeps artwork that was never approved. Approved artwork is removed from private storage as soon as it is approved, because the Media Library copy replaces it.', 'aggressive-ads' ),
				'access'                     => __( 'Access', 'aggressive-ads' ),
				'accessHelp'                 => __( 'Who can review advertising campaigns. Access is added to the person’s existing account, so their current role is unchanged.', 'aggressive-ads' ),
				'accessGranted'              => __( 'Review access given.', 'aggressive-ads' ),
				'accessRemoved'              => __( 'Review access removed.', 'aggressive-ads' ),
				/* translators: %s: person's name. */
				'accessRemoveConfirm'        => __( 'Remove review access from %s? Access that comes with their own role is kept.', 'aggressive-ads' ),
				'accessEmpty'                => __( 'Nobody has been given review access yet.', 'aggressive-ads' ),
				'brandPreview'               => __( 'Preview of the advertiser portal in these colours', 'aggressive-ads' ),
				'alwaysAdmin'                => __( 'Always, as an administrator', 'aggressive-ads' ),
				'billing'                    => __( 'Billing', 'aggressive-ads' ),
				'billingHelp'                => __( 'Whether approving a priced campaign records an order, and whether a campaign on prepay terms waits for payment before it goes live.', 'aggressive-ads' ),
				'billingOnHelp'              => __( 'On. Approving a priced campaign records an order. On prepay terms the campaign waits for payment before it goes live; on invoice terms it goes live on its dates.', 'aggressive-ads' ),
				'billingOffHelp'             => __( 'Off. Approving a campaign records no order, and every approved campaign goes live on its dates.', 'aggressive-ads' ),
				'billingUncollected'         => __( 'Payments are not collected until both Stripe keys below are set. Until then, a campaign waiting for payment goes live only if an administrator releases it.', 'aggressive-ads' ),
				'billingConfirmOn'           => __( 'Turn billing on? Campaigns already approved, scheduled, live or paused are exempt and carry on as before. Priced campaigns approved from now on wait for payment before they go live if their organization prepays.', 'aggressive-ads' ),
				'billingConfirmOff'          => __( 'Turn billing off? Campaigns waiting for payment go live on their dates. Orders are kept, and turning billing back on holds again any campaign that has not gone live.', 'aggressive-ads' ),
				'billingTurnOn'              => __( 'Turn billing on', 'aggressive-ads' ),
				'billingTurnOff'             => __( 'Turn billing off', 'aggressive-ads' ),
				'billingIsOn'                => __( 'Billing is on.', 'aggressive-ads' ),
				'billingIsOff'               => __( 'Billing is off.', 'aggressive-ads' ),
				'cancel'                     => __( 'Cancel', 'aggressive-ads' ),
				'stripe'                     => __( 'Stripe', 'aggressive-ads' ),
				'stripeHelp'                 => __( 'The Stripe account that invoices advertisers and collects their payments. Keys are stored encrypted and never shown again.', 'aggressive-ads' ),
				'stripeTestMode'             => __( 'Test mode', 'aggressive-ads' ),
				'stripeLiveMode'             => __( 'Live mode', 'aggressive-ads' ),
				'stripeSetup'                => __( 'To finish connecting Stripe', 'aggressive-ads' ),
				'stripeStepKey'              => __( 'Add your secret key below.', 'aggressive-ads' ),
				'stripeStepEndpoint'         => __( 'In Stripe, add a webhook endpoint with the address and events below.', 'aggressive-ads' ),
				'stripeStepSigning'          => __( 'Add that endpoint’s signing secret below.', 'aggressive-ads' ),
				'stripeStepDone'             => __( '(done)', 'aggressive-ads' ),
				'stripeStepToDo'             => __( '(to do)', 'aggressive-ads' ),
				'stripeWhereKey'             => __( 'Find your keys in Stripe (new tab)', 'aggressive-ads' ),
				'stripeWhereWebhook'         => __( 'Open webhooks in Stripe (new tab)', 'aggressive-ads' ),
				'stripeSecretKey'            => __( 'Secret key', 'aggressive-ads' ),
				'stripeSigningSecret'        => __( 'Webhook signing secret', 'aggressive-ads' ),
				'stripeSecretMissing'        => __( 'Needed to create invoices', 'aggressive-ads' ),
				'stripeSigningMissing'       => __( 'Needed to receive payments', 'aggressive-ads' ),
				'stripeUnreadable'           => __( 'Can no longer be opened because the site’s security keys changed. Enter it again.', 'aggressive-ads' ),
				'stripeFromConfig'           => __( 'set in wp-config.php', 'aggressive-ads' ),
				'stripeAdd'                  => __( 'Add', 'aggressive-ads' ),
				'stripeReplace'              => __( 'Replace', 'aggressive-ads' ),
				'stripeRemove'               => __( 'Remove', 'aggressive-ads' ),
				'stripeSaveKey'              => __( 'Save', 'aggressive-ads' ),
				'stripeSecretKeyHelp'        => __( 'Starts with sk_ or rk_. A restricted key (rk_) is safer: give it write access to customers, invoices, invoice items and credit notes, and read access to refunds. It is checked with Stripe before it is saved.', 'aggressive-ads' ),
				'stripeSigningSecretHelp'    => __( 'Starts with whsec_. It is on the endpoint’s page in Stripe.', 'aggressive-ads' ),
				'stripeConfirmRemoveSecret'  => __( 'Remove the secret key? No invoice is created until a new one is added.', 'aggressive-ads' ),
				'stripeConfirmRemoveSigning' => __( 'Remove the signing secret? Payments are not received until a new one is added.', 'aggressive-ads' ),
				'stripeSaved'                => __( 'Saved.', 'aggressive-ads' ),
				'stripeRemoved'              => __( 'Removed.', 'aggressive-ads' ),
				'stripeEndpoint'             => __( 'Webhook endpoint', 'aggressive-ads' ),
				'stripeEvents'               => __( 'Events to send', 'aggressive-ads' ),
				'stripeCopy'                 => __( 'Copy', 'aggressive-ads' ),
				'stripeCopied'               => __( 'Copied.', 'aggressive-ads' ),
				'stripeCopySelected'         => __( 'Selected: press Ctrl+C (⌘C on a Mac) to copy.', 'aggressive-ads' ),
				'never'                      => __( 'never', 'aggressive-ads' ),
				/* translators: %s: a date and time, or "never". */
				'healthLastEvent'            => __( 'Last Stripe event: %s', 'aggressive-ads' ),
				/* translators: %s: a date and time, or "never". */
				'healthReconciled'           => __( 'Last check against Stripe: %s', 'aggressive-ads' ),
				/* translators: %d: number of events. */
				'healthFailed'               => __( '%d Stripe events could not be processed after every retry. A payment may be among them, so a paid campaign may still be held.', 'aggressive-ads' ),
				'healthRetry'                => __( 'Retry them', 'aggressive-ads' ),
				/* translators: %d: number of events. */
				'healthRetried'              => __( '%d events will be processed again in a minute.', 'aggressive-ads' ),
				/* translators: %d: number of invoices. */
				'healthFailing'              => __( '%d invoices are waiting to be created in Stripe. Each campaign’s Awaiting payment panel says why.', 'aggressive-ads' ),
				/* translators: %d: number of credits. */
				'healthCreditsWaiting'       => __( '%d package change credits have waited more than a day to be given in Stripe. Each is retried hourly; check the campaign’s invoice.', 'aggressive-ads' ),
				'healthUnbalanced'           => __( 'The billing ledger does not balance. Nothing in the plugin edits it, so the database was changed directly. Restore the ledger tables from a backup.', 'aggressive-ads' ),
				'stripeNetworkOnly'          => __( 'Only a network administrator can change the Stripe keys.', 'aggressive-ads' ),
				'stripeKeyInvalid'           => __( 'AGGR_SECRETS_KEY in wp-config.php is not a 32-byte key, so keys cannot be stored securely. Fix or remove it.', 'aggressive-ads' ),
			),
		);

		/*
		 * This screen requires JavaScript, which is a deliberate narrowing.
		 *
		 * It saves as it is changed, and there is no form to fall back to: the
		 * server-rendered template it replaced is gone rather than kept as a
		 * second implementation of the same writes. wp-admin already has screens
		 * that need scripting, so the cost is a message rather than a dead end —
		 * but it is a real cost, and it is stated here rather than discovered.
		 */
		Screen_Shell::mount(
			__( 'Advertising settings', 'aggressive-ads' ),
			// No purpose line: every section below already says what it is for,
			// and a sentence listing them would be a table of contents.
			'',
			'aggr-settings-root',
			'data-aggr-settings',
			$payload,
			__( 'Advertising settings need JavaScript enabled.', 'aggressive-ads' ),
			Screen_Shell::section( 'setup' )
		);
	}

	/**
	 * Screen URL.
	 *
	 * @param string $section Section to open at, such as `modules`, or ''.
	 */
	public static function url( string $section = '' ): string {
		return admin_url( 'admin.php?page=' . self::MENU_SLUG ) . ( '' === $section ? '' : '#aggr-settings-' . $section );
	}
}
