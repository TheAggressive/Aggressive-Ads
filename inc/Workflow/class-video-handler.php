<?php
/**
 * Staff native-video import, with local-only media resolution and frozen bytes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Domain\Image_Set;
use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Domain\Video_Profile;
use Aggressive\Ads\Domain\Video_Package;
use Aggressive\Ads\Repository\Local_Media_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Storage\Private_Storage;

/** There are no remote requests or new publication permissions. */
final class Video_Handler {

	/**
	 * Share raster inspection and encrypted source storage.
	 *
	 * @param Creative_Uploader $rasters Existing fallback inspection.
	 * @param Private_Storage   $storage Authenticated source storage.
	 */
	public function __construct( private readonly Creative_Uploader $rasters, private readonly Private_Storage $storage ) {}

	/** The optional format must not change existing image delivery readiness. */
	public static function available(): bool {
		return class_exists( \DOMDocument::class ) && is_file( ABSPATH . 'wp-includes/ID3/getid3.php' ) && ( new \Aggressive\Ads\Repository\Image_Projection_Repository() )->available();
	}

	/**
	 * An XML upload references existing public attachments from this site only.
	 *
	 * @param array<string,mixed> $file XML upload with separate raster fallback.
	 * @param int                 $max_bytes Placement raster limit.
	 * @param string              $base Required display size.
	 * @param string              $destination Reviewed native click destination.
	 * @return array{path:string,token:string,sha256:string,bytes:int,mime:string,width:int,height:int,name:string,manifest:array<string,mixed>,video:array<string,mixed>}|\WP_Error
	 */
	public function accept( array $file, int $max_bytes, string $base, string $destination ): array|\WP_Error {
		if ( ! current_user_can( Capabilities::REVIEW_CAMPAIGNS ) ) {
			return new \WP_Error( 'aggr_video_forbidden', __( 'Only campaign reviewers may import video creative.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}
		if ( ! self::available() ) {
			return new \WP_Error( 'aggr_video_unavailable', __( 'Native video import is unavailable. Check the XML parser, WordPress media files and database upgrade.', 'aggressive-ads' ), array( 'status' => 503 ) );
		}
		$budget = new Creative_Ingest_Budget();
		if ( ! is_string( $file['name'] ?? null ) || 'xml' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) || ! is_string( $file['tmp_name'] ?? null )
			|| ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_OK || ! is_array( $file['fallback'] ?? null ) || ! empty( $file['renditions'] ) ) {
			return $this->error();
		}
		try {
			$xml  = $this->read( $file['tmp_name'], Video_Profile::MAX_TEXT );
			$vast = ( new Vast_Document() )->parse( $xml, rest_url( \Aggressive\Ads\REST\Api::NAMESPACE . '/i' ), $destination );
			$copy = null;
			if ( array_key_exists( 'video_source', $file ) ) {
				if ( ! is_int( $file['video_source'] ) || ! current_user_can( 'read_aggr_creative', $file['video_source'] ) ) {
					return $this->error();
				}
				$records = new \Aggressive\Ads\Repository\Image_Resource_Repository();
				$copy    = ( new Image_Resources( $records, $this->storage ) )->read( $file['video_source'] );
				if ( ! isset( $copy['video'] ) || $copy['video']['xml'] !== $xml ) {
					return $this->error();
				}
			}
			$path = null === $copy ? ( new Local_Media_Repository() )->path( $vast['media'], $vast['mime'] ) : null;
			if ( null === $copy && null === $path ) {
				return $this->error();
			}
			$media    = null !== $copy ? $copy['video']['media'] : $this->read( $path, Video_Profile::MAX_MEDIA );
			$metadata = $this->metadata( $media, $vast );
			if ( null === $metadata ) {
				return $this->error();
			}
			$budget->check();
			$duration = $metadata['duration_ms'];
			$captions = '';
			if ( '' !== $vast['captions'] ) {
				$path = null === $copy ? ( new Local_Media_Repository() )->path( $vast['captions'], 'text/vtt' ) : null;
				if ( null === $copy && null === $path ) {
					return $this->error();
				}
				$captions = null !== $copy ? $copy['video']['captions'] : $this->read( $path, Video_Profile::MAX_TEXT );
				if ( ! $this->captions( $captions, $duration ) ) {
					return $this->error();
				}
			} elseif ( $metadata['audio'] ) {
				return $this->error();
			}
			$fallback = $this->rasters->inspect( $file['fallback'], $max_bytes );
			if ( is_wp_error( $fallback ) || ! is_string( $file['fallback']['tmp_name'] ?? null ) ) {
				return $this->error();
			}
			$image              = $this->read( $file['fallback']['tmp_name'], Upload_Rules::resolve_max_bytes( $max_bytes ) );
			$fallback['sha256'] = hash( 'sha256', $image );
			$manifest           = Image_Set::create( $base, array( $base => $fallback ) );
			if ( null === $manifest ) {
				return $this->error();
			}
			unset( $copy );
			$video    = array(
				'version'       => 1,
				'xml'           => self::fact( $xml ),
				'media'         => array_merge(
					self::fact( $media ),
					array(
						'mime'        => $vast['mime'],
						'width'       => $vast['width'],
						'height'      => $vast['height'],
						'duration_ms' => $duration,
					)
				),
				'captions'      => self::fact( $captions ),
				'language'      => $vast['language'],
				'fallback_hash' => Image_Set::fingerprint( $manifest ),
			);
			$artifact = Video_Package::pack(
				$video,
				$manifest,
				array(
					'xml'      => $xml,
					'captions' => $captions,
					'image'    => $image,
					'media'    => $media,
				)
			);
			if ( null === $artifact ) {
				return $this->error();
			}
			unset( $media );
			$budget->check();
			$stored = $this->storage->store_bytes( $artifact, Video_Profile::EXTENSION );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			try {
				$budget->check();
			} catch ( \RuntimeException $error ) {
				$this->storage->delete( $stored['path'] );
				return $this->error();
			}
			return array_merge(
				$stored,
				array(
					'mime'     => Video_Profile::MIME,
					'width'    => $fallback['width'],
					'height'   => $fallback['height'],
					'name'     => Upload_Rules::safe_display_name( $file['name'] ),
					'manifest' => $manifest,
					'video'    => $video,
				)
			);
		} catch ( \RuntimeException $error ) {
			return $this->error();
		}
	}

	/**
	 * Reinspect frozen bytes at publication without following their original URLs.
	 *
	 * @param array<string,mixed>                                         $source Current immutable source facts.
	 * @param array{xml:string,captions:string,image:string,media:string} $parts Verified resource bytes.
	 * @param string                                                      $destination Current reviewed click destination.
	 * @param Creative_Ingest_Budget                                      $budget Shared publication work ceiling.
	 */
	public function verify( array $source, array $parts, string $destination, Creative_Ingest_Budget $budget ): bool {
		if ( ! self::available() ) {
			return false;
		}
		try {
			$vast     = ( new Vast_Document() )->parse( $parts['xml'], rest_url( \Aggressive\Ads\REST\Api::NAMESPACE . '/i' ), $destination );
			$metadata = $this->metadata( $parts['media'], $vast );
			$budget->check();
			return null !== $metadata && Video_Profile::fits( $source['video'], $source['manifest'] )
				&& $metadata['duration_ms'] === $source['video']['media']['duration_ms']
				&& $source['video']['media']['width'] === $vast['width'] && $source['video']['media']['height'] === $vast['height'] && $source['video']['media']['mime'] === $vast['mime']
				&& $source['video']['language'] === $vast['language'] && ( '' !== $vast['captions'] ) === ( '' !== $parts['captions'] )
				&& ( '' !== $parts['captions'] ? $this->captions( $parts['captions'], $metadata['duration_ms'] ) : ! $metadata['audio'] );
		} catch ( \RuntimeException $error ) {
			return false;
		}
	}

	/**
	 * WordPress's maintained media parser supplies intrinsic facts, never VAST claims.
	 *
	 * @param string              $media Bounded local snapshot.
	 * @param array<string,mixed> $vast Declared media facts.
	 * @return array{duration_ms:int,audio:bool}|null
	 */
	private function metadata( string $media, array $vast ): ?array {
		( new Video_Container() )->validate( $media, $vast['mime'] );
		$temp = $this->storage->temporary_bytes( $media );
		if ( null === $temp ) {
			return null;
		}
		try {
			if ( ! class_exists( 'getID3', false ) ) {
				require_once ABSPATH . 'wp-includes/ID3/getid3.php';
			}
			$inspector                          = new \getID3();
			$inspector->option_tags_process     = false;
			$inspector->option_tags_html        = false;
			$inspector->option_save_attachments = \getID3::ATTACHMENTS_NONE;
			$metadata                           = $inspector->analyze( $temp );
		} finally {
			wp_delete_file( $temp );
		}
		$duration = $metadata['playtime_seconds'] ?? null;
		// Core getID3 labels silent ISO MP4 as QuickTime; the preflight requires an ISO MP4 brand and AVC entry.
		$mimes = 'video/mp4' === $vast['mime'] ? array( 'video/mp4', 'video/quicktime' ) : array( 'video/webm' );
		if ( ! empty( $metadata['error'] ) || ! in_array( $metadata['mime_type'] ?? null, $mimes, true ) || ! is_numeric( $duration ) || (float) $duration <= 0 || (float) $duration > 60
			|| abs( (float) $duration - $vast['duration'] ) > 0.25 || ( $metadata['video']['resolution_x'] ?? null ) !== $vast['width'] || ( $metadata['video']['resolution_y'] ?? null ) !== $vast['height']
			|| ! in_array( $metadata['video']['fourcc'] ?? $metadata['video']['dataformat'] ?? '', array( 'avc1', 'V_VP8', 'V_VP9' ), true ) || ! empty( $metadata['video']['rotate'] ) ) {
			return null;
		}
		return array(
			'duration_ms' => (int) round( (float) $duration * 1000 ),
			'audio'       => ! empty( $metadata['audio'] ),
		);
	}

	/**
	 * Read a bounded local file without URL wrappers or partial-success semantics.
	 *
	 * @param string $path Authorized local input.
	 * @param int    $limit Actual byte ceiling.
	 * @throws \RuntimeException Missing or oversized resource.
	 */
	private function read( string $path, int $limit ): string {
		if ( $limit < 1 || str_contains( $path, '://' ) || ! is_file( $path ) ) {
			throw new \RuntimeException( 'aggr_video_resource' );
		}
		// phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Authorized local attachment or PHP upload, never an HTTP request; actual bytes are capped.
		$bytes = file_get_contents( $path, false, null, 0, $limit + 1 );
		if ( false === $bytes || '' === $bytes || strlen( $bytes ) > $limit ) {
			throw new \RuntimeException( 'aggr_video_resource' );
		}
		return $bytes;
	}

	/**
	 * Plain-text WebVTT cues, bounded to the reviewed media duration.
	 *
	 * @param string $bytes Caption bytes.
	 * @param int    $duration Duration in milliseconds.
	 */
	private function captions( string $bytes, int $duration ): bool {
		$plain = str_replace( ' --> ', ' TO ', $bytes );
		if ( ! str_starts_with( $bytes, "WEBVTT\n\n" ) || strpbrk( $plain, "<>\0\r" ) !== false || 1 !== preg_match( '//u', $bytes ) ) {
			return false;
		}
		$cues = preg_split( '/\n\n+/', trim( substr( $bytes, 8 ) ) );
		if ( ! is_array( $cues ) || count( $cues ) > 512 ) {
			return false;
		}
		foreach ( $cues as $cue ) {
			if ( 1 !== preg_match( '/\A(00:[0-5][0-9]:[0-5][0-9]\.[0-9]{3}) --> (00:[0-5][0-9]:[0-5][0-9]\.[0-9]{3})\n[^\n].*\z/s', $cue, $match ) ) {
				return false;
			}
			$times = array();
			foreach ( array( $match[1], $match[2] ) as $stamp ) {
				$times[] = (int) substr( $stamp, 3, 2 ) * 60000 + (int) substr( $stamp, 6, 2 ) * 1000 + (int) substr( $stamp, 9, 3 );
			}
			if ( $times[0] >= $times[1] || $times[1] > $duration ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Inspected resource length and checksum.
	 *
	 * @param string $bytes Resource body.
	 * @return array{bytes:int,sha256:string}
	 */
	private static function fact( string $bytes ): array {
		return array(
			'bytes'  => strlen( $bytes ),
			'sha256' => hash( 'sha256', $bytes ),
		);
	}

	/** Refuse unsupported profiles without exposing paths, XML or parser errors. */
	private function error(): \WP_Error {
		return new \WP_Error( 'aggr_video_invalid', __( 'This video does not match the native VAST profile. Use one local MP4 or WebM, matching poster, native tracking and plain WebVTT captions for audio.', 'aggressive-ads' ) );
	}
}
