<?php
/**
 * The portal's navigation rail.
 *
 * A <nav> with a real list and a real current-page marker. aria-current is what
 * a screen reader announces, and the visual treatment keys off that same
 * attribute rather than a second class — so the two cannot disagree.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Core\Settings;
use Aggressive\Ads\Domain\Settings_Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Acting_As;
use Aggressive\Ads\Portal\Acting_Actions;
use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Router;
use Aggressive\Ads\Portal\Routes;

$aggr_acting  = Plugin::instance()->container()->get( Acting_As::class );
$aggr_request = Plugin::instance()->container()->get( Router::class )->request();
$aggr_current = null !== $aggr_request ? $aggr_request->route : '';
$aggr_host    = (string) wp_parse_url( home_url(), PHP_URL_HOST );

$aggr_items = array(
	Request::ROUTE_DASHBOARD    => __( 'Dashboard', 'aggressive-ads' ),
	Request::ROUTE_CAMPAIGNS    => __( 'Campaigns', 'aggressive-ads' ),
	Request::ROUTE_INVENTORY    => __( 'Inventory', 'aggressive-ads' ),
	Request::ROUTE_ORGANIZATION => __( 'Organization', 'aggressive-ads' ),
	Request::ROUTE_PROPOSALS    => __( 'Proposals', 'aggressive-ads' ),
	Request::ROUTE_BILLING      => __( 'Billing', 'aggressive-ads' ),
	Request::ROUTE_ACCOUNT      => __( 'Account', 'aggressive-ads' ),
	Request::ROUTE_HELP         => __( 'Help', 'aggressive-ads' ),
);

// Billing is in the rail while the site bills. The page stays reachable by
// its address after billing is switched off, for the invoices issued before.
if ( ! Plugin::instance()->container()->get( Settings::class )->module_enabled( Settings_Schema::MODULE_BILLING ) ) {
	unset( $aggr_items[ Request::ROUTE_BILLING ] );
}
?>
<?php
/*
 * A labelled landmark, so the brand and the site name are inside one: a
 * screen reader moving by landmark skipped straight past them before.
 */
?>
<aside class="aggr-rail" aria-label="<?php esc_attr_e( 'Advertising portal', 'aggressive-ads' ); ?>">
	<a class="aggr-brand" href="<?php echo esc_url( Routes::url() ); ?>">
		<?php require AGGR_PLUGIN_DIR . 'templates/portal/partials/brand.php'; ?>
	</a>

	<?php
	/*
	 * In the rail rather than on one screen, because the hazard is not knowing
	 * which campaign you are looking at — it is forgetting whose portal you are
	 * in while moving around it. The rail is the only thing on every screen.
	 */
	?>
	<?php if ( $aggr_acting->active() ) : ?>
		<div class="aggr-acting" role="status">
			<p class="aggr-acting__label">
				<?php esc_html_e( 'Acting for', 'aggressive-ads' ); ?>
			</p>
			<p class="aggr-acting__org"><?php echo esc_html( $aggr_acting->org_name() ); ?></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Acting_Actions::LEAVE_ACTION ); ?>">
				<?php wp_nonce_field( Acting_Actions::LEAVE_ACTION ); ?>
				<button type="submit" class="aggr-acting__leave">
					<?php esc_html_e( 'Stop acting', 'aggressive-ads' ); ?>
				</button>
			</form>
		</div>
	<?php endif; ?>

	<?php
	/*
	 * A popover, which on a desktop the stylesheet leaves in the rail. On a
	 * phone the links took three rows above every page; the button opens them
	 * instead, and the browser supplies Escape, the tap outside and the
	 * expanded state. No script, and one list rather than one per width.
	 */
	?>
	<button class="aggr-rail__toggle" type="button" popovertarget="aggr-rail-menu">
		<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
		<?php esc_html_e( 'Menu', 'aggressive-ads' ); ?>
	</button>

	<nav id="aggr-rail-menu" class="aggr-rail__menu" popover aria-label="<?php esc_attr_e( 'Portal', 'aggressive-ads' ); ?>">
		<button class="aggr-rail__close" type="button" popovertarget="aggr-rail-menu" popovertargetaction="hide">
			<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>
			<?php esc_html_e( 'Close', 'aggressive-ads' ); ?>
		</button>
		<ul class="aggr-nav__list">
			<?php foreach ( $aggr_items as $aggr_route => $aggr_label ) : ?>
				<?php
				$aggr_is_current = $aggr_route === $aggr_current;
				$aggr_href       = Routes::canonical( $aggr_route );
				?>
				<li>
					<a
						class="aggr-nav__link"
						href="<?php echo esc_url( $aggr_href ); ?>"
						<?php echo $aggr_is_current ? 'aria-current="page"' : ''; ?>
					>
						<span class="aggr-nav__icon">
							<?php
							$aggr_icon = $aggr_route;

							require AGGR_PLUGIN_DIR . 'templates/portal/partials/icon.php';
							?>
						</span>
						<span><?php echo esc_html( $aggr_label ); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
	</nav>

	<?php
	/*
	 * Starting a campaign from wherever you are, and whose site this is. The
	 * rail is on every screen, so both are one place rather than one per page.
	 */
	?>
	<div class="aggr-rail__foot">
		<?php if ( current_user_can( Capabilities::SUBMIT_CAMPAIGN ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Campaign_Actions::CREATE_ACTION ); ?>">
				<?php wp_nonce_field( Campaign_Actions::CREATE_ACTION ); ?>
				<button class="aggr-rail__new" type="submit">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg>
					<span class="aggr-rail__new-label"><?php esc_html_e( 'New campaign', 'aggressive-ads' ); ?></span>
				</button>
			</form>
		<?php endif; ?>
		<?php if ( '' !== $aggr_host ) : ?>
			<p class="aggr-rail__site"><?php echo esc_html( $aggr_host ); ?></p>
		<?php endif; ?>
	</div>
</aside>
