<?php
/**
 * Integrity and authenticity verification for GitHub update packages.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Update;

/**
 * Resolves a signed release checksum and verifies the downloaded ZIP before install.
 *
 * A checksum is trusted only once `Update_Signature` has verified the release's
 * signature over it. Until then the release is not advertised and its package
 * is not installed.
 */
final class Package_Verifier {

	/**
	 * Trusted update metadata transient.
	 *
	 * Versioned: entries written before signatures were required hold
	 * checksums nothing authenticated, and must not outlive the upgrade.
	 */
	public const CACHE_KEY = 'aggr_update_package_signed';

	/**
	 * Release repository.
	 *
	 * @var Release_Repository
	 */
	private Release_Repository $releases;

	/**
	 * HTTP client.
	 *
	 * @var Update_Http_Client
	 */
	private Update_Http_Client $http;

	/**
	 * Base64 Ed25519 key release signatures must verify against.
	 *
	 * @var string
	 */
	private string $public_key;

	/**
	 * Constructor.
	 *
	 * @param Release_Repository $releases   Release repository.
	 * @param Update_Http_Client $http       HTTP client.
	 * @param string             $public_key Signing key; the pinned key outside tests.
	 */
	public function __construct( Release_Repository $releases, Update_Http_Client $http, string $public_key = Update_Signature::PUBLIC_KEY ) {
		$this->releases   = $releases;
		$this->http       = $http;
		$this->public_key = $public_key;
	}

	/**
	 * Resolve the signed checksum for a package from cached or fresh release data.
	 *
	 * @param string                    $package Package URL.
	 * @param array<string, mixed>|null $release GitHub release.
	 * @return string|false
	 */
	public function checksum( string $package, ?array $release = null ) {
		$cached = get_transient( self::CACHE_KEY );
		if (
			is_array( $cached )
			&& isset( $cached['package'], $cached['checksum'] )
			&& is_string( $cached['package'] )
			&& is_string( $cached['checksum'] )
			&& hash_equals( $cached['package'], $package )
			&& $this->valid_checksum( $cached['checksum'] )
		) {
			return strtolower( $cached['checksum'] );
		}

		$release = $release ?? $this->releases->latest();
		if ( ! is_array( $release ) || $package !== $this->releases->package_url( $release ) ) {
			return false;
		}

		$version       = $this->releases->version( $release );
		$checksum_url  = $this->releases->checksum_url( $release );
		$signature_url = $this->releases->signature_url( $release );
		if ( null === $version || ! is_string( $checksum_url ) || ! is_string( $signature_url ) ) {
			return false;
		}

		$body = $this->fetch( $checksum_url );
		if ( null === $body || 1 !== preg_match( '/^\s*([a-f0-9]{64})(?:\s+\*?[^\r\n]+)?\s*$/i', $body, $matches ) ) {
			return false;
		}

		$checksum  = strtolower( $matches[1] );
		$signature = $this->fetch( $signature_url );

		// The pattern above already guarantees 64 hex characters.
		if ( null === $signature || ! Update_Signature::verify( $signature, $version, $checksum, $this->public_key ) ) {
			return false;
		}

		return $checksum;
	}

	/**
	 * A small release sidecar's body, or null on any failure.
	 *
	 * @param string $url Allowlisted asset URL.
	 */
	private function fetch( string $url ): ?string {
		$response = $this->http->get(
			$url,
			array(
				'headers' => array( 'User-Agent' => 'Aggressive-Ads-Updater' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}

		$body = wp_remote_retrieve_body( $response );

		return is_string( $body ) && strlen( $body ) <= 1024 ? $body : null;
	}

	/**
	 * Cache metadata only after every release asset has been validated.
	 *
	 * @param string $version  Release version.
	 * @param string $package  Package URL.
	 * @param string $checksum SHA-256 checksum.
	 */
	public function remember( string $version, string $package, string $checksum ): void {
		if ( ! $this->releases->is_allowed_package_url( $package ) || ! $this->valid_checksum( $checksum ) ) {
			return;
		}

		set_transient(
			self::CACHE_KEY,
			array(
				'version'  => $version,
				'package'  => $package,
				'checksum' => strtolower( $checksum ),
			),
			HOUR_IN_SECONDS
		);
	}

	/**
	 * Download and verify our package before WordPress extracts it.
	 *
	 * @param false|\WP_Error|string $reply   Existing pre-download result.
	 * @param mixed                  $package Package URL.
	 * @return false|\WP_Error|string
	 */
	public function verify_download( $reply, $package ) {
		if ( false !== $reply || ! is_string( $package ) || ! $this->releases->is_allowed_package_url( $package ) ) {
			return $reply;
		}

		$checksum = $this->checksum( $package );
		if ( ! is_string( $checksum ) ) {
			return new \WP_Error(
				'aggr_update_checksum_missing',
				__( 'Aggressive Ads update is missing a valid signed SHA-256 checksum.', 'aggressive-ads' )
			);
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$downloaded = download_url( $package, 30 );
		if ( is_wp_error( $downloaded ) ) {
			return $downloaded;
		}

		$actual = hash_file( 'sha256', $downloaded );
		if ( ! is_string( $actual ) || ! hash_equals( $checksum, strtolower( $actual ) ) ) {
			wp_delete_file( $downloaded );

			return new \WP_Error(
				'aggr_update_checksum_mismatch',
				__( 'Aggressive Ads update failed integrity verification.', 'aggressive-ads' )
			);
		}

		return $downloaded;
	}

	/**
	 * Whether a string is a SHA-256 digest.
	 *
	 * @param string $checksum Candidate checksum.
	 */
	private function valid_checksum( string $checksum ): bool {
		return 1 === preg_match( '/^[a-f0-9]{64}$/i', $checksum );
	}
}
