<?php
/**
 * Portal dialog overlays — one host, shared chrome.
 *
 * Included from a campaign screen with `$aggr_overlays`. Enqueues the dialog
 * store and prints in wp_footer, outside .aggr-shell, so inert on the page
 * root does not trap the dialog. No-JS uses :target on each overlay id.
 *
 * @package Aggressive\Ads
 *
 * @var array<string, mixed> $aggr_campaign Campaign row.
 * @var list<array{kind: string, id: string, creative: array<string, mixed>, placement?: string, close_href?: string}> $aggr_overlays Dialog specs. close_href is an element id, without '#'.
 * @var bool                 $aggr_overlay_print When true, render markup (footer). When absent, enqueue.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Assets\Assets;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Portal\Creative_Actions;
use Aggressive\Ads\Portal\Creative_Feedback;
use Aggressive\Ads\Workflow\Campaign_Action_Requests;

$aggr_campaign = isset( $aggr_campaign ) && is_array( $aggr_campaign ) ? $aggr_campaign : array();
$aggr_overlays = isset( $aggr_overlays ) && is_array( $aggr_overlays ) ? $aggr_overlays : array();

if ( array() === $aggr_overlays ) {
	return;
}

if ( true !== ( $aggr_overlay_print ?? false ) ) {
	// A second require of this file would register a second footer and print every dialog twice.
	$aggr_overlays_enqueued = true;
	$aggr_dialog_state      = array();

	foreach ( $aggr_overlays as $aggr_queued ) {
		if ( ! is_array( $aggr_queued ) ) {
			continue;
		}

		$aggr_dialog_id = (string) ( $aggr_queued['id'] ?? '' );

		if ( '' === $aggr_dialog_id ) {
			continue;
		}

		/*
		 * Always closed here. Reopening after a refused save is done with a
		 * URL fragment instead — see `Creative_Feedback::error_fragment()`.
		 * Seeding this `true` looked equivalent and was not: `bootDialog()`
		 * only calls `openDialog()` when the state is still closed, so a
		 * dialog marked open here got no focus trap, no `inert` on the
		 * shell and no `.is-open` class — it did not open at all.
		 */
		$aggr_dialog_state[ $aggr_dialog_id ] = array(
			'isOpen'            => false,
			'animationDuration' => 200,
		);
	}

	if ( array() === $aggr_dialog_state ) {
		return;
	}

	Plugin::instance()->container()->get( Assets::class )->enqueue_dialog( $aggr_dialog_state );

	$aggr_campaign_for_footer = $aggr_campaign;
	$aggr_overlays_for_footer = $aggr_overlays;

	add_action(
		'wp_footer',
		static function () use ( $aggr_campaign_for_footer, $aggr_overlays_for_footer ): void {
			$aggr_campaign      = $aggr_campaign_for_footer;
			$aggr_overlays      = $aggr_overlays_for_footer;
			$aggr_overlay_print = true;
			require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-overlays.php';
		},
		5
	);

	return;
}
?>
<div
	class="aggr-overlays"
	data-wp-interactive="<?php echo esc_attr( Assets::DIALOG_STORE ); ?>"
