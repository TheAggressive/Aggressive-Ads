<?php
/**
 * One proposal: the offer the publisher sent, and the member's answer.
 *
 * @package Aggressive\Ads
 *
 * @var array<string, mixed> $aggr_offer Set by proposals-detail.php.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Portal\Portal_Notice;
use Aggressive\Ads\Portal\Proposal_Actions;
use Aggressive\Ads\Portal\Request;
use Aggressive\Ads\Portal\Routes;

$aggr_states  = require AGGR_PLUGIN_DIR . 'templates/portal/partials/proposal-states.php';
$aggr_state   = $aggr_states[ $aggr_offer['state'] ] ?? array( 'neutral', (string) $aggr_offer['state'] );
$aggr_id      = (int) $aggr_offer['id'];
$aggr_notice  = Proposal_Actions::request_notice();
$aggr_answers = array(
	Proposal_Actions::DECLINE_ACTION => array(
		'field'    => 'aggr-proposal-decline',
		'button'   => __( 'Decline', 'aggressive-ads' ),
		'label'    => __( 'Why are you declining? (optional)', 'aggressive-ads' ),
		'required' => false,
	),
	Proposal_Actions::CHANGES_ACTION => array(
		'field'    => 'aggr-proposal-changes',
		'button'   => __( 'Ask for changes', 'aggressive-ads' ),
		'label'    => __( 'What would you like changed?', 'aggressive-ads' ),
		'required' => true,
	),
);

if ( 'error' === $aggr_notice ) {
	Portal_Notice::add( Proposal_Actions::error_message( Proposal_Actions::request_error_code() ), 'error' );
} elseif ( '' !== $aggr_notice ) {
	Portal_Notice::add(
		match ( $aggr_notice ) {
			'proposal_accepted'          => __( 'Accepted. The publisher has been told. Each line becomes a campaign on these terms for you to add your ads.', 'aggressive-ads' ),
			'proposal_declined'          => __( 'Declined. The publisher has been told.', 'aggressive-ads' ),
			'proposal_changes_requested' => __( 'Sent. The publisher will revise the offer and send it to you again.', 'aggressive-ads' ),
			default                      => __( 'Request sent. The publisher will price it and send you a proposal.', 'aggressive-ads' ),
		},
		'success'
	);
}
?>
<div class="aggr-pagehead">
	<div>
		<p class="aggr-eyebrow"><a href="<?php echo esc_url( Routes::url( Request::ROUTE_PROPOSALS ) ); ?>"><?php esc_html_e( 'Proposals', 'aggressive-ads' ); ?></a></p>
		<h1 class="aggr-title">
			<?php
			/* translators: %d: proposal number. */
			echo esc_html( sprintf( __( 'Proposal #%d', 'aggressive-ads' ), $aggr_id ) );
			?>
		</h1>
		<p><span class="aggr-pill aggr-pill--<?php echo esc_attr( $aggr_state[0] ); ?>"><?php echo esc_html( $aggr_state[1] ); ?></span></p>
	</div>
	<?php if ( Proposal_Rules::ACCEPTED === $aggr_offer['state'] ) : ?>
		<a class="aggr-button aggr-button--secondary" href="<?php echo esc_url( add_query_arg( 'view', 'order', Routes::url( Request::ROUTE_PROPOSALS, $aggr_id ) ) ); ?>"><?php esc_html_e( 'Insertion order', 'aggressive-ads' ); ?></a>
	<?php endif; ?>
</div>

<?php if ( '' !== (string) $aggr_offer['request_note'] ) : ?>
	<section class="aggr-panel" aria-labelledby="aggr-proposal-request-heading">
		<h2 id="aggr-proposal-request-heading" class="aggr-panel__head"><?php esc_html_e( 'What you asked for', 'aggressive-ads' ); ?></h2>
		<p><?php echo nl2br( esc_html( (string) $aggr_offer['request_note'] ) ); ?></p>
	</section>
<?php endif; ?>

<?php if ( 0 === (int) $aggr_offer['version'] ) : ?>
	<p class="aggr-lede"><?php esc_html_e( 'The publisher is preparing a quote. You will get an email when it is ready.', 'aggressive-ads' ); ?></p>
	<?php
	return;
endif;
?>

