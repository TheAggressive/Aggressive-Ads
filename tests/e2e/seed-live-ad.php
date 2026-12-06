<?php
/**
 * One live, serving advertisement on a page tall enough to scroll.
 *
 * Viewability is the first behaviour whose correctness lives in the browser,
 * and it cannot be observed without a real fill: a real `IntersectionObserver`
 * against a real image that really enters the viewport. Every other seed here
 * stops short of that — the mapping seed makes an empty slot and the review
 * seed makes a campaign nobody approved.
 *
 * The page deliberately opens with the slot far below the fold, so "not seen"
 * is the starting state and scrolling is what changes it.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Assignment_Rules;
use Aggressive\Ads\Domain\Refresh_Policy;
use Aggressive\Ads\Domain\Slot_Options;
use Aggressive\Ads\Install\Creative_Assignment_Migrator;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Workflow\Campaign_State_Machine;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Creative_Assignment_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Placement_Repository;

$aggr_placement = get_posts(
	array(
		'post_type'      => Post_Types::PLACEMENT,
		'post_status'    => 'publish',
		'name'           => 'e2e-browser-placement',
		'fields'         => 'ids',
		'posts_per_page' => 1,
	)
);

$aggr_org = get_posts(
	array(
		'post_type'      => Post_Types::ORGANIZATION,
		'post_status'    => 'publish',
		'fields'         => 'ids',
		'posts_per_page' => 1,
	)
);

if ( array() === $aggr_placement || array() === $aggr_org ) {
	echo '0';

	return;
}

$aggr_placement_id = (int) $aggr_placement[0];
$aggr_org_id       = (int) $aggr_org[0];

require_once __DIR__ . '/fixture-campaign.php';

// Reset rather than reuse: a previous run recorded events against the old
// creative's tokens, and a viewability assertion has to start from nothing seen.
aggr_e2e_delete_campaign( 'e2e-live-ad' );

/*
 * Scheduled, not live — and that difference is the point of this fixture.
 *
 * An earlier version of this seeder created the campaign already `aggr_live`
 * and `$wpdb->insert`ed the assignment already `live` with its attachment
 * already set. That is the *output* of the delivery pipeline, hand-written, so
 * the browser test could only ever prove the renderer draws a creative it was
 * handed. It proved nothing about how a row reaches that state — and for a long
 * time nothing did: `Assignment_Rules::status_for_campaign()` had exactly one
 * production caller, the one-time P2 backfill, so every campaign that went live
 * afterwards kept assignments at `draft` and served nothing. The suite stayed
 * green throughout, this fixture included.
 *
 * So the campaign now starts one legal edge short of live, with a window that
 * has already opened, and the transition below is driven through the real state
 * machine. If the projection stops running, this fixture stops serving and the
 * viewability spec goes red — which is what it should always have done.
 */
$aggr_campaign_id = wp_insert_post(
	array(
		'post_type'   => Post_Types::CAMPAIGN,
		'post_status' => Post_Statuses::SCHEDULED,
		'post_title'  => 'E2E live advertisement',
		'post_name'   => 'e2e-live-ad',
	)
);

update_post_meta( $aggr_campaign_id, Campaign_Repository::META_ORG_ID, $aggr_org_id );
add_post_meta( $aggr_campaign_id, Campaign_Repository::META_PLACEMENT_ID, $aggr_placement_id );

// `scheduled → live` carries GUARD_STARTED, so the window has to have opened.
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_START_TS, time() - DAY_IN_SECONDS );
update_post_meta( $aggr_campaign_id, Campaign_Repository::META_END_TS, time() + ( 30 * DAY_IN_SECONDS ) );

/*
 * Assignments hang off the campaign's real line item, the one
 * `Creative_Assignment_Migrator` gives every creative. Writing the campaign id
 * in its place pointed delivery at a line item that does not exist, and
 * delivery refuses a candidate whose policy it cannot read
 * (`eligibility_policy_unavailable`) rather than serving it unrestricted. The
 * transition below syncs this row's status through `Line_Item_Lifecycle`.
 */
