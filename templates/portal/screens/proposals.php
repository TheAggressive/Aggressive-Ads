<?php
/**
 * Proposals contents: offers from the publisher and quotes the organization
 * asked for.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Proposals_View_Data;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;

$aggr_proposals = Plugin::instance()->container()->get( Proposals_View_Data::class )->page();

if ( null === $aggr_proposals ) :
	?>
	<div class="aggr-pagehead">
		<div>
			<h1 class="aggr-title"><?php esc_html_e( 'Proposals', 'aggressive-ads' ); ?></h1>
			<p class="aggr-lede"><?php esc_html_e( 'Your account is not linked to an advertising organization yet. Get in touch and we will connect it.', 'aggressive-ads' ); ?></p>
		</div>
	</div>
	<?php
	return;
endif;

$aggr_states = require AGGR_PLUGIN_DIR . 'templates/portal/partials/proposal-states.php';
?>
<div class="aggr-pagehead">
	<div>
		<p class="aggr-eyebrow"><?php echo esc_html( $aggr_proposals['org_name'] ); ?></p>
		<h1 class="aggr-title"><?php esc_html_e( 'Proposals', 'aggressive-ads' ); ?></h1>
		<p class="aggr-lede"><?php esc_html_e( 'Offers the publisher sent you, and quotes you asked for. Accepting an offer agrees its prices and dates.', 'aggressive-ads' ); ?></p>
	</div>
</div>

<?php if ( array() === $aggr_proposals['rows'] ) : ?>
	<div class="aggr-empty">
		<p class="aggr-empty__title"><?php esc_html_e( 'No proposals yet', 'aggressive-ads' ); ?></p>
		<p>
			<?php esc_html_e( 'To ask for one, check a package and dates on the Inventory screen and choose Ask for a quote.', 'aggressive-ads' ); ?>
		</p>
		<p><a class="aggr-button aggr-button--secondary" href="<?php echo esc_url( Routes::url( Request::ROUTE_INVENTORY ) ); ?>"><?php esc_html_e( 'Go to Inventory', 'aggressive-ads' ); ?></a></p>
	</div>
<?php else : ?>
	<div class="aggr-tablewrap" role="region" aria-label="<?php esc_attr_e( 'Proposals', 'aggressive-ads' ); ?>" tabindex="0">
		<table class="aggr-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Proposal', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php echo esc_html( _x( 'Status', 'proposal status column heading', 'aggressive-ads' ) ); ?></th>
					<th scope="col"><?php esc_html_e( 'Lines', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Total', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Open until', 'aggressive-ads' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $aggr_proposals['rows'] as $aggr_row ) : ?>
					<?php $aggr_state = $aggr_states[ $aggr_row['state'] ] ?? array( 'neutral', $aggr_row['state'] ); ?>
					<tr>
						<td class="aggr-table__primary">
							<a href="<?php echo esc_url( $aggr_row['url'] ); ?>">
								<?php
								/* translators: %d: proposal number. */
								echo esc_html( sprintf( __( 'Proposal #%d', 'aggressive-ads' ), $aggr_row['id'] ) );
								?>
							</a>
							<span class="aggr-hint"><?php echo esc_html( $aggr_row['created'] ); ?></span>
						</td>
						<td><span class="aggr-pill aggr-pill--<?php echo esc_attr( $aggr_state[0] ); ?>"><?php echo esc_html( $aggr_state[1] ); ?></span></td>
						<td class="aggr-table__mono"><?php echo esc_html( $aggr_row['lines'] > 0 ? number_format_i18n( $aggr_row['lines'] ) : '—' ); ?></td>
						<td class="aggr-table__mono"><?php echo esc_html( '' === $aggr_row['total'] ? '—' : $aggr_row['total'] ); ?></td>
						<td class="aggr-table__mono"><?php echo esc_html( '' === $aggr_row['expires'] ? '—' : $aggr_row['expires'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
<?php endif; ?>
