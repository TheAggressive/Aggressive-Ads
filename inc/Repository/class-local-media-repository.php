<?php
/**
 * Resolve publisher-owned public attachments without making an HTTP request.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

/** VAST cannot turn a URL, redirect or guessed filesystem path into authority. */
final class Local_Media_Repository {

	/**
	 * Return a readable attachment contained in this site's public upload root.
	 *
	 * @param string $url Exact public Media Library URL.
	 * @param string $mime Required attachment type; bytes are inspected separately.
	 */
	public function path( string $url, string $mime ): ?string {
		$uploads = wp_get_upload_dir();
		$input   = wp_parse_url( $url );
		$home    = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $input ) || ! is_array( $home ) || ( isset( $input['user'] ) || isset( $input['pass'] ) ) || isset( $input['query'] ) || isset( $input['fragment'] )
			|| ! in_array( $input['scheme'] ?? '', array( 'http', 'https' ), true )
			|| array_intersect_key( $input, array_flip( array( 'scheme', 'host', 'port' ) ) ) !== array_intersect_key( $home, array_flip( array( 'scheme', 'host', 'port' ) ) ) ) {
			return null;
		}
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.attachment_url_to_postid_attachment_url_to_postid -- One staff import resolves an exact local Media Library URL using core; this is outside the delivery hot path.
		$id = attachment_url_to_postid( $url );
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || get_post_mime_type( $id ) !== $mime || ! current_user_can( 'read_post', $id ) || wp_get_attachment_url( $id ) !== $url ) {
			return null;
		}
		$root = realpath( $uploads['basedir'] );
		$file = get_attached_file( $id );
		$path = is_string( $file ) ? realpath( $file ) : false;
		if ( false === $root || false === $path || ! is_file( $path ) || ! str_starts_with( $path, $root . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		$relative = substr( $path, strlen( $root ) + 1 );
		return str_starts_with( $relative, 'ads-uploads/' ) || ( is_multisite() && str_starts_with( $relative, 'sites/' ) ) ? null : $path;
	}
}
