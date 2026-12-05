<?php
/**
 * Frozen facts for the native, publisher-hosted VAST profile.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/** Intrinsic media size is separate from the raster's validated display size. */
final class Video_Profile {

	public const MIME         = 'application/vnd.aggressive-ads.native-video';
	public const EXTENSION    = 'aggrvideo';
	public const MAX_MEDIA    = 20971520;
	public const MAX_TEXT     = 65536;
	public const MAX_ARTIFACT = self::MAX_MEDIA + Image_Set::MAX_BYTES + 2 * self::MAX_TEXT + 20;

	/**
	 * Validate persisted inspected facts before using any resource reference.
	 *
	 * @param mixed $value Revision manifest.
	 */
	public static function valid( mixed $value ): bool {
		if ( ! is_array( $value ) || count( $value ) !== 6 || ( $value['version'] ?? null ) !== 1 || ! self::fact( $value['xml'] ?? null, self::MAX_TEXT )
			|| ! is_string( $value['fallback_hash'] ?? null ) || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $value['fallback_hash'] )
			|| ! is_array( $value['media'] ?? null ) || count( $value['media'] ) !== 6 || ! self::fact( array_intersect_key( $value['media'], array_flip( array( 'bytes', 'sha256' ) ) ), self::MAX_MEDIA )
			|| ! in_array( $value['media']['mime'] ?? null, array( 'video/mp4', 'video/webm' ), true )
			|| ! is_int( $value['media']['width'] ?? null ) || $value['media']['width'] < 1 || $value['media']['width'] > 1920
			|| ! is_int( $value['media']['height'] ?? null ) || $value['media']['height'] < 1 || $value['media']['height'] > 1080
			|| ! is_int( $value['media']['duration_ms'] ?? null ) || $value['media']['duration_ms'] < 1 || $value['media']['duration_ms'] > 60000
			|| ! self::fact( $value['captions'] ?? null, self::MAX_TEXT, true ) || ! is_string( $value['language'] ?? null ) ) {
			return false;
		}
		return $value['captions']['bytes'] > 0 ? 1 === preg_match( '/\A[a-z]{2,3}(?:-[A-Z]{2})?\z/', $value['language'] ) : '' === $value['language'];
	}

	/**
	 * Fit the display frame without confusing it with encoded video resolution.
	 *
	 * @param array<string,mixed> $video Inspected video manifest.
	 * @param array<string,mixed> $fallback Reviewed raster manifest.
	 */
	public static function fits( array $video, array $fallback ): bool {
		if ( ! self::valid( $video ) || ! Image_Set::valid( $fallback ) || count( $fallback['resources'] ) !== 1 || Image_Set::fingerprint( $fallback ) !== $video['fallback_hash'] ) {
			return false;
		}
		$frame = $fallback['resources'][ $fallback['base'] ];
		return $frame['width'] * $video['media']['height'] === $frame['height'] * $video['media']['width'];
	}

	/**
	 * Approval identity includes media, caption, XML and fallback hashes.
	 *
	 * @param array<string,mixed> $manifest Inspected facts.
	 */
	public static function fingerprint( array $manifest ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-domain canonical fingerprint; no WordPress state.
		$json = self::valid( $manifest ) ? json_encode( $manifest, JSON_UNESCAPED_SLASHES ) : false;
		return false === $json ? '' : hash( 'sha256', $json );
	}

	/**
	 * A strict length/checksum pair, including the optional empty caption body.
	 *
	 * @param mixed $value Persisted facts.
	 * @param int   $limit Byte cap.
	 * @param bool  $allow_empty Whether zero bytes are permitted.
	 */
	private static function fact( mixed $value, int $limit, bool $allow_empty = false ): bool {
		return is_array( $value ) && count( $value ) === 2 && is_int( $value['bytes'] ?? null ) && $value['bytes'] >= ( $allow_empty ? 0 : 1 ) && $value['bytes'] <= $limit
			&& is_string( $value['sha256'] ?? null ) && 1 === preg_match( '/\A[0-9a-f]{64}\z/', $value['sha256'] )
			&& ( 0 !== $value['bytes'] || hash( 'sha256', '' ) === $value['sha256'] );
	}
}
