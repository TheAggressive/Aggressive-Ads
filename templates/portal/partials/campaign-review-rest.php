<?php
/**
 * The rest of the wizard's last step, below the order total: the ads in place
 * on a page, the notes, and the button that sends the campaign.
 *
 * Scope is inherited from the screen, as it is for every partial here.
 *
 * @var array<string, mixed>             $aggr_campaign     The campaign being edited.
 * @var array<int, array<string, mixed>> $aggr_creatives    Creatives to preview.
 * @var array<int, array<string, mixed>> $aggr_slots        Placements and the creatives on each.
 * @var bool                             $aggr_review_ready Whether every submission check passes.
 * @var string                           $aggr_campaign_url This campaign's portal URL.
 * @var array{labels: array<int, array{class: string, text: string}>} $aggr_cta The step's action, decided by the order summary.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Portal\Campaign_Nonces;

$aggr_check_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
?>
<div class="aggr-form aggr-review">
	<section class="aggr-step-card aggr-review-preview" aria-labelledby="aggr-review-preview-heading">
		<div class="aggr-ads-section__head">
			<div>
				<h3 id="aggr-review-preview-heading"><?php esc_html_e( 'See it on the page', 'aggressive-ads' ); ?></h3>
				<p class="aggr-hint">
					<?php
					printf(
						/* translators: %s: the site's name. */
						esc_html__( 'Your ads in their placements on a %s article.', 'aggressive-ads' ),
						esc_html( get_bloginfo( 'name' ) )
					);
					?>
				</p>
			</div>
			<?php
			/*
			 * Two radios, not two buttons: choosing a width changes only how the
			 * sketch below is drawn, so it needs no script and no request, and
			 * the browser keeps the choice in the group like any other. The
			 * stylesheet reads which one is checked.
			 */
			?>
			<fieldset class="aggr-segmented aggr-segmented--choice" aria-describedby="aggr-preview-note">
				<legend class="aggr-sr"><?php esc_html_e( 'Preview width', 'aggressive-ads' ); ?></legend>
				<label>
					<input class="aggr-sr" type="radio" name="aggr-preview-width" value="desktop" checked>
					<span><?php esc_html_e( 'Desktop', 'aggressive-ads' ); ?></span>
				</label>
				<label>
					<input class="aggr-sr" type="radio" name="aggr-preview-width" value="mobile">
					<span><?php esc_html_e( 'Mobile', 'aggressive-ads' ); ?></span>
				</label>
			</fieldset>
			<span id="aggr-preview-note" class="aggr-sr"><?php esc_html_e( 'An illustration of the page. The list below names every ad.', 'aggressive-ads' ); ?></span>
		</div>

		<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-page-preview.php'; ?>

		<div class="aggr-review-creatives">
			<?php foreach ( $aggr_creatives as $aggr_creative ) : ?>
				<article class="aggr-review-creative">
					<div class="aggr-review-creative__preview"><img src="<?php echo esc_url( (string) $aggr_creative['preview'] ); ?>" alt="<?php echo esc_attr( (string) $aggr_creative['alt_text'] ); ?>" loading="lazy"></div>
					<div>
						<h4><?php echo esc_html( (string) $aggr_creative['placement'] ); ?></h4>
						<p><?php echo esc_html( (string) $aggr_creative['dimensions'] ); ?></p>
						<p class="aggr-table__url"><?php echo esc_html( (string) $aggr_creative['click_url'] ); ?></p>
					</div>
				</article>
			<?php endforeach; ?>
		</div>
	</section>

	<?php if ( $aggr_review_ready ) : ?>
		<section class="aggr-step-card aggr-submit-card" aria-labelledby="aggr-submit-heading">
			<form id="aggr-submit-form" class="aggr-submit" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Campaign_Actions::SUBMIT_ACTION ); ?>">
				<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign['id'] ); ?>">
				<input type="hidden" name="autosave_rev" value="<?php echo esc_attr( (string) $aggr_campaign['autosave_rev'] ); ?>">
				<?php // The total on screen, which is what submitting agrees to. ?>
				<input type="hidden" name="total_minor" value="<?php echo esc_attr( (string) (int) $aggr_campaign['budget_cents'] ); ?>">
				<input type="hidden" name="total_currency" value="<?php echo esc_attr( (string) $aggr_campaign['currency'] ); ?>">
				<?php wp_nonce_field( Campaign_Nonces::submit_nonce_action( (int) $aggr_campaign['id'] ) ); ?>

				<?php
				/*
				 * Posted by the submit button rather than autosaved as you type.
				 * Autosave runs on a 600ms debounce, and the gap between the last
				 * keystroke and the click is exactly where a note typed quickly
				 * would be lost. Submitting it with the transition closes it.
				 *
				 * Folded, because most campaigns need no note; open when there is
				 * one, so nobody submits words they have forgotten they wrote.
				 * A folded field still posts.
				 */
				?>
				<details class="aggr-notes" <?php echo '' !== (string) $aggr_campaign['advertiser_notes'] ? 'open' : ''; ?>>
					<summary>
						<h3 id="aggr-submit-heading"><?php esc_html_e( 'Notes for the review team', 'aggressive-ads' ); ?></h3>
						<span class="aggr-notes__add"><?php esc_html_e( 'Add a note (optional)', 'aggressive-ads' ); ?></span>
					</summary>
					<div class="aggr-field">
						<label class="aggr-sr" for="aggr-advertiser-notes"><?php esc_html_e( 'Notes for the review team', 'aggressive-ads' ); ?></label>
						<textarea id="aggr-advertiser-notes" name="advertiser_notes" rows="4" maxlength="2000" placeholder="<?php esc_attr_e( 'Anything that helps the team review this campaign.', 'aggressive-ads' ); ?>"><?php echo esc_textarea( (string) $aggr_campaign['advertiser_notes'] ); ?></textarea>
					</div>
				</details>

				<div class="aggr-form__actions">
					<a class="aggr-button aggr-button--secondary" href="<?php echo esc_url( add_query_arg( 'step', 'creative', $aggr_campaign_url ) ); ?>"><?php esc_html_e( 'Back to ads', 'aggressive-ads' ); ?></a>
					<button class="aggr-button aggr-wizard__primary" type="submit"><?php echo esc_html( $aggr_cta['labels'][0]['text'] ); ?></button>
				</div>
			</form>
		</section>
	<?php else : ?>
		<div class="aggr-form__actions">
			<a class="aggr-button aggr-button--secondary" href="<?php echo esc_url( add_query_arg( 'step', 'creative', $aggr_campaign_url ) ); ?>"><?php esc_html_e( 'Back to ads', 'aggressive-ads' ); ?></a>
		</div>
	<?php endif; ?>

	<ul class="aggr-nextsteps">
		<li>
			<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V8a4 4 0 0 1 8 0v3"/></svg>
			<span><?php esc_html_e( 'Editing pauses while the campaign is in review.', 'aggressive-ads' ); ?></span>
		</li>
		<li>
			<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M9 14L4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 0 12h-3"/></svg>
			<span><?php esc_html_e( 'Withdraw it any time before a reviewer starts.', 'aggressive-ads' ); ?></span>
		</li>
		<li>
			<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 16v-5a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 21h4"/></svg>
			<span><?php esc_html_e( 'You are notified if changes are needed.', 'aggressive-ads' ); ?></span>
		</li>
	</ul>
</div>
