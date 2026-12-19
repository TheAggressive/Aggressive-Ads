<?php
/**
 * The tracking-tag builder for one destination field.
 *
 * Drawn in an ad's own destination dialog, and in the campaign's Tracking fold
 * beside the click tracker. It writes nothing itself: `@aggr/link-tools` puts
 * the tags on the field named here when somebody asks for them.
 *
 * @var string               $aggr_dest_field_id Id of the link field the tags go on.
 * @var array<string, mixed> $aggr_campaign      The campaign, which fills the tags in.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Domain\Click_Macros;

/*
 * Filled in from the campaign, because the advertiser
 * came here to run an ad, not to learn what a `utm_medium`
 * is. The three that matter are on show with the words
 * around them; the two that rarely apply to a display ad
 * are behind "More options". Every value is still theirs
 * to change, and nothing is written to the link until
 * they press the button.
 *
 * The publisher's domain, which is what a media plan and
 * every other ad server call the source — "laartsonline.com",
 * not a slug of the site's title. The dot survives tidying.
 */
$aggr_tag_site = strtolower( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );

// A development host is nobody's source; the site's name reads better than "localhost".
if ( ! str_contains( $aggr_tag_site, '.' ) ) {
	$aggr_tag_site = sanitize_title( (string) get_bloginfo( 'name' ) );
}

// An invented name suggests nothing: "Untitled campaign" is not a tag.
$aggr_tag_campaign = (bool) ( $aggr_campaign['title_is_placeholder'] ?? false )
	? ''
	: sanitize_title( (string) ( $aggr_campaign['title'] ?? '' ) );

$aggr_tag_fields = array(
	'source'   => array( __( 'Where it came from', 'aggressive-ads' ), 'utm_source', $aggr_tag_site, false ),
	'medium'   => array( __( 'How it was shown', 'aggressive-ads' ), 'utm_medium', 'display', false ),
	'campaign' => array( __( 'Which campaign', 'aggressive-ads' ), 'utm_campaign', $aggr_tag_campaign, false ),
	'content'  => array( __( 'Which ad, when you run more than one', 'aggressive-ads' ), 'utm_content', '', true ),
	'term'     => array( __( 'Keyword, if your team uses one', 'aggressive-ads' ), 'utm_term', '', true ),
);

$aggr_tag_field = static function ( string $key, array $field ) use ( $aggr_dest_field_id ): void {
	?>
	<div class="aggr-field">
		<label for="<?php echo esc_attr( $aggr_dest_field_id . '-tag-' . $key ); ?>">
			<?php echo esc_html( $field[0] ); ?>
			<span class="aggr-tags__code" aria-hidden="true"><?php echo esc_html( $field[1] ); ?></span>
		</label>
		<input
			type="text"
			id="<?php echo esc_attr( $aggr_dest_field_id . '-tag-' . $key ); ?>"
			data-aggr-tag="<?php echo esc_attr( $key ); ?>"
			value="<?php echo esc_attr( $field[2] ); ?>"
			autocomplete="off"
			spellcheck="false"
		>
	</div>
	<?php
};
?>
<div
	class="aggr-tags__body"
	data-aggr-tags
	data-aggr-for="<?php echo esc_attr( $aggr_dest_field_id ); ?>"
	data-aggr-label-kept="<?php /* translators: %s: comma-separated parameter names, e.g. utm_source, utm_medium. */ esc_attr_e( 'Already on your link, so it was left alone: %s', 'aggressive-ads' ); ?>"
>
	<p class="aggr-hint"><?php esc_html_e( 'These tell your analytics where a visit came from. Filled in from this campaign — change them if your team uses different words.', 'aggressive-ads' ); ?></p>
	<div class="aggr-tags__grid">
		<?php foreach ( $aggr_tag_fields as $aggr_tag_key => $aggr_tag_def ) : ?>
			<?php if ( ! $aggr_tag_def[3] ) : ?>
				<?php $aggr_tag_field( (string) $aggr_tag_key, $aggr_tag_def ); ?>
			<?php endif; ?>
		<?php endforeach; ?>
	</div>
	<details class="aggr-tags__more">
		<summary><?php esc_html_e( 'More options', 'aggressive-ads' ); ?></summary>
		<?php
		/*
		 * Values only a click knows. They are written into a
		 * tag as `{creative_id}` and filled in on the way to
		 * the advertiser's page, so one link reports which ad
		 * and which placement earned the visit — a tracking
		 * template, as every ad server has.
		 */
		$aggr_macros = array(
			Click_Macros::CREATIVE_ID  => __( 'Which ad', 'aggressive-ads' ),
			Click_Macros::PLACEMENT_ID => __( 'Which placement', 'aggressive-ads' ),
			Click_Macros::CAMPAIGN_ID  => __( 'Campaign id', 'aggressive-ads' ),
			Click_Macros::TIMESTAMP    => __( 'Time of the click', 'aggressive-ads' ),
			Click_Macros::CACHEBUSTER  => __( 'Cache buster', 'aggressive-ads' ),
			Click_Macros::CLICK_ID     => __( 'Click id', 'aggressive-ads' ),
		);
		?>
		<p class="aggr-hint"><?php esc_html_e( 'Add a value that is filled in when somebody clicks, so your reports name the ad that earned the visit.', 'aggressive-ads' ); ?></p>
		<div class="aggr-tags__macros">
			<?php foreach ( $aggr_macros as $aggr_macro => $aggr_macro_label ) : ?>
				<button class="aggr-tags__macro" type="button" data-aggr-macro="<?php echo esc_attr( $aggr_macro ); ?>">
					<?php echo esc_html( $aggr_macro_label ); ?>
					<span class="aggr-tags__code" aria-hidden="true"><?php echo esc_html( '{' . $aggr_macro . '}' ); ?></span>
				</button>
			<?php endforeach; ?>
		</div>
		<div class="aggr-tags__grid">
			<?php foreach ( $aggr_tag_fields as $aggr_tag_key => $aggr_tag_def ) : ?>
				<?php if ( $aggr_tag_def[3] ) : ?>
					<?php $aggr_tag_field( (string) $aggr_tag_key, $aggr_tag_def ); ?>
				<?php endif; ?>
			<?php endforeach; ?>
		</div>
	</details>
	<p class="aggr-tags__preview" data-aggr-tags-preview aria-live="polite"></p>
	<p class="aggr-hint" data-aggr-tags-note hidden></p>
	<button class="aggr-button aggr-button--secondary aggr-button--small" type="button" data-aggr-tags-apply disabled><?php esc_html_e( 'Add tags to link', 'aggressive-ads' ); ?></button>
</div>