$aggr_line_items = Plugin::instance()->container()->get( Line_Item_Repository::class );
$aggr_line_item  = $aggr_line_items->ensure_default( (int) $aggr_campaign_id );

if ( null === $aggr_line_item ) {
	echo '0';

	return;
}

/*
 * An approved creative, which means the artwork is a Media Library attachment
 * and the private original is gone. That is the shape a serving ad actually has.
 *
 * Real bytes on disk, not a bare attachment post: `wp_get_attachment_image_src()`
 * reads the generated metadata, and without a file it returns false — the fill
 * then produces no payload and the slot stays empty, which looks exactly like a
 * decision that excluded the candidate.
 */
require_once ABSPATH . 'wp-admin/includes/image.php';

$aggr_uploads = wp_upload_dir();
$aggr_file    = trailingslashit( $aggr_uploads['path'] ) . 'e2e-live-ad.png';

if ( ! file_exists( $aggr_file ) ) {
	// GD frees the image itself since PHP 8; `imagedestroy()` is deprecated.
	$aggr_canvas = imagecreatetruecolor( 728, 90 );
	imagefill( $aggr_canvas, 0, 0, imagecolorallocate( $aggr_canvas, 32, 96, 160 ) );
	imagepng( $aggr_canvas, $aggr_file );
}

$aggr_image = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'E2E live creative',
		'post_status'    => 'inherit',
	),
	$aggr_file
);

wp_update_attachment_metadata( $aggr_image, wp_generate_attachment_metadata( $aggr_image, $aggr_file ) );

$aggr_creative_id = wp_insert_post(
	array(
		'post_type'   => Post_Types::CREATIVE,
		'post_status' => 'publish',
		'post_title'  => 'E2E live creative',
	)
);

update_post_meta( $aggr_creative_id, Creative_Repository::META_CAMPAIGN_ID, (int) $aggr_campaign_id );
update_post_meta( $aggr_creative_id, Creative_Repository::META_ORG_ID, $aggr_org_id );
update_post_meta( $aggr_creative_id, Creative_Repository::META_PLACEMENT_ID, $aggr_placement_id );
update_post_meta( $aggr_creative_id, Creative_Repository::META_SIZE, ( new Placement_Repository() )->size( $aggr_placement_id ) );
update_post_meta( $aggr_creative_id, Creative_Repository::META_KIND, 'image' );
update_post_meta( $aggr_creative_id, Creative_Repository::META_WIDTH, 728 );
update_post_meta( $aggr_creative_id, Creative_Repository::META_HEIGHT, 90 );
update_post_meta( $aggr_creative_id, Creative_Repository::META_CLICK_URL, home_url( '/e2e-click-landing/' ) );
update_post_meta( $aggr_creative_id, Creative_Repository::META_ALT_TEXT, 'E2E live advertisement' );
update_post_meta( $aggr_creative_id, Creative_Repository::META_ATTACHMENT_ID, (int) $aggr_image );
update_post_meta( $aggr_creative_id, Creative_Repository::META_REVIEW_STATE, 'approved' );

$aggr_assignments = Plugin::instance()->container()->get( Creative_Assignment_Repository::class );
$aggr_assignments->install_table();

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seeding this plugin's own table for a browser fixture.
$wpdb->insert(
	$aggr_assignments->table_name(),
	array(
		'line_item_id'  => (int) $aggr_line_item['id'],
		'campaign_id'   => (int) $aggr_campaign_id,
		'placement_id'  => $aggr_placement_id,
		'revision_id'   => (int) $aggr_creative_id,
		'status'        => Assignment_Rules::READY,
		'weight'        => 100,
		'click_url'     => home_url( '/e2e-click-landing/' ),
		'attachment_id' => 0,
		'alt_text'      => 'E2E live advertisement',
		'width'         => 728,
		'height'        => 90,
		'revision'      => 1,
	)
);