<section class="aggr-panel" aria-labelledby="aggr-proposal-terms-heading">
	<h2 id="aggr-proposal-terms-heading" class="aggr-panel__head"><?php esc_html_e( 'The offer', 'aggressive-ads' ); ?></h2>

	<?php if ( '' !== (string) $aggr_offer['note'] ) : ?>
		<p><?php echo nl2br( esc_html( (string) $aggr_offer['note'] ) ); ?></p>
	<?php endif; ?>

	<div class="aggr-tablewrap" role="region" aria-label="<?php esc_attr_e( 'Lines of the offer', 'aggressive-ads' ); ?>" tabindex="0">
		<table class="aggr-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Package', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Runs', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Goal', 'aggressive-ads' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Price', 'aggressive-ads' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $aggr_offer['lines'] as $aggr_line ) : ?>
					<tr>
						<td class="aggr-table__primary">
							<?php echo esc_html( (string) $aggr_line['package'] ); ?>
							<?php if ( '' !== (string) $aggr_line['url'] ) : ?>
								<br><a href="<?php echo esc_url( (string) $aggr_line['url'] ); ?>"><?php esc_html_e( 'Add your ads', 'aggressive-ads' ); ?></a>
							<?php endif; ?>
						</td>
						<td class="aggr-table__mono"><?php echo esc_html( (string) $aggr_line['dates'] ); ?></td>
						<td><?php echo esc_html( '' === (string) $aggr_line['goal'] ? __( 'As the package', 'aggressive-ads' ) : (string) $aggr_line['goal'] ); ?></td>
						<td class="aggr-table__mono"><?php echo esc_html( (string) $aggr_line['price'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
			<tfoot>
				<tr>
					<th scope="row" colspan="3"><?php esc_html_e( 'Total', 'aggressive-ads' ); ?></th>
					<td class="aggr-table__mono"><?php echo esc_html( (string) $aggr_offer['total'] ); ?></td>
				</tr>
			</tfoot>
		</table>
	</div>

	<?php if ( Proposal_Rules::SENT === $aggr_offer['state'] && '' !== (string) $aggr_offer['expires'] ) : ?>
		<p class="aggr-hint">
			<?php
			/* translators: %s: date the offer closes. */
			echo esc_html( sprintf( __( 'This offer is open until %s.', 'aggressive-ads' ), (string) $aggr_offer['expires'] ) );
			?>
		</p>
	<?php endif; ?>

	<?php if ( '' !== (string) $aggr_offer['decided'] && '' !== (string) $aggr_offer['decision_note'] ) : ?>
		<p class="aggr-hint">
			<?php
			/* translators: %s: date of the answer. */
			echo esc_html( sprintf( __( 'Your message on %s:', 'aggressive-ads' ), (string) $aggr_offer['decided'] ) );
			?>
		</p>
		<p><?php echo nl2br( esc_html( (string) $aggr_offer['decision_note'] ) ); ?></p>
	<?php endif; ?>
</section>

<?php if ( true === $aggr_offer['can_answer'] ) : ?>
	<section class="aggr-panel" aria-labelledby="aggr-proposal-answer-heading">
		<h2 id="aggr-proposal-answer-heading" class="aggr-panel__head"><?php esc_html_e( 'Your answer', 'aggressive-ads' ); ?></h2>
		<p><?php esc_html_e( 'Accepting agrees these prices and dates. You then add your ads, and each campaign goes to review as usual.', 'aggressive-ads' ); ?></p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( Proposal_Actions::ACCEPT_ACTION ); ?>">
			<input type="hidden" name="proposal_id" value="<?php echo esc_attr( (string) $aggr_id ); ?>">
			<input type="hidden" name="version" value="<?php echo esc_attr( (string) (int) $aggr_offer['version'] ); ?>">
			<input type="hidden" name="terms_token" value="<?php echo esc_attr( (string) $aggr_offer['terms_token'] ); ?>">
			<?php wp_nonce_field( Proposal_Actions::nonce_action( Proposal_Actions::ACCEPT_ACTION, $aggr_id ) ); ?>
			<button class="aggr-button" type="submit">
				<?php
				/* translators: %s: proposal total. */
				echo esc_html( sprintf( __( 'Accept for %s', 'aggressive-ads' ), (string) $aggr_offer['total'] ) );
				?>
			</button>
		</form>

		<?php foreach ( $aggr_answers as $aggr_action => $aggr_answer ) : ?>
			<form class="aggr-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $aggr_action ); ?>">
				<input type="hidden" name="proposal_id" value="<?php echo esc_attr( (string) $aggr_id ); ?>">
				<input type="hidden" name="version" value="<?php echo esc_attr( (string) (int) $aggr_offer['version'] ); ?>">
				<input type="hidden" name="terms_token" value="<?php echo esc_attr( (string) $aggr_offer['terms_token'] ); ?>">
				<?php wp_nonce_field( Proposal_Actions::nonce_action( $aggr_action, $aggr_id ) ); ?>
				<div class="aggr-field">
					<label for="<?php echo esc_attr( $aggr_answer['field'] ); ?>"><?php echo esc_html( $aggr_answer['label'] ); ?></label>
					<textarea id="<?php echo esc_attr( $aggr_answer['field'] ); ?>" name="note" rows="3" maxlength="<?php echo esc_attr( (string) Proposal_Rules::MAX_NOTE ); ?>"<?php echo $aggr_answer['required'] ? ' required' : ''; ?>></textarea>
				</div>
				<button class="aggr-button aggr-button--secondary" type="submit"><?php echo esc_html( $aggr_answer['button'] ); ?></button>
			</form>
		<?php endforeach; ?>
	</section>
<?php endif; ?>
