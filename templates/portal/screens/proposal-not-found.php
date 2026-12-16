<?php
/**
 * Shown for a proposal id that resolves to nothing the caller may read.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;

?>
<div class="aggr-pagehead">
	<div>
		<h1 class="aggr-title"><?php esc_html_e( 'Proposal not found', 'aggressive-ads' ); ?></h1>
		<p class="aggr-lede"><?php esc_html_e( 'This proposal does not exist, or it is not one of yours.', 'aggressive-ads' ); ?></p>
	</div>
</div>

<p>
	<a class="aggr-button" href="<?php echo esc_url( Routes::url( Request::ROUTE_PROPOSALS ) ); ?>">
		<?php esc_html_e( 'Back to proposals', 'aggressive-ads' ); ?>
	</a>
</p>
