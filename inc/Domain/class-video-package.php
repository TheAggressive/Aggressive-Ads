<?php
/**
 * One encrypted native-video source with bounded, length-prefixed resources.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/** Binary media is not base64-expanded into an unbounded JSON envelope. */
final class Video_Package {

	/**
	 * Freeze the exact reviewed bytes in a single private artifact.
	 *
	 * @param array<string,mixed>                                         $video Inspected video manifest.
	 * @param array<string,mixed>                                         $fallback Raster manifest.
	 * @param array{xml:string,captions:string,image:string,media:string} $parts Resource bytes.
	 */
	public static function pack( array $video, array $fallback, array $parts ): ?string {
		if ( ! self::matches( $video, $fallback, $parts ) ) {
			return null;
		}
		return implode( '', array( 'AGGRVID1', pack( 'N3', strlen( $parts['xml'] ), strlen( $parts['captions'] ), strlen( $parts['image'] ) ), ...array_values( $parts ) ) );
	}

	/**
	 * Authenticate lengths and hashes before publication, preview or copying.
	 *
	 * @param string              $bytes Decrypted private artifact.
	 * @param array<string,mixed> $video Inspected video manifest.
	 * @param array<string,mixed> $fallback Raster manifest.
	 * @return array{xml:string,captions:string,image:string,media:string}|null
	 */
	public static function unpack( string $bytes, array $video, array $fallback ): ?array {
		if ( strlen( $bytes ) > Video_Profile::MAX_ARTIFACT || ! str_starts_with( $bytes, 'AGGRVID1' ) || strlen( $bytes ) < 20 || ! Video_Profile::fits( $video, $fallback ) ) {
			return null;
		}
		$lengths = unpack( 'Nxml/Ncaptions/Nimage', substr( $bytes, 8, 12 ) );
		$base    = $fallback['resources'][ $fallback['base'] ];
		if ( ! is_array( $lengths ) || array(
			'xml'      => $video['xml']['bytes'],
			'captions' => $video['captions']['bytes'],
			'image'    => $base['bytes'],
		) !== $lengths
			|| strlen( $bytes ) !== 20 + array_sum( $lengths ) + $video['media']['bytes'] ) {
			return null;
		}
		$offset = 20;
		$parts  = array();
		foreach ( array_merge( $lengths, array( 'media' => $video['media']['bytes'] ) ) as $key => $length ) {
			$parts[ $key ] = substr( $bytes, $offset, $length );
			$offset       += $length;
		}
		return self::matches( $video, $fallback, $parts ) ? $parts : null;
	}

	/**
	 * Every resource participates in the source hash and approved manifest.
	 *
	 * @param array<string,mixed>                                         $video Inspected video manifest.
	 * @param array<string,mixed>                                         $fallback Raster manifest.
	 * @param array{xml:string,captions:string,image:string,media:string} $parts Resource bytes.
	 */
	private static function matches( array $video, array $fallback, array $parts ): bool {
		if ( ! Video_Profile::fits( $video, $fallback ) || array_keys( $parts ) !== array( 'xml', 'captions', 'image', 'media' ) ) {
			return false;
		}
		foreach ( $parts as $key => $bytes ) {
			$fact = 'image' === $key ? $fallback['resources'][ $fallback['base'] ] : $video[ $key ];
			if ( strlen( $bytes ) !== $fact['bytes'] || ! hash_equals( $fact['sha256'], hash( 'sha256', $bytes ) ) ) {
				return false;
			}
		}
		return true;
	}
}
