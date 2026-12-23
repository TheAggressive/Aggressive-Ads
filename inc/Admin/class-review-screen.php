<?php
/**
 * The staff campaign-review interface.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Domain\Preview_Frame;
use Aggressive\Ads\Portal\Routes;
use Aggressive\Ads\Assets\Assets;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\REST\Api;
use Aggressive\Ads\Security\Capabilities;

/**
 * Registers and serves the review queue without exposing the private CPT UI.
 *
 * A purpose-built screen keeps staff on the workflow: there is no generic
 * post-status dropdown that can bypass the state machine and no custom-fields
 * box that can leak or overwrite protected metadata.
 *
 * There are no admin-post handlers any more. Every decision goes to
 * `REST\Review_Controller` or, for a status change, to `Transitions_Controller`
 * — one authenticated path per decision rather than two that have to be kept in
 * agreement. What is left here is the menu, the assets and the mount point.
 *
 * Unlike the other converted admin screens this one keeps the plugin's own
 * design system rather than moving to core's component set. `src/styles/admin.css`
 * exists for these two views and is contrast-gated; replacing it would be a
 * decision about the product's visual direction, not part of moving the writes.
 * Its dialogs are the exception, by decision: core's `Modal`, as everywhere
 * else in wp-admin (`docs/admin-ui.md`, Dialogs).
 */
final class Review_Screen implements Service {

	public const MENU_SLUG = 'aggr-review';

	/**
	 * This screen's hook suffix, assigned by add_submenu_page().
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Constructor.
	 *
	 * @param Review_Data  $data    Screen data.
	 * @param Pending_Work $pending Waiting-work count, shared with the parent menu.
	 */
	public function __construct(
		private readonly Review_Data $data,
		private readonly Pending_Work $pending
	) {
	}

	/**
	 * Attaches the menu and assets.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds one constrained workflow screen rather than enabling generic CPT UI.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		$hook = add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'Campaign review', 'aggressive-ads' ),
			$this->menu_title(),
			Capabilities::REVIEW_CAMPAIGNS,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = is_string( $hook ) ? $hook : '';
	}

	/**
	 * The menu label, carrying a count of what is waiting.
	 *
	 * Core's own bubble markup, so it inherits the styling and the screen-reader
	 * treatment WordPress already applies to Comments and Updates rather than
	 * inventing a second convention.
	 *
	 * The badge exists because a request that nobody is told about is a request
	 * that does not get answered. Advertisers could submit a change to a running
	 * campaign and staff had no tab, no count and no notification carrying it —
	 * the work reached the database and stopped there.
	 *
	 * Counted only for a user who could act on it: rendering "3" to somebody
	 * whose queue would show nothing is worse than rendering nothing.
	 *
	 * @return string
	 */
	private function menu_title(): string {
		$label = __( 'Review', 'aggressive-ads' );

		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return $label;
		}

