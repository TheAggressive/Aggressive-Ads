<?php
/**
 * Design-system and accessibility constraints for campaign creation.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;
use Aggressive\Ads\Portal\Campaign_Nonces;

/**
 * Pins the semantic structure that automated CSS review cannot infer.
 */
final class CampaignCreationDesignSystemTest extends TestCase {

	/**
	 * Creation remains a real authenticated form without requiring JavaScript.
	 *
	 * @return void
	 */
	public function test_campaign_creation_has_a_progressive_form_path(): void {
		$list = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/screens/campaigns.php' );
		$base = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/base.php' );

		// The whole wizard, so an assertion survives a step moving to a partial.
		$detail = $this->wizard();

		$this->assertIsString( $list );
		$this->assertIsString( $base );
		$this->assertStringContainsString( 'show_admin_bar( false )', $base );
		$this->assertStringContainsString( "remove_action( 'wp_body_open', 'wp_admin_bar_render', 0 )", $base );
		$this->assertStringContainsString( 'Campaign_Actions::CREATE_ACTION', $list );
		$this->assertStringContainsString( 'Campaign_Actions::COPY_ACTION', $detail );
		$this->assertStringContainsString( 'Campaign_Nonces::copy_nonce_action', $detail );
		$this->assertStringContainsString( 'Campaign_Actions::SAVE_ACTION', $detail );
		$this->assertStringContainsString( 'name="package_id"', $detail );
		$this->assertStringContainsString( 'Campaign_Actions::COMPLETE_CREATIVE_ACTION', $detail );
		$this->assertStringContainsString( 'Campaign_Nonces::creative_nonce_action', $detail );
		$this->assertStringContainsString( 'Campaign_Actions::RENAME_ACTION', $detail );
		$this->assertStringContainsString( 'Campaign_Nonces::rename_nonce_action', $detail );
		$this->assertStringContainsString( 'Campaign_Actions::SUBMIT_ACTION', $detail );
		$this->assertStringContainsString( 'Campaign_Nonces::submit_nonce_action', $detail );
		$this->assertStringContainsString( 'Creative_Actions::UPLOAD_ACTION', $detail );
		$this->assertStringContainsString( 'campaign-overlays.php', $detail );
		$overlays = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-overlays.php' );
		$this->assertIsString( $overlays );
		$this->assertStringContainsString( 'Creative_Actions::REMOVE_ACTION', $overlays );
		$this->assertStringContainsString( 'wp_nonce_field', $list );
		$this->assertStringContainsString( 'wp_nonce_field', $detail );
		$this->assertStringContainsString( 'type="date"', $detail );
		// The earliest start reaches the date field through the shared schedule.
		$this->assertStringContainsString( '$aggr_sched_min          = $aggr_min_start_date;', $detail );
		$this->assertStringContainsString( 'min="\' . esc_attr( $aggr_sched_min )', $detail );
		$this->assertStringContainsString( 'type="radio"', $detail );
		$this->assertStringContainsString( 'type="file"', $detail );
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $detail );
		// From the rules, not written out: four hand-kept copies were how a new type would miss one.
		$this->assertStringContainsString( 'accept="<?php echo esc_attr( Upload_Rules::accept_attribute() ); ?>"', $detail );
		$this->assertStringNotContainsString( 'accept="image/', $detail );
		$this->assertStringContainsString( 'required', $detail );
	}

	/**
	 * Wizard progress and validation retain their announced semantics.
	 *
	 * @return void
	 */
	public function test_wizard_structure_is_accessible(): void {
		$template = $this->wizard();
		$progress = array();

		$this->assertStringContainsString( 'aria-current="step"', $template );
		$this->assertStringContainsString( 'Campaign creation progress', $template );
		$this->assertSame( 1, preg_match( '/<ol class="aggr-steps".*?<\/ol>/s', $template, $progress ) );

		/*
		 * The bar is rendered from a list, so counting `<li` in the markup
		 * counts the loop, not the steps. The list is what has to name one
		 * label per displayable step, and the bar has to be drawn from it.
		 */
		$labels = array();
		$this->assertSame( 1, preg_match( '/\$aggr_steps\s*=\s*array\((.*?)\);/s', $template, $labels ) );
		$this->assertSame( 3, substr_count( $labels[1], '=> __(' ), 'The documented wizard has three named steps.' );
		$this->assertStringContainsString( 'foreach ( $aggr_steps as', $progress[0] );
		$this->assertStringContainsString( 'role="alert"', $template );
		$this->assertStringContainsString( 'aria-describedby=', $template );
		$this->assertStringContainsString( 'aggr-readiness-heading', $template );
		$this->assertStringContainsString( 'aggr-review-preview-heading', $template );
		$this->assertStringContainsString( 'id="aggr-rename"', $template );
		$this->assertStringContainsString( 'aggr-submit-heading', $template );
		$this->assertStringContainsString( 'Submit for review', $template );
		$this->assertStringContainsString( '<fieldset', $template );
		$this->assertStringContainsString( '<legend>', $template );
		$this->assertStringContainsString( 'Assets::WIZARD_STORE', $template );
		$this->assertStringContainsString( 'Assets::AUTOSAVE_STORE', $template );
		$this->assertStringContainsString( 'Assets::UPLOAD_STORE', $template );
		$this->assertStringContainsString( 'tabindex="-1"', $template );
		$this->assertStringContainsString( 'id="aggr-details-heading"', $template );

		/*
		 * Both questions the first step asks, each its own named group: the
		 * package a radio group and the dates a fieldset of labelled inputs.
		 * Merging steps is only an improvement if each still announces as the
		 * question it is. The name keeps a labelled input for a browser without
		 * script, on review.
		 */
		$this->assertStringContainsString( 'for="aggr-title"', $template );
		$this->assertStringContainsString( 'id="aggr-packages"', $template );
		$this->assertStringContainsString( 'id="aggr-schedule"', $template );
		// Each package card is described by the sentence above the grid, named by the step that draws it.
		$this->assertStringContainsString( "\$aggr_grid_hint     = 'aggr-packages-hint';", $template );
		$this->assertStringContainsString( 'aria-describedby="<?php echo esc_attr( $aggr_grid_hint ); ?>"', $template );

		foreach ( array( 'package', 'destination', 'submit' ) as $retired ) {
			$this->assertSame(
				0,
				substr_count( $template, "add_query_arg( 'step', '{$retired}'" ),
				"Nothing may still link to the {$retired} step, which no longer exists."
			);
		}
	}

	/**
	 * The wizard as a reader meets it: the screen plus the steps it requires.
	 *
	 * Assertions here are about the rendered wizard, not about which file a
	 * given line currently sits in. Reading only `campaign.php` made them fail
	 * the moment the creative step moved to a partial — the content was
	 * unchanged and the guard had simply stopped looking at it, which is the
	 * same failure as a guard that silently stops matching.
	 *
	 * @return string
	 */
	private function wizard(): string {
		$parts = array(
			AGGR_PLUGIN_DIR . 'templates/portal/screens/campaign.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-more-actions.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-plan-step.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-package-grid.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-schedule-fields.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-destination-card.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-creative-step.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-review-step.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-order-summary.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-review-rest.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-upload-form.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-destination.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-artwork.php',
			AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-share.php',
		);

		$read = array();

		foreach ( $parts as $path ) {
			$contents = file_get_contents( $path );

			$this->assertIsString( $contents, $path . ' could not be read, so these assertions cover nothing.' );

			$read[] = $contents;
		}

		return implode( "\n", $read );
	}

	/**
	 * Field labels state their own case rather than inheriting the theme's.
	 *
	 * The portal renders inside whatever theme the site runs. LAAO's own
	 * stylesheet opens with a bare `label { text-transform: uppercase }`,
	 * which reached every field in the portal and made the forms shout —
	 * costing width in a card that is already a third of the page. Asserted
	 * here because the defence is one declaration and its absence looks
	 * exactly like nothing being wrong.
	 *
	 * @return void
	 */
	public function test_submit_buttons_resist_a_theme_button_rule(): void {
		$css = Portal_Styles::contents();

		/*
		 * LAAO styles `button[type="submit"]` red, white and uppercase, which
		 * outranks every single-class button rule in the portal. The guard is
		 * a handful of `.aggr-portal`-scoped declarations, and losing any of
		 * them looks like nothing until a theme repaints the buttons.
		 */
		$this->assertSame( 1, preg_match( '/\.aggr-portal button\[type="submit"\] \{[^}]*text-transform: none;/s', $css ), 'Portal submit buttons will take a theme\'s capitals again.' );
		$this->assertSame( 1, preg_match( '/\.aggr-portal \.aggr-button \{[^}]*background: var\(--aggr-color-primary\);[^}]*color: var\(--aggr-color-on-primary\);/s', $css ), 'Portal buttons will take a theme\'s colours again.' );
		$this->assertSame( 1, preg_match( '/\.aggr-portal \.aggr-button--secondary \{[^}]*background: var\(--aggr-color-surface\);/s', $css ), 'Secondary buttons will take a theme\'s red again.' );
	}

	/**
	 * Field labels state their own case rather than inheriting the theme's.
	 *
	 * @return void
	 */
	public function test_field_labels_resist_a_theme_shouting_at_them(): void {
		$css = Portal_Styles::contents();

		$this->assertSame(
			1,
			preg_match(
				'/\.aggr-field label,\s*\.aggr-fieldset legend \{[^}]*text-transform: none;/s',
				$css
			),
			'A theme with a bare label rule will uppercase every field in the portal again.'
		);

		// The package cards are labels too, and shouted their names until guarded.
		$this->assertSame(
			1,
			preg_match( '/\.aggr-portal label\.aggr-choice \{[^}]*text-transform: none;/s', $css ),
			'A theme with a bare label rule will uppercase the package cards again.'
		);
	}

	/**
	 * Every stated size limit comes from the placement, never from a constant.
	 *
	 * The form said "Maximum file size: 2 MB" on every placement while the
	 * server enforced whatever that placement was set to. A hardcoded figure
	 * in this template is the failure, so the absence of one is asserted
	 * alongside the slot value being read.
	 *
	 * @return void
	 */
	public function test_the_upload_form_states_the_placement_limit(): void {
		$template = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-upload-form.php' );

		$this->assertIsString( $template, 'The upload form could not be read, so these assertions cover nothing.' );

		$this->assertSame(
			1,
			substr_count( $template, "\$aggr_slot['max_size']" ),
			'The size hint has to read the placement own limit from the slot.'
		);
		$this->assertSame(
			0,
			substr_count( $template, '2 MB' ),
			'A fixed size is back in the creative step. Every limit here belongs to a placement.'
		);
	}

	/**
	 * Automatic upload buttons do not flash; responsive and scriptless forms retain explicit submission.
	 *
	 * It shipped visible and `init` hid it, so every load flashed a button and
	 * then withdrew it, directly under a sentence saying there is no upload
	 * button. All three halves are asserted because any one of them alone
	 * passes over a broken state: the attribute without the `<noscript>` rule
	 * strands a browser that will never run the module, the rule without the
	 * attribute still flashes, and leaving the assignment in the module means
	 * the next reader cannot tell which half is load-bearing.
	 *
	 * @return void
	 */
	public function test_upload_button_ships_hidden_with_a_noscript_restore(): void {
		$form   = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-upload-form.php' );
		$step   = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-creative-step.php' );
		$module = file_get_contents( AGGR_PLUGIN_DIR . 'src/interactivity/upload.ts' );

		$this->assertIsString( $form, 'The upload form could not be read, so these assertions cover nothing.' );
		$this->assertIsString( $step, 'The creative step could not be read, so these assertions cover nothing.' );
		$this->assertIsString( $module, 'The upload module could not be read, so these assertions cover nothing.' );

		$this->assertSame(
			1,
			substr_count( $form, "type=\"submit\" <?php echo \$aggr_responsive ? '' : 'hidden'; ?>>" ),
			'Automatic forms must start hidden; responsive forms need an explicit button before optional files are selected.'
		);

		/*
		 * The rule stays on the step rather than moving with the form: the
		 * form renders twice — inline on an empty placement and inside the
		 * add-a-creative dialog — and one document-wide rule covers both,
		 * where one per form would emit it twice.
		 */
		$this->assertStringContainsString(
			'<noscript><style>.aggr-portal .aggr-upload-form button[type="submit"][hidden]{display:inline-flex!important}</style></noscript>',
			$step,
			'A browser that never runs the module needs the button back.'
		);
		$this->assertStringNotContainsString(
			'button.hidden = true',
			$module,
			'Hiding from script is what caused the flash. The template owns it now.'
		);
	}

	/**
	 * Metric tiles are gated on View_Data, not hardcoded zeros in the template.
	 *
	 * @return void
	 */
	public function test_dashboard_metrics_are_gated(): void {
		$dashboard = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/screens/dashboard.php' );
		$table     = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-table.php' );
		$detail    = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/screens/campaign.php' );

		$this->assertIsString( $dashboard );
		$this->assertIsString( $table );
		$this->assertIsString( $detail );
		// The delivery card is shared by the dashboard and a campaign's page.
		$card = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/delivery-card.php' );

		$this->assertIsString( $card );
		$this->assertStringContainsString( 'delivery_counts()', $dashboard );
		$this->assertStringContainsString( 'delivery_series()', $dashboard );
		$this->assertStringContainsString( 'partials/delivery-card.php', $dashboard );
		$this->assertStringContainsString( 'partials/delivery-card.php', $detail );
		$this->assertStringContainsString( 'partials/sparkline.php', $card );
		$this->assertStringContainsString( 'Impressions and clicks from native delivery', $card );
		$this->assertStringContainsString( '$aggr_show_metrics', $table );
		$this->assertStringContainsString( 'CTR', $table );

		/*
		 * A campaign's figures are the delivery card's alone now; the Summary
		 * panel that repeated them is gone. The card is only drawn when there
		 * is delivery to show, which is empty whenever Reporting is off — the
		 * gate this assertion follows to where it now lives.
		 */
		$this->assertStringContainsString( "array() !== ( \$aggr_campaign['delivery'] ?? array() )", $detail );

		/*
		 * Conversions are gated the same way and, unlike the others, have an
		 * absence that must not render as a number: a campaign nothing measured
		 * says so in words. A template that printed `0` there would claim the
		 * campaign converted nobody.
		 */
		// The card prints what Delivery_View_Data formats, which is where the
		// words for an unmeasured figure live.
		$delivery = file_get_contents( AGGR_PLUGIN_DIR . 'inc/Portal/class-delivery-view-data.php' );

		$this->assertIsString( $delivery );
		$this->assertStringContainsString( "__( 'Not measured', 'aggressive-ads' )", $delivery );
		$this->assertStringContainsString( 'Not measured', $table );
	}

	/**
	 * The share control appears only where there is something to share with.
	 *
	 * A weight beside a single creative claims a choice the selector never
	 * makes: with nothing to compete against, every weight delivers the same
	 * hundred per cent. Rendering it anyway would be the interface asserting
	 * behaviour the domain does not have — the failure this codebase keeps
	 * finding from the other direction, where a control exists over a mechanism
	 * that does nothing.
	 *
	 * @return void
	 */
	public function test_the_share_control_needs_a_second_creative_to_appear(): void {
		$partial = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/campaign-variant-share.php' );

		$this->assertIsString( $partial );

		$this->assertStringContainsString(
			"count( \$aggr_slot['creatives'] ) < 2",
			$partial,
			'The share control no longer checks that the placement holds a second creative.'
		);

		/*
		 * A creative with no assignment carries a null weight and a null
		 * share rather than zero, and the control must not offer to set a
		 * share for something that is not delivering yet.
		 */
		$this->assertStringContainsString( "null === ( \$aggr_creative['weight'] ?? null )", $partial );
		$this->assertStringContainsString( 'null === $aggr_share_ratio', $partial );

		/*
		 * The field is the percentage, and its bounds come from the domain:
		 * at least the minimum, and at most a hundred less one per cent for
		 * every other creative on the placement.
		 */
		$this->assertStringContainsString( 'name="share"', $partial );
		$this->assertStringContainsString( 'Assignment_Rules::MIN_WEIGHT', $partial );
		$this->assertStringContainsString( 'Assignment_Rules::SHARE_TOTAL - ( count( $aggr_slot[\'creatives\'] ) - 1 )', $partial );

		// And the write is nonce-protected, like every other portal write.
		$this->assertStringContainsString( 'weight_nonce_action', $partial );
	}

	/**
	 * **The wizard lets a placement carry more than one creative.**
	 *
	 * It used to require exactly one, which contradicted the only two rules
	 * that decide anything: `Creative_Manager` permits ten on a placement, and
	 * `Campaign_Validator` accepts a placement covered by any number of them,
	 * because `Coverage_Service` counts a placement as covered once however
	 * many cover it. An advertiser could upload a second creative, was
	 * permitted to, would have been accepted — and was stopped by a wizard step
	 * telling them a placement needs exactly one.
	 *
	 * That is why weighted variants were unreachable without calling the REST
	 * route by hand, despite delivery having supported them all along.
	 *
	 * Asserted on the template because that is where the contradicting rule
	 * lived. A count comparison here is the shape of the defect: `1 !==` is a
	 * cap, `array() ===` is a requirement, and only one of them agrees with the
	 * validator.
	 *
	 * @return void
	 */
	public function test_the_creative_step_requires_at_least_one_not_exactly_one(): void {
		$screen = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/screens/campaign.php' );

		$this->assertIsString( $screen );

		$this->assertStringContainsString(
			"array() === \$aggr_slot['creatives']",
			$screen,
			'The creative step no longer asks whether a placement has any creative at all.'
		);
		$this->assertStringNotContainsString(
			"1 !== count( \$aggr_slot['creatives'] )",
			$screen,
			'The wizard requires exactly one creative again, so a second variant is a dead end.'
		);

		/*
		 * And the copy agrees with the rule. A gate that accepts two while its
		 * own sentence says "exactly one" teaches the advertiser the wrong
		 * thing about their own campaign.
		 */
		$this->assertStringNotContainsString( 'needs exactly one creative', $screen );
		$this->assertStringContainsString( 'at least one creative', $screen );
	}

	/**
	 * The reporting window governs the figures it sits beside, and only those.
	 *
	 * The dashboard shows two kinds of number: all-time counts of where each
	 * campaign has got to, and delivery for a chosen window. Both were rendered
	 * as the same `aggr-stat` card with the window picker floating between
	 * them, so narrowing to seven days read as "3 campaigns ran this week" —
	 * a correct figure answering a question nobody asked, which misinforms just
	 * as effectively as a wrong one.
	 *
	 * Order is the assertion because order is the fix: the pipeline counts come
	 * first in their own markup, then the delivery section, then the picker
	 * inside it, then the tiles the picker changes.
	 *
	 * @return void
	 */
	public function test_the_reporting_window_is_scoped_to_the_delivery_figures(): void {
		$dashboard = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/screens/dashboard.php' );
		$card      = file_get_contents( AGGR_PLUGIN_DIR . 'templates/portal/partials/delivery-card.php' );

		$this->assertIsString( $dashboard );
		$this->assertIsString( $card );

		// The pipeline counts come first, then the card that carries the window.
		$counts  = strpos( $dashboard, 'class="aggr-pipeline"' );
		$include = strpos( $dashboard, 'partials/delivery-card.php' );

		$this->assertIsInt( $counts, 'The pipeline counts render as their own list, not as metric tiles.' );
		$this->assertIsInt( $include );
		$this->assertLessThan( $include, $counts );
		$this->assertSame( 0, substr_count( $dashboard, 'class="aggr-stats"' ), 'Delivery tiles belong to the card, not the dashboard.' );

		$section = strpos( $card, 'class="aggr-delivery"' );
		$picker  = strpos( $card, 'class="aggr-range"' );
		$tiles   = strpos( $card, 'class="aggr-stats"' );

		$this->assertIsInt( $section, 'Delivery is a section so the picker has something to belong to.' );
		$this->assertIsInt( $picker );
		$this->assertIsInt( $tiles );
		$this->assertLessThan( $picker, $section, 'The picker must sit inside the section it governs.' );
		$this->assertLessThan( $tiles, $picker );

		$this->assertSame(
			1,
			substr_count( $card, 'class="aggr-stats"' ),
			'A second tile row is how the two kinds of number became indistinguishable.'
		);
	}

	/**
	 * New controls use the shared touch-target and color token vocabulary.
	 *
	 * @return void
	 */
	public function test_creation_styles_use_shared_tokens(): void {
		$css = Portal_Styles::contents();

		$this->assertStringContainsString( '.aggr-form', $css );
		$this->assertStringContainsString( '.aggr-steps', $css );
		$this->assertStringContainsString( '.aggr-choice--package', $css );
		$this->assertStringContainsString( '.aggr-dashboard--split', $css );
		$this->assertStringContainsString( '.aggr-pipeline__value', $css );
		$this->assertStringContainsString( '.aggr-delivery__head', $css );
		$this->assertStringContainsString( '.aggr-spark__track', $css );
		$this->assertStringContainsString( '.aggr-button--secondary', $css );
		$this->assertStringContainsString( '.aggr-upload-card', $css );
		$this->assertStringContainsString( '.aggr-upload-form', $css );
		$this->assertStringContainsString( '.aggr-confirmation', $css );
		$this->assertStringContainsString( '.aggr-destination-card', $css );
		$this->assertStringContainsString( '.aggr-readiness--ready', $css );
		$this->assertStringContainsString( '.aggr-readiness--issues', $css );
		$this->assertStringContainsString( '.aggr-review-card', $css );
		$this->assertStringContainsString( '.aggr-review-creative', $css );
		$this->assertStringContainsString( '.aggr-submit-card', $css );
		$this->assertStringContainsString( '.aggr-sr', $css );
		$this->assertStringContainsString( '.aggr-upload-form.is-drop-target', $css );
		$this->assertStringContainsString( '::file-selector-button', $css );
		$this->assertStringContainsString( 'min-height: var(--aggr-control-min)', $css );
		$this->assertStringContainsString( 'var(--aggr-color-danger-tint)', $css );
	}

	/**
	 * Host-theme element rules cannot outrank the scoped component system.
	 *
	 * Token defaults stay layered so a theme can override them deliberately.
	 * Component rules must remain unlayered because the CSS cascade gives every
	 * unlayered declaration priority over every normal declaration in a layer,
	 * regardless of selector specificity.
	 *
	 * @return void
	 */
	public function test_only_token_defaults_use_a_cascade_layer(): void {
		$css = Portal_Styles::contents();

		$this->assertSame( 2, substr_count( $css, '@layer aggr-tokens' ) );
		$this->assertStringNotContainsString( '@layer aggr-reset', $css );
		$this->assertStringNotContainsString( '@layer aggr-layout', $css );
		$this->assertStringNotContainsString( '@layer aggr-components', $css );
	}

	/**
	 * Archivo is self-hosted. A Google Fonts URL is a privacy defect.
	 *
	 * @return void
	 */
	public function test_archivo_is_self_hosted(): void {
		$css = Portal_Styles::contents();

		$this->assertStringContainsString( '@font-face', $css );
		$this->assertStringContainsString( 'archivo-latin-wght-normal.woff2', $css );
		$this->assertStringContainsString( 'font-display: swap', $css );
		$this->assertStringNotContainsString( 'fonts.googleapis.com', $css );
		$this->assertStringNotContainsString( 'fonts.gstatic.com', $css );
		$this->assertFileExists( AGGR_PLUGIN_DIR . 'src/styles/fonts/archivo-latin-wght-normal.woff2' );
		$this->assertFileExists( AGGR_PLUGIN_DIR . 'src/styles/fonts/archivo-latin-ext-wght-normal.woff2' );
		$this->assertFileExists( AGGR_PLUGIN_DIR . 'assets/fonts/OFL.txt' );
	}
}
