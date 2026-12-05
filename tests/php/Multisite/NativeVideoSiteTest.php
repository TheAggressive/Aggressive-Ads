<?php
/**
 * Native video resources and local attachment resolution stay within one site.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Multisite;

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Image_Resource_Repository;
use Aggressive\Ads\Repository\Local_Media_Repository;
use Aggressive\Ads\Workflow\Creative_Manager;
use Aggressive\Ads\Workflow\Creative_Promoter;
use Aggressive\Ads\Tests\Integration\CreativeFixtures;
use WP_UnitTestCase;

/** Real writers create the facts subsequently tested on a different blog. */
final class NativeVideoSiteTest extends WP_UnitTestCase {

	use CreativeFixtures;

	/** Metadata copied to a colliding id cannot authorize a foreign publication. */
	public function test_native_video_publication_and_media_import_cannot_cross_site_scope(): void {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$this->assertNull( activate_plugin( plugin_basename( AGGR_PLUGIN_FILE ), '', true ) );
		$first       = (int) self::factory()->blog->create();
		$second      = (int) self::factory()->blog->create();
		$staff       = (int) self::factory()->user->create();
		$previous    = get_current_user_id();
		$attachments = array();
		$campaign    = 0;
		try {
			switch_to_blog( $first );
			add_user_to_blog( $first, $staff, 'administrator' );
			wp_set_current_user( $staff );
			$placement = $this->placement( 'Site video', '280x160' );
			$campaign  = $this->campaign( $staff, $this->org( $staff ), array( $placement ) );
			$uploads   = wp_upload_dir();
			$media     = $uploads['path'] . '/' . wp_generate_uuid4() . '.mp4';
			$this->assertTrue( copy( AGGR_PLUGIN_DIR . 'tests/fixtures/native-video.mp4', $media ) );
			$attachment = wp_insert_attachment(
				array(
					'post_mime_type' => 'video/mp4',
					'post_title'     => 'Site video source',
				),
				$media
			);
			$this->assertIsInt( $attachment );
			$attachments[] = $attachment;
			$url           = wp_get_attachment_url( $attachment );
			$this->assertSame( realpath( $media ), ( new Local_Media_Repository() )->path( $url, 'video/mp4' ) );
			$xml               = wp_tempnam( 'site-video.xml' );
			$this->temporary[] = $xml;
			file_put_contents( $xml, '<VAST version="4.3"><Ad><InLine><AdSystem>Publisher</AdSystem><AdTitle>Site video</AdTitle><AdServingId>site-video</AdServingId><Impression>' . esc_html( rest_url( 'aggr/v1/i' ) ) . '</Impression><Creatives><Creative><UniversalAdId idRegistry="unknown">unknown</UniversalAdId><Linear><Duration>00:00:02.000</Duration><MediaFiles><MediaFile delivery="progressive" type="video/mp4" width="560" height="320">' . esc_html( $url ) . '</MediaFile></MediaFiles></Linear></Creative></Creatives></InLine></Ad></VAST>' );
			$result = Plugin::instance()->container()->get( Creative_Manager::class )->upload(
				$campaign,
				$placement,
				array(
					'name'     => 'site.xml',
					'tmp_name' => $xml,
					'error'    => UPLOAD_ERR_OK,
					'fallback' => $this->image_file( 280, 160, 1 ),
				),
				'https://example.com/ad',
				'Site video'
			);
			$this->assertIsArray( $result );
			$id = $result['id'];
			$this->assertIsInt( Plugin::instance()->container()->get( Creative_Promoter::class )->promote( $id ) );
			$records = new Image_Resource_Repository();
			$receipt = $records->publication( $id );
			$this->assertIsArray( $receipt );
			$attachments = array_merge( $attachments, array_column( $receipt['resources'], 'attachment_id' ), array( $receipt['video']['media']['attachment_id'], $receipt['video']['metadata']['attachment_id'] ) );
			$this->assertTrue( $records->ready( $id ) );
			$metadata = get_post_meta( $id );
			$tuple    = array(
				'revision_id'  => $id,
				'campaign_id'  => $campaign,
				'placement_id' => $placement,
			);
			$this->assertIsArray( $records->delivery( $tuple, '280x160' ) );
			restore_current_blog();
			switch_to_blog( $second );
			add_user_to_blog( $second, $staff, 'administrator' );
			$this->assertNull( ( new Local_Media_Repository() )->path( $url, 'video/mp4' ) );
			$this->assertNull( $records->source( $id ) );
			$this->assertSame(
				$id,
				wp_insert_post(
					array(
						'import_id'   => $id,
						'post_type'   => \Aggressive\Ads\Core\Post_Types::CREATIVE,
						'post_status' => 'publish',
						'post_title'  => 'Foreign copied video',
					)
				)
			);
			foreach ( $metadata as $key => $values ) {
				foreach ( $values as $value ) {
					add_post_meta( $id, $key, wp_slash( $value ) );
				}
			}
			$this->assertIsArray( $records->source( $id ) );
			$this->assertNull( $records->publication( $id ) );
			$this->assertFalse( $records->ready( $id ) );
			$this->assertNull( $records->delivery( $tuple, '280x160' ) );
			$this->assertNull( ( new \Aggressive\Ads\Workflow\Image_Resources( $records, Plugin::instance()->container()->get( \Aggressive\Ads\Storage\Private_Storage::class ) ) )->read( $id ) );
		} finally {
			while ( ms_is_switched() ) {
				restore_current_blog();
			}
			switch_to_blog( $first );
			if ( $campaign > 0 ) {
				$this->remove_creative_files( $campaign );
			}
			foreach ( $attachments as $attachment ) {
				wp_delete_attachment( $attachment, true );
			}
			restore_current_blog();
			wp_set_current_user( $previous );
		}
	}
}
