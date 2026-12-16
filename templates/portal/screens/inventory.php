<?php
/**
 * Browse packages, assess a dated request, and continue through campaign review.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Inventory_Actions;
use Aggressive\Ads\Portal\Inventory_View_Data;
use Aggressive\Ads\Portal\Proposal_Actions;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;

// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only query fields are strictly typed and validated by the view's shared parser; GET never creates a campaign or reservation.
$aggr_inventory = Plugin::instance()->container()->get( Inventory_View_Data::class )->view( $_GET );
?>
<div class="aggr-pagehead">
	<div><p class="aggr-eyebrow"><?php esc_html_e( 'Inventory', 'aggressive-ads' ); ?></p>
	<h1 class="aggr-title"><?php esc_html_e( 'Browse advertising', 'aggressive-ads' ); ?></h1>
	<p class="aggr-lede"><?php esc_html_e( 'Choose a package and dates, then prepare a campaign request for review.', 'aggressive-ads' ); ?></p></div>
</div>
<?php if ( is_wp_error( $aggr_inventory ) ) : ?>
	<p role="alert"><?php echo esc_html( $aggr_inventory->get_error_message() ); ?></p>
<?php elseif ( array() === $aggr_inventory['packages'] ) : ?>
	<div class="aggr-empty"><p class="aggr-empty__title"><?php esc_html_e( 'No packages are available', 'aggressive-ads' ); ?></p>
	<p><?php esc_html_e( 'Please get in touch with the publisher to discuss advertising.', 'aggressive-ads' ); ?></p></div>
<?php else : ?>
	<section class="aggr-panel aggr-panel--padded" aria-labelledby="aggr-inventory-request">
		<h2 id="aggr-inventory-request"><?php esc_html_e( 'Check your dates', 'aggressive-ads' ); ?></h2>
		<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict equality allowlists one fixed PRG display flag; no user-supplied sentence is rendered. ?>
		<?php if ( '1' === ( $_GET['inventory_error'] ?? '' ) ) : ?>
			<p role="alert"><?php esc_html_e( 'Your request could not be started. Check the package and dates, or try again later.', 'aggressive-ads' ); ?></p>
		<?php endif; ?>
		<?php
		if ( '' !== $aggr_inventory['error'] ) :
			?>
			<p role="alert"><?php echo esc_html( $aggr_inventory['error'] ); ?></p><?php endif; ?>
		<form class="aggr-form" method="get" action="<?php echo esc_url( Routes::url( Request::ROUTE_INVENTORY ) ); ?>">
			<input type="hidden" name="check" value="1">
			<div class="aggr-field"><label for="aggr-inventory-package"><?php esc_html_e( 'Package', 'aggressive-ads' ); ?></label>
			<select id="aggr-inventory-package" name="package_id" required>
				<?php foreach ( $aggr_inventory['packages'] as $aggr_offer ) : ?>
					<option value="<?php echo esc_attr( (string) $aggr_offer['id'] ); ?>" <?php selected( $aggr_inventory['selected']['id'] ?? 0, $aggr_offer['id'] ); ?>><?php echo esc_html( $aggr_offer['name'] . ' — ' . $aggr_offer['price'] . ' — ' . $aggr_offer['duration'] ); ?></option>
				<?php endforeach; ?>
			</select></div>
			<p class="aggr-hint" id="aggr-inventory-zone"><?php printf( /* translators: %s: site timezone. */ esc_html__( 'Dates use %s. Fixed packages calculate their own end date; custom packages require an end date.', 'aggressive-ads' ), esc_html( $aggr_inventory['timezone'] ) ); ?></p>
			<div class="aggr-field"><label for="aggr-inventory-start"><?php esc_html_e( 'Start date', 'aggressive-ads' ); ?></label>
			<input id="aggr-inventory-start" type="date" name="start_date" value="<?php echo esc_attr( $aggr_inventory['start_date'] ); ?>" min="<?php echo esc_attr( $aggr_inventory['min_date'] ); ?>" required aria-describedby="aggr-inventory-zone"></div>
			<div class="aggr-field"><label for="aggr-inventory-end"><?php esc_html_e( 'End date', 'aggressive-ads' ); ?></label>
			<input id="aggr-inventory-end" type="date" name="end_date" value="<?php echo esc_attr( $aggr_inventory['end_date'] ); ?>" min="<?php echo esc_attr( $aggr_inventory['min_date'] ); ?>" aria-describedby="aggr-inventory-zone"></div>
			<button class="aggr-button aggr-button--secondary" type="submit"><?php esc_html_e( 'Check availability', 'aggressive-ads' ); ?></button>
		</form>
		<?php if ( null !== $aggr_inventory['plan'] ) : ?>
			<section class="aggr-panel aggr-inventory-result" aria-labelledby="aggr-inventory-result-title">
				<div class="aggr-inventory-result__head">
					<div>
						<h3 id="aggr-inventory-result-title"><?php echo esc_html( $aggr_inventory['selected']['name'] ); ?></h3>
						<p class="aggr-inventory-result__dates"><?php echo esc_html( $aggr_inventory['dates'] ); ?> <span class="aggr-inventory-result__zone"><?php echo esc_html( $aggr_inventory['timezone'] ); ?></span></p>
					</div>
					<?php if ( '' !== $aggr_inventory['availability'] ) : ?>
						<p class="aggr-inventory-result__status" role="status"><span class="aggr-pill aggr-pill--<?php echo esc_attr( $aggr_inventory['tone'] ); ?>"><?php echo esc_html( $aggr_inventory['availability'] ); ?></span></p>
					<?php endif; ?>
				</div>
				<p class="aggr-hint"><?php esc_html_e( 'Availability is advisory and can change. Limited means the publisher needs to confirm these dates. A request does not hold inventory; reservations are arranged by staff.', 'aggressive-ads' ); ?></p>
				<div class="aggr-inventory-result__paths">
					<section class="aggr-inventory-path" aria-labelledby="aggr-inventory-book">
						<h4 id="aggr-inventory-book"><?php esc_html_e( 'Book this package', 'aggressive-ads' ); ?></h4>
						<p class="aggr-hint"><?php esc_html_e( 'You can ask the publisher to review a request even when availability needs confirmation. No impression volume or reach is promised here.', 'aggressive-ads' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Inventory_Actions::CREATE_ACTION ); ?>">
							<input type="hidden" name="package_id" value="<?php echo esc_attr( (string) $aggr_inventory['plan']['package_id'] ); ?>">
							<input type="hidden" name="start_date" value="<?php echo esc_attr( $aggr_inventory['start_date'] ); ?>">
							<input type="hidden" name="end_date" value="<?php echo esc_attr( $aggr_inventory['end_date'] ); ?>">
							<?php wp_nonce_field( Inventory_Actions::CREATE_ACTION ); ?>
							<button class="aggr-button" type="submit"><?php esc_html_e( 'Prepare campaign request', 'aggressive-ads' ); ?></button>
						</form>
					</section>
					<section class="aggr-inventory-path" aria-labelledby="aggr-inventory-quote">
						<h4 id="aggr-inventory-quote"><?php esc_html_e( 'Need something different?', 'aggressive-ads' ); ?></h4>
						<p class="aggr-hint" id="aggr-quote-hint"><?php esc_html_e( 'Ask for a quote for several flights, other dates or a different price. The publisher replies with a proposal.', 'aggressive-ads' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( Proposal_Actions::QUOTE_ACTION ); ?>">
							<input type="hidden" name="package_id" value="<?php echo esc_attr( (string) $aggr_inventory['plan']['package_id'] ); ?>">
							<input type="hidden" name="start_date" value="<?php echo esc_attr( $aggr_inventory['start_date'] ); ?>">
							<input type="hidden" name="end_date" value="<?php echo esc_attr( $aggr_inventory['end_date'] ); ?>">
							<?php wp_nonce_field( Proposal_Actions::QUOTE_ACTION ); ?>
							<div class="aggr-field">
								<label for="aggr-quote-note"><?php esc_html_e( 'Note to the publisher (optional)', 'aggressive-ads' ); ?></label>
								<textarea id="aggr-quote-note" name="note" rows="3" aria-describedby="aggr-quote-hint" maxlength="<?php echo esc_attr( (string) Proposal_Rules::MAX_NOTE ); ?>"></textarea>
							</div>
							<button class="aggr-button aggr-button--secondary" type="submit"><?php esc_html_e( 'Ask for a quote', 'aggressive-ads' ); ?></button>
						</form>
					</section>
				</div>
			</section>
		<?php endif; ?>
	</section>
	<?php if ( array() !== $aggr_inventory['placements'] ) : ?>
		<section aria-labelledby="aggr-inventory-placements">
			<h2 id="aggr-inventory-placements"><?php esc_html_e( 'Placement examples and requirements', 'aggressive-ads' ); ?></h2>
			<p class="aggr-hint"><?php printf( /* translators: %s: supported image formats. */ esc_html__( 'Supported image formats: %s.', 'aggressive-ads' ), esc_html( $aggr_inventory['formats'] ) ); ?></p>
			<div class="aggr-inventory-grid">
				<?php foreach ( $aggr_inventory['placements'] as $aggr_place ) : ?>
					<article class="aggr-panel aggr-placement-card">
						<?php if ( '' !== $aggr_place['image'] ) : ?>
							<div class="aggr-placement-card__stage">
								<img class="aggr-placement-card__example" src="<?php echo esc_url( $aggr_place['image'] ); ?>" alt="<?php esc_attr_e( 'Publisher example', 'aggressive-ads' ); ?>" loading="lazy">
							</div>
						<?php elseif ( null !== $aggr_place['frame'] ) : ?>
							<div class="aggr-placement-card__stage" aria-hidden="true">
								<span class="aggr-placement-card__frame" style="width: <?php echo esc_attr( (string) $aggr_place['frame']['box_width'] ); ?>px; aspect-ratio: <?php echo esc_attr( $aggr_place['frame']['width'] . ' / ' . $aggr_place['frame']['height'] ); ?>"></span>
							</div>
						<?php endif; ?>
						<div class="aggr-placement-card__body">
							<h3><?php echo esc_html( $aggr_place['name'] ); ?></h3>
							<dl class="aggr-placement-card__specs">
								<div>
									<dt><?php esc_html_e( 'Ad size', 'aggressive-ads' ); ?></dt>
									<dd><?php echo esc_html( null !== $aggr_place['frame'] ? $aggr_place['frame']['label'] : $aggr_place['size'] ); ?></dd>
								</div>
								<div>
									<dt><?php esc_html_e( 'Largest file', 'aggressive-ads' ); ?></dt>
									<dd><?php echo esc_html( $aggr_place['max_size'] ); ?></dd>
								</div>
							</dl>
						</div>
					</article>
				<?php endforeach; ?>
			</div>
		</section>
	<?php endif; ?>
	<section aria-labelledby="aggr-inventory-packages">
		<h2 id="aggr-inventory-packages"><?php esc_html_e( 'Packages', 'aggressive-ads' ); ?></h2>
		<div class="aggr-inventory-grid">
			<?php foreach ( $aggr_inventory['packages'] as $aggr_offer ) : ?>
				<?php $aggr_offer_selected = (int) ( $aggr_inventory['selected']['id'] ?? 0 ) === (int) $aggr_offer['id']; ?>
				<article class="aggr-panel aggr-offer<?php echo $aggr_offer_selected ? ' aggr-offer--selected' : ''; ?>" aria-labelledby="aggr-offer-<?php echo esc_attr( (string) $aggr_offer['id'] ); ?>">
					<h3 class="aggr-package__name" id="aggr-offer-<?php echo esc_attr( (string) $aggr_offer['id'] ); ?>"><?php echo esc_html( $aggr_offer['name'] ); ?></h3>
					<?php if ( $aggr_offer_selected ) : ?>
						<span class="aggr-package__badge"><?php esc_html_e( 'Selected', 'aggressive-ads' ); ?></span>
					<?php elseif ( (bool) $aggr_offer['is_default'] ) : ?>
						<span class="aggr-package__badge"><?php esc_html_e( 'Recommended', 'aggressive-ads' ); ?></span>
					<?php endif; ?>
					<p class="aggr-package__price"><?php echo esc_html( $aggr_offer['price'] ); ?></p>
					<p class="aggr-package__meta">
						<?php
						printf(
							/* translators: 1: duration, e.g. 30 days. 2: number of ad sizes. */
							esc_html( _n( '%1$s · %2$d size', '%1$s · %2$d sizes', count( $aggr_offer['sizes'] ), 'aggressive-ads' ) ),
							esc_html( (string) $aggr_offer['duration'] ),
							(int) count( $aggr_offer['sizes'] )
						);
						?>
					</p>
					<?php if ( array() !== $aggr_offer['sizes'] ) : ?>
						<span class="aggr-package__sizes" aria-hidden="true">
							<?php foreach ( $aggr_offer['sizes'] as $aggr_offer_size ) : ?>
								<span class="aggr-package__size">
									<span class="aggr-package__shape" style="width: <?php echo esc_attr( (string) (int) $aggr_offer_size['width'] ); ?>px; height: <?php echo esc_attr( (string) (int) $aggr_offer_size['height'] ); ?>px"></span>
									<?php echo esc_html( (string) $aggr_offer_size['label'] ); ?>
								</span>
							<?php endforeach; ?>
						</span>
					<?php endif; ?>
					<p class="aggr-package__places"><?php echo esc_html( implode( ', ', $aggr_offer['placements'] ) ); ?></p>
					<?php
					$aggr_offer_url = add_query_arg(
						array(
							'package_id' => $aggr_offer['id'],
							'start_date' => $aggr_inventory['start_date'],
							'end_date'   => $aggr_inventory['end_date'],
						),
						Routes::url( Request::ROUTE_INVENTORY )
					) . '#aggr-inventory-request';
					?>
					<a class="aggr-button aggr-button--secondary aggr-offer__choose" href="<?php echo esc_url( $aggr_offer_url ); ?>"><?php printf( /* translators: %s: package name. */ esc_html__( 'Choose %s', 'aggressive-ads' ), esc_html( $aggr_offer['name'] ) ); ?></a>
				</article>
			<?php endforeach; ?>
		</div>
	</section>
<?php endif; ?>
