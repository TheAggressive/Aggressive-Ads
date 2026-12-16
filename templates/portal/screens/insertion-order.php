<?php
/**
 * The insertion order of an accepted proposal, inside the portal.
 *
 * @package Aggressive\Ads
 *
 * @var array<string, mixed> $aggr_order Set by proposals-detail.php.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;
?>
<p class="aggr-eyebrow aggr-no-print">
	<a href="<?php echo esc_url( Routes::url( Request::ROUTE_PROPOSALS, (int) $aggr_order['number'] ) ); ?>">
		<?php
		/* translators: %d: proposal number. */
		echo esc_html( sprintf( __( 'Back to proposal #%d', 'aggressive-ads' ), (int) $aggr_order['number'] ) );
		?>
	</a>
</p>
<p class="aggr-hint aggr-no-print"><?php esc_html_e( 'Print this page, or save it as a PDF, from your browser’s print menu.', 'aggressive-ads' ); ?></p>

<?php require AGGR_PLUGIN_DIR . 'templates/partials/insertion-order.php'; ?>
