<?php
/**
 * The wizard's first step: what to buy, and when it runs.
 *
 * The package and the dates share a step because the one prices the other. A
 * fixed package sells a number of days, so an end-date field beside it asked
 * the advertiser for arithmetic the server then had to check. For a fixed
 * package the end is derived and stated; only a custom package asks for one.
 *
 * Scope is inherited from the screen, as it is for every partial here.
 *
 * @var array<string, mixed>             $aggr_campaign         The campaign being edited.
 * @var array<int, array<string, mixed>> $aggr_packages         Package options.
 * @var int                              $aggr_package_id       The campaign's saved package, or zero.
 * @var string                           $aggr_error_for        Field the current error belongs to.
 * @var string                           $aggr_min_start_date   Earliest date the start input offers.
 * @var string                           $aggr_wizard_id        Store instance id.
 * @var string                           $aggr_autosave_context Autosave store context attribute.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Assets\Assets;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Portal\Campaign_Actions;
use Aggressive\Ads\Portal\Campaign_Nonces;
use Aggressive\Ads\Portal\Date_Input;

/*
 * The package this form will post: the saved one, or else the catalogue
 * default. Whether the end date is asked for follows it, so the form a browser
 * without script submits describes the schedule the server is about to derive.
 */
$aggr_selected_package_id = $aggr_package_id;
$aggr_selected_days       = 0;
$aggr_saved_package       = null;

foreach ( $aggr_packages as $aggr_package ) {
	if ( 0 === $aggr_selected_package_id && (bool) $aggr_package['is_default'] ) {
		$aggr_selected_package_id = (int) $aggr_package['id'];
	}
}

foreach ( $aggr_packages as $aggr_package ) {
	if ( (int) $aggr_package['id'] === $aggr_selected_package_id ) {
		$aggr_selected_days = (int) $aggr_package['duration_days'];
	}

	if ( $aggr_package_id > 0 && (int) $aggr_package['id'] === $aggr_package_id ) {
		$aggr_saved_package = $aggr_package;
	}
}

/*
 * **A package already chosen is not asked for again.** Most campaigns arrive
 * here with one — picked on the dashboard, in the inventory, or kept by a
 * copy — and drawing every card again put the one open question, the dates,
 * beneath all of them. The cards are still here, folded behind "Change". They
 * stay open when the package is what is wrong, and when the saved one is no
 * longer sold, which leaves the choice to be made again.
 */
$aggr_fold_packages = null !== $aggr_saved_package && 'aggr-packages' !== $aggr_error_for;

$aggr_fixed_run   = $aggr_selected_days > 0;
$aggr_start_ts    = Date_Input::parse( (string) $aggr_campaign['start_date'], false );
$aggr_run_end     = $aggr_fixed_run && is_int( $aggr_start_ts ) ? Campaign_Rules::fixed_end_ts( $aggr_start_ts, $aggr_selected_days, wp_timezone()->getName() ) : 0;
$aggr_date_errors = in_array( $aggr_error_for, array( 'aggr-start-date', 'aggr-end-date' ), true );
?>
<form
	id="aggr-plan-form"
	class="aggr-form"
	method="post"
	action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
	data-wp-interactive="<?php echo esc_attr( Assets::AUTOSAVE_STORE ); ?>"
	<?php echo $aggr_autosave_context; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_interactivity_data_wp_context(). ?>
	data-aggr-autosave="<?php echo esc_attr( $aggr_wizard_id ); ?>"
	data-wp-init="actions.init"