/*
 * A placement that asks to rotate and is not permitted to.
 *
 * **Created before the transition below, and sold, and both matter.**
 *
 * Sold, because an unsold placement never rotates whatever its policy says:
 * the first fill returns nothing, the slot collapses, and no timer is ever
 * scheduled. A browser test built on an empty placement passes with the policy
 * gate deleted, because it measures the absence of inventory rather than the
 * presence of a rule. That is what the first version of this fixture did.
 *
 * Before the transition, because `Assignment_Projection` promotes artwork onto
 * the assignments that exist when the campaign goes live. An assignment
 * inserted afterwards keeps `attachment_id` at zero, the engine refuses it with
 * `eligibility_missing_attachment`, and the slot silently never fills — which
 * is the same defect the projection entry in `open-work.md` was written about.
 * Nothing here writes the projected columns by hand; the real transition does.
 */
$aggr_forbidden = get_page_by_path( 'e2e-forbidden-placement', OBJECT, Post_Types::PLACEMENT );

if ( $aggr_forbidden instanceof WP_Post ) {
	wp_delete_post( $aggr_forbidden->ID, true );
}

$aggr_forbidden_id = (int) wp_insert_post(
	array(
		'post_type'   => Post_Types::PLACEMENT,
		'post_status' => 'publish',
		'post_title'  => 'E2E forbidden refresh',
		'post_name'   => 'e2e-forbidden-placement',
	)
);

update_post_meta( $aggr_forbidden_id, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_forbidden_id, Placement_Repository::META_SIZE, '728x90' );

( new Placement_Repository() )->set_refresh_policy( $aggr_forbidden_id, false, 2, 6 );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seeding this plugin's own table for a browser fixture.
$wpdb->insert(
	$aggr_assignments->table_name(),
	array(
		'line_item_id'  => (int) $aggr_line_item['id'],
		'campaign_id'   => (int) $aggr_campaign_id,
		'placement_id'  => $aggr_forbidden_id,
		'revision_id'   => (int) $aggr_creative_id,
		'status'        => Assignment_Rules::READY,
		'weight'        => 100,
		'click_url'     => home_url( '/e2e-click-landing/' ),
		'attachment_id' => 0,
		'alt_text'      => 'E2E forbidden refresh advertisement',
		'width'         => 728,
		'height'        => 90,
		'revision'      => 1,
	)
);

/*
 * A placement that is allowed to rotate and has nothing to rotate to.
 *
 * The counterpart to the fixture below. One eligible creative means every
 * rotation redraws the same image and fires another beacon for it, so the
 * timer must never start — and proving that needs a placement whose refresh
 * policy permits it, or the assertion would pass on the policy gate instead.
 * `e2e-forbidden-placement` cannot serve here for exactly that reason.
 */
$aggr_lonely = get_page_by_path( 'e2e-lonely-placement', OBJECT, Post_Types::PLACEMENT );

if ( $aggr_lonely instanceof WP_Post ) {
	wp_delete_post( $aggr_lonely->ID, true );
}

$aggr_lonely_id = (int) wp_insert_post(
	array(
		'post_type'   => Post_Types::PLACEMENT,
		'post_status' => 'publish',
		'post_title'  => 'E2E lonely placement',
		'post_name'   => 'e2e-lonely-placement',
	)
);

update_post_meta( $aggr_lonely_id, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_lonely_id, Placement_Repository::META_SIZE, '728x90' );

( new Placement_Repository() )->set_refresh_policy( $aggr_lonely_id, true, 2, 6 );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seeding this plugin's own table for a browser fixture.
$wpdb->insert(
	$aggr_assignments->table_name(),
	array(
		'line_item_id'  => (int) $aggr_line_item['id'],
		'campaign_id'   => (int) $aggr_campaign_id,
		'placement_id'  => $aggr_lonely_id,
		'revision_id'   => (int) $aggr_creative_id,
		'status'        => Assignment_Rules::READY,
		'weight'        => 100,
		'click_url'     => home_url( '/e2e-click-landing/' ),
		'attachment_id' => 0,
		'alt_text'      => 'E2E lonely advertisement',
		'width'         => 728,
		'height'        => 90,
		'revision'      => 1,
	)
);

