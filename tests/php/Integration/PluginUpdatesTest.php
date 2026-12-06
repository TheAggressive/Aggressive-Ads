<?php
/**
 * GitHub plugin updater integration.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Update\Package_Verifier;
use Aggressive\Ads\Update\Plugin_Updates;
use Aggressive\Ads\Update\Release_Repository;
use Aggressive\Ads\Update\Update_Http_Client;
use Aggressive\Ads\Update\Update_Signature;
use WP_UnitTestCase;

/**
 * The updater advertises only exact, checksummed, signed, stable release artifacts.
 */
final class PluginUpdatesTest extends WP_UnitTestCase {

	/**
	 * Release repository.
	 *
	 * @var Release_Repository
	 */
	private Release_Repository $releases;

	/**
	 * Package verifier.
	 *
	 * @var Package_Verifier
	 */
	private Package_Verifier $packages;

	/**
	 * Plugin updater.
	 *
	 * @var Plugin_Updates
	 */
	private Plugin_Updates $updates;

	/**
	 * Ed25519 key pair standing in for the release key.
	 *
	 * @var string
	 */
	private string $keypair;

	/**
	 * Build updater collaborators with real WordPress HTTP filters.
	 */
	public function set_up(): void {
		parent::set_up();

		delete_transient( Release_Repository::CACHE_KEY );
		delete_transient( Package_Verifier::CACHE_KEY );

		$http           = new Update_Http_Client();
		$this->keypair  = sodium_crypto_sign_keypair();
		$this->releases = new Release_Repository( $http );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Test public key.
		$this->packages = new Package_Verifier( $this->releases, $http, base64_encode( sodium_crypto_sign_publickey( $this->keypair ) ) );
		$this->updates  = new Plugin_Updates( $this->releases, $this->packages );
	}

	/**
	 * Remove cross-test HTTP and cache state.
	 */
	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		delete_transient( Release_Repository::CACHE_KEY );
		delete_transient( Package_Verifier::CACHE_KEY );

