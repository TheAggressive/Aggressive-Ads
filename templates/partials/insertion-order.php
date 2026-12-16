<?php
/**
 * An insertion order: the terms of an accepted proposal, as a printable
 * record. Shared by the portal and the staff screen, so both print the same
 * document.
 *
 * @package Aggressive\Ads
 *
 * @var array{number: int, site: string, organization: string, version: int, accepted_by: string, accepted: string, total: string, lines: list<array{package: string, dates: string, goal: string, price: string}>} $aggr_order
 * @var string|null $aggr_order_heading 'h2' under a page that has its own h1 (wp-admin); h1 otherwise.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$aggr_io_tag = isset( $aggr_order_heading ) && 'h2' === $aggr_order_heading ? 'h2' : 'h1';
?>
<article class="aggr-io" aria-labelledby="aggr-io-title">
	<header class="aggr-io__head">
		<p class="aggr-io__site"><?php echo esc_html( $aggr_order['site'] ); ?></p>
		<<?php echo esc_attr( $aggr_io_tag ); ?> id="aggr-io-title" class="aggr-io__title">
			<?php
			/* translators: %d: proposal number. */
			echo esc_html( sprintf( __( 'Insertion order #%d', 'aggressive-ads' ), $aggr_order['number'] ) );
			?>
		</<?php echo esc_attr( $aggr_io_tag ); ?>>
	</header>

	<dl class="aggr-io__facts">
		<div>
			<dt><?php esc_html_e( 'Advertiser', 'aggressive-ads' ); ?></dt>
			<dd><?php echo esc_html( $aggr_order['organization'] ); ?></dd>
		</div>
		<div>
			<dt><?php esc_html_e( 'Proposal version', 'aggressive-ads' ); ?></dt>
			<dd><?php echo esc_html( (string) $aggr_order['version'] ); ?></dd>
		</div>
		<div>
			<dt><?php esc_html_e( 'Accepted by', 'aggressive-ads' ); ?></dt>
			<dd><?php echo esc_html( '' === $aggr_order['accepted_by'] ? __( '(deleted user)', 'aggressive-ads' ) : $aggr_order['accepted_by'] ); ?></dd>
		</div>
		<div>
			<dt><?php esc_html_e( 'Accepted on', 'aggressive-ads' ); ?></dt>
			<dd><?php echo esc_html( $aggr_order['accepted'] ); ?></dd>
		</div>
	</dl>

	<table class="aggr-io__lines">
		<caption class="aggr-io__caption"><?php esc_html_e( 'What was bought', 'aggressive-ads' ); ?></caption>
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Package', 'aggressive-ads' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Runs', 'aggressive-ads' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Goal', 'aggressive-ads' ); ?></th>
				<th scope="col" class="aggr-io__money"><?php esc_html_e( 'Price', 'aggressive-ads' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $aggr_order['lines'] as $aggr_line ) : ?>
				<tr>
					<td><?php echo esc_html( $aggr_line['package'] ); ?></td>
					<td><?php echo esc_html( $aggr_line['dates'] ); ?></td>
					<td><?php echo esc_html( '' === $aggr_line['goal'] ? __( 'As the package', 'aggressive-ads' ) : $aggr_line['goal'] ); ?></td>
					<td class="aggr-io__money"><?php echo esc_html( $aggr_line['price'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
		<tfoot>
			<tr>
				<th scope="row" colspan="3"><?php esc_html_e( 'Total', 'aggressive-ads' ); ?></th>
				<td class="aggr-io__money"><?php echo esc_html( $aggr_order['total'] ); ?></td>
			</tr>
		</tfoot>
	</table>

	<p class="aggr-io__foot">
		<?php
		/* translators: %s: the publisher's site name. */
		echo esc_html( sprintf( __( 'Accepted online through %s. Each line is billed when its campaign is approved, at the price above.', 'aggressive-ads' ), $aggr_order['site'] ) );
		?>
	</p>
</article>