/*
 * A second creative for the rotating placement, so there is something to
 * rotate *to*.
 *
 * **The fixture used to have one, and that made the rotation test dishonest.**
 * A placement with a single eligible creative redraws the same image on every
 * interval and fires a beacon for each one, so the test was demonstrating the
 * defect rather than the feature. Rotation now stops when nothing else could
 * be served, which means proving rotation needs inventory a publisher would
 * actually rotate through.
 *
 * A second colour as well as a second row: the assertion downstream is about a
 * replaced element rather than a changed `src`, but a visibly different image
 * is what makes a failing screenshot legible.
 */
$aggr_second_file = trailingslashit( $aggr_uploads['path'] ) . 'e2e-live-ad-2.png';

if ( ! file_exists( $aggr_second_file ) ) {
	$aggr_second_canvas = imagecreatetruecolor( 728, 90 );
	imagefill( $aggr_second_canvas, 0, 0, imagecolorallocate( $aggr_second_canvas, 160, 64, 32 ) );
	imagepng( $aggr_second_canvas, $aggr_second_file );
}

$aggr_second_image = wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'E2E live creative two',
		'post_status'    => 'inherit',
	),
	$aggr_second_file
);

wp_update_attachment_metadata( $aggr_second_image, wp_generate_attachment_metadata( $aggr_second_image, $aggr_second_file ) );

$aggr_second_creative_id = wp_insert_post(
	array(
		'post_type'   => Post_Types::CREATIVE,
		'post_status' => 'publish',
		'post_title'  => 'E2E live creative two',
	)
);

update_post_meta( $aggr_second_creative_id, Creative_Repository::META_CAMPAIGN_ID, (int) $aggr_campaign_id );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_ORG_ID, $aggr_org_id );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_PLACEMENT_ID, $aggr_placement_id );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_SIZE, ( new Placement_Repository() )->size( $aggr_placement_id ) );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_KIND, 'image' );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_WIDTH, 728 );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_HEIGHT, 90 );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_CLICK_URL, home_url( '/e2e-click-landing/' ) );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_ALT_TEXT, 'E2E live advertisement two' );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_ATTACHMENT_ID, (int) $aggr_second_image );
update_post_meta( $aggr_second_creative_id, Creative_Repository::META_REVIEW_STATE, 'approved' );

// Inserted before the transition for the reason spelled out above: the
// projection promotes artwork onto the assignments that exist when the
// campaign goes live, and a row added afterwards never gets an attachment.
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seeding this plugin's own table for a browser fixture.
$wpdb->insert(
	$aggr_assignments->table_name(),
	array(
		'line_item_id'  => (int) $aggr_line_item['id'],
		'campaign_id'   => (int) $aggr_campaign_id,
		'placement_id'  => $aggr_placement_id,
		'revision_id'   => (int) $aggr_second_creative_id,
		'status'        => Assignment_Rules::READY,
		'weight'        => 100,
		'click_url'     => home_url( '/e2e-click-landing/' ),
		'attachment_id' => 0,
		'alt_text'      => 'E2E live advertisement two',
		'width'         => 728,
		'height'        => 90,
		'revision'      => 1,
	)
);

// Serving reads assignments only once the backfill reports finished.
update_option( Creative_Assignment_Migrator::OPTION_DONE, 1 );

/*
 * The transition under test. `apply_system()` because `scheduled → live` is a
 * system edge — the campaign clock's, not a person's.
 */
Plugin::instance()->container()->get( Campaign_State_Machine::class )
	->apply_system( (int) $aggr_campaign_id, Post_Statuses::LIVE );

/*
 * Assert the fixture actually serves before the browser is asked to look at it.
 *
 * A seeder that silently produces a non-serving ad turns a broken pipeline into
 * a confusing screenshot diff twenty seconds later. Failing here names the
 * cause instead.
 */