		parent::tear_down();
	}

	/**
	 * A newer stable release with all three exact assets reaches WordPress.
	 */
	public function test_advertises_an_exact_checksummed_release(): void {
		$this->mock_github( $this->release( '1.4.0' ), str_repeat( 'a', 64 ) );

		$transient          = new \stdClass();
		$transient->checked = array( plugin_basename( AGGR_PLUGIN_FILE ) => '1.3.0' );
		$result             = $this->updates->check( $transient );
		$plugin             = plugin_basename( AGGR_PLUGIN_FILE );

		$this->assertTrue( property_exists( $result, 'response' ) );
		$this->assertArrayHasKey( $plugin, $result->response );
		$this->assertSame( '1.4.0', $result->response[ $plugin ]->new_version );
		$this->assertSame(
			'https://github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.4.0.zip',
			$result->response[ $plugin ]->package
		);
		$this->assertSame( str_repeat( 'a', 64 ), get_transient( Package_Verifier::CACHE_KEY )['checksum'] );
	}

	/**
	 * The update modal uses the product name, not a previous site identity.
	 *
	 * @return void
	 */
	public function test_plugin_information_uses_the_product_name(): void {
		$this->mock_github( $this->release( '1.4.0' ), str_repeat( 'a', 64 ) );

		$info = $this->updates->plugin_information(
			false,
			'plugin_information',
			(object) array( 'slug' => 'aggressive-ads' )
		);

		$this->assertIsObject( $info );
		$this->assertSame( 'Aggressive Ads', $info->name );
		$this->assertSame(
			'Live means live. White-label advertising management for WordPress.',
			$info->short_description
		);
		$this->assertStringNotContainsString( 'LAAO', $info->name );
		$this->assertStringNotContainsString( 'LAAO', $info->short_description );
		$this->assertStringNotContainsString( 'LAArtsOnline', $info->short_description );
	}

	/**
	 * A missing checksum makes the release invisible, not merely un-installable.
	 */
	public function test_missing_checksum_asset_fails_closed(): void {
		$release           = $this->release( '1.4.0' );
		$release['assets'] = array_slice( $release['assets'], 0, 1 );
		$this->mock_github( $release, str_repeat( 'a', 64 ) );

		$transient          = new \stdClass();
		$transient->checked = array( plugin_basename( AGGR_PLUGIN_FILE ) => '1.3.0' );
		$result             = $this->updates->check( $transient );

		$this->assertFalse( property_exists( $result, 'response' ) );
	}

	/**
	 * A release with no signature is not offered: its checksum proves nothing
	 * about who published it.
	 */
	public function test_missing_signature_asset_fails_closed(): void {
		$release           = $this->release( '1.4.0' );
		$release['assets'] = array_slice( $release['assets'], 0, 2 );
		$this->mock_github( $release, str_repeat( 'a', 64 ) );

		$this->assertFalse( property_exists( $this->offer( '1.3.0' ), 'response' ) );
		$this->assertFalse( get_transient( Package_Verifier::CACHE_KEY ) );
	}

	/**
	 * A signature by any key but the pinned one is refused, as is a valid
	 * signature for another version: an older signed package re-published
	 * under a newer tag must not roll a site back.
	 *
	 * @param string $signed_version Version the signature was made for.
	 * @param bool   $other_key      Whether a different key signed it.
	 * @dataProvider data_forged_signatures
	 */
	public function test_forged_or_replayed_signatures_fail_closed( string $signed_version, bool $other_key ): void {
		$key = $other_key ? sodium_crypto_sign_keypair() : $this->keypair;
		$this->mock_github( $this->release( '1.4.0' ), str_repeat( 'a', 64 ), $this->sign( $signed_version, str_repeat( 'a', 64 ), $key ) );

		$this->assertFalse( property_exists( $this->offer( '1.3.0' ), 'response' ) );

		$verified = $this->packages->verify_download(
			false,
			'https://github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.4.0.zip'
		);

		$this->assertWPError( $verified );
		$this->assertSame( 'aggr_update_checksum_missing', $verified->get_error_code(), 'An unauthenticated package was downloaded.' );
	}

	/**
	 * Forged signature cases.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function data_forged_signatures(): array {
		return array(
			'another key'           => array( '1.4.0', true ),
			'replayed older signed' => array( '1.3.0', false ),
		);
	}

	/**
	 * Drafts, prereleases, and malformed versions cannot outrank stable tags.
	 */
	public function test_selects_the_highest_strict_stable_release(): void {
		$stable                   = $this->release( '1.9.0' );
		$draft                    = $this->release( '9.0.0' );
		$prerelease               = $this->release( '8.0.0' );
		$malformed                = $this->release( '7.0.0' );
		$draft['draft']           = true;
		$prerelease['prerelease'] = true;
		$malformed['tag_name']    = 'release-7.0.0';
		$this->mock_github( array( $draft, $prerelease, $malformed, $stable ), str_repeat( 'b', 64 ) );

		$release = $this->releases->latest();

		$this->assertIsArray( $release );
		$this->assertSame( '1.9.0', $this->releases->version( $release ) );
	}

	/**
	 * URL validation rejects alternate origins, credentials, traversal, and
	 * mismatched tag/filename versions.
	 *
	 * @param string $url Candidate package URL.
	 * @dataProvider data_untrusted_package_urls
	 */
	public function test_rejects_untrusted_package_urls( string $url ): void {
		$this->assertFalse( $this->releases->is_allowed_package_url( $url ) );
	}

	/**
	 * Untrusted package URL cases.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_untrusted_package_urls(): array {
		return array(
			'http'        => array( 'http://github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.4.0.zip' ),
			'lookalike'   => array( 'https://github.example/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.4.0.zip' ),
			'credentials' => array( 'https://user@github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.4.0.zip' ),
			'traversal'   => array( 'https://github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/../aggressive-ads-1.4.0.zip' ),
			'mismatch'    => array( 'https://github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.5.0.zip' ),
			'query'       => array( 'https://github.com/TheAggressive/Aggressive-Ads/releases/download/v1.4.0/aggressive-ads-1.4.0.zip?token=nope' ),
		);
	}

	/**
	 * Construct GitHub release metadata with the exact public contract.
	 *
	 * @param string $version Version.
	 * @return array<string, mixed>
	 */
	private function release( string $version ): array {
		$base = "https://github.com/TheAggressive/Aggressive-Ads/releases/download/v{$version}";
		$zip  = "aggressive-ads-{$version}.zip";

		return array(
			'tag_name'     => "v{$version}",
			'draft'        => false,
			'prerelease'   => false,
			'published_at' => '2026-08-11T12:00:00Z',
			'body'         => 'Release notes.',
			'assets'       => array(
				array(
					'name'                 => $zip,
					'browser_download_url' => "{$base}/{$zip}",
				),
				array(
					'name'                 => "{$zip}.sha256",
					'browser_download_url' => "{$base}/{$zip}.sha256",
				),
				array(
					'name'                 => "{$zip}.sig",
					'browser_download_url' => "{$base}/{$zip}.sig",
				),
			),
		);
	}

	/**
	 * Runs the update check as WordPress would from an installed version.
	 *
	 * @param string $installed Installed version.
	 * @return \stdClass
	 */
	private function offer( string $installed ): \stdClass {
		$transient          = new \stdClass();
		$transient->checked = array( plugin_basename( AGGR_PLUGIN_FILE ) => $installed );

		return $this->updates->check( $transient );
	}

	/**
	 * A `.zip.sig` body for a version and checksum.
	 *
	 * @param string $version  Version signed.
	 * @param string $checksum Checksum signed.
	 * @param string $keypair  Signing key pair.
	 */
	private function sign( string $version, string $checksum, string $keypair ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- The signature asset is base64 text.
		return base64_encode(
			sodium_crypto_sign_detached(
				Update_Signature::statement( $version, $checksum ),
				sodium_crypto_sign_secretkey( $keypair )
			)
		) . "\n";
	}

	/**
	 * Mock only GitHub API, checksum and signature requests; unexpected traffic fails.
	 *
	 * Each release is signed for its own version by the test key unless a
	 * signature is given.
	 *
	 * @param array<mixed> $releases  Release or release list.
	 * @param string       $checksum  Checksum response.
	 * @param string|null  $signature Signature response for every release.
	 */
	private function mock_github( array $releases, string $checksum, ?string $signature = null ): void {
		if ( isset( $releases['tag_name'] ) ) {
			$releases = array( $releases );
		}

		$keypair = $this->keypair;

		add_filter(
			'pre_http_request',
			function ( $preempt, array $_args, string $url ) use ( $releases, $checksum, $signature, $keypair ) {
				if ( str_contains( $url, 'api.github.com/repos/' ) ) {
					return self::response( (string) wp_json_encode( $releases ) );
				}

				if ( str_ends_with( $url, '.zip.sha256' ) ) {
					return self::response( $checksum . '  package.zip' );
				}

				if ( str_ends_with( $url, '.zip.sig' ) && 1 === preg_match( '#/v(\d+\.\d+\.\d+)/#', $url, $tag ) ) {
					return self::response( $signature ?? $this->sign( $tag[1], $checksum, $keypair ) );
				}

				return new \WP_Error( 'unexpected_updater_request', $url );
			},
			10,
			3
		);
	}

	/**
	 * WordPress HTTP response fixture.
	 *
	 * @param string $body Response body.
	 * @return array<string, mixed>
	 */
	private static function response( string $body ): array {
		return array(
			'headers'  => array(),
			'body'     => $body,
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
