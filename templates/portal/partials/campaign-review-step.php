<?php
/**
 * The wizard's last step: a check of everything the review team needs.
 *
 * The rest of the step — the ads on a page, the notes and the button that
 * sends it — is `campaign-review-rest.php`, so the order total can sit between
 * the two: what is being bought, then what it costs, then everything else.
 *
 * Review and submit used to be two steps, and before that the check was a red
 * box of problems over a grid of summary cards. It is one list now, a row per
 * thing the campaign needs, each saying what it holds or what is missing and
 * linking straight to where it is changed.
 *
 * Scope is inherited from the screen, as it is for every partial here.
 *
 * @var array<string, mixed>             $aggr_campaign        The campaign being edited.
 * @var array<int, array<string, mixed>> $aggr_slots           Placements and the creatives on each.
 * @var bool                             $aggr_review_ready    Whether every submission check passes.
 * @var array<int, array<string, mixed>> $aggr_review_problems Advertiser-safe readiness problems.
 * @var string                           $aggr_campaign_url    This campaign's portal URL.
 * @var string                           $aggr_error_for       Field the current error belongs to.
 * @var int                              $aggr_run_days        Days in the run, or zero when open or unset.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Portal\Campaign_Nonces;

$aggr_title_problem = 'aggr-title' === $aggr_error_for
	|| in_array( 'title_missing', array_column( $aggr_review_problems, 'code' ), true );

/*
 * Every problem belongs to the row it is about. Grouped by what the code names
 * rather than by the step it links to: a missing link and a missing file both
 * live on the ads step, and they are two different things to fix.
 */
$aggr_check_problems = array(
	'package'     => array(),
	'schedule'    => array(),
	'destination' => array(),
	'tracker'     => array(),
	'ads'         => array(),
	'name'        => array(),
	'account'     => array(),
);

foreach ( $aggr_review_problems as $aggr_problem ) {
	$aggr_code = (string) ( $aggr_problem['code'] ?? '' );
	$aggr_row  = match ( true ) {
		'no_creatives' === $aggr_code, 'placement_uncovered' === $aggr_code, str_starts_with( $aggr_code, 'creative_' ) => 'ads',
		str_starts_with( $aggr_code, 'click_url' ) => 'destination',
		str_starts_with( $aggr_code, 'start_' ), str_starts_with( $aggr_code, 'end_' ) => 'schedule',
		str_starts_with( $aggr_code, 'package' ), str_starts_with( $aggr_code, 'price' ), str_starts_with( $aggr_code, 'placement' ), 'no_placements' === $aggr_code => 'package',
		'title_missing' === $aggr_code => 'name',
		default => 'account',
	};

	$aggr_check_problems[ $aggr_row ][] = $aggr_problem;
}

$aggr_check_total   = 0;
$aggr_check_ready   = 0;
$aggr_check_missing = array();

foreach ( $aggr_slots as $aggr_check_slot ) {
	if ( ! is_array( $aggr_check_slot ) ) {
		continue;
	}

	++$aggr_check_total;

	if ( ! empty( $aggr_check_slot['active'] ) && array() !== ( $aggr_check_slot['creatives'] ?? array() ) ) {
		++$aggr_check_ready;
	} else {
		$aggr_check_missing[] = (string) $aggr_check_slot['name'];
	}
}

$aggr_check_ads = sprintf(
	/* translators: 1: sizes that have an ad. 2: sizes in the package. */
	_n( '%1$d of %2$d size ready.', '%1$d of %2$d sizes ready.', $aggr_check_total, 'aggressive-ads' ),
	$aggr_check_ready,
	$aggr_check_total
);

if ( array() !== $aggr_check_missing ) {
	$aggr_check_ads .= ' ' . sprintf(
		/* translators: %s: placement names still without a file, comma-separated. */
		_n( '%s still needs a file.', '%s still need a file.', count( $aggr_check_missing ), 'aggressive-ads' ),
		implode( ', ', $aggr_check_missing )
	);
}