$aggr_seeded = $wpdb->get_row(
	$wpdb->prepare(
		'SELECT status, attachment_id FROM %i WHERE campaign_id = %d LIMIT 1',
		$aggr_assignments->table_name(),
		(int) $aggr_campaign_id
	),
	ARRAY_A
);

if ( Assignment_Rules::LIVE !== ( $aggr_seeded['status'] ?? '' ) ) {
	throw new RuntimeException(
		'Seed failed: the campaign went live and its assignment did not. Assignment_Projection is not running.'
	);
}

if ( (int) ( $aggr_seeded['attachment_id'] ?? 0 ) !== (int) $aggr_image ) {
	throw new RuntimeException(
		'Seed failed: the promoted attachment was not projected onto the assignment, so the slot cannot fill.'
	);
}

/*
 * Two slots on one page: one that a scroll can reach and one that a scroll
 * cannot, so the negative half of the assertion is a real page state rather
 * than a mocked one.
 */
$aggr_spacer = str_repeat( '<!-- wp:paragraph --><p>Scrolling filler.</p><!-- /wp:paragraph -->', 60 );
$aggr_slot   = '<!-- wp:aggr/ad-slot {"slot":"e2e-browser-placement"} /-->';

$aggr_page = get_page_by_path( 'e2e-viewability', OBJECT, 'page' );

if ( $aggr_page instanceof WP_Post ) {
	wp_delete_post( $aggr_page->ID, true );
}

wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'E2E viewability',
		'post_name'    => 'e2e-viewability',
		'post_content' => $aggr_spacer . $aggr_slot . $aggr_spacer,
	)
);

/*
 * A second page whose slot rotates, and whose slot is at the top.
 *
 * Rotation is gated on the slot being on screen, so the viewability page —
 * which deliberately opens with its slot far below the fold — would never
 * rotate at all. Two pages rather than two slots on one, because the negative
 * half of the rotation assertion is the viewability page's static slot: same
 * placement, same creative, no interval.
 */
$aggr_rotating = '<!-- wp:aggr/ad-slot {"slot":"e2e-browser-placement","rotate":true,"rotateSeconds":2} /-->';

/*
 * The same file that asks to rotate has to grant the policy. This placement
 * is created after activation, so the upgrade backfill never sees it, and a
 * grant sitting only in another seed is how a new rotating page would ship
 * with `rotate:true` resolved to off.
 */
$aggr_placements = new Placement_Repository();
$aggr_placements->set_refresh_policy(
	$aggr_placement_id,
	true,
	Slot_Options::MIN_ROTATE_SECONDS,
	Refresh_Policy::LEGACY_CLIENT_MAX_PER_VIEW
);

/*
 * A placement nothing can ever fill: active, correctly sized, and with no
 * campaign pointing at it. That is an unsold slot, which is the ordinary state
 * of most inventory most of the time — not an error, and the case the slot has
 * to collapse for.
 */
$aggr_empty = get_page_by_path( 'e2e-empty-placement', OBJECT, Post_Types::PLACEMENT );

if ( $aggr_empty instanceof WP_Post ) {
	wp_delete_post( $aggr_empty->ID, true );
}

$aggr_empty_id = wp_insert_post(
	array(
		'post_type'   => Post_Types::PLACEMENT,
		'post_status' => 'publish',
		'post_title'  => 'E2E empty placement',
		'post_name'   => 'e2e-empty-placement',
	)
);

update_post_meta( $aggr_empty_id, Placement_Repository::META_IS_ACTIVE, 1 );
update_post_meta( $aggr_empty_id, Placement_Repository::META_SIZE, '728x90' );

$aggr_unsold = '<!-- wp:aggr/ad-slot {"slot":"e2e-empty-placement"} /-->';

/*
 * The same placement as the rotating slot, deliberately. Both fill from one
 * URL, so counting requests to it distinguishes "one slot rotated" from "both
 * slots refetched" without either slot needing a marker the production markup
 * would not carry.
 */
$aggr_static = '<!-- wp:aggr/ad-slot {"slot":"e2e-browser-placement"} /-->';

