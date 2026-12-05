<?php
/**
 * Public local input media and empty campaigns; the browser writes every approval fact.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Portal\Acting_As;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Placement_Repository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Native video fixtures require the local CLI test environment.' );
}
$aggr_staff = get_user_by( 'login', 'admin' );
if ( ! $aggr_staff instanceof WP_User ) {
	throw new RuntimeException( 'Video browser reviewer is missing.' );
}
$aggr_video_fixtures = array();
foreach ( array( 'mp4', 'webm' ) as $aggr_format ) {
	ob_start();
	require __DIR__ . '/seed-responsive-images.php';
	$aggr_fixture = json_decode( (string) ob_get_clean(), true, 8, JSON_THROW_ON_ERROR );
	wp_set_current_user( $aggr_staff->ID );
	$aggr_placements = new Placement_Repository();
	if ( ! $aggr_placements->save(
		$aggr_fixture['placement'],
		array(
			'name'       => 'Native video browser placement',
			'slug'       => get_post_field( 'post_name', $aggr_fixture['placement'] ),
			'size'       => '280x160',
			'is_active'  => true,
			'sort_order' => 0,
		)
	) || ! $aggr_placements->set_size_map( $aggr_fixture['placement'], array( 0 => '280x160' ) ) ) {
		throw new RuntimeException( 'Native video display frame could not be saved.' );
	}
	$aggr_uploads = wp_upload_dir();
	$aggr_inputs  = array();
	foreach ( array( 'media', 'captions' ) as $aggr_resource ) {
		$aggr_extension = 'media' === $aggr_resource ? $aggr_format : 'vtt';
		// phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Original checked-in media fixture, never a network input.
		$aggr_bytes = 'media' === $aggr_resource ? file_get_contents( AGGR_PLUGIN_DIR . 'tests/fixtures/native-video.' . $aggr_format ) : "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nNative video test\n";
		$aggr_path  = $aggr_uploads['path'] . '/' . wp_generate_uuid4() . '.' . $aggr_extension;
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents -- Generated filename beneath wp_upload_dir in the marked disposable browser site.
		if ( ! is_string( $aggr_bytes ) || strlen( $aggr_bytes ) !== file_put_contents( $aggr_path, $aggr_bytes ) ) {
			throw new RuntimeException( 'Video fixture media could not be written.' );
		}
		$aggr_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'media' === $aggr_resource ? 'video/' . $aggr_format : 'text/vtt',
				'post_title'     => 'Native video test input',
			),
			$aggr_path
		);
		if ( ! is_int( $aggr_id ) || $aggr_id < 1 ) {
			throw new RuntimeException( 'Video fixture attachment could not be created.' );
		}
		$aggr_inputs[ $aggr_resource ] = wp_get_attachment_url( $aggr_id );
	}
	if ( ! Plugin::instance()->container()->get( Acting_As::class )->enter( ( new Campaign_Repository() )->org_id( $aggr_fixture['campaign'] ) ) ) {
		throw new RuntimeException( 'Staff video acting context could not be established.' );
	}
	$aggr_fixture['xml']                 = '<VAST version="4.3"><Ad><InLine><AdSystem>Publisher</AdSystem><AdTitle>Native video test</AdTitle><AdServingId>' . wp_generate_uuid4() . '</AdServingId><Impression>' . esc_html( rest_url( 'aggr/v1/i' ) ) . '</Impression><Creatives><Creative><UniversalAdId idRegistry="unknown">unknown</UniversalAdId><Linear><Duration>00:00:02.000</Duration><MediaFiles><MediaFile delivery="progressive" type="video/' . $aggr_format . '" width="560" height="320">' . esc_html( $aggr_inputs['media'] ) . '</MediaFile><ClosedCaptionFiles><ClosedCaptionFile type="text/vtt" language="en">' . esc_html( $aggr_inputs['captions'] ) . '</ClosedCaptionFile></ClosedCaptionFiles></MediaFiles><TrackingEvents><Tracking event="start">' . esc_html( rest_url( 'aggr/v1/i' ) ) . '</Tracking><Tracking event="complete">' . esc_html( rest_url( 'aggr/v1/i' ) ) . '</Tracking></TrackingEvents></Linear></Creative></Creatives></InLine></Ad></VAST>';
	$aggr_video_fixtures[ $aggr_format ] = $aggr_fixture;
}
echo wp_json_encode( $aggr_video_fixtures );