>
	<input type="hidden" name="action" value="<?php echo esc_attr( Campaign_Actions::SAVE_ACTION ); ?>">
	<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $aggr_campaign['id'] ); ?>">
	<input type="hidden" name="autosave_rev" value="<?php echo esc_attr( (string) $aggr_campaign['autosave_rev'] ); ?>">
	<?php wp_nonce_field( Campaign_Nonces::save_nonce_action( (int) $aggr_campaign['id'] ) ); ?>

	<?php
	/*
	 * Not `required`, deliberately. A draft has to be savable before anything
	 * is decided so somebody can come back to it; the package is enforced at
	 * review, where Review_Readiness points the error straight back here.
	 */
	?>
	<div class="aggr-step-card">
	<fieldset id="aggr-packages" class="aggr-fieldset" <?php echo 'aggr-packages' === $aggr_error_for ? 'aria-invalid="true"' : ''; ?>>
		<legend>
			<span class="aggr-eyebrow" aria-hidden="true"><?php esc_html_e( '01 · Package', 'aggressive-ads' ); ?></span>
			<span class="aggr-step-card__title"><?php echo esc_html( $aggr_fold_packages ? __( 'Your package', 'aggressive-ads' ) : __( 'Choose a package', 'aggressive-ads' ) ); ?></span>
		</legend>
		<?php if ( $aggr_fold_packages ) : ?>
		<details class="aggr-package-fold" data-aggr-package-fold>
			<summary>
				<?php
				/*
				 * No price: a discount code or a price change since the last
				 * save makes the catalogue's figure differ from this
				 * campaign's, and the order total already states that one.
				 * `follow-plan.ts` keeps both parts true to the card chosen.
				 */
				?>
				<span class="aggr-package__name" data-aggr-chosen="name"><?php echo esc_html( (string) $aggr_saved_package['name'] ); ?></span>
				<span class="aggr-package__meta" data-aggr-chosen="meta">
					<?php
					printf(
						/* translators: 1: duration, e.g. 30 days. 2: number of ad sizes. */
						esc_html( _n( '%1$s · %2$d size', '%1$s · %2$d sizes', count( $aggr_saved_package['sizes'] ), 'aggressive-ads' ) ),
						esc_html( (string) $aggr_saved_package['duration'] ),
						(int) count( $aggr_saved_package['sizes'] )
					);
					?>
				</span>
				<span class="aggr-package-fold__change"><?php esc_html_e( 'Change package', 'aggressive-ads' ); ?></span>
			</summary>
		<?php endif; ?>
		<p id="aggr-packages-hint" class="aggr-hint"><?php esc_html_e( 'Its price and ad sizes are locked into this campaign when you choose it.', 'aggressive-ads' ); ?></p>

		<?php if ( array() === $aggr_packages ) : ?>
			<div class="aggr-empty">
				<p class="aggr-empty__title"><?php esc_html_e( 'No packages are available', 'aggressive-ads' ); ?></p>
				<p><?php esc_html_e( 'The catalogue is not configured yet. Your draft is safe; please return later or get in touch.', 'aggressive-ads' ); ?></p>
			</div>
		<?php else : ?>
			<?php
			$aggr_grid_packages = $aggr_packages;
			$aggr_grid_selected = $aggr_selected_package_id;
			$aggr_grid_current  = 0;
			$aggr_grid_hint     = 'aggr-packages-hint';

			require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-package-grid.php';
			?>
		<?php endif; ?>
		<?php if ( $aggr_fold_packages ) : ?>
		</details>
		<?php endif; ?>
	</fieldset>
	</div>

	<div class="aggr-step-card">
	<fieldset id="aggr-schedule" class="aggr-fieldset" <?php echo $aggr_date_errors ? 'aria-invalid="true"' : ''; ?>>
		<legend>
			<span class="aggr-eyebrow" aria-hidden="true"><?php esc_html_e( '02 · Schedule', 'aggressive-ads' ); ?></span>
			<span class="aggr-step-card__title"><?php esc_html_e( 'When should it run?', 'aggressive-ads' ); ?></span>
		</legend>
		<p class="aggr-hint">
			<?php
			echo $aggr_fixed_run
				? esc_html__( 'The package sets how long it runs. The start day counts as the first day.', 'aggressive-ads' )
				: esc_html__( 'A custom schedule: choose a start and an end.', 'aggressive-ads' );
			?>
		</p>

		<?php
		$aggr_sched_start        = (string) $aggr_campaign['start_date'];
		$aggr_sched_end          = (string) $aggr_campaign['end_date'];
		$aggr_sched_min          = $aggr_min_start_date;
		$aggr_sched_fixed        = $aggr_fixed_run;
		$aggr_sched_run_end      = $aggr_run_end;
		$aggr_sched_locked       = false;
		$aggr_sched_end_required = true;
		$aggr_sched_marks        = (array) ( $aggr_campaign['calendar_marks'] ?? array() );

		require AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-schedule-fields.php';
		?>
	</fieldset>
	</div>

	<?php
	/*
	 * Two labels, both true, and the right one is chosen before paint.
	 *
	 * Without JavaScript this button is the save, and "Save and continue"
	 * describes it exactly. With autosave running the step is already stored
	 * by the time anyone reaches it, so all that is left is to move on.
	 */
	?>
	<div class="aggr-form__actions">
		<button class="aggr-button aggr-wizard__primary" type="submit">
			<span class="aggr-noscript-label"><?php esc_html_e( 'Save and continue', 'aggressive-ads' ); ?></span>
			<span class="aggr-script-label"><?php esc_html_e( 'Continue to ads', 'aggressive-ads' ); ?></span>
		</button>
	</div>
</form>