// Asks to rotate, is permitted to, and has one creative to show.
$aggr_lonely_slot = '<!-- wp:aggr/ad-slot {"slot":"e2e-lonely-placement","rotate":true,"rotateSeconds":2} /-->';

$aggr_forbidden_slot = '<!-- wp:aggr/ad-slot {"slot":"e2e-forbidden-placement","rotate":true,"rotateSeconds":2} /-->';

$aggr_forbidden_page = get_page_by_path( 'e2e-refresh-policy', OBJECT, 'page' );

if ( $aggr_forbidden_page instanceof WP_Post ) {
	wp_delete_post( $aggr_forbidden_page->ID, true );
}

wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'E2E refresh policy',
		'post_name'    => 'e2e-refresh-policy',
		'post_content' => $aggr_forbidden_slot . $aggr_spacer,
	)
);

$aggr_rotation_page = get_page_by_path( 'e2e-rotation', OBJECT, 'page' );

if ( $aggr_rotation_page instanceof WP_Post ) {
	wp_delete_post( $aggr_rotation_page->ID, true );
}

wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'E2E rotation',
		'post_name'    => 'e2e-rotation',
		/*
		 * A rotating slot, a static one on the same placement, an unsold one,
		 * and one that may rotate but has nothing to rotate to. Four slots so
		 * a single wait proves all four behaviours at once: the rotating slot
		 * refetches, the static slot does not, the unsold slot removes itself,
		 * and the lonely slot stops rather than redrawing the same image.
		 */
		'post_content' => $aggr_rotating . $aggr_static . $aggr_unsold . $aggr_lonely_slot . $aggr_spacer,
	)
);

/*
 * ── The page-batch rotation fixture ─────────────────────────────────────────
 *
 * **One slot, alone on its page, so the page batch is what answers it.**
 *
 * `batchableSlugs()` drops any slug appearing twice, and the rotation page
 * above carries `e2e-browser-placement` twice on purpose — so every assertion
 * on that page is about the per-slot fallback route, and the batch route had
 * no rotation coverage at all. It shipped without `servable` on its payload:
 * `view.js` read `undefined`, treated it as zero, and refused to start a timer
 * on every page a real visitor loads. Two live creatives, refresh enabled, the
 * block's toggle on, and an advertisement that never changed.
 *
 * A separate page rather than a fifth slot on the rotation page, because a
 * unique slug is the whole precondition — adding it there would make it a
 * duplicate and send it straight back down the route that already worked.
 *
 * Two slots, because one is not a page: `requestPageDecisions()` returns an
 * empty map below two batchable slugs, on the grounds that every page rule
 * compares one slot's candidate against what another slot already took. The
 * rotating slot is placed *first* so it is decided before anything has been
 * served — page coordination can exclude a candidate that duplicates an asset
 * or an advertiser already on the page, and a shrunken candidate set would
 * fail this test for a reason that has nothing to do with what it is asking.
 */
$aggr_batch_slot = '<!-- wp:aggr/ad-slot {"slot":"e2e-browser-placement","rotate":true,"rotateSeconds":2} /-->';

// A second slug so the batch is reached at all; static, so it rotates nothing.
$aggr_batch_neighbour = '<!-- wp:aggr/ad-slot {"slot":"e2e-lonely-placement"} /-->';

$aggr_batch_page = get_page_by_path( 'e2e-rotation-batch', OBJECT, 'page' );

if ( $aggr_batch_page instanceof WP_Post ) {
	wp_delete_post( $aggr_batch_page->ID, true );
}

wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'E2E rotation batch',
		'post_name'    => 'e2e-rotation-batch',
		'post_content' => $aggr_batch_slot . $aggr_batch_neighbour . $aggr_spacer,
	)
);

