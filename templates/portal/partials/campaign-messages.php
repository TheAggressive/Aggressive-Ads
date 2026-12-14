<?php
/**
 * The campaign's conversation with the review team.
 *
 * Only advertiser-visible messages reach this template: the view model reads
 * them through a query restricted to this campaign's organization and to
 * `visibility = 'advertiser'`. Bodies are plain text, escaped here, with the
 * writer's line breaks kept by CSS rather than by markup.
 *
 * @package Aggressive\Ads
 *
 * @var array<string, mixed> $aggr_campaign The campaign being viewed.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Message_Actions;
use Aggressive\Ads\Repository\Campaign_Message_Repository;

$aggr_thread      = is_array( $aggr_campaign['messages'] ?? null ) ? $aggr_campaign['messages'] : array();
$aggr_items       = is_array( $aggr_thread['items'] ?? null ) ? $aggr_thread['items'] : array();
$aggr_campaign_id = (int) $aggr_campaign['id'];
?>
<section class="aggr-panel" aria-labelledby="<?php echo esc_attr( Message_Actions::ANCHOR ); ?>">
	<h2 id="<?php echo esc_attr( Message_Actions::ANCHOR ); ?>" class="aggr-panel__head" tabindex="-1">
		<?php esc_html_e( 'Messages', 'aggressive-ads' ); ?>
	</h2>

	<?php if ( '' !== (string) ( $aggr_thread['older_url'] ?? '' ) ) : ?>
		<p><a href="<?php echo esc_url( (string) $aggr_thread['older_url'] ); ?>"><?php esc_html_e( 'Show earlier messages', 'aggressive-ads' ); ?></a></p>
	<?php endif; ?>

	<?php if ( array() === $aggr_items ) : ?>
		<p class="aggr-hint"><?php esc_html_e( 'No messages yet. Ask the review team anything about this campaign.', 'aggressive-ads' ); ?></p>
	<?php else : ?>
		<ol class="aggr-messages__list">
			<?php foreach ( $aggr_items as $aggr_message ) : ?>
				<li class="aggr-message<?php echo true === $aggr_message['from_team'] ? ' aggr-message--team' : ''; ?>">
					<p class="aggr-message__meta">
						<strong><?php echo esc_html( (string) $aggr_message['author'] ); ?></strong>
						<span><?php echo esc_html( (string) $aggr_message['at_text'] ); ?></span>
					</p>
					<?php if ( true === $aggr_message['redacted'] ) : ?>
						<p class="aggr-message__body aggr-quiet"><?php esc_html_e( 'This message was removed.', 'aggressive-ads' ); ?></p>
					<?php else : ?>
						<p class="aggr-message__body"><?php echo esc_html( (string) $aggr_message['body'] ); ?></p>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ol>
	<?php endif; ?>

	<form class="aggr-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="<?php echo esc_attr( Message_Actions::POST_ACTION ); ?>">
		<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign_id ); ?>">
		<?php wp_nonce_field( Message_Actions::nonce_action( $aggr_campaign_id ) ); ?>
		<div class="aggr-field">
			<label for="aggr-message-body"><?php esc_html_e( 'Message the review team', 'aggressive-ads' ); ?></label>
			<textarea id="aggr-message-body" name="body" rows="3" maxlength="<?php echo esc_attr( (string) Campaign_Message_Repository::MAX_BODY ); ?>" required></textarea>
		</div>
		<button class="aggr-button" type="submit"><?php esc_html_e( 'Send message', 'aggressive-ads' ); ?></button>
	</form>
</section>
