<?php
/**
 * Billing contents: the organization's invoices, with Stripe's page to pay
 * an open one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Billing_View_Data;

$aggr_billing = Plugin::instance()->container()->get( Billing_View_Data::class )->page();

if ( null === $aggr_billing ) :
	?>
	<div class="aggr-pagehead">
		<div>
			<h1 class="aggr-title"><?php esc_html_e( 'Billing', 'aggressive-ads' ); ?></h1>
			<p class="aggr-lede"><?php esc_html_e( 'Your account is not linked to an advertising organization yet. Get in touch and we will connect it.', 'aggressive-ads' ); ?></p>
		</div>
	</div>
	<?php
	return;
endif;

$aggr_billing_states = array(
	'open'          => array( 'pending', _x( 'To pay', 'invoice state', 'aggressive-ads' ) ),
	'overdue'       => array( 'danger', _x( 'Overdue', 'invoice state', 'aggressive-ads' ) ),
	'paid'          => array( 'live', _x( 'Paid', 'invoice state', 'aggressive-ads' ) ),
	'uncollectible' => array( 'neutral', _x( 'Closed unpaid', 'invoice state', 'aggressive-ads' ) ),
	'void'          => array( 'neutral', _x( 'Void', 'invoice state', 'aggressive-ads' ) ),
);
?>
<div class="aggr-pagehead">
	<div>
		<p class="aggr-eyebrow"><?php echo esc_html( $aggr_billing['org_name'] ); ?></p>
		<h1 class="aggr-title"><?php esc_html_e( 'Billing', 'aggressive-ads' ); ?></h1>
		<p class="aggr-lede">
			<?php
			echo $aggr_billing['open_total'] > 0
				? esc_html(
					sprintf(
						/* translators: %s: number of invoices waiting to be paid. */
						_n( '%s invoice is waiting to be paid. Paying it opens Stripe’s secure payment page.', '%s invoices are waiting to be paid. Paying one opens Stripe’s secure payment page.', $aggr_billing['open_total'], 'aggressive-ads' ),
						number_format_i18n( $aggr_billing['open_total'] )
					)
				)
				: esc_html__( 'Invoices for your approved campaigns. Nothing is waiting to be paid.', 'aggressive-ads' );
			?>
		</p>
	</div>
</div>

<?php if ( array() === $aggr_billing['rows'] ) : ?>
	<div class="aggr-empty">
		<p class="aggr-empty__title"><?php esc_html_e( 'No invoices yet', 'aggressive-ads' ); ?></p>
		<p><?php esc_html_e( 'When a campaign is approved, its invoice appears here.', 'aggressive-ads' ); ?></p>
	</div>
<?php else : ?>
	<div class="aggr-tablewrap" role="region" aria-label="<?php esc_attr_e( 'Invoices', 'aggressive-ads' ); ?>" tabindex="0">
		<table class="aggr-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Invoice', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Campaign', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Amount', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php echo esc_html( _x( 'Paid', 'amount paid column heading', 'aggressive-ads' ) ); ?></th>
					<th scope="col"><?php esc_html_e( 'Due', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php echo esc_html( _x( 'Status', 'invoice status column heading', 'aggressive-ads' ) ); ?></th>
					<th scope="col"><span class="aggr-sr"><?php esc_html_e( 'Pay', 'aggressive-ads' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $aggr_billing['rows'] as $aggr_invoice ) : ?>
					<?php $aggr_state = $aggr_billing_states[ $aggr_invoice['state'] ] ?? array( 'neutral', $aggr_invoice['state'] ); ?>
					<tr>
						<td class="aggr-table__mono"><?php echo esc_html( $aggr_invoice['number'] ); ?></td>
						<td class="aggr-table__primary"><?php echo esc_html( $aggr_invoice['campaign'] ); ?></td>
						<td class="aggr-table__mono"><?php echo esc_html( $aggr_invoice['amount'] ); ?></td>
						<td class="aggr-table__mono"><?php echo esc_html( $aggr_invoice['paid'] ); ?></td>
						<td class="aggr-table__mono"><?php echo esc_html( '' === $aggr_invoice['due'] ? '—' : $aggr_invoice['due'] ); ?></td>
						<td><span class="aggr-pill aggr-pill--<?php echo esc_attr( $aggr_state[0] ); ?>"><?php echo esc_html( $aggr_state[1] ); ?></span></td>
						<td>
							<?php if ( '' !== $aggr_invoice['pay_url'] ) : ?>
								<a class="aggr-button" href="<?php echo esc_url( $aggr_invoice['pay_url'] ); ?>">
									<?php
									printf(
										/* translators: %s: invoice number. */
										esc_html__( 'Pay %s', 'aggressive-ads' ),
										'<span class="aggr-sr">' . esc_html( $aggr_invoice['number'] ) . '</span>'
									);
									?>
								</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<p class="aggr-hint"><?php esc_html_e( 'Payments are taken by Stripe; card details never reach this site. A paid campaign starts on its dates without anything more from you.', 'aggressive-ads' ); ?></p>
<?php endif; ?>