/*
 * ── The slot-surfaces fixture ────────────────────────────────────────────────
 *
 * Two things no other page here asks about.
 *
 * **A shortcode slot.** Every browser fixture places its slots with the block,
 * and the block wrapper is built by `get_block_wrapper_attributes()`. The
 * shortcode and `aggr_placement()` share a different wrapper, which named its
 * attributes by hand and so dropped the Interactivity directives from the day
 * they were added — neither surface had ever filled an ad, and neither is
 * watched by anything but this. They emit identical bytes, so the shortcode
 * standing in for both is the whole helper's coverage too.
 *
 * **An unsold slot that was told to keep its space**, beside an unsold slot
 * that was not. The same placement twice, so the pair is one assertion: after
 * both have settled, exactly one may remain.
 */
$aggr_shortcode_slot = '<!-- wp:shortcode -->[aggr_placement slot="e2e-browser-placement"]<!-- /wp:shortcode -->';

/*
 * A border, because the reserved box is deliberately invisible without one —
 * `empty.js` ships no placeholder appearance. It gives the spec something laid
 * out to measure, and it is also the shape a publisher who wanted the space
 * held would actually build.
 */
$aggr_reserved_slot = '<!-- wp:aggr/ad-slot {"slot":"e2e-empty-placement","collapseWhenEmpty":false,"style":{"border":{"width":"2px","color":"#333333","style":"solid"}}} /-->';

$aggr_surfaces_page = get_page_by_path( 'e2e-slot-surfaces', OBJECT, 'page' );

if ( $aggr_surfaces_page instanceof WP_Post ) {
	wp_delete_post( $aggr_surfaces_page->ID, true );
}

wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'E2E slot surfaces',
		'post_name'    => 'e2e-slot-surfaces',
		'post_content' => $aggr_shortcode_slot . $aggr_reserved_slot . $aggr_unsold . $aggr_spacer,
	)
);

/*
 * ── The click-carrier fixture ────────────────────────────────────────────────
 *
 * P12 requires browser evidence that the hop's destination carries `aggr_ct`,
 * and that a destination already carrying one is not given two. Both halves are
 * asserted through the real hop in `FillRoutesTest`; what no PHP test can do is
 * prove that a person clicking a rendered advertisement in a real browser ends
 * up on that URL. Between the assertion and the click sit the anchor the fill
 * script builds, the browser's own navigation, and the redirect — none of which
 * a Location-header assertion exercises.
 *
 * The landing page is on this site rather than `example.com` so a real click can
 * actually arrive somewhere and the address bar can be read.
 */
$aggr_landing = get_page_by_path( 'e2e-click-landing', OBJECT, 'page' );

if ( $aggr_landing instanceof WP_Post ) {
	wp_delete_post( $aggr_landing->ID, true );
}

wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'E2E click landing',
		'post_name'    => 'e2e-click-landing',
		'post_content' => '<!-- wp:paragraph --><p>The advertiser’s page.</p><!-- /wp:paragraph -->',
	)
);

$aggr_carrier_placement = get_posts(
	array(
		'post_type'      => Post_Types::PLACEMENT,
		'post_status'    => 'publish',
		'name'           => 'e2e-carrier-placement',
		'fields'         => 'ids',
		'posts_per_page' => 1,
	)
);