$aggr_check_package = (string) ( $aggr_campaign['package_name'] ?? '' );
$aggr_check_price   = (string) ( $aggr_campaign['package_price'] ?? '' );
$aggr_check_link    = (string) ( $aggr_campaign['default_click_url'] ?? '' );
$aggr_check_tracker = (string) ( $aggr_campaign['click_tracker'] ?? '' );
$aggr_check_rows    = array(
	array(
		'key'    => 'package',
		'title'  => __( 'Package', 'aggressive-ads' ),
		'detail' => '' === $aggr_check_package ? __( 'Not chosen yet', 'aggressive-ads' ) : trim( $aggr_check_package . ( '' === $aggr_check_price ? '' : ' · ' . $aggr_check_price ) ),
		'href'   => add_query_arg( 'step', 'details', $aggr_campaign_url ) . '#aggr-packages',
		'action' => __( 'Change', 'aggressive-ads' ),
	),
	array(
		'key'    => 'schedule',
		'title'  => __( 'Schedule', 'aggressive-ads' ),
		'detail' => (string) ( $aggr_campaign['dates'] ?? '' ) . ( $aggr_run_days > 0
			? ' · ' . sprintf(
				/* translators: %d: number of days. */
				_n( '%d day', '%d days', $aggr_run_days, 'aggressive-ads' ),
				$aggr_run_days
			)
			: '' ),
		'href'   => add_query_arg( 'step', 'details', $aggr_campaign_url ) . '#aggr-schedule',
		'action' => __( 'Change', 'aggressive-ads' ),
	),
	array(
		'key'    => 'destination',
		'title'  => __( 'Destination', 'aggressive-ads' ),
		'detail' => '' === $aggr_check_link ? __( 'Given with your first ad', 'aggressive-ads' ) : $aggr_check_link,
		'href'   => add_query_arg( 'step', 'creative', $aggr_campaign_url ) . '#aggr-campaign-link',
		'action' => __( 'Change', 'aggressive-ads' ),
	),
	array(
		'key'    => 'ads',
		'title'  => __( 'Ads', 'aggressive-ads' ),
		'detail' => $aggr_check_ads,
		'href'   => add_query_arg( 'step', 'creative', $aggr_campaign_url ) . '#aggr-uploads',
		'action' => __( 'Change', 'aggressive-ads' ),
	),
	array(
		'key'    => 'name',
		'title'  => __( 'Name', 'aggressive-ads' ),
		'detail' => (string) ( $aggr_campaign['title'] ?? '' ),
		'href'   => '#aggr-rename',
		'action' => __( 'Rename', 'aggressive-ads' ),
	),
);

/*
 * Only when there is one, and beside the destination it sits in front of: a
 * reader sent through a third party should be a thing the advertiser sees
 * stated before they submit, not something found later in the review.
 */
if ( '' !== $aggr_check_tracker ) {
	array_splice(
		$aggr_check_rows,
		3,
		0,
		array(
			array(
				'key'    => 'tracker',
				'title'  => __( 'Click tracker', 'aggressive-ads' ),
				'detail' => $aggr_check_tracker,
				'href'   => add_query_arg( 'step', 'creative', $aggr_campaign_url ) . '#aggr-campaign-tracker',
				'action' => __( 'Change', 'aggressive-ads' ),
			),
		)
	);
}

if ( array() !== $aggr_check_problems['account'] ) {
	$aggr_check_rows[] = array(
		'key'    => 'account',
		'title'  => __( 'Account', 'aggressive-ads' ),
		'detail' => '',
		'href'   => '',
		'action' => '',
	);
}

$aggr_check_left = 0;

