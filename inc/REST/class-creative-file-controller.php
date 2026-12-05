<?php
/**
 * Serving private creative bytes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

use Aggressive\Ads\Domain\Preview_Frame;
use Aggressive\Ads\Core\Service;
use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Repository\Creative_Attachment_Repository;
use Aggressive\Ads\Repository\Creative_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Storage\Private_Storage;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The authorized read path for unapproved creative.
 *
 * The highest-value endpoint in the system, so its contract is explicit:
 *
 * **It streams bytes and never redirects.** A redirect hands the caller a URL
 * that outlives their session and can be pasted anywhere, which turns
 * authorization into a one-time check on a permanent capability. Streaming
 * keeps every single request authorized.
 *
 * **Unauthorized reads return 404, not 403.** A 403 on a real id and a 404 on
 * a fake one is a working object-id oracle: an attacker enumerates the id
 * space, learns which creatives exist, and from that how many customers you
 * have and when they onboarded. Both answers here are identical.
 *
 * **The Content-Type comes from an allowlist, never from stored data.** The
 * stored value was derived from the file at upload, but serving a stored
 * string as a header means one bad write becomes a content-type the browser
 * will execute.
 *
 * See docs/rest-api.md and docs/threat-model.md.
 */
final class Creative_File_Controller implements Service {


	/**
	 * Registers a route on the plugin namespace.
	 *
	 * @param non-falsy-string         $route Route pattern.
	 * @param array<int|string, mixed> $args  register_rest_route() arguments.
	 * @return void
	 */
	public static function register_route( string $route, array $args ): void {
		register_rest_route( Api::NAMESPACE, $route, $args );
	}

	/**
	 * Stored relative path to serve once the response has been approved.
	 *
	 * Held on the instance rather than passed through the response, because a
	 * response header is sent to the client and the private root is the one
	 * secret protecting unapproved artwork.
	 *
	 * Relative rather than absolute so that the containment check in
	 * `Private_Storage::resolve()` runs again at the moment the bytes are
	 * read, instead of the streaming half trusting a path the authorizing
	 * half resolved on an earlier hook.
	 *
	 * @var string
	 */
	private string $pending_path = '';

	/**
	 * Bounded authorized raster extracted from an encrypted set.
	 *
	 * @var string|null
	 */
	private ?string $pending_bytes = null;

	/**
	 * The preview document waiting to be emitted, if any.
	 *
	 * Held the way `$pending_path` is, and for the same reason: the response
	 * body is not JSON, so it is written by the serve hook rather than
	 * returned.
	 *
	 * @var string
	 */
	private string $pending_document = '';

	/**
	 * The status the pending document was written for.
	 *
	 * The serve hook emits the document only when the response still carries
	 * this status, so a response something else turned into an error is never
	 * given a body meant for another outcome.
	 *
	 * @var int
	 */
	private int $pending_status = 200;

	/**
	 * Constructor.
	 *
	 * @param Creative_Repository            $creatives Creative persistence.
	 * @param Private_Storage                $storage   Private file storage.
	 * @param Creative_Attachment_Repository $attachments Where an approved creative's bytes live.
	 */
	public function __construct(
		private readonly Creative_Repository $creatives,
		private readonly Private_Storage $storage,
		private readonly Creative_Attachment_Repository $attachments
	) {
	}

