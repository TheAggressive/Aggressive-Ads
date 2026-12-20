<?php
/**
 * Says that the package's price has moved since the draft was saved.
 *
 * On every step rather than only the last, so nobody uploads a set of ads
 * before finding out. It asks for nothing here: the total and the submit
 * button carry the new price, and pressing it is the agreement.
 *
 * Scope is inherited from the screen, as it is for every partial here.
 *
 * @var array<string, mixed> $aggr_campaign     The campaign being edited.
 * @var string               $aggr_campaign_url This campaign's portal URL.
 * @var string               $aggr_step         Current display step.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aggr_moved = is_array( $aggr_campaign['price_change'] ?? null ) ? $aggr_campaign['price_change'] : array();

if ( array() === $aggr_moved ) {
	return;
}
?>
<section class="aggr-notice" aria-labelledby="aggr-price-change-heading">
	<h2 id="aggr-price-change-heading" class="aggr-notice__head">
		<?php
		echo esc_html(
			match ( $aggr_moved['direction'] ) {
				'up'    => __( 'This package’s price went up', 'aggressive-ads' ),
				'down'  => __( 'This package’s price went down', 'aggressive-ads' ),
				default => __( 'This package’s price changed', 'aggressive-ads' ),
			}
		);
		?>
	</h2>
	<p>
		<?php
		printf(
			/* translators: 1: price when the draft was saved, e.g. USD 450.00. 2: price now. */
			esc_html__( 'It was %1$s when you saved this draft and is %2$s now. You only agree to the new price when you submit.', 'aggressive-ads' ),
			esc_html( (string) $aggr_moved['from'] ),
			'<strong>' . esc_html( (string) $aggr_moved['to'] ) . '</strong>'
		);
		?>
		<?php if ( 'details' !== $aggr_step ) : ?>
			<a href="<?php echo esc_url( add_query_arg( 'step', 'details', $aggr_campaign_url ) . '#aggr-packages' ); ?>"><?php esc_html_e( 'Compare packages', 'aggressive-ads' ); ?></a>
		<?php endif; ?>
	</p>
</section>