foreach ( $aggr_check_rows as $aggr_check_row ) {
	if ( array() !== $aggr_check_problems[ $aggr_check_row['key'] ] ) {
		++$aggr_check_left;
	}
}
?>
<div class="aggr-form aggr-review">
	<?php if ( $aggr_review_ready ) : ?>
		<section class="aggr-step-card aggr-readiness aggr-readiness--ready" aria-labelledby="aggr-readiness-heading" role="status">
	<?php else : ?>
		<section class="aggr-step-card aggr-readiness aggr-readiness--issues" aria-labelledby="aggr-readiness-heading" role="alert">
	<?php endif; ?>
		<div class="aggr-ads-section__head">
			<div>
				<h3 id="aggr-readiness-heading">
					<?php
					esc_html_e( 'Ready check', 'aggressive-ads' );
					?>
				</h3>
				<p class="aggr-hint"><?php esc_html_e( 'Everything the review team needs, checked as you go.', 'aggressive-ads' ); ?></p>
			</div>
			<?php if ( $aggr_review_ready ) : ?>
				<span class="aggr-pill aggr-pill--live"><?php esc_html_e( 'Ready', 'aggressive-ads' ); ?></span>
			<?php else : ?>
				<span class="aggr-pill aggr-pill--pending">
					<?php
					printf(
						/* translators: %d: number of things still to resolve. */
						esc_html( _n( '%d thing left', '%d things left', $aggr_check_left, 'aggressive-ads' ) ),
						(int) $aggr_check_left
					);
					?>
				</span>
			<?php endif; ?>
		</div>

		<ul class="aggr-check">
			<?php foreach ( $aggr_check_rows as $aggr_check_row ) : ?>
				<?php
				$aggr_check_issues = $aggr_check_problems[ $aggr_check_row['key'] ];
				$aggr_check_done   = array() === $aggr_check_issues;
				$aggr_check_first  = $aggr_check_done ? array() : $aggr_check_issues[0];
				$aggr_check_href   = $aggr_check_done
					? (string) $aggr_check_row['href']
					: add_query_arg( 'step', (string) $aggr_check_first['step'], $aggr_campaign_url ) . '#' . (string) $aggr_check_first['target'];
				?>
				<li class="aggr-check__row">
					<span class="aggr-check__mark<?php echo $aggr_check_done ? ' aggr-check__mark--done' : ' aggr-check__mark--todo'; ?>" aria-hidden="true">
						<?php if ( $aggr_check_done ) : ?>
							<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
						<?php endif; ?>
					</span>
					<span class="aggr-check__text">
						<span class="aggr-check__title">
							<?php echo esc_html( (string) $aggr_check_row['title'] ); ?>
							<span class="aggr-sr"><?php echo esc_html( $aggr_check_done ? __( 'done', 'aggressive-ads' ) : __( 'needs attention', 'aggressive-ads' ) ); ?></span>
						</span>
						<?php foreach ( $aggr_check_done || 'ads' === $aggr_check_row['key'] ? array( array( 'message' => $aggr_check_row['detail'] ) ) : $aggr_check_issues as $aggr_check_line ) : ?>
							<?php if ( '' !== (string) $aggr_check_line['message'] ) : ?>
								<span class="aggr-check__detail"><?php echo esc_html( (string) $aggr_check_line['message'] ); ?></span>
							<?php endif; ?>
						<?php endforeach; ?>
					</span>
					<?php if ( '' !== $aggr_check_href ) : ?>
						<a class="aggr-check__action<?php echo $aggr_check_done ? '' : ' aggr-button aggr-button--secondary aggr-button--small'; ?>" href="<?php echo esc_url( $aggr_check_href ); ?>">
							<?php
							echo esc_html(
								$aggr_check_done
									? (string) $aggr_check_row['action']
									: ( 'ads' === $aggr_check_row['key'] ? __( 'Add file', 'aggressive-ads' ) : __( 'Fix', 'aggressive-ads' ) )
							);
							?>
							<span class="aggr-sr">: <?php echo esc_html( (string) $aggr_check_row['title'] ); ?></span>
						</a>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>

		<?php
		/*
		 * The page heading renames the campaign when script runs. This is the
		 * same write for a browser where it does not, and it opens itself when
		 * the name is what is wrong, because a link that lands on a closed fold
		 * looks like a link that did nothing.
		 */
		?>
		<details id="aggr-rename" class="aggr-rename" <?php echo $aggr_title_problem ? 'open' : ''; ?>>
			<summary><?php esc_html_e( 'Rename', 'aggressive-ads' ); ?></summary>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( Campaign_Actions::RENAME_ACTION ); ?>">
				<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign['id'] ); ?>">
				<input type="hidden" name="autosave_rev" value="<?php echo esc_attr( (string) $aggr_campaign['autosave_rev'] ); ?>">
				<input type="hidden" name="return_step" value="review">
				<?php wp_nonce_field( Campaign_Nonces::rename_nonce_action( (int) $aggr_campaign['id'] ) ); ?>

				<div class="aggr-field">
					<label for="aggr-title"><?php esc_html_e( 'Campaign name', 'aggressive-ads' ); ?></label>
					<p id="aggr-title-hint" class="aggr-hint"><?php esc_html_e( 'Only your team and the review team see this. It is not shown with the ad.', 'aggressive-ads' ); ?></p>
					<input
						id="aggr-title"
						name="title"
						type="text"
						value="<?php echo esc_attr( (string) $aggr_campaign['title'] ); ?>"
						maxlength="160"
						required
						aria-describedby="aggr-title-hint"
						<?php echo 'aggr-title' === $aggr_error_for ? 'aria-invalid="true"' : ''; ?>
					>
				</div>

				<div class="aggr-form__actions">
					<button class="aggr-button aggr-button--secondary" type="submit"><?php esc_html_e( 'Save name', 'aggressive-ads' ); ?></button>
				</div>
			</form>
		</details>
	</section>
</div>