	/**
	 * Attaches the route and the streaming hook.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve' ), 10, 2 );
	}

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		$size_arg = array(
			'type'              => 'string',
			'default'           => '',
			'validate_callback' => static fn ( $value ): bool => is_string( $value ) && ( '' === $value || \Aggressive\Ads\Domain\Ad_Sizes::is_valid( $value ) ),
		);
		self::register_route(
			'/creatives/(?P<id>\d+)/preview',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'size' => $size_arg,
					'id'   => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
				),
			)
		);

		self::register_route(
			'/creatives/(?P<id>\d+)/file',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'size' => $size_arg,
					'id'   => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn ( $value ): bool => is_numeric( $value ) && (int) $value > 0,
					),
				),
			)
		);
	}

	/**
	 * A document holding one creative, for a frame to render.
	 *
	 * **Ours, not the browser's.** Handed an image to render on its own, a
	 * browser builds a viewer document around it, with inline styles and a
	 * script of its own; the policy on those bytes correctly refuses both, and
	 * says so in the console sixty-seven times per preview. This is the
	 * document that frame loads instead: one `img`, no script, and the same
	 * authorization as the bytes it points at — checked here so a document is
	 * never produced for a creative the caller may not see.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function preview( WP_REST_Request $request ): WP_REST_Response {
		$this->pending_bytes = null;
		$this->pending_path  = '';
		$creative_id         = (int) $request->get_param( 'id' );

		/*
		 * The same one answer every failure gets below: not a creative, no
		 * such id, not yours, no file. Distinguishing them is what builds the
		 * oracle.
		 *
		 * As a document, not JSON. The caller is a frame, and a frame shows
		 * whatever it is given: the REST error rendered as raw JSON inside a
		 * phone outline on the reviewer's screen, under a "Pretty print" box.
		 */
		if ( ! current_user_can( 'read_aggr_creative', $creative_id ) ) {
			return $this->document_response( 404, self::unavailable_body() );
		}
		$records = new \Aggressive\Ads\Repository\Image_Resource_Repository();
		if ( null !== $records->source( $creative_id ) ) {
			$set  = ( new \Aggressive\Ads\Workflow\Image_Resources( $records, $this->storage ) )->read( $creative_id );
			$size = (string) ( $request->get_param( 'size' ) ?? '' );
			if ( null === $set || ( '' !== $size && ! isset( $set['manifest']['resources'][ $size ] ) ) ) {
				return $this->document_response( 404, self::unavailable_body() );
			}
			if ( isset( $set['package'] ) ) {
				$base     = $set['manifest']['resources'][ $set['manifest']['base'] ];
				$body     = '<div><figure><figcaption>' . esc_html__( 'Static HTML5 creative', 'aggressive-ads' ) . '</figcaption><iframe sandbox="" title="' . esc_attr__( 'Static HTML5 creative', 'aggressive-ads' ) . '" style="border:0;width:100%;aspect-ratio:' . (int) $base['width'] . '/' . (int) $base['height'] . ';height:auto" srcdoc="' . esc_attr( $set['package']['document'] ) . '"></iframe></figure>';
				$fallback = 'data:' . $base['mime'] . ';base64,' . base64_encode( $set['package']['image'] );
				$body    .= '<figure><figcaption>' . esc_html__( 'Raster fallback', 'aggressive-ads' ) . '</figcaption><img src="' . esc_url( $fallback, array( 'data' ) ) . '" alt=""></figure></div>';
				$response = $this->document_response( 200, $body );
				$response->header( 'Content-Security-Policy', Preview_Frame::document_policy( self::document_origin() ) . '; frame-src about:' );
				return $response;
			}
			if ( isset( $set['video'] ) ) {
				$source  = $records->source( $creative_id );
				$details = $this->creatives->details( $creative_id );
				if ( ! is_array( $source ) || null === $details ) {
					return $this->document_response( 404, self::unavailable_body() ); }
				$base   = $set['manifest']['resources'][ $set['manifest']['base'] ];
				$poster = 'data:' . $base['mime'] . ';base64,' . base64_encode( $set['video']['image'] );
				$media  = base64_encode( $set['video']['media'] );
				unset( $set['video']['media'] );
				// Base64 has no attribute delimiters. Sanitize the MIME prefix without rescanning/copying 28 MiB of encoded media.
				$prefix = esc_url( 'data:' . $source['video']['media']['mime'] . ';base64,', array( 'data' ) );
				$body   = '<figure><figcaption>' . esc_html__( 'Native video creative', 'aggressive-ads' ) . '</figcaption><video controls playsinline preload="none" aria-label="' . esc_attr( $details['alt_text'] ) . '" style="width:100%;height:auto" poster="' . esc_url( $poster, array( 'data' ) ) . '" src="' . $prefix . $media . '">';
				unset( $media );
				if ( '' !== $set['video']['captions'] ) {
					$caption = 'data:text/vtt;base64,' . base64_encode( $set['video']['captions'] );
					$body   .= '<track kind="captions" default srclang="' . esc_attr( $source['video']['language'] ) . '" label="' . esc_attr( self::language_name( $source['video']['language'] ) ) . '" src="' . esc_url( $caption, array( 'data' ) ) . '">';
				}
				$body    .= '</video><img class="video-fallback" src="' . esc_url( $poster, array( 'data' ) ) . '" alt="' . esc_attr( $details['alt_text'] ) . '"><style>.video-fallback{display:none}@media(prefers-reduced-motion:reduce){video{display:none}.video-fallback{display:block}}</style></figure>';
				$response = $this->document_response( 200, $body );
				$response->header( 'Content-Security-Policy', Preview_Frame::document_policy( self::document_origin() ) . '; media-src data:' );
				return $response;
			}
			$body = '<div>';
			foreach ( $set['manifest']['resources'] as $key => $resource ) {
				if ( '' !== $size && $size !== $key ) {
					continue;
				}
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Bounded authorized raster bytes; the preview retains its empty sandbox and restrictive CSP.
				$source = 'data:' . $resource['mime'] . ';base64,' . base64_encode( $set['images'][ $key ] );
				$body  .= sprintf( '<figure><figcaption>%s</figcaption><img src="%s" alt=""></figure>', esc_html( $key ), esc_url( $source, array( 'data' ) ) );
			}
			return $this->document_response( 200, $body . '</div>' );
		}

