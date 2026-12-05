<?php
/**
 * Native video uses actual local media, upload, publication and delivery paths.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Repository\Image_Resource_Repository;
use Aggressive\Ads\Workflow\Creative_Manager;
use Aggressive\Ads\Workflow\Creative_Promoter;
use Aggressive\Ads\Workflow\Image_Resources;
use Aggressive\Ads\Storage\Private_Storage;
use WP_UnitTestCase;

final class NativeVideoTest extends WP_UnitTestCase {

	use CreativeFixtures;

	/**
	 * Tenant owner.
	 *
	 * @var int
	 */
	private int $owner;
	/**
	 * Publisher.
	 *
	 * @var int
	 */
	private int $staff;
	/**
	 * Editable campaign.
	 *
	 * @var int
	 */
	private int $campaign_id;
	/**
	 * Display frame, deliberately smaller than the media.
	 *
	 * @var int
	 */
	private int $placement_id;
	/**
	 * Real attachment resources to remove.
	 *
	 * @var list<int>
	 */
	private array $published = array();
	/**
	 * Source Media Library attachment.
	 *
	 * @var int
	 */
	private int $media;
	/**
	 * Caption attachment.
	 *
	 * @var int
	 */
	private int $captions;

	public function set_up(): void {
		parent::set_up();
		$this->owner        = (int) self::factory()->user->create( array( 'role' => 'aggr_advertiser' ) );
		$this->staff        = (int) self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->placement_id = $this->placement( 'Native video', '280x160' );
		$this->campaign_id  = $this->campaign( $this->owner, $this->org( $this->owner ), array( $this->placement_id ) );
		wp_set_current_user( $this->staff );
		$this->media    = $this->attachment( file_get_contents( DIR_TESTDATA . '/uploads/small-video.mp4' ), 'mp4', 'video/mp4' );
		$this->captions = $this->attachment( "WEBVTT\n\n00:00:00.000 --> 00:00:05.000\nExample caption\n", 'vtt', 'text/vtt' );
	}

	public function tear_down(): void {
		$this->remove_creative_files( $this->campaign_id );
		foreach ( $this->published as $id ) {
			wp_delete_attachment( $id, true );
		}
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_real_video_import_freezes_mutable_library_media_and_publishes_typed_resources(): void {
		$id      = $this->upload();
		$records = new Image_Resource_Repository();
		$source  = $records->source( $id );
		$this->assertSame( 3, $source['version'] );
		$this->assertSame( 560, $source['video']['media']['width'] );
		$this->assertSame( 280, $source['upload']['width'] );
		file_put_contents( get_attached_file( $this->media ), 'Changed after review' );
		$this->publish( $id );
		$receipt = $records->publication( $id );
		$this->assertSame( $source['video']['media']['sha256'], hash_file( 'sha256', get_attached_file( $receipt['video']['media']['attachment_id'] ) ) );
		$this->assertTrue( $records->ready( $id ) );
		$this->assertSame( '', $records->source( $id )['upload']['path'] );
		$set = ( new Image_Resources( $records, Plugin::instance()->container()->get( Private_Storage::class ) ) )->published( $id );
		$this->assertIsArray( $set );
		$this->assertSame( $source['video']['media']['bytes'], strlen( $set['video']['media'] ) );
		$row     = array_merge(
			array(
				'revision_id'     => $id,
				'campaign_id'     => $this->campaign_id,
				'placement_id'    => $this->placement_id,
				'organization_id' => $receipt['org_id'],
			),
			$records->projection( $id )
		);
		$payload = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Decision_Engine::class )->payload_from_row( $row, $this->placement_id, '280x160' );
		$this->assertSame( 'video-native', $payload['format'] );
		$this->assertSame( 280, $payload['width'] );
		$this->assertStringEndsWith( '.mp4', $payload['media'] );
		$this->assertStringEndsWith( '.vtt', $payload['captions'] );
	}

	public function test_advertiser_cannot_select_video_via_xml_or_fallback_fields(): void {
		$file = $this->file();
		wp_set_current_user( $this->owner );
		$result = $this->manager()->upload( $this->campaign_id, $this->placement_id, $file, 'https://example.com/ad', 'Video advertisement' );
		$this->assertWPError( $result );
		$this->assertSame( 'aggr_video_forbidden', $result->get_error_code() );
		$this->assertSame( array(), ( new Creative_Repository() )->for_campaign( $this->campaign_id ) );
	}

	public function test_external_media_is_refused_without_any_http_request(): void {
		$file = $this->file();
		file_put_contents( $file['tmp_name'], str_replace( wp_get_attachment_url( $this->media ), 'https://vendor.test/ad.mp4', file_get_contents( $file['tmp_name'] ) ) );
		$requests = 0;
		$deny     = static function ( $pre ) use ( &$requests ) {
			++$requests;
			return $pre;
		};
		add_filter( 'pre_http_request', $deny );
		try {
			$result = $this->manager()->upload( $this->campaign_id, $this->placement_id, $file, 'https://example.com/ad', 'Video advertisement' );
		} finally {
			remove_filter( 'pre_http_request', $deny );
		}
			$this->assertWPError( $result );
			$this->assertSame( 0, $requests );
	}

	public function test_missing_captions_refuses_media_with_audio(): void {
		$file = $this->file();
		$xml  = file_get_contents( $file['tmp_name'] );
		$xml  = preg_replace( '#<ClosedCaptionFiles>.*?</ClosedCaptionFiles>#', '', $xml );
		file_put_contents( $file['tmp_name'], $xml );
		$this->assertWPError( $this->manager()->upload( $this->campaign_id, $this->placement_id, $file, 'https://example.com/ad', 'Video advertisement' ) );
	}

	public function test_fake_intrinsic_dimensions_and_wrong_frame_ratio_are_refused(): void {
		$file = $this->file();
		file_put_contents( $file['tmp_name'], str_replace( 'width="560"', 'width="280"', file_get_contents( $file['tmp_name'] ) ) );
		$this->assertWPError( $this->manager()->upload( $this->campaign_id, $this->placement_id, $file, 'https://example.com/ad', 'Video advertisement' ) );
		$file             = $this->file();
		$file['fallback'] = $this->image_file( 280, 180, 1 );
		$this->assertWPError( $this->manager()->upload( $this->campaign_id, $this->placement_id, $file, 'https://example.com/ad', 'Video advertisement' ) );
	}

	public function test_webm_uses_actual_container_metadata_and_native_publication(): void {
		$this->media = $this->attachment( file_get_contents( DIR_TESTDATA . '/uploads/small-video.webm' ), 'webm', 'video/webm' );
		$file        = $this->file();
		file_put_contents( $file['tmp_name'], str_replace( 'type="video/mp4"', 'type="video/webm"', file_get_contents( $file['tmp_name'] ) ) );
		$result = $this->manager()->upload( $this->campaign_id, $this->placement_id, $file, 'https://example.com/ad', 'Video advertisement' );
		$this->assertIsArray( $result );
		$this->publish( $result['id'] );
		$this->assertSame( 'video/webm', ( new Image_Resource_Repository() )->source( $result['id'] )['video']['media']['mime'] );
	}

	public function test_failed_publication_compensates_and_retry_keeps_the_frozen_media(): void {
		$id      = $this->upload();
		$records = new Image_Resource_Repository();
		$source  = $records->source( $id );
		$deny    = static fn ( bool $rejected, array $post ): bool => $rejected || 'video/mp4' === ( $post['post_mime_type'] ?? '' );
		add_filter( 'wp_insert_post_empty_content', $deny, 10, 2 );
		try {
			$result = Plugin::instance()->container()->get( Creative_Promoter::class )->promote( $id );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $deny, 10 );
		}
			$this->assertWPError( $result );
			$this->assertNull( $records->publication( $id ) );
			$this->assertSame( $source, $records->source( $id ) );
			$this->assertSame(
				array(),
				get_posts(
					array(
						'post_type'  => 'attachment',
						'meta_key'   => Creative_Repository::META_IS_CREATIVE,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Test-only failed publication cleanup assertion over a tiny fixture.
						'meta_value' => $id,
						'fields'     => 'ids',
					)
				)
			);
		$this->publish( $id );
		$this->assertTrue( $records->ready( $id ) );
	}

	public function test_copy_after_purge_uses_frozen_resources_instead_of_changed_import_urls(): void {
		$id = $this->upload();
		$this->publish( $id );
		file_put_contents( get_attached_file( $this->media ), 'Changed source media' );
		$copy = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Creative_Source::class )->upload( $id );
		$this->assertIsArray( $copy );
		try {
			$result = $this->manager()->upload( $this->campaign_id, $this->placement_id, $copy['file'], 'https://example.com/ad', 'Copied video' );
		} finally {
			foreach ( $copy['temporary'] as $path ) {
				wp_delete_file( $path );
			}
		}
			$this->assertIsArray( $result );
			$records = new Image_Resource_Repository();
			$this->assertSame( $records->source( $id )['video'], $records->source( $result['id'] )['video'] );
			$this->assertFalse( $records->ready( $result['id'] ) );
			$this->publish( $result['id'] );
	}

	public function test_private_preview_keeps_media_inline_without_scripts_or_measurement(): void {
		$id      = $this->upload();
		$request = new \WP_REST_Request( 'GET', '/aggr/v1/creatives/' . $id . '/preview' );
		$request->set_param( 'id', $id );
		$controller = Plugin::instance()->container()->get( \Aggressive\Ads\REST\Creative_File_Controller::class );
		$response   = $controller->preview( $request );
		ob_start();
		$controller->serve( false, $response );
		$body = ob_get_clean();
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'media-src data:', $response->get_headers()['Content-Security-Policy'] );
		$this->assertStringContainsString( 'sandbox;', $response->get_headers()['Content-Security-Policy'] );
		$this->assertStringContainsString( 'data:video/mp4;base64,', $body );
		$this->assertStringContainsString( 'data:text/vtt;base64,', $body );
		$this->assertStringContainsString( 'srclang="en" label="English"', $body, 'The captions track was named by its language code.' );
		$this->assertStringNotContainsString( '<script', $body );
		$this->assertStringNotContainsString( '/aggr/v1/i', $body );
		wp_set_current_user( 0 );
		$this->assertSame( 404, $controller->preview( $request )->get_status() );
	}

	public function test_real_approval_single_batch_and_video_token_validation_keep_delivery_budgets(): void {
		global $wpdb;
		$id = $this->upload();
		( new \Aggressive\Ads\Repository\Campaign_Repository() )->update_status( $this->campaign_id, \Aggressive\Ads\Core\Post_Statuses::LIVE );
		update_post_meta( $this->campaign_id, \Aggressive\Ads\Repository\Campaign_Repository::META_START_TS, time() - 60 );
		update_post_meta( $this->campaign_id, \Aggressive\Ads\Repository\Campaign_Repository::META_END_TS, time() + DAY_IN_SECONDS );
		$this->assertIsInt( Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Creative_Approval::class )->approve( $id ) );
		$this->publish( $id );
		$migrator = Plugin::instance()->container()->get( \Aggressive\Ads\Install\Creative_Assignment_Migrator::class );
		$migrator->run_batch();
		$this->assertTrue( $migrator->is_complete() );
		$assignments = new \Aggressive\Ads\Repository\Creative_Assignment_Repository();
		$row         = $assignments->for_campaign( $this->campaign_id )[0];
		$this->assertSame( 3, (int) $row['image_version'] );
		$this->assertSame( 'live', $row['status'] );
		unset( $row['id'] );
		$row['compat_key'] = null;
		for ( $i = 0; $i < 500; ++$i ) {
			$this->assertSame( 1, $wpdb->insert( $assignments->table_name(), $row ) );
		}
		$settings = Plugin::instance()->container()->get( \Aggressive\Ads\Core\Settings::class );
		$document = $settings->get();
		$document['modules'][ \Aggressive\Ads\Domain\Settings_Schema::MODULE_NATIVE_DELIVERY ] = true;
		$this->assertTrue( $settings->save( $document ) );
		$fill  = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Fill_Service::class );
		$cache = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Fill_Cache::class );
		$cache->delete( $this->placement_id );
		$slug  = get_post_field( 'post_name', $this->placement_id );
		$start = $wpdb->num_queries;
		$cold  = $fill->for_slug( $slug );
		$this->assertLessThanOrEqual( 12, $wpdb->num_queries - $start );
		$this->assertIsArray( $cold['creative'] );
		$this->assertSame( 'video-native', $cold['creative']['format'] );
		$this->assertLessThanOrEqual( 16384, strlen( wp_json_encode( $cold ) ) );
		$start = $wpdb->num_queries;
		$this->assertIsArray( $fill->for_slug( $slug )['creative'] );
		$this->assertLessThanOrEqual( 4, $wpdb->num_queries - $start );
		$this->assertLessThanOrEqual( 1048576, strlen( wp_json_encode( $cache->get( $this->placement_id ) ) ) );
		$identity = ( new \Aggressive\Ads\Workflow\Fill_Token() )->parse( $cold['creative']['token'] );
		wp_cache_flush();
		$start = $wpdb->num_queries;
		$this->assertTrue( $fill->accepts( $identity, true ) );
		$this->assertLessThanOrEqual( 8, $wpdb->num_queries - $start );
		$this->assertSame( 'video-native', $fill->for_slots( array( $slug ) )[ $slug ]['creative']['format'] );
		foreach ( array( 'native_vid_end', 'native_vid_start', 'served' ) as $event ) {
			$request = new \WP_REST_Request( 'POST', '/aggr/v1/i' );
			$request->set_param( 'token', $cold['creative']['token'] );
			$request->set_param( 'event', $event );
			$response = Plugin::instance()->container()->get( \Aggressive\Ads\REST\Beacon_Controller::class )->record( $request );
			$this->assertSame( 'native_vid_end' === $event ? 204 : 409, is_wp_error( $response ) ? $response->get_error_data()['status'] : $response->get_status() );
		}
		$events = new \Aggressive\Ads\Repository\Event_Repository();
		$hash   = ( new \Aggressive\Ads\Workflow\Fill_Token() )->hash( $cold['creative']['token'] );
		$this->assertTrue( $events->exists( 'native_vid_start', $hash ) );
		$this->assertTrue( $events->exists( 'native_vid_end', $hash ) );
		$this->assertTrue( $events->exists( 'served', $hash ) );
		// Playback facts stay outside both commercial impression and click projections.
		$totals = $wpdb->get_row( $wpdb->prepare( 'SELECT SUM(impressions) AS impressions,SUM(clicks) AS clicks FROM %i WHERE campaign_id=%d', ( new \Aggressive\Ads\Repository\Rollup_Repository() )->table_name(), $this->campaign_id ), ARRAY_A );
		$this->assertSame(
			array(
				'impressions' => '1',
				'clicks'      => '0',
			),
			$totals
		);
		$image = $this->manager()->upload( $this->campaign_id, $this->placement_id, $this->image_file( 280, 160, 9 ), 'https://example.com/image', 'Image advertisement' );
		$this->assertIsArray( $image );
		$this->assertIsInt( Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Creative_Approval::class )->approve( $image['id'] ) );
		$image_token    = ( new \Aggressive\Ads\Workflow\Fill_Token() )->mint( $this->placement_id, $this->campaign_id, $image['id'] )['token'];
		$image_identity = ( new \Aggressive\Ads\Workflow\Fill_Token() )->parse( $image_token );
		$this->assertTrue( $fill->accepts( $image_identity ) );
		$this->assertFalse( $fill->accepts( $image_identity, true ) );
		foreach ( array( 'native_vid_start', 'native_vid_end' ) as $event ) {
			$request = new \WP_REST_Request( 'POST', '/aggr/v1/i' );
			$request->set_param( 'token', $image_token );
			$request->set_param( 'event', $event );
			$this->assertWPError( Plugin::instance()->container()->get( \Aggressive\Ads\REST\Beacon_Controller::class )->record( $request ) );
			$this->assertFalse( $events->exists( $event, ( new \Aggressive\Ads\Workflow\Fill_Token() )->hash( $image_token ) ) );
		}
	}

	/** Campaign copying carries inspected video facts but cannot copy approval authority. */
	public function test_campaign_renewal_preserves_frozen_video_and_requires_new_review(): void {
		$id = $this->upload();
		$this->publish( $id );
		file_put_contents( get_attached_file( $this->media ), 'Original library resource has changed' );
		$copy = Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Campaign_Copier::class )->copy( $this->campaign_id );
		$this->assertIsInt( $copy );
		try {
			$creatives = ( new Creative_Repository() )->for_campaign( $copy );
			$this->assertCount( 1, $creatives );
			$records = new Image_Resource_Repository();
			$source  = $records->source( $creatives[0]['id'] );
			$this->assertIsArray( $source );
			$this->assertSame( 3, $source['version'] );
			$this->assertSame( $records->source( $id )['video'], $source['video'] );
			$this->assertFalse( $records->ready( $creatives[0]['id'] ) );
			$this->publish( $creatives[0]['id'] );
		} finally {
			$this->remove_creative_files( $copy );
		}
	}

	/** A changed public object cannot become the source of a newly approved revision. */
	public function test_tampered_published_media_refuses_copy_and_reapproval_until_exact_bytes_are_restored(): void {
		$id = $this->upload();
		$this->publish( $id );
		$records  = new Image_Resource_Repository();
		$receipt  = $records->publication( $id );
		$path     = get_attached_file( $receipt['video']['media']['attachment_id'] );
		$original = file_get_contents( $path );
		file_put_contents( $path, str_repeat( 'x', strlen( $original ) ) );
		$reader = new Image_Resources( $records, Plugin::instance()->container()->get( Private_Storage::class ) );
		$this->assertNull( $reader->published( $id ) );
		$this->assertNull( Plugin::instance()->container()->get( \Aggressive\Ads\Workflow\Creative_Source::class )->upload( $id ) );
		$this->assertWPError( Plugin::instance()->container()->get( Creative_Promoter::class )->promote( $id ) );
		$this->assertSame( $receipt, $records->publication( $id ) );
		file_put_contents( $path, $original );
		$this->assertIsArray( $reader->published( $id ) );
		$this->assertIsInt( Plugin::instance()->container()->get( Creative_Promoter::class )->promote( $id ) );
	}

	/** Actual media at the byte boundary must fit the same work budget as smaller imports. */
	public function test_twenty_mib_media_publishes_and_one_extra_byte_is_refused(): void {
		$path    = get_attached_file( $this->media );
		$padding = \Aggressive\Ads\Domain\Video_Profile::MAX_MEDIA - filesize( $path );
		$stream  = fopen( $path, 'ab' );
		fwrite( $stream, pack( 'N', $padding ) . 'free' );
		$remaining = $padding - 8;
		while ( $remaining > 0 ) {
			$chunk = min( $remaining, 65536 );
			fwrite( $stream, str_repeat( "\0", $chunk ) );
			$remaining -= $chunk;
		}
		fclose( $stream );
		clearstatcache( true, $path );
		$this->assertSame( \Aggressive\Ads\Domain\Video_Profile::MAX_MEDIA, filesize( $path ) );
		$started  = hrtime( true );
		$baseline = memory_get_usage( true );
		$id       = $this->upload();
		$this->assertLessThanOrEqual( 67108864, memory_get_peak_usage( true ) - $baseline );
		$this->assertLessThan( 5_000_000_000, hrtime( true ) - $started );
		$this->publish( $id );
		$baseline = memory_get_usage( true );
		memory_reset_peak_usage();
		$request = new \WP_REST_Request( 'GET', '/aggr/v1/creatives/' . $id . '/preview' );
		$request->set_param( 'id', $id );
		$response = Plugin::instance()->container()->get( \Aggressive\Ads\REST\Creative_File_Controller::class )->preview( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertLessThanOrEqual( 67108864, memory_get_peak_usage( true ) - $baseline );
		file_put_contents( $path, 'x', FILE_APPEND );
		$this->assertWPError( $this->manager()->upload( $this->campaign_id, $this->placement_id, $this->file(), 'https://example.com/ad', 'Oversized video' ) );
	}

	/** A competing artwork writer wins without letting stale video overwrite its source. */
	public function test_overlapping_replacement_keeps_only_the_winning_frozen_video(): void {
		$id                        = $this->upload();
		$outer                     = $this->file();
		$outer['fallback']['name'] = 'overlapping-video-poster.png';
		$other                     = $this->file();
		$other['fallback']         = $this->image_file( 280, 160, 7 );
		$records                   = new Image_Resource_Repository();
		$winner                    = null;
		$interleave                = function ( array $checked, string $path, string $filename ) use ( $id, $other, &$winner, $records ): array {
			if ( 'overlapping-video-poster.png' === $filename && null === $winner ) {
				$this->assertIsArray( $this->manager()->replace_artwork( $id, $other ) );
				$winner = $records->source( $id );
			}
			return $checked;
		};
		add_filter( 'wp_check_filetype_and_ext', $interleave, 10, 3 );
		try {
			$this->assertWPError( $this->manager()->replace_artwork( $id, $outer ) );
			$this->assertIsArray( $winner );
			$this->assertSame( $winner, $records->source( $id ) );
			$this->publish( $id );
		} finally {
			remove_filter( 'wp_check_filetype_and_ext', $interleave );
		}
	}

	/** A second independent database owner prevents duplicate native resource publication. */
	public function test_publication_claim_refuses_a_competing_connection_and_allows_retry(): void {
		$id         = $this->upload();
		$connection = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$name       = 'aggr_image_' . get_current_blog_id() . '_' . $id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Independent MySQL connection proves the real cross-process publication claim.
		$this->assertSame( '1', $connection->get_var( $connection->prepare( 'SELECT GET_LOCK(%s,0)', $name ) ) );
		try {
			$this->assertWPError( Plugin::instance()->container()->get( Creative_Promoter::class )->promote( $id ) );
			$this->assertNull( ( new Image_Resource_Repository() )->publication( $id ) );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the exact lock owned by the independent test connection.
			$connection->get_var( $connection->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			$connection->close();
		}
		$this->publish( $id );
	}

	/**
	 * Actual VAST and raster uploads.
	 *
	 * @return array<string,mixed>
	 */
	private function file(): array {
		$path              = wp_tempnam( 'native-vast.xml' );
		$this->temporary[] = $path;
		$xml               = '<VAST version="4.3"><Ad><InLine><AdSystem>Publisher</AdSystem><AdTitle>Video advertisement</AdTitle><AdServingId>native-test</AdServingId><Impression>' . esc_html( rest_url( 'aggr/v1/i' ) ) . '</Impression><Creatives><Creative><UniversalAdId idRegistry="unknown">unknown</UniversalAdId><Linear><Duration>00:00:05.568</Duration><MediaFiles><MediaFile delivery="progressive" type="video/mp4" width="560" height="320">' . esc_html( wp_get_attachment_url( $this->media ) ) . '</MediaFile><ClosedCaptionFiles><ClosedCaptionFile type="text/vtt" language="en">' . esc_html( wp_get_attachment_url( $this->captions ) ) . '</ClosedCaptionFile></ClosedCaptionFiles></MediaFiles></Linear></Creative></Creatives></InLine></Ad></VAST>';
		file_put_contents( $path, $xml );
		return array(
			'tmp_name' => $path,
			'name'     => 'creative.xml',
			'error'    => UPLOAD_ERR_OK,
			'fallback' => $this->image_file( 280, 160, 1 ),
		);
	}

	private function manager(): Creative_Manager {
		return Plugin::instance()->container()->get( Creative_Manager::class );
	}

	private function upload(): int {
		$result = $this->manager()->upload( $this->campaign_id, $this->placement_id, $this->file(), 'https://example.com/ad', 'Video advertisement' );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result['id'];
	}

	private function publish( int $id ): void {
		$this->assertIsInt( Plugin::instance()->container()->get( Creative_Promoter::class )->promote( $id ) );
		$receipt = ( new Image_Resource_Repository() )->publication( $id );
		$this->assertIsArray( $receipt );
		$this->published = array_merge( $this->published, array_column( $receipt['resources'], 'attachment_id' ) );
		foreach ( array( 'media', 'captions', 'metadata' ) as $key ) {
			if ( null !== $receipt['video'][ $key ] ) {
				$this->published[] = $receipt['video'][ $key ]['attachment_id'];
			}
		}
	}

	private function attachment( string $bytes, string $extension, string $mime ): int {
		$uploads = wp_upload_dir();
		$path    = $uploads['path'] . '/' . wp_generate_uuid4() . '.' . $extension;
		file_put_contents( $path, $bytes );
		$id = wp_insert_attachment(
			array(
				'post_mime_type' => $mime,
				'post_title'     => 'Native video test source',
			),
			$path
		);
		$this->assertIsInt( $id );
		$this->published[] = $id;
		return $id;
	}
}