		return $this->pending->label_with_badge( $label, $this->pending->submenu_badge() );
	}

	/**
	 * Loads the shared design tokens, the admin layout and the screen's bundle.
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

		/*
		 * **`Shared_Assets::DATAVIEWS` is named as a *style* dependency.**
		 *
		 * The queue is a DataViews table now, and the bundle names that handle
		 * in its `.asset.php` — but WordPress resolves script and style handles
		 * separately, so that brings the script and no CSS at all. Omitting it
		 * renders DataViews entirely unstyled: a table sized to its content,
		 * hugging the left edge, with none of its responsive behaviour.
		 *
		 * The reports screen shipped exactly that twice before the cause was
		 * found. `ScreenStylesheetTest` now fails when a screen loads a
		 * DataViews bundle without resolving this handle.
		 *
		 * It sits at the end of the chain so this screen's own rules, which
		 * restyle nothing of DataViews but do own the pill beside it, load
		 * after the component they sit next to.
		 */
		Shared_Assets::register();

		$this->enqueue_style( Assets::HANDLE, Assets::STYLE_PORTAL );
		$this->enqueue_style(
			'aggr-review',
			Assets::STYLE_ADMIN,
			array( Assets::HANDLE, 'wp-components', Shared_Assets::DATAVIEWS )
		);

		$asset = AGGR_PLUGIN_DIR . 'dist/admin/review.asset.php';

		if ( ! is_file( $asset ) ) {
			return;
		}

		$meta = require $asset;

		wp_enqueue_script(
			'aggr-review-screen',
			AGGR_PLUGIN_URL . 'dist/admin/review.js',
			is_array( $meta['dependencies'] ?? null ) ? $meta['dependencies'] : array(),
			is_string( $meta['version'] ?? null ) ? $meta['version'] : AGGR_VERSION,
			true
		);
	}

	/**
	 * Renders the authorized review interface.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			wp_die(
				esc_html__( 'You do not have permission to view this page.', 'aggressive-ads' ),
				'',
				array( 'response' => 403 )
			);
		}

		$this->render_screen();
	}

	/**
	 * Prints the mount point and the state it opens on.
	 *
	 * The first view is server-rendered *state*, not markup: the queue or the
	 * campaign named in the URL travels in the payload so the screen draws
	 * without a round trip, and a bookmarked campaign opens on that campaign.
	 *
	 * @return void
	 */
	private function render_screen(): void {
		if ( ! is_file( AGGR_PLUGIN_DIR . 'dist/admin/review.asset.php' ) ) {
			Screen_Shell::unbuilt(
				__( 'Campaign review', 'aggressive-ads' ),
				__( 'The review screen has not been built. Run “pnpm build” and reload.', 'aggressive-ads' ),
				Screen_Shell::section( 'campaigns' )
			);

			return;
		}

		$filter      = $this->request_filter();
		$page        = $this->request_page();
		$search      = $this->request_search();
		$campaign_id = $this->request_campaign_id();

		$payload = array(
			'filter'              => $filter,
			'search'              => $search,
			'paged'               => $page,
			'campaignId'          => $campaign_id,
			'queueUrl'            => self::queue_url(),
			'restPath'            => '/' . Api::NAMESPACE . '/review',
			'tabs'                => $this->data->tabs(),
			'queue'               => $campaign_id > 0 ? self::empty_queue( $page ) : $this->data->queue( $filter, $page, $search ),
			'campaign'            => $campaign_id > 0 ? $this->data->campaign( $campaign_id ) : null,
			// Only the queue offers creation, and the detail view is opened
			// straight from a link — listing every advertiser there would put a
			// query and a payload behind a control that is not on the screen.
			'advertisers'         => $campaign_id > 0 ? array() : $this->data->advertisers(),

			// Who can own a campaign: the queue's bulk assignment and the
			// campaign's own owner choice both offer them.
			'owners'              => $this->data->owners(),

			// Creating an advertiser is organization administration, which a
			// reviewer does not hold. The route checks it again regardless.
			'canCreateAdvertiser' => current_user_can( Capabilities::MANAGE_ORGS ),

			// Holding inventory is placement management. The routes check it again.
			'canBook'             => current_user_can( Capabilities::MANAGE_PLACEMENTS ),
			'organizationsPath'   => '/' . Api::NAMESPACE . '/organizations',
			'portalBase'          => Routes::url( 'campaigns' ),

			/*
			 * The widths and the sandbox the preview frame uses, from the
			 * domain rather than retyped here. The advertiser's portal draws
			 * the same frame from PHP, and a phone that is 390 pixels in one
			 * and 375 in the other is two answers to one question.
			 */
			'preview'             => array(
				'widths'  => Preview_Frame::widths(),
				'sandbox' => Preview_Frame::SANDBOX,
			),
			'i18n'                => self::strings(),
		);

		printf(
			'<div class="wrap aggr-portal aggr-admin"><noscript><div class="notice notice-error"><p>%1$s</p></div></noscript><div id="aggr-review-root" data-aggr-review="%2$s"></div></div>',
			esc_html__( 'The campaign review screen needs JavaScript enabled.', 'aggressive-ads' ),
			esc_attr( (string) wp_json_encode( $payload ) )
		);
	}

	/**
	 * A queue placeholder for the campaign view.
	 *
	 * Opening straight onto one campaign should not also run the queue's paged
	 * query for a list nobody is about to look at.
	 *
	 * @param int $page Current page.
	 * @return array{rows: array<int, mixed>, total: int, pages: int, page: int}
	 */
	private static function empty_queue( int $page ): array {
		return array(
			'rows'  => array(),
			'total' => 0,
			'pages' => 1,
			'page'  => max( 1, $page ),
		);
	}

	/**
	 * Every string the screen renders.
	 *
	 * They live here rather than in the .tsx because `wp i18n make-pot` does not
	 * parse TypeScript: an `__()` call over there would compile, run, and
	 * produce no catalog entry at all.
	 *
	 * @return array<string, string>
	 */
	private static function strings(): array {
		return Targeting_Copy::strings() + array(
			'queueTitle'               => __( 'Campaign review', 'aggressive-ads' ),
			'queueSection'             => Screen_Shell::section( 'campaigns' ),
			'queueLede'                => __( 'Review advertiser submissions, provide clear feedback, and approve campaigns into the live set.', 'aggressive-ads' ),
			'tabsLabel'                => __( 'Review queue filters', 'aggressive-ads' ),
			'searchLabel'              => __( 'Campaign or advertiser', 'aggressive-ads' ),
			'pagesLabel'               => __( 'Campaign review pages', 'aggressive-ads' ),
			'previous'                 => __( 'Previous', 'aggressive-ads' ),
			'next'                     => __( 'Next', 'aggressive-ads' ),
			/* translators: 1: current page number. 2: total number of pages. */
			'pageOf'                   => __( 'Page %1$s of %2$s', 'aggressive-ads' ),
			/* translators: %s: number of campaigns in the selected queue. */
			'campaignsCount'           => __( 'Campaigns (%s)', 'aggressive-ads' ),
			'queueEmptyTitle'          => __( 'Nothing is waiting here.', 'aggressive-ads' ),
			'queueEmptyBody'           => __( 'Campaigns will appear in this view as their status changes.', 'aggressive-ads' ),
			'queueTableLabel'          => __( 'Campaign review queue table', 'aggressive-ads' ),
			'colCampaign'              => __( 'Campaign', 'aggressive-ads' ),
			'colAdvertiser'            => __( 'Advertiser', 'aggressive-ads' ),
			'colPlacement'             => __( 'Placement', 'aggressive-ads' ),
			'colStatus'                => __( 'Status', 'aggressive-ads' ),
			'colSubmitted'             => __( 'Submitted', 'aggressive-ads' ),
			'colReviewer'              => __( 'Reviewer', 'aggressive-ads' ),
			'colUpdates'               => __( 'Ad updates', 'aggressive-ads' ),
			'unassigned'               => __( 'Unassigned', 'aggressive-ads' ),
			'noPlacements'             => __( 'None chosen', 'aggressive-ads' ),
			'backToQueue'              => __( 'Back to campaign review', 'aggressive-ads' ),
			'createCampaign'           => __( 'Create campaign', 'aggressive-ads' ),
			'createForAdvertiser'      => __( 'Create a campaign for an advertiser', 'aggressive-ads' ),
			'advertiserLabel'          => __( 'Advertiser', 'aggressive-ads' ),
			'advertiserChoose'         => __( 'Choose an advertiser', 'aggressive-ads' ),
			'campaignNameLabel'        => __( 'Campaign name', 'aggressive-ads' ),
			'campaignNameHint'         => __( 'Optional. You can change this in the campaign.', 'aggressive-ads' ),
			'createAndOpen'            => __( 'Create and open', 'aggressive-ads' ),
			'noAdvertisers'            => __( 'No active advertisers yet. Someone who manages organizations can create one here.', 'aggressive-ads' ),
			'advertiserNew'            => __( 'New advertiser…', 'aggressive-ads' ),
			'advertiserNameLabel'      => __( 'Business name', 'aggressive-ads' ),
			'advertiserEmailLabel'     => __( 'Contact email (optional)', 'aggressive-ads' ),
			'advertiserEmailHint'      => __( 'They are emailed an invitation to sign in and see their campaigns. Leave it blank to manage the advertiser yourself; you can invite someone later from Organizations.', 'aggressive-ads' ),
			/* translators: %s: why the invitation was not sent. */
			'advertiserInviteFailed'   => __( 'The advertiser was created, but the invitation was not sent: %s Create the campaign now, and invite them later from Organizations.', 'aggressive-ads' ),
			'advertiserNotCreated'     => __( 'The advertiser could not be created. Please try again.', 'aggressive-ads' ),
			'editCampaign'             => __( 'Edit', 'aggressive-ads' ),
			'campaignSummary'          => __( 'Campaign summary', 'aggressive-ads' ),
			'deliveryStrategy'         => __( 'Delivery strategy', 'aggressive-ads' ),
			'lineItem'                 => __( 'Line item', 'aggressive-ads' ),
			'status'                   => __( 'Status', 'aggressive-ads' ),
			'pricing'                  => __( 'Pricing', 'aggressive-ads' ),
			'goal'                     => __( 'Goal', 'aggressive-ads' ),
			'pacing'                   => __( 'Pacing', 'aggressive-ads' ),
			'organization'             => __( 'Organization', 'aggressive-ads' ),
			'placements'               => __( 'Placements', 'aggressive-ads' ),
			'schedule'                 => __( 'Schedule', 'aggressive-ads' ),
			'reviewer'                 => __( 'Reviewer', 'aggressive-ads' ),
			'submission'               => __( 'Submission', 'aggressive-ads' ),
			'notSubmitted'             => __( 'Not submitted', 'aggressive-ads' ),
			'revision'                 => __( 'Revision', 'aggressive-ads' ),
			'renewalOf'                => __( 'Renewal of', 'aggressive-ads' ),
			'code'                     => _x( 'Code', 'a discount or prepaid code on a campaign', 'aggressive-ads' ),
			'advertiserFacingFeedback' => __( 'Advertiser-facing feedback', 'aggressive-ads' ),
			'creativeReview'           => __( 'Creative review', 'aggressive-ads' ),
			'noCreativeTitle'          => __( 'No creative uploaded', 'aggressive-ads' ),
			'noCreativeBody'           => __( 'This campaign cannot be approved until every placement has creative.', 'aggressive-ads' ),
			'requiredSize'             => __( 'Required size', 'aggressive-ads' ),
			'uploadedSize'             => __( 'Uploaded size', 'aggressive-ads' ),
			'artworkUnchanged'         => __( 'Artwork unchanged — only the text differs', 'aggressive-ads' ),
			'previewWidth'             => __( 'Preview width', 'aggressive-ads' ),
			'previewPhone'             => __( 'Phone', 'aggressive-ads' ),
			'previewTablet'            => __( 'Tablet', 'aggressive-ads' ),
			'previewDesktop'           => __( 'Desktop', 'aggressive-ads' ),
			/* translators: %s: the placement an ad runs in. */
			'previewTitle'             => __( 'Preview of the ad for %s', 'aggressive-ads' ),
			'reviewHistory'            => __( 'Review history', 'aggressive-ads' ),
			'decisionApproved'         => __( 'Approved', 'aggressive-ads' ),
			'decisionRejected'         => __( 'Not approved', 'aggressive-ads' ),
			'decisionUpdateApproved'   => __( 'Update approved', 'aggressive-ads' ),
			'decisionUpdateRejected'   => __( 'Update not approved', 'aggressive-ads' ),
			'reviewed'                 => __( 'Reviewed', 'aggressive-ads' ),
			'altText'                  => __( 'Alt text', 'aggressive-ads' ),
			'destination'              => __( 'Destination', 'aggressive-ads' ),
			'currentDestination'       => __( 'Current destination', 'aggressive-ads' ),
			'proposedDestination'      => __( 'Proposed destination', 'aggressive-ads' ),
			'currentAlt'               => __( 'Current alt text', 'aggressive-ads' ),
			'proposedAlt'              => __( 'Proposed alt text', 'aggressive-ads' ),
			'advertiserAsked'          => __( 'The advertiser has asked for something', 'aggressive-ads' ),
			'awaitingPayment'          => __( 'Awaiting payment', 'aggressive-ads' ),
			'released'                 => __( 'Released without payment', 'aggressive-ads' ),
			/* translators: %s: when the release ends, e.g. December 16, 2026 4:00 pm. */
			'releasedUntil'            => __( 'Until %s.', 'aggressive-ads' ),
			/* translators: %s: the reason the administrator gave. */
			'releaseReasonWas'         => __( 'Reason: %s', 'aggressive-ads' ),
			'releaseFor'               => __( 'Release for', 'aggressive-ads' ),
			'releaseReason'            => __( 'Reason', 'aggressive-ads' ),
			'releaseReasonHelp'        => __( 'Kept in the audit log, for example how the advertiser has paid. After the release ends the campaign is held again unless it has gone live.', 'aggressive-ads' ),
			'release'                  => __( 'Release', 'aggressive-ads' ),
			'changeRelease'            => __( 'Change the release', 'aggressive-ads' ),
			'releaseSaved'             => __( 'Released.', 'aggressive-ads' ),
			'viewInvoice'              => __( 'Open the invoice on Stripe (new tab)', 'aggressive-ads' ),
			/* translators: %s: the requested action, already translated. */
			'requested'                => __( 'Requested: %s', 'aggressive-ads' ),
			'requestHint'              => __( 'Carrying it out clears the request. If you decline, the advertiser sees your explanation.', 'aggressive-ads' ),
			'declineExplanation'       => __( 'Explanation for the advertiser', 'aggressive-ads' ),
			'declineRequest'           => __( 'Decline request', 'aggressive-ads' ),
			'requestedChanges'         => __( 'Requested campaign changes', 'aggressive-ads' ),
			'requestedChangesLede'     => __( 'The campaign keeps running exactly as approved until you decide. Approving writes these values and refreshes delivery immediately.', 'aggressive-ads' ),
			'field'                    => __( 'Field', 'aggressive-ads' ),
			'currently'                => __( 'Currently', 'aggressive-ads' ),
			'requestedCol'             => __( 'Requested', 'aggressive-ads' ),
			'placementChangeWarn'      => __( 'This change alters the ad sizes.', 'aggressive-ads' ),
			'placementChangeBody'      => __( 'A size it adds runs no ad until the advertiser supplies one and it is reviewed.', 'aggressive-ads' ),
			'approveChanges'           => __( 'Approve changes', 'aggressive-ads' ),
			'rejectChanges'            => __( 'Reject changes', 'aggressive-ads' ),
			'pendingUpdates'           => __( 'Pending ad updates', 'aggressive-ads' ),
			'pendingUpdatesLede'       => __( 'The current ads remain in rotation until an update below is approved.', 'aggressive-ads' ),
			'approveReplace'           => __( 'Approve and replace', 'aggressive-ads' ),
			'rejectUpdate'             => __( 'Reject update', 'aggressive-ads' ),
			'reviewActions'            => __( 'Review actions', 'aggressive-ads' ),
			/* translators: %s: campaign title. */
			'nextWaiting'              => __( 'Next: %s', 'aggressive-ads' ),
			/* translators: %s: number of campaigns waiting for review. */
			'waitingCount'             => __( '(%s waiting)', 'aggressive-ads' ),
			'noActions'                => __( 'No staff action is available from this status.', 'aggressive-ads' ),
			'advertiserFeedback'       => __( 'Feedback the advertiser will see', 'aggressive-ads' ),
			'cancel'                   => __( 'Cancel', 'aggressive-ads' ),
			'goBack'                   => __( 'Go back', 'aggressive-ads' ),
			'confirmFinal'             => __( 'This cannot be undone: a cancelled campaign cannot be reopened.', 'aggressive-ads' ),
			'close'                    => __( 'Close', 'aggressive-ads' ),
			'deliveryPolicy'           => __( 'Delivery policy', 'aggressive-ads' ),
			'deliveryPolicyLede'       => __( 'These settings decide when a live campaign may fill a slot. Leave a section alone to place no limit.', 'aggressive-ads' ),
			'priority'                 => __( 'Priority', 'aggressive-ads' ),
			'priorityHelp'             => __( 'When more than one campaign fits, the smaller number is served first.', 'aggressive-ads' ),
			'pacingMode'               => __( 'Pacing', 'aggressive-ads' ),
			'pacingEven'               => __( 'Spread across the schedule', 'aggressive-ads' ),
			'pacingAsap'               => __( 'As fast as the caps allow', 'aggressive-ads' ),
			'pacingHelp'               => __( 'Spreading the schedule holds impressions back so a cap is not spent on the first day. As fast as the caps allow serves until a cap is reached.', 'aggressive-ads' ),
			'dailyCap'                 => __( 'Daily impression limit', 'aggressive-ads' ),
			'lifetimeCap'              => __( 'Lifetime impression limit', 'aggressive-ads' ),
			'capHelp'                  => __( '0 means no limit. A day starts at midnight UTC. The daily limit cannot be higher than the lifetime limit.', 'aggressive-ads' ),
			'frequencyPolicy'          => __( 'How often one visitor may see it', 'aggressive-ads' ),
			'frequencyLimit'           => __( 'Limit repeat views', 'aggressive-ads' ),
			'frequencyAtMost'          => __( 'At most', 'aggressive-ads' ),
			'frequencyTimes'           => __( 'times per', 'aggressive-ads' ),
			'frequencyWindowSession'   => __( 'visit', 'aggressive-ads' ),
			'frequencyWindowHour'      => __( 'hour', 'aggressive-ads' ),
			'frequencyWindowDay'       => __( 'day', 'aggressive-ads' ),
			'frequencyCounted'         => __( 'counted across', 'aggressive-ads' ),
			'frequencyLevelCampaign'   => __( 'the whole campaign', 'aggressive-ads' ),
			'frequencyLevelLineItem'   => __( 'this line item', 'aggressive-ads' ),
			'frequencyLevelCreative'   => __( 'each creative', 'aggressive-ads' ),
			'frequencyHelp'            => __( 'After this many views, that visitor stops seeing it until the period resets.', 'aggressive-ads' ),
			'frequencyMaxInvalid'      => __( 'Enter how many times one visitor may see it.', 'aggressive-ads' ),
			'deliverySettings'         => __( 'When it may run', 'aggressive-ads' ),
			'hoursLimit'               => __( 'Only during certain hours', 'aggressive-ads' ),
			'hoursFrom'                => __( 'From', 'aggressive-ads' ),
			'hoursUntil'               => __( 'until', 'aggressive-ads' ),
			'hoursTimezone'            => __( 'Timezone', 'aggressive-ads' ),
			'hoursInvalid'             => __( 'Enter a start and end time, or leave a time blank.', 'aggressive-ads' ),
			'hoursSame'                => __( 'The end time has to be different from the start. To run overnight, set the end earlier than the start.', 'aggressive-ads' ),
			'dayMon'                   => __( 'Mon', 'aggressive-ads' ),
			'dayTue'                   => __( 'Tue', 'aggressive-ads' ),
			'dayWed'                   => __( 'Wed', 'aggressive-ads' ),
			'dayThu'                   => __( 'Thu', 'aggressive-ads' ),
			'dayFri'                   => __( 'Fri', 'aggressive-ads' ),
			'daySat'                   => __( 'Sat', 'aggressive-ads' ),
			'daySun'                   => __( 'Sun', 'aggressive-ads' ),
			'deliverySettingsHelp'     => __( 'Blank hours mean all day. Leave the timezone blank for UTC. Use a name such as America/Los_Angeles.', 'aggressive-ads' ),
			'saveDeliveryPolicy'       => __( 'Save delivery policy', 'aggressive-ads' ),
			'deliveryPolicySaved'      => __( 'Delivery policy saved.', 'aggressive-ads' ),
			'deliveryPolicyNotJson'    => __( 'One of the JSON fields is not valid JSON. Fix it and save again.', 'aggressive-ads' ),
			'advertiserNotes'          => __( 'Notes from the advertiser', 'aggressive-ads' ),
			'clickTracker'             => __( 'Click tracker', 'aggressive-ads' ),
			'clickTrackerHelp'         => __( 'Visitors are sent here first, then on to the destination. Check that you recognise the host before approving.', 'aggressive-ads' ),
			'noAdvertiserNotes'        => __( 'The advertiser left no notes.', 'aggressive-ads' ),
			'auditTimeline'            => __( 'Audit timeline', 'aggressive-ads' ),
			'noAudit'                  => __( 'No audit events have been recorded for this campaign.', 'aggressive-ads' ),
			'unknownUser'              => __( 'Unknown user', 'aggressive-ads' ),
			/* translators: 1: how many identical entries were collapsed into one. 2: date and time of the earliest of them. */
			'activityRepeated'         => __( '%1$d times since %2$s', 'aggressive-ads' ),
			/* translators: %d: number of older audit entries not shown. */
			'activityShowAll'          => __( 'Show %d earlier entries', 'aggressive-ads' ),
			'activityShowFewer'        => __( 'Show fewer', 'aggressive-ads' ),
			/* translators: 1: current day of the schedule. 2: total days in the schedule. */
			'scheduleDay'              => __( 'Day %1$d of %2$d', 'aggressive-ads' ),
			'readinessTitle'           => __( 'Before approval', 'aggressive-ads' ),
			'readyToApprove'           => __( 'Ready to approve', 'aggressive-ads' ),
			'showBlockers'             => __( 'Show what blocks it', 'aggressive-ads' ),
			'artworkMissingTitle'      => __( 'Artwork file missing', 'aggressive-ads' ),
			'artworkMissing'           => __( 'This ad’s file is gone, so it cannot be previewed or published. Ask the advertiser to upload it again.', 'aggressive-ads' ),
			/* translators: %d: number of readiness checks that block approval (one). */
			'blockedOne'               => __( '%d check blocks approval', 'aggressive-ads' ),
			/* translators: %d: number of readiness checks that block approval (more than one). */
			'blockedMany'              => __( '%d checks block approval', 'aggressive-ads' ),
			'checkPassed'              => _x( '(passed)', 'readiness check state, read after its name', 'aggressive-ads' ),
			'checkBlocked'             => _x( '(blocks approval)', 'readiness check state, read after its name', 'aggressive-ads' ),
			'deliveryEdit'             => __( 'Edit delivery', 'aggressive-ads' ),
			'deliveryClose'            => __( 'Close', 'aggressive-ads' ),
			/* translators: %s: delivery priority number. */
			'summaryPriority'          => __( 'Priority %s', 'aggressive-ads' ),
			/* translators: %s: impressions per day. */
			'summaryDailyCap'          => __( '%s a day', 'aggressive-ads' ),
			/* translators: %s: impressions in total. */
			'summaryLifetimeCap'       => __( '%s in total', 'aggressive-ads' ),
			'summaryNoCaps'            => __( 'No impression limits', 'aggressive-ads' ),
			/* translators: 1: most views per visitor. 2: the period, e.g. "day" or "visit". */
			'summaryFrequency'         => __( 'At most %1$s per %2$s', 'aggressive-ads' ),
			'summaryNoFrequency'       => __( 'No repeat-view limit', 'aggressive-ads' ),
			'summaryAnyTime'           => __( 'Any time', 'aggressive-ads' ),
			'summaryHours'             => __( 'Certain days and hours', 'aggressive-ads' ),
			'summaryEveryone'          => __( 'Everyone', 'aggressive-ads' ),
			/* translators: %d: number of targeting conditions (one). */
			'summaryConditionOne'      => __( '%d targeting condition', 'aggressive-ads' ),
			/* translators: %d: number of targeting conditions (more than one). */
			'summaryConditionMany'     => __( '%d targeting conditions', 'aggressive-ads' ),
			'summaryCustom'            => __( 'Custom rule', 'aggressive-ads' ),
			'transitioned'             => __( 'Campaign updated.', 'aggressive-ads' ),
			'colOwner'                 => __( 'Owner', 'aggressive-ads' ),
			'ownerNone'                => __( 'No owner', 'aggressive-ads' ),
			'ownerLabel'               => __( 'Account owner', 'aggressive-ads' ),
			'ownerHelp'                => __( 'Receives the advertiser’s messages about this campaign. With no owner, every reviewer does.', 'aggressive-ads' ),
			'ownerSave'                => __( 'Save owner', 'aggressive-ads' ),
			'ownerSaved'               => __( 'Owner saved.', 'aggressive-ads' ),
			'bulkClaim'                => __( 'Start review', 'aggressive-ads' ),
			'bulkRelease'              => __( 'Release review', 'aggressive-ads' ),
			'bulkPause'                => __( 'Pause', 'aggressive-ads' ),
			'bulkResume'               => __( 'Resume', 'aggressive-ads' ),
			'bulkOfferRenewal'         => __( 'Offer renewal', 'aggressive-ads' ),
			'bulkAssignOwner'          => __( 'Assign owner', 'aggressive-ads' ),
			'bulkOwnerTitle'           => __( 'Assign an owner', 'aggressive-ads' ),
			'bulkOwnerApply'           => __( 'Assign', 'aggressive-ads' ),
			/* translators: %s: number of campaigns changed. */
			'bulkDone'                 => __( 'Campaigns changed: %s.', 'aggressive-ads' ),
			/* translators: %s: number of campaigns not changed. */
			'bulkRefused'              => __( 'Not changed: %s.', 'aggressive-ads' ),
			'messageSaved'             => __( 'Note saved for staff.', 'aggressive-ads' ),
			'messageSent'              => __( 'Message sent to the advertiser.', 'aggressive-ads' ),
			'messageRemoved'           => __( 'Message removed.', 'aggressive-ads' ),
			'messages'                 => __( 'Messages', 'aggressive-ads' ),
			'messagesNone'             => __( 'No messages yet.', 'aggressive-ads' ),
			'inventory'                => __( 'Inventory', 'aggressive-ads' ),
			'inventoryLoading'         => __( 'Loading inventory…', 'aggressive-ads' ),
			/* translators: 1: first day of the campaign, 2: last day of the campaign. */
			'inventoryWindow'          => __( 'Forecast and holds for %1$s to %2$s (UTC).', 'aggressive-ads' ),
			'inventoryNoPlacements'    => __( 'This campaign has no placements to hold.', 'aggressive-ads' ),
			'inventoryForecast'        => __( 'Forecast', 'aggressive-ads' ),
			'inventoryCommitted'       => __( 'Already held', 'aggressive-ads' ),
			'inventoryRemaining'       => __( 'Remaining', 'aggressive-ads' ),
			/* translators: 1: number of impressions held, 2: booking status such as Held or Confirmed. */
			'inventoryBooking'         => __( '%1$s impressions — %2$s.', 'aggressive-ads' ),
			'inventoryStale'           => __( 'The campaign’s dates have changed; release this and hold again.', 'aggressive-ads' ),
			'holdQuantity'             => __( 'Impressions to hold', 'aggressive-ads' ),
			'holdReason'               => __( 'This is more than the forecast supports. Why hold it anyway?', 'aggressive-ads' ),
			'hold'                     => __( 'Hold', 'aggressive-ads' ),
			'holdAnyway'               => __( 'Hold anyway', 'aggressive-ads' ),
			'confirmBooking'           => __( 'Confirm', 'aggressive-ads' ),
			'releaseBooking'           => __( 'Release', 'aggressive-ads' ),
			'booking_held'             => __( 'Held', 'aggressive-ads' ),
			'booking_confirmed'        => __( 'Confirmed', 'aggressive-ads' ),
			'booking_released'         => __( 'Released', 'aggressive-ads' ),
			'booking_expired'          => __( 'Expired', 'aggressive-ads' ),
			'messagesOlder'            => __( 'Show earlier messages', 'aggressive-ads' ),
			'messageStaffOnly'         => __( 'Staff only', 'aggressive-ads' ),
			'messageShared'            => __( 'Seen by advertiser', 'aggressive-ads' ),
			'messageFeedback'          => __( 'Review feedback', 'aggressive-ads' ),
			'messageWrite'             => __( 'New message', 'aggressive-ads' ),
			'messageWho'               => __( 'Who can see it', 'aggressive-ads' ),
			'messageToAdvertiser'      => __( 'Staff and the advertiser', 'aggressive-ads' ),
			'messageSaveInternal'      => __( 'Save note', 'aggressive-ads' ),
			'messageSendAdvertiser'    => __( 'Send to advertiser', 'aggressive-ads' ),
			'messageRemove'            => __( 'Remove', 'aggressive-ads' ),
			'messageRemoveTitle'       => __( 'Remove this message?', 'aggressive-ads' ),
			'messageRemoveHelp'        => __( 'Its text is deleted. A note that it was removed, by whom and why, stays in its place.', 'aggressive-ads' ),
			'messageRemoveReason'      => __( 'Why is it being removed?', 'aggressive-ads' ),
			'changesApproved'          => __( 'Campaign changes approved.', 'aggressive-ads' ),
			'changesRejected'          => __( 'Campaign changes rejected.', 'aggressive-ads' ),
			'requestDeclined'          => __( 'The advertiser request was declined.', 'aggressive-ads' ),
			'updateApproved'           => __( 'Ad update approved.', 'aggressive-ads' ),
			'publishCreative'          => __( 'Publish this advertisement', 'aggressive-ads' ),
			'publishCreativeHint'      => __( 'Added after this campaign went live, so it has not been published yet and is not being served.', 'aggressive-ads' ),
			'creativePublished'        => __( 'Advertisement published.', 'aggressive-ads' ),
			'rejectCreative'           => __( 'Do not publish', 'aggressive-ads' ),
			'rejectCreativeReason'     => __( 'Why not? The advertiser will read this.', 'aggressive-ads' ),
			'creativeRejected'         => __( 'Advertisement turned down.', 'aggressive-ads' ),
			'updateRejected'           => __( 'Ad update rejected.', 'aggressive-ads' ),
			'saveFailed'               => __( 'That change could not be saved.', 'aggressive-ads' ),
			'retry'                    => __( 'Try again', 'aggressive-ads' ),
		);
	}

	/**
	 * URL for the queue, optionally filtered and paged.
	 *
	 * @param string $filter Queue filter.
	 * @param int    $page   Page number.
	 * @return string
	 */
	public static function queue_url( string $filter = Review_Data::DEFAULT_FILTER, int $page = 1 ): string {
		$args = array( 'page' => self::MENU_SLUG );

		if ( Review_Data::is_filter( $filter ) && Review_Data::DEFAULT_FILTER !== $filter ) {
			$args['filter'] = $filter;
		}

		if ( $page > 1 ) {
			$args['paged'] = $page;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * URL for one campaign in the review interface.
	 *
	 * Still a real URL, and still what the notification emails link to. The
	 * screen reads these parameters on load and keeps them in step as the
	 * reviewer moves, so a link pasted to a colleague opens the campaign it
	 * names rather than the queue.
	 *
	 * @param int    $campaign_id Campaign post id.
	 * @param string $filter      Queue filter to return to.
	 * @param int    $page        Queue page to return to.
	 * @return string
	 */
	public static function campaign_url( int $campaign_id, string $filter = Review_Data::DEFAULT_FILTER, int $page = 1 ): string {
		return add_query_arg(
			array(
				'campaign' => max( 0, $campaign_id ),
				'filter'   => Review_Data::is_filter( $filter ) ? $filter : Review_Data::DEFAULT_FILTER,
				'paged'    => max( 1, $page ),
			),
			self::queue_url()
		);
	}

	/**
	 * Enqueues one local stylesheet with cache-safe versioning.
	 *
	 * @param string             $handle       Style handle.
	 * @param string             $relative     Plugin-relative path.
	 * @param array<int, string> $dependencies Style dependencies.
	 * @return void
	 */
	private function enqueue_style( string $handle, string $relative, array $dependencies = array() ): void {
		$path = AGGR_PLUGIN_DIR . $relative;

		if ( ! is_file( $path ) ) {
			return;
		}

		$mtime = filemtime( $path );

		wp_enqueue_style(
			$handle,
			AGGR_PLUGIN_URL . $relative,
			$dependencies,
			false === $mtime ? AGGR_VERSION : (string) $mtime
		);
	}

	/**
	 * Campaign selected in the read-only admin URL.
	 *
	 * @return int
	 */
	private function request_campaign_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation; object authorization occurs before data is returned.
		return isset( $_GET['campaign'] ) ? absint( wp_unslash( $_GET['campaign'] ) ) : 0;
	}

	/**
	 * Page selected in the read-only admin URL.
	 *
	 * @return int
	 */
	private function request_page(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination state.
		return isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
	}

	/**
	 * Search in the read-only admin URL: where Organizations links to, and what
	 * a reload keeps.
	 *
	 * @return string
	 */
	private function request_search(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation; a search of what this capability already lists.
		return isset( $_GET['search'] ) && is_string( $_GET['search'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_GET['search'] ) ), 0, Review_Data::MAX_SEARCH ) : '';
	}

	/**
	 * Filter selected in the read-only admin URL.
	 *
	 * @return string
	 */
	private function request_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation constrained to Review_Data's allowlist.
		$filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : Review_Data::DEFAULT_FILTER;

		return Review_Data::is_filter( $filter ) ? $filter : Review_Data::DEFAULT_FILTER;
	}
}
