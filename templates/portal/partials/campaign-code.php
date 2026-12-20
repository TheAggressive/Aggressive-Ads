<?php
/**
 * The order summary's code: what it saves or paid, or somewhere to enter one.
 *
 * Entered on the review step only. The step before it may hold a package the
 * advertiser has picked and not saved, and a code prices the saved one; the
 * other steps show the saving without the controls.
 *
 * Scope is inherited from the screen, as it is for every partial here.
 *
 * @var array<string, mixed> $aggr_campaign  The campaign being edited.
 * @var string               $aggr_step      Current display step.
 * @var string               $aggr_error_for Field the current error belongs to.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Code_Actions;

$aggr_code = is_array( $aggr_campaign['code'] ?? null ) ? $aggr_campaign['code'] : array();

if ( array() === $aggr_code ) {
	return;
}

$aggr_code_open  = 'review' === $aggr_step && true === $aggr_code['accepts'] && '' !== (string) ( $aggr_campaign['package_name'] ?? '' );
$aggr_code_ends  = true === ( $aggr_code['change']['code_ends'] ?? false );
$aggr_code_error = Code_Actions::FIELD === $aggr_error_for;
?>
<?php if ( '' !== $aggr_code['code'] ) : ?>
	<div class="aggr-summary__code">
		<?php if ( $aggr_code['prepaid'] ) : ?>
			<span>
				<strong><?php echo esc_html( $aggr_code_ends ? __( 'Prepaid code', 'aggressive-ads' ) : __( 'Already paid', 'aggressive-ads' ) ); ?></strong>
				<span class="aggr-summary__sub">
					<?php
					if ( $aggr_code_ends ) {
						esc_html_e( 'Does not cover the new price', 'aggressive-ads' );
					} else {
						printf(
							/* translators: %s: the code's last four characters. */
							esc_html__( 'Nothing more to pay. Code ending %s', 'aggressive-ads' ),
							esc_html( (string) $aggr_code['code'] )
						);
					}
					?>
				</span>
			</span>
		<?php else : ?>
			<span>
				<?php
				printf(
					/* translators: %s: discount code. */
					esc_html__( 'Code %s', 'aggressive-ads' ),
					'<strong>' . esc_html( (string) $aggr_code['code'] ) . '</strong>'
				);
				?>
				<span class="aggr-summary__sub">
					<?php
					if ( $aggr_code_ends ) {
						esc_html_e( 'Does not cover the new price', 'aggressive-ads' );
					} else {
						printf(
							/* translators: 1: amount saved, e.g. USD 45.00. 2: the price before it. */
							esc_html__( '%1$s off %2$s', 'aggressive-ads' ),
							esc_html( (string) $aggr_code['saving'] ),
							esc_html( (string) $aggr_code['list'] )
						);
					}
					?>
				</span>
			</span>
		<?php endif; ?>
		<?php if ( $aggr_code_open ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Code_Actions::REMOVE_ACTION ); ?>">
				<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign['id'] ); ?>">
				<input type="hidden" name="autosave_rev" value="<?php echo esc_attr( (string) $aggr_campaign['autosave_rev'] ); ?>">
				<?php wp_nonce_field( Code_Actions::nonce_action( Code_Actions::REMOVE_ACTION, (int) $aggr_campaign['id'] ), '_wpnonce', false ); ?>
				<button class="aggr-button aggr-button--secondary aggr-button--small" type="submit">
					<?php echo esc_html_x( 'Remove', 'take a discount code off a campaign', 'aggressive-ads' ); ?>
					<span class="aggr-sr"><?php echo esc_html_x( 'code', 'after "Remove": what is removed', 'aggressive-ads' ); ?></span>
				</button>
			</form>
		<?php endif; ?>
	</div>
<?php elseif ( $aggr_code_open ) : ?>
	<?php if ( '' !== $aggr_code['dropped'] ) : ?>
		<p class="aggr-hint">
			<?php
			printf(
				/* translators: %s: discount code, or the last four characters of a prepaid one. */
				esc_html__( 'The code %s does not cover this package, so it was removed.', 'aggressive-ads' ),
				esc_html( (string) $aggr_code['dropped'] )
			);
			?>
		</p>
	<?php endif; ?>
	<?php // Opens itself on a refusal: an error about a field inside a closed fold has nowhere to point. ?>
	<details class="aggr-code" <?php echo $aggr_code_error ? 'open' : ''; ?>>
		<summary><?php esc_html_e( 'Have a code?', 'aggressive-ads' ); ?></summary>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Code_Actions::ENTER_ACTION ); ?>">
			<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign['id'] ); ?>">
			<input type="hidden" name="autosave_rev" value="<?php echo esc_attr( (string) $aggr_campaign['autosave_rev'] ); ?>">
			<?php wp_nonce_field( Code_Actions::nonce_action( Code_Actions::ENTER_ACTION, (int) $aggr_campaign['id'] ), '_wpnonce', false ); ?>
			<div class="aggr-field">
				<label for="<?php echo esc_attr( Code_Actions::FIELD ); ?>"><?php esc_html_e( 'Discount or prepaid code', 'aggressive-ads' ); ?></label>
				<div class="aggr-code__entry">
					<input
						id="<?php echo esc_attr( Code_Actions::FIELD ); ?>"
						name="code"
						type="text"
						maxlength="60"
						required
						autocomplete="off"
						autocapitalize="characters"
						spellcheck="false"
						<?php echo $aggr_code_error ? 'aria-invalid="true"' : ''; ?>
					>
					<button class="aggr-button aggr-button--secondary" type="submit"><?php echo esc_html_x( 'Apply', 'use a discount code', 'aggressive-ads' ); ?></button>
				</div>
			</div>
		</form>
	</details>
<?php endif; ?>