>
	<?php foreach ( $aggr_overlays as $aggr_overlay ) : ?>
		<?php
		if ( ! is_array( $aggr_overlay ) ) {
			continue;
		}

		$aggr_kind      = (string) ( $aggr_overlay['kind'] ?? '' );
		$aggr_dialog_id = (string) ( $aggr_overlay['id'] ?? '' );
		$aggr_creative  = is_array( $aggr_overlay['creative'] ?? null ) ? $aggr_overlay['creative'] : array();
		$aggr_placement = (string) ( $aggr_overlay['placement'] ?? ( $aggr_creative['placement'] ?? '' ) );

		/*
		 * `add` has no creative behind it — it is the form for the creative
		 * that does not exist yet — and `request` asks about the campaign.
		 * The creative check has to skip both rather than dropping the dialog.
		 */
		$aggr_slot = is_array( $aggr_overlay['slot'] ?? null ) ? $aggr_overlay['slot'] : array();

		// The footer closure carries only the campaign and the specs, so a body
		// that marks its own invalid field has to be told which one that is.
		$aggr_creative_error_for = (string) ( $aggr_overlay['error_for'] ?? '' );

		if ( '' === $aggr_dialog_id || ! in_array( $aggr_kind, array( 'preview', 'remove', 'replace', 'window', 'destination', 'artwork', 'add', 'request' ), true ) ) {
			continue;
		}

		/*
		 * `request` is the other kind with no creative: it asks staff to pause,
		 * restart or cancel the campaign. An empty option list means the
		 * advertiser can already do the thing, so there is no dialog.
		 */
		$aggr_request_options = array();

		if ( 'request' === $aggr_kind ) {
			$aggr_request_options = is_array( $aggr_campaign['requestable_actions'] ?? null ) ? $aggr_campaign['requestable_actions'] : array();

			if ( array() === $aggr_request_options ) {
				continue;
			}
		} elseif ( 'add' === $aggr_kind ? array() === $aggr_slot : array() === $aggr_creative ) {
			continue;
		}

		$aggr_request_prompt     = '';
		$aggr_request_error      = '';
		$aggr_request_error_code = '';
		$aggr_describedby        = '';

		if ( 'request' === $aggr_kind ) {
			$aggr_request_prompt     = Campaign_Action_Requests::prompt_label( $aggr_request_options );
			$aggr_request_error_code = (string) ( $aggr_overlay['error_code'] ?? '' );

			if ( in_array( $aggr_request_error_code, Campaign_Action_Requests::FORM_ERROR_CODES, true ) ) {
				$aggr_request_error = Campaign_Actions::error_message( $aggr_request_error_code );
				$aggr_describedby   = $aggr_dialog_id . '-error';
			}
		}

		$aggr_close_href     = (string) ( $aggr_overlay['close_href'] ?? 'aggr-details-heading' );
		$aggr_label_id       = $aggr_dialog_id . '-label';
		$aggr_is_preview     = 'preview' === $aggr_kind;
		$aggr_dialog_context = wp_interactivity_data_wp_context(
			array(
				'dialogId' => $aggr_dialog_id,
			)
		);
		$aggr_opened_label   = match ( $aggr_kind ) {
			'preview' => sprintf(
				/* translators: %s: placement name. */
				__( 'Preview dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
			'remove'  => sprintf(
				/* translators: %s: placement name. */
				__( 'Remove creative dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
			'window'  => sprintf(
				/* translators: %s: placement name. */
				__( 'Run dates dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
			'destination' => sprintf(
				/* translators: %s: placement name. */
				__( 'Destination dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
			'artwork' => sprintf(
				/* translators: %s: placement name. */
				__( 'Replace artwork dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
			'add'     => sprintf(
				/* translators: %s: placement name. */
				__( 'Add creative dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
			'request' => sprintf(
				/* translators: %s: what was asked, e.g. Pause or cancel. */
				__( '%s dialog opened', 'aggressive-ads' ),
				$aggr_request_prompt
			),
			default   => sprintf(
				/* translators: %s: placement name. */
				__( 'Update ad dialog opened for %s', 'aggressive-ads' ),
				$aggr_placement
			),
		};
	?>
		<div
			id="<?php echo esc_attr( $aggr_dialog_id ); ?>"
			class="aggr-overlay<?php echo $aggr_is_preview ? ' aggr-overlay--preview' : ''; ?>"
			data-dialog-id="<?php echo esc_attr( $aggr_dialog_id ); ?>"
			<?php echo $aggr_dialog_context; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_interactivity_data_wp_context(). ?>
			data-wp-init="actions.init"
		>
			<div
				class="aggr-overlay__backdrop"
				data-aggr-dialog-close
				aria-hidden="true"
			></div>

			<div
				class="aggr-overlay__panel"
				role="dialog"
				aria-modal="true"
				aria-labelledby="<?php echo esc_attr( $aggr_label_id ); ?>"
				<?php if ( '' !== $aggr_describedby ) : ?>
					aria-describedby="<?php echo esc_attr( $aggr_describedby ); ?>"
				<?php endif; ?>
				tabindex="-1"
			>
				<div class="aggr-overlay__header">
					<h2 id="<?php echo esc_attr( $aggr_label_id ); ?>" class="aggr-overlay__title">
						<?php
						if ( 'preview' === $aggr_kind ) {
							printf(
								/* translators: %s: placement name. */
								esc_html__( 'Preview %s', 'aggressive-ads' ),
								esc_html( $aggr_placement )
							);
						} elseif ( 'remove' === $aggr_kind ) {
							esc_html_e( 'Remove this creative?', 'aggressive-ads' );
						} elseif ( 'window' === $aggr_kind ) {
							esc_html_e( 'Custom run dates', 'aggressive-ads' );
						} elseif ( 'destination' === $aggr_kind ) {
							esc_html_e( 'Edit destination', 'aggressive-ads' );
						} elseif ( 'artwork' === $aggr_kind ) {
							esc_html_e( 'Replace artwork', 'aggressive-ads' );
						} elseif ( 'add' === $aggr_kind ) {
							printf(
								/* translators: %s: placement name. */
								esc_html__( 'Add a creative to %s', 'aggressive-ads' ),
								esc_html( $aggr_placement )
							);
						} elseif ( 'request' === $aggr_kind ) {
							echo esc_html( $aggr_request_prompt );
						} else {
							printf(
								/* translators: %s: placement name. */
								esc_html__( 'Update %s', 'aggressive-ads' ),
								esc_html( $aggr_placement )
							);
						}
						?>
					</h2>
					<a
						class="aggr-overlay__close"
						href="#<?php echo esc_attr( $aggr_close_href ); ?>"
						aria-label="<?php esc_attr_e( 'Close', 'aggressive-ads' ); ?>"
						data-aggr-dialog-close
					>
						<?php
						$aggr_icon = 'close';
						require AGGR_PLUGIN_DIR . 'templates/portal/partials/icon.php';
						?>
					</a>
				</div>

				<div class="aggr-overlay__body">
					<?php if ( 'preview' === $aggr_kind ) : ?>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-device-preview.php'; ?>
					<?php elseif ( 'window' === $aggr_kind ) : ?>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-window.php'; ?>
					<?php elseif ( 'destination' === $aggr_kind ) : ?>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-destination.php'; ?>
					<?php elseif ( 'artwork' === $aggr_kind ) : ?>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-artwork.php'; ?>
					<?php elseif ( 'add' === $aggr_kind ) : ?>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-upload-form.php'; ?>
					<?php elseif ( 'request' === $aggr_kind ) : ?>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-request-form.php'; ?>
					<?php elseif ( 'remove' === $aggr_kind ) : ?>
						<p class="aggr-hint">
							<?php esc_html_e( 'This removes the file from the campaign. You can upload a replacement afterwards.', 'aggressive-ads' ); ?>
						</p>

						<form class="aggr-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Creative_Actions::REMOVE_ACTION ); ?>">
							<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) ( $aggr_campaign['id'] ?? '' ) ); ?>">
							<input type="hidden" name="creative_id" value="<?php echo esc_attr( (string) $aggr_creative['id'] ); ?>">
							<?php wp_nonce_field( Creative_Actions::remove_nonce_action( (int) $aggr_creative['id'] ) ); ?>
							<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-same-file-remove.php'; ?>

							<div class="aggr-overlay__actions">
								<a
									class="aggr-button aggr-button--secondary"
									href="#<?php echo esc_attr( $aggr_close_href ); ?>"
									data-aggr-dialog-close
								>
									<?php esc_html_e( 'Cancel', 'aggressive-ads' ); ?>
								</a>
								<button class="aggr-button aggr-button--danger" type="submit"><?php esc_html_e( 'Remove creative', 'aggressive-ads' ); ?></button>
							</div>
						</form>
					<?php else : ?>
						<p class="aggr-hint">
							<?php esc_html_e( 'The current ad keeps running until staff approve this replacement.', 'aggressive-ads' ); ?>
						</p>
						<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-same-file-note.php'; ?>

						<form class="aggr-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" enctype="multipart/form-data">
							<input type="hidden" name="action" value="<?php echo esc_attr( Creative_Actions::REPLACE_ACTION ); ?>">
							<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) ( $aggr_campaign['id'] ?? '' ) ); ?>">
							<input type="hidden" name="creative_id" value="<?php echo esc_attr( (string) $aggr_creative['id'] ); ?>">
							<?php wp_nonce_field( Creative_Actions::replace_nonce_action( (int) $aggr_creative['id'] ) ); ?>

							<div class="aggr-field">
								<label for="aggr-replacement-file-<?php echo esc_attr( (string) $aggr_creative['id'] ); ?>"><?php esc_html_e( 'Replacement ad creative (optional)', 'aggressive-ads' ); ?></label>
								<?php
								/*
								 * Optional, and that is the point of this dialog's own
								 * heading: it offers to change the creative *or* the
								 * destination, and requiring a file made the second half
								 * of that sentence untrue. Leaving it empty stages a
								 * text-only revision, which is reviewed the same way and
								 * keeps the current ad serving meanwhile.
								 */
								?>
								<input id="aggr-replacement-file-<?php echo esc_attr( (string) $aggr_creative['id'] ); ?>" name="file" type="file" accept="<?php echo esc_attr( Upload_Rules::accept_attribute() . ( current_user_can( \Aggressive\Ads\Security\Capabilities::REVIEW_CAMPAIGNS ) ? ',.zip,.xml' : '' ) ); ?>">
								<?php
								$aggr_rendition_placement = (int) ( $aggr_creative['placement_id'] ?? 0 );
								$aggr_rendition_key       = 'replacement-' . $aggr_creative['id'];
								require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-renditions.php';
								require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-rich-fallback.php';
								?>
								<p class="aggr-hint">
									<?php
									printf(
										/* translators: 1: required creative dimensions, for example 728x90. 2: the accepted image formats, e.g. JPEG, PNG, GIF. */
										esc_html__( 'Exactly %1$s. %2$s. Leave this empty to change only the destination.', 'aggressive-ads' ),
										esc_html( (string) $aggr_creative['size'] ),
										esc_html( Upload_Rules::type_list() )
									);
									?>
								</p>
							</div>

							<div class="aggr-field">
								<label for="aggr-replacement-url-<?php echo esc_attr( (string) $aggr_creative['id'] ); ?>"><?php esc_html_e( 'Destination URL', 'aggressive-ads' ); ?></label>
								<input id="aggr-replacement-url-<?php echo esc_attr( (string) $aggr_creative['id'] ); ?>" name="click_url" type="url" value="<?php echo esc_attr( (string) $aggr_creative['click_url'] ); ?>" required>
							</div>

							<div class="aggr-overlay__actions">
								<a
									class="aggr-button aggr-button--secondary"
									href="#<?php echo esc_attr( $aggr_close_href ); ?>"
									data-aggr-dialog-close
								>
									<?php esc_html_e( 'Cancel', 'aggressive-ads' ); ?>
								</a>
								<button class="aggr-button" type="submit"><?php esc_html_e( 'Submit for review', 'aggressive-ads' ); ?></button>
							</div>
						</form>
					<?php endif; ?>
				</div>
			</div>

			<div
				class="aggr-overlay__announcer"
				data-label="<?php echo esc_attr( $aggr_opened_label ); ?>"
				aria-live="polite"
			></div>
		</div>
		<?php
		unset( $aggr_dialog_context, $aggr_opened_label, $aggr_label_id, $aggr_is_preview, $aggr_request_options, $aggr_request_prompt, $aggr_request_error, $aggr_request_error_code, $aggr_describedby );
		?>
	<?php endforeach; ?>
</div>
