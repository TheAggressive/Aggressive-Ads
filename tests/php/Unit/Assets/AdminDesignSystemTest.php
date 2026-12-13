<?php
/**
 * Design-system constraints for the staff review surface.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;

/**
 * Prevents the admin workflow from becoming a second, disconnected UI system.
 */
final class AdminDesignSystemTest extends TestCase {

	/**
	 * Admin layout owns no literal colors; all visual decisions stay in tokens.
	 *
	 * @return void
	 */
	public function test_admin_css_uses_the_shared_color_tokens(): void {
		$css = file_get_contents( AGGR_PLUGIN_DIR . 'src/styles/admin.css' );

		$this->assertIsString( $css, 'src/styles/admin.css must be readable.' );
		$this->assertStringContainsString( '--aggr-', $css );
		$this->assertDoesNotMatchRegularExpression( '/#[0-9a-fA-F]{3,8}\b/', $css, 'Admin CSS introduced a literal color outside the token layer.' );
	}

	/**
	 * Interactive controls keep the shared minimum touch target.
	 *
	 * @return void
	 */
	public function test_admin_navigation_uses_the_control_size_token(): void {
		$css = file_get_contents( AGGR_PLUGIN_DIR . 'src/styles/admin.css' );

		$this->assertIsString( $css );
		$this->assertGreaterThanOrEqual( 2, substr_count( $css, 'var(--aggr-control-min)' ) );
		$this->assertStringNotContainsString( '@layer', $css, 'Layered component rules lose to unlayered wp-admin element styles.' );
	}

	/**
	 * The review screens keep their accessible structure after the conversion.
	 *
	 * The two templates these assertions read no longer exist — the screens are
	 * React writing through REST. What they were protecting is the structure
	 * itself, so it is asserted against the components that now render it.
	 *
	 * **The scoped-header assertion moved, because the queue table did.** The
	 * queue is a DataViews table now, so `queue.tsx` no longer writes a `<th>`
	 * at all — DataViews emits `scope="col"` itself, and `review.spec.ts` runs
	 * axe against the rendered screen three times, which checks header
	 * semantics on real output rather than by matching a string in a file. That
	 * is the stronger guarantee; this one was checking the wrong place once the
	 * markup moved.
	 *
	 * **One dialog and one button vocabulary with the other staff screens.**
	 * Review's panels, pills and forms stay the plugin's own, which is what
	 * `src/styles/admin.css` exists for. Its dialogs are core's `Modal` and its
	 * buttons core's `Button`, like every other staff screen's (#330, #338):
	 * so wp-components may reach Review, but only those and the dialog's
	 * controls, and the portal's `aggr-button` may not. The queue's table is
	 * DataViews, the one thing DataViews is for, keeping the portal's pill
	 * through the field's `render`.
	 *
	 * @return void
	 */
	public function test_review_screens_keep_accessible_structure(): void {
		$queue    = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/queue.tsx' );
		$campaign = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/campaign.tsx' );

		$this->assertIsString( $queue );
		$this->assertIsString( $campaign );

		$this->assertStringContainsString( 'aria-current', $queue );
		$this->assertStringContainsString( 'aria-labelledby', $campaign );

		// The queue's table is DataViews; the pill beside it is not. Mixing on
		// purpose, and only this far.
		$table = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/queue-table.tsx' );
		$this->assertIsString( $table );
		$this->assertStringContainsString( '@wordpress/dataviews', $table );
		$this->assertStringContainsString( 'aggr-pill', $table );

		/*
		 * The detail screen is several files: the creative card and the
		 * delivery policy were split out of campaign.tsx, and a check that
		 * read only that file would go on passing over textareas it can no
		 * longer see. Every file that draws part of the screen is read.
		 */
		$detail = '';

		foreach ( array( 'campaign.tsx', 'creative.tsx', 'delivery.tsx', 'activity.tsx', 'readiness.tsx' ) as $file ) {
			$part = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/' . $file );
			$this->assertIsString( $part, $file . ' is part of the detail screen and must be readable.' );
			$detail .= $part;
		}

		$this->assertGreaterThan( 0, substr_count( $detail, '<textarea' ), 'No textareas found: has the detail screen moved?' );

		// Every textarea on the detail screen is reachable by its label. These
		// two files label nothing else, so the counts must match exactly.
		foreach ( array( 'campaign.tsx', 'creative.tsx' ) as $file ) {
			$part = (string) file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/' . $file );

			$this->assertSame(
				substr_count( $part, '<textarea' ),
				substr_count( $part, 'htmlFor=' ),
				'A textarea in ' . $file . ' has no label bound to it.'
			);
		}

		// The delivery policy labels many inputs, so its one textarea — the
		// JSON fallback — is checked for the pairing itself.
		$delivery = (string) file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/delivery.tsx' );
		$this->assertSame( 1, substr_count( $delivery, '<textarea' ) );
		$this->assertMatchesRegularExpression(
			'/<label htmlFor=\{ id \}>.*?<textarea\s+id=\{ id \}/s',
			$delivery,
			'The policy fallback textarea is not bound to its label.'
		);

		// The page's own pieces stay the plugin's.
		$this->assertStringContainsString( 'aggr-panel', $campaign );

		/*
		 * From wp-components, Review takes the button and the dialog with its
		 * controls, and nothing else: a Card or a Panel here would be the
		 * half-and-half page admin.css exists to avoid. Every file of both
		 * screens is read, by glob, so a new one cannot go unseen.
		 */
		$allowed = array( 'Button', 'Modal', 'SelectControl', 'TextControl', 'TextareaControl' );
		$files   = (array) glob( AGGR_PLUGIN_DIR . 'src/admin/review/*.tsx' );

		$this->assertGreaterThan( 8, count( $files ), 'The review sources moved; this reads nothing.' );

		foreach ( $files as $file ) {
			$source = (string) file_get_contents( (string) $file );
			$name   = basename( (string) $file );

			$this->assertStringNotContainsString( 'aggr-button', $source, "{$name} uses the portal's button; use core's Button." );

			if ( 1 === preg_match( "/import \\{([^}]*)\\} from '@wordpress\\/components';/", $source, $import ) ) {
				$names = array_filter( array_map( 'trim', explode( ',', $import[1] ) ) );

				$this->assertSame( array(), array_values( array_diff( $names, $allowed ) ), "{$name} imports more of wp-components than the button and the dialog." );
			}
		}

		$decisions = (string) file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/review/decisions.tsx' );
		$this->assertStringContainsString( "from './decisions'", $campaign );

		// And there is no second dialog: no screen of Review draws its own.
		foreach ( (array) glob( AGGR_PLUGIN_DIR . 'src/admin/review/*.tsx' ) as $file ) {
			$this->assertStringNotContainsString( 'role="dialog"', (string) file_get_contents( (string) $file ), basename( (string) $file ) . ' draws its own dialog; use core\'s Modal.' );
		}

		$this->assertStringContainsString( '<Modal', $decisions );
		$this->assertStringContainsString( '<Modal', $queue );
	}