if ( array() !== $aggr_carrier_placement ) {
	$aggr_carrier_placement_id = (int) $aggr_carrier_placement[0];

	/*
	 * A destination that already carries the parameter. `stale` is a value the
	 * hop must overwrite: if the carrier ever appended instead of replacing,
	 * the advertiser's page would see two `aggr_ct` values and PHP's own
	 * parsing would hand it the last one — so the bug would look like a working
	 * integration until the wrong token was reported against.
	 */
	$aggr_stale_url = add_query_arg( 'aggr_ct', 'stale', home_url( '/e2e-click-landing/' ) );

	aggr_e2e_delete_campaign( 'e2e-carrier-ad' );

	$aggr_carrier_campaign_id = wp_insert_post(
		array(
			'post_type'   => Post_Types::CAMPAIGN,
			'post_status' => Post_Statuses::SCHEDULED,
			'post_title'  => 'E2E carrier advertisement',
			'post_name'   => 'e2e-carrier-ad',
		)
	);

	update_post_meta( $aggr_carrier_campaign_id, Campaign_Repository::META_ORG_ID, $aggr_org_id );
	add_post_meta( $aggr_carrier_campaign_id, Campaign_Repository::META_PLACEMENT_ID, $aggr_carrier_placement_id );
	update_post_meta( $aggr_carrier_campaign_id, Campaign_Repository::META_START_TS, time() - DAY_IN_SECONDS );
	update_post_meta( $aggr_carrier_campaign_id, Campaign_Repository::META_END_TS, time() + ( 30 * DAY_IN_SECONDS ) );

	// Its own real line item, for the reason given at the live fixture's.
	$aggr_carrier_line_item = $aggr_line_items->ensure_default( (int) $aggr_carrier_campaign_id );

	if ( null === $aggr_carrier_line_item ) {
		echo '0';

		return;
	}

	// The same artwork as the live fixture: this spec is about the URL a click
	// produces, and a second image would only be a second thing to keep in size.
	$aggr_carrier_creative_id = wp_insert_post(
		array(
			'post_type'   => Post_Types::CREATIVE,
			'post_status' => 'publish',
			'post_title'  => 'E2E carrier creative',
		)
	);

	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_CAMPAIGN_ID, (int) $aggr_carrier_campaign_id );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_ORG_ID, $aggr_org_id );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_PLACEMENT_ID, $aggr_carrier_placement_id );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_SIZE, '728x90' );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_KIND, 'image' );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_WIDTH, 728 );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_HEIGHT, 90 );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_CLICK_URL, $aggr_stale_url );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_ALT_TEXT, 'E2E carrier advertisement' );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_ATTACHMENT_ID, (int) $aggr_image );
	update_post_meta( $aggr_carrier_creative_id, Creative_Repository::META_REVIEW_STATE, 'approved' );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seeding this plugin's own table for a browser fixture.
	$wpdb->insert(
		$aggr_assignments->table_name(),
		array(
			'line_item_id'  => (int) $aggr_carrier_line_item['id'],
			'campaign_id'   => (int) $aggr_carrier_campaign_id,
			'placement_id'  => $aggr_carrier_placement_id,
			'revision_id'   => (int) $aggr_carrier_creative_id,
			'status'        => Assignment_Rules::READY,
			'weight'        => 100,
			'click_url'     => $aggr_stale_url,
			'attachment_id' => 0,
			'alt_text'      => 'E2E carrier advertisement',
			'width'         => 728,
			'height'        => 90,
			'revision'      => 1,
		)
	);

	Plugin::instance()->container()->get( Campaign_State_Machine::class )
		->apply_system( (int) $aggr_carrier_campaign_id, Post_Statuses::LIVE );

	// Same fail-fast as the live fixture: a seeder that produces a non-serving
	// ad turns a broken pipeline into a confusing timeout in the browser.
	$aggr_carrier_seeded = $wpdb->get_row(
		$wpdb->prepare(
			'SELECT status FROM %i WHERE campaign_id = %d LIMIT 1',
			$aggr_assignments->table_name(),
			(int) $aggr_carrier_campaign_id
		),
		ARRAY_A
	);

	if ( Assignment_Rules::LIVE !== ( $aggr_carrier_seeded['status'] ?? '' ) ) {
		throw new RuntimeException(
			'Seed failed: the carrier campaign went live and its assignment did not.'
		);
	}

	$aggr_carrier_page = get_page_by_path( 'e2e-carrier', OBJECT, 'page' );

	if ( $aggr_carrier_page instanceof WP_Post ) {
		wp_delete_post( $aggr_carrier_page->ID, true );
	}

	// Both slots on one page, and both above the fold: the spec clicks them, it
	// does not scroll to them, and one page is one fill wait instead of two.
	wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'E2E carrier',
			'post_name'    => 'e2e-carrier',
			'post_content' => '<!-- wp:aggr/ad-slot {"slot":"e2e-browser-placement"} /-->'
				. '<!-- wp:aggr/ad-slot {"slot":"e2e-carrier-placement"} /-->',
		)
	);
}

echo (int) $aggr_campaign_id;