		/*
		 * **Where the bytes are depends on whether they were approved.**
		 * Promotion copies the artwork into the Media Library and may clear
		 * the private stage, so an approved creative has no private file to
		 * stream — the same order the card's own thumbnail uses.
		 */
		$source = $this->attachments->attachment_url( $creative_id );

		/*
		 * **An unapproved creative rides inside the document.** The frame is
		 * sandboxed to an opaque origin, so the browser sends no login cookie
		 * with its requests: pointed at the file route, the image was refused,
		 * Chrome blocked the refusal (ERR_BLOCKED_BY_ORB), and every pending
		 * creative previewed as an empty white box. This request is
		 * authenticated, so the bytes come with it (`Preview_Frame` allows
		 * `data:` images and still no script).
		 */
		if ( '' === $source ) {
			$file  = $this->prepare( $creative_id );
			$bytes = is_wp_error( $file ) ? null : $this->storage->read( $file['path'], Upload_Rules::CEILING_MAX_BYTES );

			if ( is_wp_error( $file ) || null === $bytes ) {
				return $this->document_response( 404, self::unavailable_body() );
			}

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A data: URI for an image the caller is authorized to see.
			$source = 'data:' . $file['mime'] . ';base64,' . base64_encode( $bytes );
		}

		/*
		 * `alt=""`: the frame carries the accessible name — "Preview of the
		 * ad for Header" — and the creative's own description is on the card
		 * beside it. A second name here would be read twice, and inventing one
		 * from a filename is worse than none.
		 */
		return $this->document_response( 200, sprintf( '<img src="%s" alt="">', esc_url( $source, array( 'http', 'https', 'data' ) ) ) );
	}

	/**
	 * A caption track's name for its menu and for screen readers: "English", not "en".
	 *
	 * Named in the reviewer's own locale. Without the intl extension, or for a
	 * code it does not know, the code itself is the name.
	 *
	 * @param string $code BCP 47 language tag.
	 */
	private static function language_name( string $code ): string {
		if ( ! class_exists( \Locale::class ) ) {
			return $code;
		}

		$name = \Locale::getDisplayLanguage( $code, str_replace( '_', '-', get_user_locale() ) );

		return is_string( $name ) && '' !== $name && strtolower( $name ) !== strtolower( $code ) ? $name : $code;
	}

	/**
	 * What the frame shows when there is nothing it may show. One sentence for
	 * every refusal, for the reason the 404 is one answer.
	 *
	 * @return string
	 */
	private static function unavailable_body(): string {
		return '<p>' . esc_html__( 'Preview unavailable', 'aggressive-ads' ) . '</p>';
	}

	/**
	 * Wraps a body in the preview document and queues it for the serve hook.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Markup built from escaped parts.
	 * @return WP_REST_Response
	 */
	private function document_response( int $status, string $body ): WP_REST_Response {
		$this->pending_document = sprintf(
			'<!DOCTYPE html><html lang="%1$s"><head><meta charset="utf-8"><title>%2$s</title>'
			. '<style>html,body{margin:0;height:100%%;display:flex;align-items:center;justify-content:center;background:#fff}'
			. 'img{max-width:100%%;height:auto;display:block}body>div{align-self:flex-start;width:100%%}figure{margin:0;padding:0.5rem}figcaption{font:14px/1.4 system-ui,sans-serif}'
			. 'p{margin:0;padding:1rem;font:14px/1.4 system-ui,sans-serif;color:#50575e;text-align:center}</style></head>'
			. '<body>%3$s</body></html>',
			esc_attr( str_replace( '_', '-', (string) get_locale() ) ),
			esc_html__( 'Advertisement preview', 'aggressive-ads' ),
			$body
		);
		$this->pending_status   = $status;

		$response = new WP_REST_Response( null, $status );

		$response->header( 'Content-Type', 'text/html; charset=utf-8' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'X-Frame-Options', 'SAMEORIGIN' );
		$response->header( 'Content-Security-Policy', Preview_Frame::document_policy( self::document_origin() ) );

		return $response;
	}

	/**
	 * The site's own origin, as a source expression `img-src` will match.
	 *
	 * The port is part of it. Built from scheme and host alone this read
	 * `http://localhost` for a site served at `http://localhost:8882`, which
	 * matches nothing it is pointed at — so the policy blocked the very image
	 * the document exists to show, on every install not using a default port,
	 * which is every local and CI environment this runs in.
	 *
	 * @return string
	 */
	private static function document_origin(): string {
		$home   = home_url();
		$scheme = (string) wp_parse_url( $home, PHP_URL_SCHEME );
		$host   = (string) wp_parse_url( $home, PHP_URL_HOST );
		$port   = wp_parse_url( $home, PHP_URL_PORT );

		return $scheme . '://' . $host . ( null === $port ? '' : ':' . (int) $port );
	}

	/**
	 * Whether the caller may use this feature at all.
	 *
	 * Deliberately feature-level, not object-level. An object-level denial here
	 * would produce a 403 that distinguishes a real creative from an imaginary
	 * one; the object check happens in the handler, where both answers are 404.
	 *
	 * @return bool
	 */
	public function permission(): bool {
		return is_user_logged_in() && current_user_can( Capabilities::ACCESS_PORTAL );
	}

	/**
	 * Authorizes the request and prepares the response.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function handle( WP_REST_Request $request ) {
		$this->pending_document = '';
		$creative_id            = (int) $request->get_param( 'id' );

		$this->pending_bytes = null;
		$this->pending_path  = '';
		$prepared            = $this->prepare( $creative_id, (string) ( $request->get_param( 'size' ) ?? '' ) );

		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$this->pending_path  = $prepared['path'];
		$this->pending_bytes = $prepared['content'] ?? null;

		$response = new WP_REST_Response( null, 200 );

		$response->header( 'Content-Type', $prepared['mime'] );
		$response->header( 'Content-Length', (string) $prepared['bytes'] );
		$response->header( 'Content-Disposition', sprintf( 'inline; filename="%s"', $prepared['filename'] ) );

		// Sniffing is how a file served as one type gets executed as another.
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		// Never shared, never stored: this is one organization's unpublished
		// artwork, and a cache between here and them does not know that.
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'Referrer-Policy', 'no-referrer' );

		/*
		 * **Untrusted rendering, and P17 says so.** A reviewer's browser is
		 * not a safer place to run a creative than a visitor's, so the bytes
		 * are served under a policy that permits the image and nothing else:
		 * no script, no style, no fetch, no frame of its own, no form, and no
		 * embedding by another site. `sandbox` covers the case where this
		 * response is the document — opened directly, or framed for a device
		 * preview — where the attribute alone would not be enough.
		 */
		$response->header( 'Content-Security-Policy', Preview_Frame::POLICY );

		// For the browsers that still read the older header instead.
		$response->header( 'X-Frame-Options', 'SAMEORIGIN' );

		return $response;
	}

	/**
	 * Resolves and authorizes a creative's file.
	 *
	 * Separated from the response so the decision — which is the part with
	 * security consequences — is testable without emitting bytes.
	 *
	 * @param int    $creative_id Creative post id.
	 * @param string $size Requested rendition, or empty for the base.
	 * @return array{path: string, mime: string, filename: string, bytes: int,content?:string}|WP_Error Path is relative to the private root.
	 */
	public function prepare( int $creative_id, string $size = '' ) {
		/*
		 * One answer for every failure below: not a creative, no such id, not
		 * yours, no file on disk. Distinguishing them is what builds the
		 * oracle.
		 */
		$denied = new WP_Error(
			'aggr_not_found',
			__( 'Not found.', 'aggressive-ads' ),
			array( 'status' => 404 )
		);

		if ( ! current_user_can( 'read_aggr_creative', $creative_id ) ) {
			return $denied;
		}
		$records = new \Aggressive\Ads\Repository\Image_Resource_Repository();
		if ( null !== $records->source( $creative_id ) ) {
			$set = ( new \Aggressive\Ads\Workflow\Image_Resources( $records, $this->storage ) )->read( $creative_id );
			if ( null === $set ) {
				return $denied;
			}
			$size     = '' === $size ? $set['manifest']['base'] : $size;
			$resource = $set['manifest']['resources'][ $size ] ?? null;
			if ( ! is_array( $resource ) ) {
				return $denied;
			}
			return array(
				'path'     => '',
				'content'  => $set['images'][ $size ],
				'mime'     => $resource['mime'],
				'filename' => $this->safe_filename( $resource['name'], $resource['mime'] ),
				'bytes'    => $resource['bytes'],
			);
		}

		$details = $this->creatives->storage_details( $creative_id );

		if ( null === $details || '' === $details['path'] ) {
			return $denied;
		}

		$path = $this->storage->resolve( $details['path'] );

		if ( null === $path ) {
			return $denied;
		}

		$mime = $this->safe_content_type( $details['mime'] );

		if ( '' === $mime ) {
			return $denied;
		}

		// The plaintext length, not the file's. Stored creative is encrypted, so
		// filesize() describes the ciphertext and would send a Content-Length
		// the body cannot match.
		$bytes = $this->storage->plaintext_bytes( $details['path'] );

		return array(
			'path'     => $details['path'],
			'mime'     => $mime,
			'filename' => $this->safe_filename( $details['name'], $mime ),
			'bytes'    => null === $bytes ? 0 : $bytes,
		);
	}

	/**
	 * Streams the bytes, taking over from the JSON serializer.
	 *
	 * @param bool             $served  Whether the request has already been served.
	 * @param WP_HTTP_Response $result  The response.
	 * @return bool
	 */
	public function serve( bool $served, WP_HTTP_Response $result ): bool {
		if ( $served ) {
			return $served;
		}
		if ( null !== $this->pending_bytes ) {
			$bytes               = $this->pending_bytes;
			$this->pending_bytes = null;
			if ( 200 !== $result->get_status() ) {
				return $served;
			}
			echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized, hash-verified raster response with allowlisted MIME, nosniff and restrictive CSP.
			return true;
		}

		if ( '' !== $this->pending_document ) {
			$document = $this->pending_document;

			// Cleared before emitting, as the path below is, so a later
			// response in the same request cannot inherit it.
			$this->pending_document = '';

			if ( $this->pending_status !== $result->get_status() ) {
				return $served;
			}

			echo $document; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built in preview() from escaped parts; it is the response body, not a fragment.

			return true;
		}

		if ( '' === $this->pending_path ) {
			return $served;
		}

		$path = $this->pending_path;

		// Cleared before emitting, so a later response in the same request
		// cannot inherit a path somebody else was authorized for.
		$this->pending_path = '';

		if ( 200 !== $result->get_status() ) {
			return $served;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response body. Opened as a stream so the creative is decrypted a chunk at a time rather than assembled in memory.
		$out = fopen( 'php://output', 'wb' );

		if ( false === $out ) {
			return $served;
		}

		// A failure here is a file that could not be decrypted — a lost key, a
		// truncated file, a tampered one. The headers are already sent, so
		// there is nothing to turn it into: the body simply stops, which is the
		// honest outcome and is what a client sees as a broken transfer.
		$this->storage->copy_to( $path, $out );

		fclose( $out );

		return true;
	}

	/**
	 * The Content-Type to send, from our allowlist rather than from storage.
	 *
	 * @param string $stored Stored MIME type.
	 * @return string Empty when the stored type is not one we serve.
	 */
	private function safe_content_type( string $stored ): string {
		$stored = strtolower( trim( $stored ) );

		return in_array( $stored, Upload_Rules::ALLOWED_MIME, true ) ? $stored : '';
	}

	/**
	 * A filename safe to put in a Content-Disposition header.
	 *
	 * Quotes and control characters would let the stored name break out of the
	 * header value, and the extension comes from the type we are actually
	 * serving rather than from the name.
	 *
	 * @param string $name Stored display name.
	 * @param string $mime Content type being served.
	 * @return string
	 */
	private function safe_filename( string $name, string $mime ): string {
		$base = pathinfo( Upload_Rules::safe_display_name( $name ), PATHINFO_FILENAME );
		$base = preg_replace( '/[^A-Za-z0-9 _.-]/', '', is_string( $base ) ? $base : '' );

		if ( ! is_string( $base ) || '' === trim( $base ) ) {
			$base = 'creative';
		}

		return trim( $base ) . '.' . Upload_Rules::extension_for_mime( $mime );
	}
}