	/**
	 * A placement is deactivated, never deleted.
	 *
	 * The markup assertions that used to live here described a server-rendered
	 * form that no longer exists — Placements is a React screen writing through
	 * REST. What they were really protecting survives the move and is asserted
	 * where it now lives: there is no delete affordance and no route to reach
	 * one. Deleting a placement would orphan every package that sells it and
	 * every campaign snapshot that bought one.
	 *
	 * @return void
	 */
	public function test_a_placement_can_never_be_deleted(): void {
		$controller = file_get_contents( AGGR_PLUGIN_DIR . 'inc/REST/class-placements-controller.php' );

		$this->assertIsString( $controller );
		$this->assertStringNotContainsString( "'DELETE'", $controller );
		$this->assertStringContainsString( 'is_active', $controller );

		/*
		 * Every module, because this is a negative assertion.
		 *
		 * Pinned to `index.tsx` it passed while a delete affordance sat in
		 * `form.tsx` — verified, not supposed. A negative that only looks at
		 * one of two files reports the absence of what it did not look for,
		 * which for a safety guard is worse than having none: deleting a
		 * placement orphans every package that sells it and every campaign
		 * snapshot that bought one.
		 */
		$this->assertStringNotContainsString( 'Delete placement', $this->inventory_screen() );
	}

