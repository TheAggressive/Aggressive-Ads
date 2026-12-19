<?php
/**
 * What an advertiser does next: finish what is waiting, start a campaign, or
 * run an earlier one again.
 *
 * Its own file because the dashboard draws it in one of two places — above the
 * reports with nothing running, beside the campaign list otherwise — and never
 * in both.
 *
 * Scope is inherited from the dashboard.
 *
 * @var array{rows: list<array<string, mixed>>, total: int} $aggr_attention      Campaigns waiting on the advertiser.
 * @var array<int, array<string, mixed>>                    $aggr_start_packages Packages to start from, or none.
 * @var list<array<string, mixed>>                          $aggr_finished       Finished campaigns to run again, or none.
 * @var string                                              $aggr_list_url       The campaign list.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Domain\Campaign_Filter;
use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Portal\Campaign_Nonces;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;
?>
<?php if ( $aggr_attention['total'] > 0 ) : ?>
	<section class="aggr-summary aggr-attention" aria-labelledby="aggr-attention-heading">
		<div class="aggr-summary__head">
			<h2 id="aggr-attention-heading" class="aggr-eyebrow"><?php esc_html_e( 'Needs your attention', 'aggressive-ads' ); ?></h2>
			<span class="aggr-pill aggr-pill--pending"><?php echo esc_html( number_format_i18n( $aggr_attention['total'] ) ); ?></span>
		</div>
		<ul class="aggr-attention__list">
			<?php foreach ( array_slice( $aggr_attention['rows'], 0, 5 ) as $aggr_waiting ) : ?>
				<li class="aggr-attention__item">
					<span class="aggr-attention__name"><?php echo esc_html( $aggr_waiting['title'] ); ?></span>
					<span class="aggr-hint"><?php echo esc_html( $aggr_waiting['reason'] ); ?></span>
					<a class="aggr-attention__action" href="<?php echo esc_url( $aggr_waiting['url'] ); ?>"><?php echo esc_html( $aggr_waiting['action'] ); ?><span class="aggr-sr">: <?php echo esc_html( $aggr_waiting['title'] ); ?></span></a>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( $aggr_attention['total'] > 5 ) : ?>
			<a class="aggr-panel__link" href="<?php echo esc_url( add_query_arg( 'status', Campaign_Filter::ATTENTION, $aggr_list_url ) ); ?>">
				<?php
				printf(
					/* translators: %s: number of further campaigns needing attention. */
					esc_html( _n( 'And %s more', 'And %s more', $aggr_attention['total'] - 5, 'aggressive-ads' ) ),
					esc_html( number_format_i18n( $aggr_attention['total'] - 5 ) )
				);
				?>
			</a>
		<?php endif; ?>
	</section>
<?php endif; ?>

<?php
/*
 * **Choosing what to buy starts the campaign.** Each package posts the create
 * action with its id, and the draft opens on the dates. One form with a submit
 * button per package: the button pressed posts its own `package_id`, and one
 * nonce serves them all.
 */
?>
<?php if ( array() !== $aggr_start_packages ) : ?>
	<section class="aggr-summary" aria-labelledby="aggr-start-heading">
		<div>
			<h2 id="aggr-start-heading" class="aggr-eyebrow"><?php esc_html_e( 'Start a campaign', 'aggressive-ads' ); ?></h2>
			<p class="aggr-hint"><?php esc_html_e( 'Pick a package. Dates and ads come next.', 'aggressive-ads' ); ?> <a href="<?php echo esc_url( Routes::url( Request::ROUTE_INVENTORY ) ); ?>"><?php esc_html_e( 'Browse inventory and check dates', 'aggressive-ads' ); ?></a></p>
		</div>

		<form class="aggr-start" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Campaign_Actions::CREATE_ACTION ); ?>">
			<?php wp_nonce_field( Campaign_Actions::CREATE_ACTION ); ?>
			<?php foreach ( $aggr_start_packages as $aggr_start_package ) : ?>
				<button class="aggr-start__choice" type="submit" name="package_id" value="<?php echo esc_attr( (string) $aggr_start_package['id'] ); ?>">
					<span class="aggr-start__text">
						<span class="aggr-start__name"><?php echo esc_html( (string) $aggr_start_package['name'] ); ?></span>
						<span class="aggr-start__meta">
							<?php
							printf(
								/* translators: 1: duration, e.g. 30 days. 2: number of ad sizes. */
								esc_html( _n( '%1$s · %2$d size', '%1$s · %2$d sizes', count( $aggr_start_package['sizes'] ), 'aggressive-ads' ) ),
								esc_html( (string) $aggr_start_package['duration'] ),
								(int) count( $aggr_start_package['sizes'] )
							);
							?>
						</span>
					</span>
					<span class="aggr-start__price"><?php echo esc_html( (string) $aggr_start_package['price'] ); ?></span>
				</button>
			<?php endforeach; ?>
		</form>
	</section>
<?php endif; ?>

<?php if ( array() !== $aggr_finished ) : ?>
	<section class="aggr-summary" aria-labelledby="aggr-again-heading">
		<div>
			<h2 id="aggr-again-heading" class="aggr-eyebrow"><?php esc_html_e( 'Run a past campaign again', 'aggressive-ads' ); ?></h2>
			<p class="aggr-hint"><?php esc_html_e( 'Keeps the package, ads and links, at today’s price. You choose new dates.', 'aggressive-ads' ); ?></p>
		</div>

		<div class="aggr-start">
			<?php foreach ( $aggr_finished as $aggr_past ) : ?>
				<?php // A form each: the nonce names the campaign it may copy. ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( Campaign_Actions::COPY_ACTION ); ?>">
					<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) (int) $aggr_past['id'] ); ?>">
					<?php wp_nonce_field( Campaign_Nonces::copy_nonce_action( (int) $aggr_past['id'] ) ); ?>
					<button class="aggr-start__choice" type="submit">
						<span class="aggr-start__text">
							<span class="aggr-start__name"><?php echo esc_html( (string) $aggr_past['title'] ); ?></span>
							<span class="aggr-start__meta"><?php echo esc_html( implode( ' · ', array_filter( array( (string) $aggr_past['package'], (string) $aggr_past['schedule'] ) ) ) ); ?></span>
						</span>
						<span class="aggr-start__again"><?php esc_html_e( 'Run again', 'aggressive-ads' ); ?></span>
					</button>
				</form>
			<?php endforeach; ?>
		</div>
	</section>
<?php endif; ?>
