<?php
/**
 * Staff rich-format fallback shared by native upload and replacement forms.
 *
 * @var string $aggr_rendition_key Unique form identity.
 * @package Aggressive\Ads
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Domain\Upload_Rules;

if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
	return;
}
?>
<div class="aggr-field">
	<label for="aggr-html5-fallback-<?php echo esc_attr( $aggr_rendition_key ); ?>"><?php esc_html_e( 'Raster fallback', 'aggressive-ads' ); ?></label>
	<p class="aggr-hint" id="aggr-html5-hint-<?php echo esc_attr( $aggr_rendition_key ); ?>"><?php esc_html_e( 'For static HTML5, choose a ZIP as the creative file and a matching raster fallback here. Review covers both; all files in an approved package become public. Use one index.html, supported local styles and raster assets. Scripts and external resources are unavailable. For native video, choose VAST 4.3 XML (up to 64 KiB) referencing this site’s public MP4/WebM and WebVTT attachments. The poster must match the placement. Leave this field empty for an image creative.', 'aggressive-ads' ); ?></p>
	<p class="aggr-hint"><?php esc_html_e( 'Native VAST impression and playback tracking must use this endpoint:', 'aggressive-ads' ); ?> <code><?php echo esc_html( rest_url( \Aggressive\Ads\REST\Api::NAMESPACE . '/i' ) ); ?></code></p>
	<input id="aggr-html5-fallback-<?php echo esc_attr( $aggr_rendition_key ); ?>" name="fallback" type="file" accept="<?php echo esc_attr( Upload_Rules::accept_attribute() ); ?>" aria-describedby="aggr-html5-hint-<?php echo esc_attr( $aggr_rendition_key ); ?>">
</div>