	/**
	 * Every module of the placements screen, concatenated.
	 *
	 * **Read as a directory, never as a filename.** Both guards below were
	 * pinned to `index.tsx`, and the DataViews refactor moved half the screen
	 * into `form.tsx`. One of them failed loudly and was found; the other is a
	 * negative assertion and passed over a file it was no longer looking at.
	 * A guard tied to a filename is a guard the next split escapes.
	 *
	 * @return string
	 */
	private function inventory_screen(): string {
		$modules = glob( AGGR_PLUGIN_DIR . 'src/admin/inventory/*.tsx' );

		$this->assertIsArray( $modules );
		$this->assertNotCount(
			0,
			$modules,
			'The placements screen has no modules, so every assertion over it would pass over nothing.'
		);

		$source = '';

		foreach ( $modules as $module ) {
			$source .= (string) file_get_contents( $module );
		}

		return $source;
	}

	/**
	 * Placements keeps the size choices the deleted template offered.
	 *
	 * The common-size list and the custom escape hatch are the whole point of
	 * the screen: without the second, a site with a slot that is not an IAB
	 * size cannot sell it at all.
	 *
	 * @return void
	 */
	public function test_inventory_offers_common_and_custom_sizes(): void {
		$screen = $this->inventory_screen();
		$php    = file_get_contents( AGGR_PLUGIN_DIR . 'inc/Admin/class-placement-screen.php' );

		$this->assertIsString( $php );

		// The strings live in PHP because make-pot does not parse .tsx.
		$this->assertStringContainsString( "'customSize'", $screen );
		$this->assertStringContainsString( 'Custom size', $php );
		$this->assertStringContainsString( 'Create placement', $php );
		// A translation call would need this import, and make-pot would still
		// never see the string. Asserting on the import rather than on "__("
		// matters: the only "__(" in the file is the comment saying not to.
		$this->assertStringNotContainsString( "from '@wordpress/i18n'", $screen );
	}

	/**
	 * A package is deactivated, never deleted.
	 *
	 * The markup assertions that used to live here described a server-rendered
	 * form that no longer exists — the catalogue is a React screen writing
	 * through REST. What they were really protecting survives the move and is
	 * asserted where it now lives: there is no delete affordance and no route to
	 * reach one. Deleting a package would orphan the snapshot every campaign that
	 * bought it still points at.
	 *
	 * @return void
	 */
	public function test_a_package_can_never_be_deleted(): void {
		$controller = file_get_contents( AGGR_PLUGIN_DIR . 'inc/REST/class-packages-controller.php' );
		$screen     = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/packages/index.tsx' );

		$this->assertIsString( $controller );
		$this->assertIsString( $screen );

		$this->assertStringNotContainsString( "'DELETE'", $controller );
		$this->assertStringNotContainsString( "method: 'DELETE'", $screen );
		$this->assertStringNotContainsString( 'Delete package', $screen );
	}

	/**
	 * Money never becomes a float on its way to the server.
	 *
	 * Prices are integer cents end to end. Parsing "12.34" as a float and
	 * multiplying by 100 yields 1233.9999999999998, and (int) of that is 1233 —
	 * a penny lost per package, silently, on a value customers are charged.
	 *
	 * @return void
	 */
	public function test_the_package_screen_converts_price_without_floating_point(): void {
		$screen = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/packages/index.tsx' );
		$money  = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/shared/money.ts' );
		$credit = file_get_contents( AGGR_PLUGIN_DIR . 'src/admin/billing/invoice.ts' );

		$this->assertIsString( $screen );
		$this->assertIsString( $money );
		$this->assertIsString( $credit );
		$this->assertStringNotContainsString( 'parseFloat', $screen . $money . $credit );
		$this->assertStringContainsString( 'export function toMinor', $money );
		$this->assertStringContainsString( "from '../shared/money'", $screen );
		// A credit or refund amount is converted the same way.
		$this->assertStringContainsString( "from '../shared/money'", $credit );
	}

	/**
	 * Native delivery is not a Modules checkbox. Unchecking it would black out
	 * the public site with no fallback publisher.
	 *
	 * @return void
	 */
	public function test_settings_screen_does_not_offer_native_delivery(): void {
		// The toggle list moved out of a template and into the payload the React
		// screen is hydrated with. The rule did not move: whichever file builds
		// the list is the file that must never build this one.
		$screen = file_get_contents( AGGR_PLUGIN_DIR . 'inc/Admin/class-settings-screen.php' );

		$this->assertIsString( $screen );
		$this->assertStringNotContainsString( 'MODULE_NATIVE_DELIVERY', $screen );
		$this->assertStringNotContainsString( 'Native delivery', $screen );
		$this->assertStringNotContainsString( 'native_delivery', $screen );
	}
}
