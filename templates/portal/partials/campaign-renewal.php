<?php
/**
 * Renewing the campaign: run it again from the day it ends.
 *
 * The dates and price come from the renewal workflow's own terms. The price is
 * posted back with the button so a price changed since this page was drawn is
 * refused rather than charged.
 *
 * @package Aggressive\Ads
 *
 * @var array<string, mixed> $aggr_campaign The campaign being viewed.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Renewal_Actions;

$aggr_renewal = is_array( $aggr_campaign['renewal'] ?? null ) ? $aggr_campaign['renewal'] : null;

if ( null === $aggr_renewal ) {
	return;
}

$aggr_campaign_id = (int) $aggr_campaign['id'];
?>
<section class="aggr-panel" aria-labelledby="<?php echo esc_attr( Renewal_Actions::ANCHOR ); ?>">
	<h2 id="<?php echo esc_attr( Renewal_Actions::ANCHOR ); ?>" class="aggr-panel__head" tabindex="-1">
		<?php esc_html_e( 'Renew', 'aggressive-ads' ); ?>
	</h2>

	<?php if ( 'renewed' === $aggr_renewal['state'] ) : ?>
		<?php if ( '' !== (string) $aggr_renewal['renewed_url'] ) : ?>
			<p>
				<?php esc_html_e( 'This campaign has been renewed:', 'aggressive-ads' ); ?>
				<a href="<?php echo esc_url( (string) $aggr_renewal['renewed_url'] ); ?>"><?php echo esc_html( (string) $aggr_renewal['renewed_title'] ); ?></a>
			</p>
		<?php else : ?>
			<p><?php esc_html_e( 'This campaign has been renewed.', 'aggressive-ads' ); ?></p>
		<?php endif; ?>
	<?php else : ?>
		<p><?php esc_html_e( 'Run this campaign again with the same package, ads and links. It goes to the review team like any new campaign.', 'aggressive-ads' ); ?></p>
		<dl class="aggr-facts">
			<div class="aggr-fact">
				<dt><?php esc_html_e( 'Package', 'aggressive-ads' ); ?></dt>
				<dd><?php echo esc_html( (string) $aggr_renewal['package'] ); ?></dd>
			</div>
			<div class="aggr-fact">
				<dt><?php esc_html_e( 'Runs', 'aggressive-ads' ); ?></dt>
				<dd>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: start date. 2: end date. */
							__( '%1$s to %2$s', 'aggressive-ads' ),
							(string) $aggr_renewal['start_text'],
							(string) $aggr_renewal['end_text']
						)
					);
					?>
				</dd>
			</div>
			<div class="aggr-fact">
				<dt><?php esc_html_e( 'Price', 'aggressive-ads' ); ?></dt>
				<dd><?php echo esc_html( (string) $aggr_renewal['price_text'] ); ?></dd>
			</div>
		</dl>
		<?php if ( '' !== (string) $aggr_renewal['expires_text'] ) : ?>
			<p class="aggr-hint">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: date the offer closes. */
						__( 'This offer is open until %s.', 'aggressive-ads' ),
						(string) $aggr_renewal['expires_text']
					)
				);
				?>
			</p>
		<?php endif; ?>
		<div class="aggr-actions">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Renewal_Actions::ACCEPT_ACTION ); ?>">
				<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign_id ); ?>">
				<input type="hidden" name="price_minor" value="<?php echo esc_attr( (string) (int) $aggr_renewal['price_minor'] ); ?>">
				<?php wp_nonce_field( Renewal_Actions::nonce_action( Renewal_Actions::ACCEPT_ACTION, $aggr_campaign_id ) ); ?>
				<button class="aggr-button" type="submit">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: price. */
							__( 'Renew for %s', 'aggressive-ads' ),
							(string) $aggr_renewal['price_text']
						)
					);
					?>
				</button>
			</form>
			<?php if ( true === $aggr_renewal['can_decline'] ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( Renewal_Actions::DECLINE_ACTION ); ?>">
					<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign_id ); ?>">
					<?php wp_nonce_field( Renewal_Actions::nonce_action( Renewal_Actions::DECLINE_ACTION, $aggr_campaign_id ) ); ?>
					<button class="aggr-button aggr-button--secondary" type="submit"><?php esc_html_e( 'No thanks', 'aggressive-ads' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</section>
