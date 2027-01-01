<?php
/**
 * Signed URL service.
 *
 * Generates time-limited, HMAC-signed URLs for gated media delivery.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;


/**
 * Generates and validates signed URLs for protected media files.
 */
class SignedUrlService {

	/**
	 * Thumbnail size => its meta key (`<key>_path` holds the stored path).
	 */
	private const THUMB_META = array(
		'large'     => 'thumb_large',
		'medium'    => 'thumb_medium',
		'thumbnail' => 'thumb_thumb',
	);

	/**
	 * Expiry of the signed URL being served, for the private cache lifetime.
	 *
	 * @var int
	 */
	private int $serving_expires = 0;

	/**
	 * Default URL expiration in seconds (1 hour).
	 *
	 * @var int
	 */
	const DEFAULT_TTL = 3600;

	/**
	 * Query parameter names.
	 */
	const PARAM_MEDIA_ID  = 'mvs_id';
	const PARAM_EXPIRES   = 'mvs_exp';
	const PARAM_SIGNATURE = 'mvs_sig';
	const PARAM_USER      = 'mvs_uid';
	const PARAM_DOWNLOAD  = 'mvs_dl';
	const PARAM_SIZE      = 'mvs_size';

	/**
	 * Privacy service.
	 *
	 * @var PrivacyService
	 */
	private $privacy;

	/**
	 * Constructor.
	 *
	 * @param PrivacyService $privacy Privacy service.
	 */
	public function __construct( PrivacyService $privacy ) {
		$this->privacy = $privacy;
	}

	/**
	 * Generate a signed URL for a media item.
	 *
	 * @param int  $media_id Media post ID.
	 * @param int  $user_id  User ID requesting the URL.
	 * @param int  $ttl      Time to live in seconds.
	 * @param bool $download  Whether this is a download (vs stream/view).
	 * @return string|false Signed URL or false if not authorized.
	 */
	public function generate( int $media_id, int $user_id, int $ttl = 0, bool $download = false ) {
		// Verify the user has access.
		if ( ! $this->privacy->can_view( $media_id, $user_id ) ) {
			return false;
		}

		// Opt-in: skip the gated proxy and return the active driver's direct
		// URL for public media on cloud drivers. Browsers hit the CDN edge
		// instead of WordPress for every <img>. Download requests stay on
		// the gated path (Content-Disposition headers + download counters).
		if ( ! $download ) {
			$direct = $this->maybe_direct_cloud_url( $media_id );
			if ( '' === $direct ) {
				$direct = $this->direct_url( $media_id, $user_id );
			}
			if ( '' !== $direct ) {
				return $direct;
			}
		}

		if ( 0 === $ttl ) {
			$ttl = $this->get_ttl();
		}

		$expires = $this->resolve_expiry( $media_id, $ttl );

		$params = array(
			self::PARAM_MEDIA_ID => $media_id,
			self::PARAM_USER     => $user_id,
			self::PARAM_EXPIRES  => $expires,
		);

		if ( $download ) {
			$params[ self::PARAM_DOWNLOAD ] = 1;
		}

		$signature                       = $this->sign( $params );
		$params[ self::PARAM_SIGNATURE ] = $signature;

		return add_query_arg( $params, $this->get_serve_endpoint() );
	}

	/**
	 * Generate a signed URL for a media thumbnail.
	 *
	 * @param int    $media_id           Media ID.
	 * @param int    $user_id            User ID requesting the URL.
	 * @param string $size               Thumbnail size: large, medium, thumbnail.
	 * @param int    $ttl                Time to live in seconds.
	 * @param bool   $skip_privacy_check Skip the privacy check (caller already verified access).
	 * @return string|false Signed URL or false if not authorized.
	 */
	public function generate_thumbnail( int $media_id, int $user_id, string $size = 'large', int $ttl = 0, bool $skip_privacy_check = false ) {
		if ( ! $skip_privacy_check && ! $this->privacy->can_view( $media_id, $user_id ) ) {
			return false;
		}

		// Direct CDN path — size-aware. If thumbnails for this media were
		// pushed to cloud at upload time (UploadService Phase 1.2.2 work),
		// the stored thumb_<size> meta IS already the cloud URL — return
		// it directly so the browser hits the CDN edge instead of WP.
		$direct_thumb = $this->maybe_direct_cloud_thumbnail_url( $media_id, $size );
		if ( '' !== $direct_thumb ) {
			return $direct_thumb;
		}

		// Fallback: full-file direct-CDN. Only valid for images — an MP4 / MP3
		// / WebM served as <img src> renders as a broken image (the browser
		// cannot decode media bytes as a still). Videos must fall through to
		// the <video preload="metadata"> render path, and audio to the audio
		// placeholder card — both in TemplateHelpers::media_thumbnail(). This
		// mirrors the file_type gate already present in has_resolvable_thumbnail()
		// and serve_thumbnail().
		$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$file_type = (string) $repo->get_raw( $media_id, 'file_type' );
		if ( 0 === strpos( $file_type, 'image/' ) ) {
			$direct = $this->maybe_direct_cloud_url( $media_id );
			if ( '' !== $direct ) {
				return $direct;
			}
		}

		// Existence gate. For videos with no embedded
		// poster frame, no thumb_<size> meta was ever written. Without this gate the
		// function would return a valid-looking signed URL — the template
		// would render <img src=signed-url> which then 404s at serve time,
		// producing a blank/broken poster instead of triggering the template's
		// <video>/placeholder fallback. Mirror serve_thumbnail()'s fallback
		// chain here so we only sign URLs that will actually resolve to bytes.
		if ( ! $this->has_resolvable_thumbnail( $media_id ) ) {
			return false;
		}

		$direct = $this->direct_url( $media_id, $user_id, $size, ! $skip_privacy_check );
		if ( '' !== $direct ) {
			return $direct;
		}

		$expires = $this->resolve_expiry( $media_id, $ttl ?: $this->get_ttl() );

		$params = array(
			self::PARAM_MEDIA_ID => $media_id,
			self::PARAM_USER     => $user_id,
			self::PARAM_EXPIRES  => $expires,
			self::PARAM_SIZE     => $size,
		);

		$params[ self::PARAM_SIGNATURE ] = $this->sign( $params );

		return add_query_arg( $params, $this->get_serve_endpoint() );
	}

	/**
	 * Will serve_thumbnail() be able to find any byte for this media?
	 *
	 * Mirrors the fallback chain inside serve_thumbnail() exactly:
	 *   1. Any of thumb_large / thumb_medium / thumb_thumb meta exists
	 *   2. OR (image only) file_url exists
	 *
	 * Returning false here lets generate_thumbnail() return false, which lets
	 * the calling template render its placeholder/<video> fallback instead of
	 * shipping a signed URL that's guaranteed to 404.
	 *
	 * @since 1.2.1
	 *
	 * @param int $media_id Media ID.
	 * @return bool True when at least one resolvable bytes source exists.
	 */
	private function has_resolvable_thumbnail( int $media_id ): bool {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Check _path keys first (1.4.0+ source of truth), then fall back to
		// the legacy URL keys for pre-migration rows.
		foreach ( array( 'thumb_large_path', 'thumb_medium_path', 'thumb_thumb_path' ) as $key ) {
			$value = $repo->get_raw( $media_id, $key );
			if ( is_string( $value ) && '' !== $value ) {
				return true;
			}
		}
		foreach ( array( 'thumb_large', 'thumb_medium', 'thumb_thumb' ) as $thumb_key ) {
			$value = $repo->get_raw( $media_id, $thumb_key );
			if ( is_string( $value ) && '' !== $value ) {
				return true;
			}
		}

		// Images can use the original file as a poster — videos cannot
		// (serving a .mp4 with image headers produces a black poster).
		$file_type = (string) $repo->get_raw( $media_id, 'file_type' );
		if ( 0 === strpos( $file_type, 'image/' ) ) {
			$file_path = $repo->get_raw( $media_id, 'file_path' );
			if ( is_string( $file_path ) && '' !== $file_path ) {
				return true;
			}
			$file_url = $repo->get_raw( $media_id, 'file_url' );
			if ( is_string( $file_url ) && '' !== $file_url ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Validate a signed URL's parameters.
	 *
	 * @param array $params URL query parameters.
	 * @return int|false Media ID if valid, false otherwise.
	 */
	public function validate( array $params ) {
		$expired = false;
		$result  = $this->validate_signature( $params, $expired );

		return ( false === $result || $expired ) ? false : $result;
	}

	/**
	 * Verify a signed URL's HMAC and report expiry separately.
	 *
	 * Signature verification and expiry are distinct concerns: a correct HMAC
	 * proves the URL was minted by this site for exactly these params; expiry
	 * only bounds how long a non-public URL works as a bearer token. serve()
	 * needs them apart so public media behind a full-page cache (whose cached
	 * HTML outlives the TTL) keeps rendering — the privacy gate, not the
	 * clock, is what protects public files.
	 *
	 * @param array $params  URL query parameters.
	 * @param bool  $expired Set to true when the HMAC is valid but past expiry.
	 * @return int|false Media ID when the HMAC verifies, false otherwise.
	 */
	private function validate_signature( array $params, bool &$expired ) {
		$expired  = false;
		$required = array( self::PARAM_MEDIA_ID, self::PARAM_USER, self::PARAM_EXPIRES, self::PARAM_SIGNATURE );

		foreach ( $required as $key ) {
			// Use isset check — empty() rejects 0 which is valid for anonymous user ID.
			if ( ! isset( $params[ $key ] ) || '' === $params[ $key ] ) {
				return false;
			}
		}

		$media_id  = (int) $params[ self::PARAM_MEDIA_ID ];
		$user_id   = (int) $params[ self::PARAM_USER ];
		$expires   = (int) $params[ self::PARAM_EXPIRES ];
		$signature = $params[ self::PARAM_SIGNATURE ];

		// Rebuild params without signature for verification.
		$verify_params = array(
			self::PARAM_MEDIA_ID => $media_id,
			self::PARAM_USER     => $user_id,
			self::PARAM_EXPIRES  => $expires,
		);

		if ( ! empty( $params[ self::PARAM_DOWNLOAD ] ) ) {
			$verify_params[ self::PARAM_DOWNLOAD ] = 1;
		}

		if ( ! empty( $params[ self::PARAM_SIZE ] ) ) {
			$verify_params[ self::PARAM_SIZE ] = sanitize_text_field( $params[ self::PARAM_SIZE ] );
		}

		$expected_sig = $this->sign( $verify_params );

		if ( ! hash_equals( $expected_sig, $signature ) ) {
			return false;
		}

		$expired = time() > $expires;

		return $media_id;
	}

	/**
	 * Whether a signed link to a trashed item is refused for this viewer.
	 *
	 * The can_view() check always lets an owner through, and an owner's links last for years
	 * in pages and caches, so whoever holds one could still fetch a photo the owner
	 * deleted. Only a moderator's screen still draws it, on the admin Trash list.
	 * Documents keep their own trash, which their editors can open and restore.
	 *
	 * @since 2.6.3
	 *
	 * @param int $media_id  Media id.
	 * @param int $viewer_id Viewer the link was signed for, or the live session.
	 * @return bool
	 */
	public function refuses_trashed( int $media_id, int $viewer_id ): bool {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		return 'trash' === (string) $repo->get( $media_id, 'status' )
			&& ! in_array( (string) $repo->get( $media_id, 'media_type' ), \WPMediaVerse\Core\MediaTypes::DOCUMENT_LIBRARY, true )
			&& ! PrivacyService::staff_sees( $viewer_id, $media_id );
	}

	/**
	 * End a signed-URL request with a plain-text refusal.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Message shown to the browser.
	 */
	private function refuse( int $status, string $message ): never {
		status_header( $status );
		header( 'Content-Type: text/plain' );
		echo esc_html( $message );
		exit;
	}

	/**
	 * The stored MIME type when it is one /serve may send as is, otherwise application/octet-stream.
	 *
	 * @since 2.8.2 Split out of serve().
	 *
	 * @param mixed $file_type Stored MIME type.
	 * @return string
	 */
	private static function safe_content_type( $file_type ): string {
		$safe_types = array(
			'image/jpeg',
			'image/png',
			'image/gif',
			'image/webp',
			'image/svg+xml',
			'image/bmp',
			'video/mp4',
			'video/webm',
			'video/ogg',
			'video/quicktime',
			'audio/mpeg',
			'audio/ogg',
			'audio/wav',
			'audio/webm',
			'audio/mp4',
			'audio/flac',
			'application/pdf',
		);
		return ( $file_type && in_array( $file_type, $safe_types, true ) ) ? $file_type : 'application/octet-stream';
	}

	/**
	 * Serve a file for a validated signed URL request.
	 *
	 * @param array $params Validated URL parameters.
	 */
	public function serve( array $params ): void {
		$this->serving_expires = (int) ( $params[ self::PARAM_EXPIRES ] ?? 0 );
		$expired               = false;
		$media_id              = $this->validate_signature( $params, $expired );

		if ( ! $media_id ) {
			$this->refuse( 403, 'Invalid or expired signed URL.' );
		}

		// Restricted media: re-check view access for the token's signed viewer.
		// Browsers fetch <img src> without the X-WP-Nonce header, so
		// get_current_user_id() returns 0 even for the owner and every non-public
		// privacy level denies. The HMAC verified in validate_signature() above
		// guarantees mvs_uid was not tampered with, and the token's expiry bounds
		// the bearer-style transferability window. Prefer the live session id
		// when one is present (cookie-authenticated tab fetches), otherwise fall
		// back to the signed viewer id.
		$privacy        = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'privacy' );
		$session_uid    = (int) get_current_user_id();
		// A link made while the item was open to all lasts for a year, so it never speaks for the member it was
		// signed for: the item may have been made private since. Short links still do (the apps send no cookie).
		$names_viewer   = ! $expired && ! self::is_stable_expiry( $this->serving_expires );
		if ( 0 === $session_uid && ! $names_viewer ) {
			// A REST <img> fetch carries the login cookie but no nonce, so the user reads as 0. For a link that
			// names nobody, read the cookie itself: the stale tab of someone who may still see the
			// item keeps working (can_view below decides), while the link stops being a pass for anyone else.
			// GET-only and never writes, so the nonce's CSRF guard has nothing to protect here.
			$session_uid = (int) wp_validate_auth_cookie( '', 'logged_in' );
		}
		$token_uid      = $names_viewer ? (int) ( $params[ self::PARAM_USER ] ?? 0 ) : 0;
		$viewer_user_id = $session_uid > 0 ? $session_uid : $token_uid;

		if ( $expired ) {
			/**
			 * Whether /serve still honours an expired but correctly signed URL for public media.
			 *
			 * Expiry bounds the bearer window only for non-public media; full-page caches routinely serve
			 * HTML older than the URL lifetime. Return false to refuse.
			 *
			 * @since 1.6.0
			 *
			 * @param bool $serve    Default true.
			 * @param int  $media_id Media ID.
			 */
			$serve_expired_public = apply_filters( 'mvs_serve_expired_public_urls', true, $media_id );

			// Non-public: only for a signed-in viewer, checked by can_view() below as themselves.
			if ( 'public' === $privacy ? ! $serve_expired_public : $session_uid <= 0 ) {
				$this->refuse( 403, 'Invalid or expired signed URL.' );
			}
		}

		// No 'public' short-circuit: can_view() now also enforces moderation, and a
		// flagged or rejected item is public right up until it is taken down. For
		// approved public media check_access() still returns true, so this costs one
		// repo read rather than a behaviour change.
		if ( $this->refuses_trashed( $media_id, $viewer_user_id ) || ! $this->privacy->can_view( $media_id, $viewer_user_id ) ) {
			$this->refuse( 403, 'Access denied.' );
		}

		// Dispatch thumbnail requests to a dedicated handler.
		$size = ! empty( $params[ self::PARAM_SIZE ] ) ? sanitize_text_field( $params[ self::PARAM_SIZE ] ) : '';
		if ( $size ) {
			$this->serve_thumbnail( $media_id, $size, $privacy );
			return;
		}

		// Resolve absolute filesystem path with traversal containment baked in.
		$full_path = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_filesystem_path( $media_id );
		$file_type = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'file_type' );

		$is_download = ! empty( $params[ self::PARAM_DOWNLOAD ] );
		$repo        = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// A signed download link outlives the setting it was signed under: the
		// site switch or the owner's per-item "no download" applies at serve time.
		if ( $is_download && ! $repo->downloads_allowed( $media_id ) ) {
			$this->refuse( 403, __( 'Downloads are turned off for this item.', 'wpmediaverse' ) );
		}

		if ( null === $full_path ) {
			$this->serve_from_cloud( $media_id, $is_download, (int) $params[ self::PARAM_USER ] );
		}

		// Prefer the original (user-provided) filename when present — keeps
		// downloads recognisable for end users even when the on-disk basename
		// is a 1.2.1+ hash. Falls back to the on-disk basename for older
		// uploads where original_filename meta is absent.
		$original_filename = (string) $repo->get( $media_id, 'original_filename' );
		$filename          = '' !== $original_filename
			? sanitize_file_name( $original_filename )
			: sanitize_file_name( basename( $full_path ) );
		$filename          = str_replace( array( "\r", "\n", '"' ), '', $filename );

		// Record download event if applicable.
		if ( $is_download ) {
			$this->record_download( $media_id, (int) $params[ self::PARAM_USER ] );
		}

		// Validate Content-Type against safe MIME types.
		$content_type = self::safe_content_type( $file_type );

		// Modern-format content negotiation: prefer AVIF, then WebP, then the
		// original. The signed URL still validates the JPEG/PNG path; we just
		// substitute the response body so HTTP caches and the browser only
		// ever see one surface per signed URL. Vary: Accept keeps shared
		// caches honest. AVIF/WebP since 1.3.0.
		$avif_path = $this->local_avif_variant_path( $media_id, '', $content_type, $is_download );
		if ( '' !== $avif_path ) {
			$full_path    = $avif_path;
			$content_type = 'image/avif';
		} else {
			$webp_path = $this->local_webp_variant_path( $media_id, '', $content_type, $is_download );
			if ( '' !== $webp_path ) {
				$full_path    = $webp_path;
				$content_type = 'image/webp';
			}
		}

		// Drain output buffers + disable compression BEFORE sending headers
		// so the Content-Length on the wire matches the body bytes exactly.
		// Without this, php.ini output_buffering / zlib.output_compression /
		// stray plugin output produces ERR_CONTENT_LENGTH_MISMATCH (Chrome)
		// for HTML5 <video> range requests.
		$this->prepare_binary_stream();

		// Send appropriate headers. Public media is cacheable (privacy gate, not
		// the clock, protects it); private/restricted stays no-store. (1.7.0)
		$this->emit_cache_headers( $privacy );
		header( 'Vary: Accept' );
		header( 'Content-Type: ' . $content_type );

		// SVG defense in depth: force
		// attachment disposition + restrictive CSP for SVG so an unsanitized
		// SVG carrying inline <script> cannot execute in the site origin even
		// if an admin enables image/svg+xml uploads. The proper long-term
		// fix is integrating a sanitizer on upload; this prevents the worst-
		// case execution today.
		$is_svg = ( 'image/svg+xml' === $content_type );
		if ( $is_svg ) {
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
			header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox" );
			header( 'X-Content-Type-Options: nosniff' );
		} elseif ( $is_download ) {
			header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		} else {
			header( 'Content-Disposition: inline; filename="' . $filename . '"' );
		}

		// handle_range_request sets the correct Content-Length for both
		// the full-file (200) and partial (206) branches.
		$this->handle_range_request( $full_path );
	}

	/**
	 * The file's own URL, when this viewer may see it and it can be served
	 * directly by the web server (see DirectDelivery), else ''.
	 *
	 * '' sends the caller on to the signed /serve URL, exactly as before. Only
	 * local files with MediaVerse's random names qualify; message attachments,
	 * documents and SVGs (served with a sandbox CSP) always stay signed.
	 *
	 * @param int    $media_id Media id.
	 * @param int    $user_id  Viewer the URL is for.
	 * @param string $size     '' for the file itself, else a thumbnail size.
	 * @param bool   $checked  Whether can_view() already passed for this viewer.
	 * @return string
	 */
	private function direct_url( int $media_id, int $user_id, string $size = '', bool $checked = true ): string {
		if ( ! DirectDelivery::enabled() ) {
			return '';
		}
		// /serve re-checks the viewer when the file is fetched; a direct URL
		// cannot, so the check must have happened before the URL is handed out.
		if ( ! $checked && ! $this->privacy->can_view( $media_id, $user_id ) ) {
			return '';
		}
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		// Only PUBLIC media gets a plain file link. Anything narrower (members, followers, friends, private, chat)
		// stays on the signed route, which re-checks the viewer on every fetch: a plain link is reachable by anyone
		// who holds it, and nothing revokes it when someone is unfriended or blocked. Public media is the cheap path
		// by design (no PHP per image); the signed route's cost is what keeps non-public media safe.
		if ( ! $this->privacy->is_open_to_all( $media_id ) || 'image/svg+xml' === (string) $repo->get_raw( $media_id, 'file_type' ) ) {
			return '';
		}
		$rel_path = '' === $size ? (string) $repo->get_raw( $media_id, 'file_path' ) : $this->thumbnail_rel_path( $media_id, $size );
		if ( '' === $rel_path || '/' === $rel_path[0] || ! DirectDelivery::is_random_name( $rel_path ) ) {
			return '';
		}
		$driver = \WPMediaVerse\Core\Plugin::container()->get( 'storage' )->get_driver_for_location( $media_id );
		return $driver instanceof LocalDriver ? $driver->url( $rel_path ) : '';
	}

	/**
	 * The stored path of a media item's thumbnail for a size, by path meta.
	 *
	 * One answer for both /serve and direct delivery, so they always mean the same
	 * file: the requested size, then medium, then thumb; for an image with none,
	 * the original. Never a video file for a still.
	 *
	 * @param int    $media_id Media id.
	 * @param string $size     'large' | 'medium' | 'thumbnail' (anything else: large).
	 * @return string Path relative to uploads/wpmediaverse/, or ''.
	 */
	private function thumbnail_rel_path( int $media_id, string $size ): string {
		$meta_key = self::THUMB_META[ $size ] ?? 'thumb_large';
		$repo     = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Path-meta first (1.4.0+, driver-agnostic). Fall back through
		// image sizes the same way the URL chain did. NEVER fall back
		// to file_url for videos — serving a .mp4 with image/jpeg
		// headers produces a black <video poster> instead of a 404 the
		// browser can recover from. Skip any variant that points at a
		// non-image file: pre-1.6.0 video rows wrote the .mp4 itself into
		// thumb_large_path for upscale-skipped sizes, so the requested size
		// must fall through to a real poster.
		$rel_path = self::first_image_path(
			array(
				(string) $repo->get_raw( $media_id, $meta_key . '_path' ),
				(string) $repo->get_raw( $media_id, 'thumb_medium_path' ),
				(string) $repo->get_raw( $media_id, 'thumb_thumb_path' ),
			)
		);

		if ( '' === $rel_path ) {
			$file_type = (string) $repo->get_raw( $media_id, 'file_type' );
			if ( 0 === strpos( $file_type, 'image/' ) ) {
				$rel_path = (string) $repo->get_raw( $media_id, 'file_path' );
			}
		}
		return $rel_path;
	}

	/**
	 * First candidate that points at an image (a valid poster), skipping empties
	 * and any video/audio variant. Pre-1.6.0 video rows wrote the source .mp4
	 * into thumb_<size>_path for upscale-skipped sizes; serving that as a
	 * thumbnail produces a broken poster.
	 *
	 * @param string[] $candidates Ordered paths or URLs.
	 * @return string First image candidate, or '' when none qualify.
	 */
	private static function first_image_path( array $candidates ): string {
		foreach ( $candidates as $candidate ) {
			if ( '' === $candidate ) {
				continue;
			}
			$path = (string) ( wp_parse_url( $candidate, PHP_URL_PATH ) ?: $candidate );
			$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
			if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' ), true ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Stream a thumbnail size of a media item from disk (the /serve path).
	 *
	 * @param int    $media_id Media id.
	 * @param string $size     'large' | 'medium' | 'thumbnail'.
	 * @param string $privacy  Media privacy, for the cache headers.
	 * @return void
	 */
	private function serve_thumbnail( int $media_id, string $size, string $privacy = '' ): void {
		// Internal: signing service serves the underlying file from disk —
		// must use the raw stored URL, not a signed-URL re-emission.
		$thumb_url = '';
		$meta_key  = self::THUMB_META[ $size ] ?? 'thumb_large';

		$repo     = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$rel_path = $this->thumbnail_rel_path( $media_id, $size );

		// Legacy URL fallback for pre-migration rows. Same image-only guard:
		// a video URL stored in thumb_large must not win over the medium /
		// thumb poster URLs.
		if ( '' === $rel_path ) {
			$thumb_url = self::first_image_path(
				array(
					(string) $repo->get_raw( $media_id, $meta_key ),
					(string) $repo->get_raw( $media_id, 'thumb_medium' ),
					(string) $repo->get_raw( $media_id, 'thumb_thumb' ),
				)
			);
			if ( '' === $thumb_url ) {
				$file_type = (string) $repo->get_raw( $media_id, 'file_type' );
				if ( 0 === strpos( $file_type, 'image/' ) ) {
					$thumb_url = (string) $repo->get_raw( $media_id, 'file_url' );
				}
			}
		}

		$upload_dir = wp_upload_dir();
		$base_url   = trailingslashit( set_url_scheme( $upload_dir['baseurl'], 'http' ) );

		// When we have a clean rel path, derive the on-disk filename from it
		// directly. This is the new preferred path — it cannot fail the
		// uploads-base containment check the way a stranded CDN URL did,
		// because we never trust an absolute URL stored in meta. The
		// realpath() containment check below still applies.
		if ( '' !== $rel_path ) {
			$full_path = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/' . ltrim( $rel_path, '/' );
		} else {
			if ( ! $thumb_url ) {
				status_header( 404 );
				header( 'Content-Type: text/plain' );
				echo 'Thumbnail not found.';
				exit;
			}

			$thumb_url_http = set_url_scheme( $thumb_url, 'http' );

			if ( 0 !== strpos( $thumb_url_http, $base_url ) ) {
				// Stored thumb URL points at a different host/path (staging
				// URL after a migration, retired CDN). We never serve the
				// foreign URL — leave $full_path empty so the realpath
				// missing-file fallback below degrades to the original file.
				$full_path = '';
			} else {
				$full_path = trailingslashit( $upload_dir['basedir'] ) . substr( $thumb_url_http, strlen( $base_url ) );
			}
		}

		$real_path = realpath( $full_path );
		$real_base = realpath( trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse' );

		// Variant file missing on disk (meta points at a file that was never
		// generated or was lost, or only a stale foreign-host URL is stored):
		// for image media, degrade to the original file instead of breaking
		// the grid — a full-size image beats a broken thumbnail on every
		// surface. Distinct from the containment check below, which guards
		// traversal on files that DO exist.
		if ( false === $real_path || ! is_file( $real_path ) ) {
			$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$file_type = (string) $repo->get_raw( $media_id, 'file_type' );
			if ( 0 === strpos( $file_type, 'image/' ) ) {
				$original_path = (string) $repo->get_filesystem_path( $media_id );
				$original_real = '' !== $original_path ? realpath( $original_path ) : false;
				if ( false !== $original_real && is_file( $original_real ) ) {
					$real_path = $original_real;
					$full_path = $original_path;
				}
			}
		}

		if ( false === $real_path || false === $real_base || ! is_file( $real_path ) ) {
			status_header( 404 );
			header( 'Content-Type: text/plain' );
			echo esc_html( 'Thumbnail not found.' );
			exit;
		}

		if ( 0 !== strpos( $real_path, $real_base . DIRECTORY_SEPARATOR ) ) {
			status_header( 403 );
			header( 'Content-Type: text/plain' );
			echo esc_html( 'Access denied.' );
			exit;
		}

		$ext      = strtolower( pathinfo( $full_path, PATHINFO_EXTENSION ) );
		$mime_map = array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
		);

		// Refuse to serve non-image bytes from the thumbnail endpoint —
		// otherwise a misconfigured fallback could ship a video file with
		// `Content-Type: image/jpeg` and the browser silently renders a
		// black <video poster>.
		if ( ! isset( $mime_map[ $ext ] ) ) {
			status_header( 404 );
			header( 'Content-Type: text/plain' );
			echo esc_html( 'Thumbnail not found.' );
			exit;
		}

		$mime_type = $mime_map[ $ext ];
		$filename  = sanitize_file_name( basename( $full_path ) );

		// Modern-format content negotiation for thumbnails (1.3.0+) — AVIF
		// first, then WebP, then the original. Same pattern as serve().
		$avif_path = $this->local_avif_variant_path( $media_id, $size, $mime_type, false );
		if ( '' !== $avif_path ) {
			$full_path = $avif_path;
			$mime_type = 'image/avif';
		} else {
			$webp_path = $this->local_webp_variant_path( $media_id, $size, $mime_type, false );
			if ( '' !== $webp_path ) {
				$full_path = $webp_path;
				$mime_type = 'image/webp';
			}
		}

		$this->prepare_binary_stream();

		// Public thumbnails are cacheable; private/restricted stay no-store. The
		// privacy level is resolved once in serve() and passed down. (1.7.0)
		$this->emit_cache_headers( $privacy );
		header( 'Vary: Accept' );
		header( 'Content-Type: ' . $mime_type );
		header( 'Content-Disposition: inline; filename="' . $filename . '"' );
		$this->handle_range_request( $full_path );
	}

	/**
	 * Resolve the `mvs_exp` value for a signed URL.
	 *
	 * Private/restricted media gets a rolling `now + ttl` bearer window. PUBLIC
	 * media instead gets a coarse, render-STABLE far-future value so the signed
	 * URL (and therefore its browser/CDN cache key) is identical across renders.
	 * Without this every render mints a unique `mvs_exp`/`mvs_sig`, so no client
	 * can ever cache a public image and each request pays a full WP bootstrap.
	 * Public access is gated by privacy, not this clock (see validate_signature()
	 * + serve()), so a long stable expiry is safe. Opt out per-site with
	 * add_filter( 'mvs_stable_public_urls', '__return_false' ).
	 *
	 * @since 1.7.0
	 *
	 * @param int $media_id Media ID.
	 * @param int $ttl      Rolling TTL (seconds) for non-public media.
	 * @return int Unix timestamp for the mvs_exp param.
	 */
	private function resolve_expiry( int $media_id, int $ttl ): int {
		$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		// Open to a visitor, not only set to public: a held or hidden member's item is shown to its owner through a short link.
		$is_public = 'public' === (string) $repo->get_raw( $media_id, 'privacy' ) && $this->privacy->can_view( $media_id, 0 );

		/**
		 * Whether public media gets a render-stable (cacheable) signed URL.
		 *
		 * @since 1.7.0
		 *
		 * @param bool $stable   Default true.
		 * @param int  $media_id Media ID.
		 */
		if ( $is_public && (bool) apply_filters( 'mvs_stable_public_urls', true, $media_id ) ) {
			// Bucket to the start of the current month so the value is stable for
			// roughly a month (real caching) then rotates; + 1 year keeps it
			// comfortably in the future so it never trips the expiry branch in
			// serve(). MONTH/YEAR constants are WordPress core.
			$bucket = (int) ( time() / MONTH_IN_SECONDS ) * MONTH_IN_SECONDS;
			return $bucket + YEAR_IN_SECONDS;
		}

		// Non-public: a window of half the TTL keeps the URL identical across page
		// views inside it, so a member's browser can reuse the image instead of
		// fetching it through PHP on every page. Every link still expires within
		// $ttl (between $ttl/2 and $ttl from minting); a rolling time() + $ttl
		// made each render a new URL and the browser cache useless.
		$window = max( 60, intdiv( $ttl, 2 ) );
		$expires = intdiv( time(), $window ) * $window + $ttl;
		return self::is_stable_expiry( $expires ) ? $expires + 1 : $expires;
	}

	/**
	 * Whether an expiry was made by the long-lived branch of resolve_expiry(): a month bucket plus one year.
	 *
	 * Told by its shape, not by the time left, so a link does not start to speak for its owner again near its end.
	 *
	 * @since 2.8.3
	 *
	 * @param int $expires The mvs_exp value.
	 * @return bool
	 */
	private static function is_stable_expiry( int $expires ): bool {
		return YEAR_IN_SECONDS % MONTH_IN_SECONDS === $expires % MONTH_IN_SECONDS;
	}

	/**
	 * Emit cache-control headers for a /serve response based on privacy.
	 *
	 * Public media is protected by the privacy gate, not the signed-URL clock,
	 * so the historical unconditional nocache_headers() was pure overhead — it
	 * forced a full WP bootstrap per image and blocked browser/CDN caching even
	 * on scroll-back or repeat visits. Public media now gets a long, cacheable
	 * max-age (paired with the render-stable URL from resolve_expiry());
	 * private/restricted media keeps the no-store bearer-token behaviour.
	 *
	 * @since 1.7.0
	 *
	 * @param string $privacy Stored privacy level for the media.
	 */
	private function emit_cache_headers( string $privacy ): void {
		if ( 'public' === $privacy ) {
			/**
			 * Cache lifetime (seconds) for public media served through /serve.
			 * Return 0 to keep public media on no-store too.
			 *
			 * @since 1.7.0
			 *
			 * @param int    $max_age Default one week.
			 * @param string $privacy Media privacy level.
			 */
			$max_age = (int) apply_filters( 'mvs_public_media_max_age', WEEK_IN_SECONDS, $privacy );
			if ( $max_age > 0 ) {
				header( 'Cache-Control: public, max-age=' . $max_age );
				header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + $max_age ) . ' GMT' );
				return;
			}
		} else {
			/**
			 * Browser-only cache lifetime (seconds) for non-public media.
			 *
			 * Defaults to the rest of the signed URL's life: the same browser may
			 * reuse the bytes it was already allowed to fetch, no shared cache may
			 * store them, and nothing outlives the link. Return 0 for no-store.
			 *
			 * @since 2.6.1
			 *
			 * @param int    $max_age Seconds until the signed URL expires.
			 * @param string $privacy Media privacy level.
			 */
			$max_age = (int) apply_filters( 'mvs_private_media_max_age', max( 0, $this->serving_expires - time() ), $privacy );
			if ( $max_age > 0 ) {
				header( 'Cache-Control: private, max-age=' . $max_age );
				return;
			}
		}

		nocache_headers();
	}

	/**
	 * Direct CDN URL for a public media's size-specific thumbnail, if its file
	 * lives on cloud.
	 *
	 * Display URLs are derived from where the file ACTUALLY lives, not from the
	 * active driver or any global toggle. Storage is either local or a single
	 * cloud at a time, and a media's stored `thumb_<size>` URL is the source of
	 * truth for its location (set at upload time, rewritten by
	 * CloudOps::migrate_one on a verified migration). When that stored URL is an
	 * absolute cloud URL, it is the ONLY working source — the `/serve` proxy can
	 * only stream local files and 403s a cloud-hosted thumbnail. So we serve it
	 * directly.
	 *
	 * Returns a non-empty URL only when ALL of:
	 *   - media privacy = 'public' (restricted media must stay on /serve so the
	 *     per-request access check fires)
	 *   - no active access rules
	 *   - the stored `thumb_<size>` URL is cloud-hosted (not under local uploads)
	 *
	 * Else returns '' so the caller falls through to the full-file direct path
	 * or the gated /serve proxy (which works for local files).
	 *
	 * @param int    $media_id Media ID.
	 * @param string $size     Size key: large / medium / thumbnail.
	 * @return string Cloud URL for the size-specific thumbnail or empty string.
	 */
	private function maybe_direct_cloud_thumbnail_url( int $media_id, string $size ): string {
		if ( ! $this->public_cloud_direct_allowed( $media_id ) ) {
			return '';
		}

		$size_map = array(
			'large'     => 'thumb_large',
			'medium'    => 'thumb_medium',
			'thumbnail' => 'thumb_thumb',
		);
		$meta_key = $size_map[ $size ] ?? null;
		if ( null === $meta_key ) {
			return '';
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// 1.4.0+ — the meta is a relative path (`2026/05/foo-1024.jpg`).
		// Resolve via the CURRENTLY-ACTIVE driver so switching CDN/storage
		// providers does not strand stored URLs. The legacy
		// `thumb_*` URL meta is consulted only as a fallback when no _path
		// is present yet (pre-migration rows). Skip non-image variants so a
		// pre-1.6.0 video row (.mp4 stored in thumb_large_path) falls through
		// to a real poster instead of emitting the video as a CDN <img src>
		$rel_path = self::first_image_path(
			array(
				(string) $repo->get_raw( $media_id, $meta_key . '_path' ),
				(string) $repo->get_raw( $media_id, 'thumb_medium_path' ),
				(string) $repo->get_raw( $media_id, 'thumb_thumb_path' ),
			)
		);
		if ( '' !== $rel_path ) {
			$storage = \WPMediaVerse\Core\Plugin::container()->get( 'storage' );
			// Resolve by where the file ACTUALLY lives, not the active driver:
			// a public file still on local disk (cloud enabled but not migrated
			// yet) must not be served from a cloud URL that 404s.
			$driver = $storage->get_driver_for_location( $media_id );
			if ( $driver instanceof LocalDriver ) {
				/**
				 * Filters a direct URL for a public thumbnail on local storage.
				 *
				 * Return a non-empty URL (for example a cacheable static or CDN path in front of
				 * wp-content/uploads) to bypass the signed /serve route. Default '' keeps /serve.
				 *
				 * @since 1.7.0
				 *
				 * @param string $url      Default ''.
				 * @param int    $media_id Media ID.
				 * @param string $size     Size key.
				 * @param string $rel_path Path relative to the uploads folder.
				 */
				return (string) apply_filters( 'mvs_public_local_thumbnail_url', '', $media_id, $size, $rel_path );
			}
			$thumb_url = (string) $driver->url( $rel_path );
			if ( '' === $thumb_url || ! $this->is_cloud_hosted_url( $thumb_url ) ) {
				return '';
			}
			/** This filter is documented in includes/Services/SignedUrlService.php */
			return (string) apply_filters( 'mvs_public_cloud_thumbnail_url', $thumb_url, $media_id, $size );
		}

		// Legacy fallback — pre-1.4.0 rows have only the URL meta. The
		// Migrator v14 backfill writes `_path` for these, so this branch
		// shrinks toward zero as the migration completes. Image-only guard
		// skip a video URL stored in thumb_large.
		$thumb_url = self::first_image_path(
			array(
				(string) $repo->get_raw( $media_id, $meta_key ),
				(string) $repo->get_raw( $media_id, 'thumb_medium' ),
				(string) $repo->get_raw( $media_id, 'thumb_thumb' ),
			)
		);

		if ( ! $this->is_cloud_hosted_url( $thumb_url ) ) {
			// Empty, or still on local disk — let /serve stream the local file.
			return '';
		}

		// A stored URL on ANY other host is a leftover from a migration (an old
		// staging site, a retired CDN), not a working thumbnail. Emitting it
		// pointed the grid at a dead address while the original file was still
		// here. Only a URL on the host the file's driver serves from is direct;
		// anything else falls through to /serve.
		if ( ! $this->is_on_driver_host( $thumb_url, $media_id ) ) {
			return '';
		}

		/**
		 * Filter the direct public URL for a media's cloud-hosted thumbnail.
		 *
		 * Lets operators rewrite the emitted URL (e.g. a custom CDN domain) or
		 * return '' to force the request back through the gated /serve proxy.
		 *
		 * @since 1.4.0
		 *
		 * @param string $thumb_url Cloud thumbnail URL.
		 * @param int    $media_id  Media ID.
		 * @param string $size      Size key.
		 */
		return (string) apply_filters( 'mvs_public_cloud_thumbnail_url', $thumb_url, $media_id, $size );
	}

	/**
	 * Send a viewer to the CDN copy of a file that is no longer on this server, or refuse with 404.
	 *
	 * @param int  $media_id    Media id.
	 * @param bool $is_download Whether to record a download.
	 * @param int  $user_id     Signed-URL user (0 = visitor).
	 * @return void Ends the request.
	 */
	private function serve_from_cloud( int $media_id, bool $is_download, int $user_id ): void {
		// shortcut: only open-to-all media has a public CDN URL; a private-bucket copy still 404s until drivers can presign one.
		$cloud_url = $this->maybe_direct_cloud_url( $media_id );
		if ( '' === $cloud_url ) {
			$this->refuse( 404, 'File not found.' );
		}
		if ( $is_download ) {
			$this->record_download( $media_id, $user_id );
		}
		wp_redirect( $cloud_url, 302, 'WPMediaVerse' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the active storage driver's own URL, an external CDN host.
		exit;
	}

	/**
	 * Direct CDN URL for a public media's original file, if it lives on cloud.
	 *
	 * Companion to maybe_direct_cloud_thumbnail_url for full-file reads. Serves
	 * from the media's actual stored `file_url` (the source of truth for its
	 * location) when the file is cloud-hosted and the media is public + ungated.
	 *
	 * **Privacy caveat:** the direct URL is on the CDN's public domain. Anyone
	 * with the URL can keep viewing, including after the media is later flipped
	 * to private (until the bucket/object is also restricted). This is inherent
	 * to public CDN hosting and only applies to media that WAS public.
	 *
	 * @since 1.2.1
	 *
	 * @param int $media_id Media ID.
	 * @return string Direct CDN URL or empty string.
	 */
	private function maybe_direct_cloud_url( int $media_id ): string {
		if ( ! $this->public_cloud_direct_allowed( $media_id ) ) {
			return '';
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// 1.4.0+ — resolve via the CURRENTLY-ACTIVE driver against the
		// canonical `file_path` column (driver-agnostic). Switching CDNs no
		// longer requires URL meta rewrites; the active driver knows its
		// own base URL.
		$rel_path = (string) $repo->get_raw( $media_id, 'file_path' );
		if ( '' !== $rel_path ) {
			$storage = \WPMediaVerse\Core\Plugin::container()->get( 'storage' );
			// Resolve by where the file ACTUALLY lives, not the active driver, so a
			// public file still on local disk (cloud enabled but not migrated yet)
			// is served locally instead of from a 404-ing cloud URL.
			$driver = $storage->get_driver_for_location( $media_id );
			if ( $driver instanceof LocalDriver ) {
				/**
				 * Filters a direct URL for a public file on local storage.
				 *
				 * The full-file twin of mvs_public_local_thumbnail_url. Default '' keeps the signed /serve route.
				 *
				 * @since 1.7.0
				 *
				 * @param string $url      Default ''.
				 * @param int    $media_id Media ID.
				 * @param string $rel_path Path relative to the uploads folder.
				 */
				return (string) apply_filters( 'mvs_public_local_file_url', '', $media_id, $rel_path );
			}
			$file_url = (string) $driver->url( $rel_path );
			if ( '' === $file_url || ! $this->is_cloud_hosted_url( $file_url ) ) {
				return '';
			}
			/**
			 * Filter the direct public URL for a media's cloud-hosted file.
			 *
			 * Lets operators rewrite the emitted URL (e.g. a custom CDN domain) or
			 * return '' to force the request back through the gated /serve proxy.
			 *
			 * @since 1.4.0
			 *
			 * @param string $file_url Cloud file URL.
			 * @param int    $media_id Media ID.
			 * @param string $size     Always '' for the full file (the thumbnail filter passes its size key).
			 */
			return (string) apply_filters( 'mvs_public_cloud_file_url', $file_url, $media_id, '' );
		}

		// Legacy fallback — rows missing `file_path` (extremely rare).
		$file_url = (string) $repo->get_raw( $media_id, 'file_url' );
		if ( ! $this->is_cloud_hosted_url( $file_url ) ) {
			return '';
		}
		// Same rule as the thumbnail: a leftover URL on a host the file is not
		// served from is not a working location. Fall through to /serve, which
		// streams the local copy.
		if ( ! $this->is_on_driver_host( $file_url, $media_id ) ) {
			return '';
		}
		/** This filter is documented in includes/Services/SignedUrlService.php */
		return (string) apply_filters( 'mvs_public_cloud_file_url', $file_url, $media_id, '' );
	}

	/**
	 * Is this stored URL on the host the media's file is actually served from?
	 *
	 * A migrated site keeps `thumb_*` and `file_url` values that point at the
	 * host it came from. Those are not working locations, and emitting one sends
	 * public pages to a dead address while the file is still here. The host to
	 * match is the one the file's own driver serves from.
	 *
	 * @param string $url      Stored URL.
	 * @param int    $media_id Media ID.
	 * @return bool
	 */
	private function is_on_driver_host( string $url, int $media_id ): bool {
		$driver_host = (string) wp_parse_url(
			(string) \WPMediaVerse\Core\Plugin::container()->get( 'storage' )->get_driver_for_location( $media_id )->url( 'x.jpg' ),
			PHP_URL_HOST
		);

		if ( '' !== $driver_host && $driver_host === \WPMediaVerse\Services\StorageService::host_of( $url ) ) {
			return true;
		}

		// A known storage host (an r2.dev URL on a bucket that later got a custom
		// domain, a b-cdn.net zone) is still a working location. Only a host no
		// driver owns (an old staging site) is a leftover.
		return '' !== \WPMediaVerse\Services\StorageService::driver_name_for_url( $url );
	}

	/**
	 * Whether a media may be served directly from its cloud location.
	 *
	 * Gate shared by the thumbnail and full-file resolvers. Only PUBLIC media
	 * with no active access rules may bypass the gated /serve proxy — restricted
	 * media must flow through /serve so the per-request privacy check fires. The
	 * decision is independent of the active storage driver: it depends only on
	 * the media's privacy and (in the callers) where its file actually lives.
	 *
	 * @param int $media_id Media ID.
	 * @return bool True when direct cloud serving is permitted for this media.
	 */
	private function public_cloud_direct_allowed( int $media_id ): bool {
		/**
		 * Escape hatch: return false to force public media back through the
		 * gated /serve proxy instead of emitting a direct cloud URL. Note that
		 * /serve can only stream LOCAL files, so forcing it for cloud-only media
		 * will 404 — intended for sites that keep a local copy and want every
		 * request proxied (e.g. for access logging).
		 *
		 * @since 1.4.0
		 *
		 * @param bool $allowed  Whether direct cloud serving is permitted.
		 * @param int  $media_id Media ID.
		 */
		if ( ! (bool) apply_filters( 'mvs_serve_public_cloud_direct', true, $media_id ) ) {
			return false;
		}

		return $this->privacy->is_open_to_all( $media_id );
	}

	/**
	 * Whether a stored URL is a directly-servable PUBLIC cloud location.
	 *
	 * The media's stored `file_url` / `thumb_<size>` is the source of truth for
	 * where the bytes live. We only emit it to the browser when it is genuinely
	 * publicly readable; otherwise the caller falls through to the /serve proxy
	 * (which streams the local copy). Returns false when the URL is:
	 *   - empty or not absolute http(s) (treated as local),
	 *   - under the local uploads base (the file is local — let /serve stream it),
	 *   - a known NON-public storage API host. R2's S3 API endpoint
	 *     ({account}.r2.cloudflarestorage.com) is never publicly readable; a
	 *     correctly-configured R2 stores the r2.dev / custom-domain URL instead.
	 *     Emitting the raw API host guarantees a broken image, so we decline it
	 *     and serve the local copy via /serve — never switch a media to a remote
	 *     URL that does not actually work.
	 * Scheme-insensitive so an https stored URL still matches an http uploads
	 * base (and vice versa) on dev/staging.
	 *
	 * @param string $url Stored URL.
	 * @return bool True when the URL is an absolute, publicly-servable cloud URL.
	 */
	private function is_cloud_hosted_url( string $url ): bool {
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return false;
		}

		// Known non-public storage API hosts — see docblock. The R2 S3 API
		// endpoint is private by design; without a configured public domain
		// there is no working remote URL, so fall back to the local /serve copy.
		if ( preg_match( '#^https?://[^/]*\.r2\.cloudflarestorage\.com/#i', $url ) ) {
			return false;
		}

		return ! \WPMediaVerse\Services\StorageService::is_local_url( $url );
	}

	/**
	 * Get the configured TTL for signed URLs.
	 *
	 * @return int TTL in seconds.
	 */
	public function get_ttl(): int {
		$ttl = (int) get_option( 'mvs_signed_url_ttl', self::DEFAULT_TTL );
		// At least a minute, at most a week: with no ceiling a large value made
		// a private file's link effectively permanent once it was shared.
		return min( WEEK_IN_SECONDS, max( 60, $ttl ) );
	}

	/**
	 * Get the signing secret key.
	 *
	 * @return string
	 */
	private function get_secret(): string {
		$secret = get_option( 'mvs_signed_url_secret' );

		if ( ! $secret ) {
			$secret = wp_generate_password( 64, true, true );
			update_option( 'mvs_signed_url_secret', $secret, false );
		}

		return $secret;
	}

	/**
	 * Generate HMAC-SHA256 signature for URL parameters.
	 *
	 * @param array $params Parameters to sign.
	 * @return string Hex-encoded signature.
	 */
	private function sign( array $params ): string {
		ksort( $params );
		$payload = http_build_query( $params );
		return hash_hmac( 'sha256', $payload, $this->get_secret() );
	}

	/**
	 * Get the serve endpoint URL.
	 *
	 * @return string
	 */
	private function get_serve_endpoint(): string {
		return rest_url( 'mvs/v1/serve' );
	}

	/**
	 * Record a download event in the stats.
	 *
	 * @param int $media_id Media post ID.
	 * @param int $user_id  User ID.
	 */
	private function record_download( int $media_id, int $user_id ): void {
		// StatsService owns this write. A byte-identical copy of the same insert +
		// downloads counter here would mean a change to how a download is recorded
		// has to be made in two files or the two paths disagree.
		//
		// Resolved lazily at call time, matching how this class already reaches
		// media_repository. StatsService holds no reference back here, so there
		// is no cycle.
		// The container always returns the stats service, so no null guard.
		\WPMediaVerse\Core\Plugin::container()->get( 'stats' )->record_download( $media_id, $user_id );
	}

	/**
	 * Resolve the absolute local path of the WebP sibling for the given
	 * media + size, or '' to fall through to the JPEG/PNG bytes.
	 *
	 * Returns '' when ANY of:
	 *   - the request is a download (downloads preserve the original format)
	 *   - the source is already image/webp
	 *   - the source is not an image (`image/*`)
	 *   - the client's Accept header doesn't advertise image/webp
	 *   - no `original_webp` / `thumb_<size>_webp` meta is present
	 *   - the resolved WebP URL is not under the local uploads tree
	 *     (cloud-only WebP — out of scope for H1; the gated /serve currently
	 *     requires a local file anyway, see Repository::get_filesystem_path)
	 *   - path-traversal containment fails
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id          Media ID.
	 * @param string $size              Size key ('' / 'large' / 'medium' / 'thumbnail').
	 * @param string $current_mime_type The Content-Type the caller would have used
	 *                                  without negotiation.
	 * @param bool   $is_download       True when the request asked for download
	 *                                  semantics — never substitute in that case.
	 * @return string Absolute FS path of a readable WebP file, or '' to fall through.
	 */
	private function local_webp_variant_path( int $media_id, string $size, string $current_mime_type, bool $is_download ): string {
		if ( $is_download || $media_id <= 0 ) {
			return '';
		}
		if ( 'image/webp' === $current_mime_type ) {
			return '';
		}
		if ( 0 !== strpos( $current_mime_type, 'image/' ) ) {
			return '';
		}
		if ( ! $this->client_accepts_webp() ) {
			return '';
		}

		switch ( $size ) {
			case '':
				$meta_key = \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP;
				break;
			case 'large':
			case 'medium':
				$meta_key = 'thumb_' . $size . '_webp';
				break;
			case 'thumbnail':
				$meta_key = 'thumb_thumb_webp';
				break;
			default:
				return '';
		}

		$upload_dir = wp_upload_dir();
		if ( ! is_array( $upload_dir ) || empty( $upload_dir['baseurl'] ) || empty( $upload_dir['basedir'] ) ) {
			return '';
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Prefer the rel-path meta (driver-agnostic, 1.4.0+); fall back to URL
		// parsing for legacy rows the Migrator v14 backfill hasn't reached.
		$rel_path = (string) $repo->get_raw( $media_id, $meta_key . '_path' );
		if ( '' !== $rel_path ) {
			$candidate = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/' . ltrim( $rel_path, '/' );
		} else {
			$webp_url = (string) $repo->get_raw( $media_id, $meta_key );
			if ( '' === $webp_url ) {
				return '';
			}

			// Normalize both sides to a single scheme so HTTPS-vs-HTTP doesn't
			// break the prefix match.
			$base_url      = trailingslashit( set_url_scheme( $upload_dir['baseurl'], 'http' ) );
			$webp_url_http = set_url_scheme( $webp_url, 'http' );
			if ( 0 !== strpos( $webp_url_http, $base_url ) ) {
				// Cloud-stored WebP: out of scope for H1. See method docblock.
				return '';
			}

			$candidate = trailingslashit( $upload_dir['basedir'] ) . substr( $webp_url_http, strlen( $base_url ) );
		}

		$real_path = realpath( $candidate );
		$real_base = realpath( trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse' );
		if ( false === $real_path || false === $real_base ) {
			return '';
		}
		if ( 0 !== strpos( $real_path, $real_base . DIRECTORY_SEPARATOR ) ) {
			return '';
		}
		if ( ! is_readable( $real_path ) ) {
			return '';
		}

		return $real_path;
	}

	/**
	 * Inspect the client's `Accept` header for `image/webp` advertisement.
	 *
	 * Returns true for explicit `image/webp`. Anything else (legacy
	 * `image/jpeg,image/png`, or generic `image/*` / `*\/*` which doesn't
	 * actually guarantee WebP support) returns false so we don't ship WebP
	 * bytes to a client that didn't ask for them.
	 *
	 * @since 1.3.0
	 *
	 * @return bool
	 */
	private function client_accepts_webp(): bool {
		if ( empty( $_SERVER['HTTP_ACCEPT'] ) ) {
			return false;
		}
		$accept = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) );
		return ( false !== strpos( $accept, 'image/webp' ) );
	}

	/**
	 * Inspect the client's `Accept` header for `image/avif` advertisement.
	 *
	 * Same conservative rule as `client_accepts_webp()`: explicit advertisement
	 * only. Modern browsers send `image/avif` in the Accept list when they
	 * have decoder support; we won't ship AVIF to anything else.
	 *
	 * @since 1.3.0
	 *
	 * @return bool
	 */
	private function client_accepts_avif(): bool {
		if ( empty( $_SERVER['HTTP_ACCEPT'] ) ) {
			return false;
		}
		$accept = strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) );
		return ( false !== strpos( $accept, 'image/avif' ) );
	}

	/**
	 * AVIF analogue of `local_webp_variant_path()`. See that method's docblock
	 * for the full contract — this differs only in the Accept-header check,
	 * the source-mime short-circuit (image/avif), and the meta key map.
	 *
	 * @since 1.3.0
	 *
	 * @param int    $media_id          Media ID.
	 * @param string $size              Size key ('' / 'large' / 'medium' / 'thumbnail').
	 * @param string $current_mime_type Content-Type the caller would have used.
	 * @param bool   $is_download       True when the request is a download.
	 * @return string Absolute FS path of a readable AVIF file, or '' to fall through.
	 */
	private function local_avif_variant_path( int $media_id, string $size, string $current_mime_type, bool $is_download ): string {
		if ( $is_download || $media_id <= 0 ) {
			return '';
		}
		if ( 'image/avif' === $current_mime_type ) {
			return '';
		}
		if ( 0 !== strpos( $current_mime_type, 'image/' ) ) {
			return '';
		}
		if ( ! $this->client_accepts_avif() ) {
			return '';
		}

		switch ( $size ) {
			case '':
				$meta_key = \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_AVIF;
				break;
			case 'large':
			case 'medium':
				$meta_key = 'thumb_' . $size . '_avif';
				break;
			case 'thumbnail':
				$meta_key = 'thumb_thumb_avif';
				break;
			default:
				return '';
		}

		$upload_dir = wp_upload_dir();
		if ( ! is_array( $upload_dir ) || empty( $upload_dir['baseurl'] ) || empty( $upload_dir['basedir'] ) ) {
			return '';
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Prefer the rel-path meta (1.4.0+); URL parse is the legacy fallback.
		$rel_path = (string) $repo->get_raw( $media_id, $meta_key . '_path' );
		if ( '' !== $rel_path ) {
			$candidate = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/' . ltrim( $rel_path, '/' );
		} else {
			$avif_url = (string) $repo->get_raw( $media_id, $meta_key );
			if ( '' === $avif_url ) {
				return '';
			}

			$base_url      = trailingslashit( set_url_scheme( $upload_dir['baseurl'], 'http' ) );
			$avif_url_http = set_url_scheme( $avif_url, 'http' );
			if ( 0 !== strpos( $avif_url_http, $base_url ) ) {
				return '';
			}

			$candidate = trailingslashit( $upload_dir['basedir'] ) . substr( $avif_url_http, strlen( $base_url ) );
		}

		$real_path = realpath( $candidate );
		$real_base = realpath( trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse' );
		if ( false === $real_path || false === $real_base ) {
			return '';
		}
		if ( 0 !== strpos( $real_path, $real_base . DIRECTORY_SEPARATOR ) ) {
			return '';
		}
		if ( ! is_readable( $real_path ) ) {
			return '';
		}

		return $real_path;
	}

	/**
	 * Drain output buffers and disable transports that would corrupt a
	 * binary stream's byte count.
	 *
	 * Must run before any header() / echo of file bytes. Fixes
	 * ERR_CONTENT_LENGTH_MISMATCH for HTML5 <video> range requests when the
	 * host has output_buffering or zlib.output_compression enabled, or a
	 * plugin echoes a stray byte during shutdown.
	 */
	private function prepare_binary_stream(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'ini_set' ) ) {
			@ini_set( 'zlib.output_compression', '0' );
			@ini_set( 'output_buffering', '0' );
		}
		// header_remove() doesn't exist below PHP 5.3; we target 7.4+, so safe.
		header_remove( 'Content-Encoding' );
		header_remove( 'Content-Length' );
		ignore_user_abort( true );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Generic.PHP.NoSilencedErrors.Discouraged
		@set_time_limit( 0 );
	}

	/**
	 * Handle HTTP range requests for media streaming.
	 *
	 * Sets the authoritative Content-Length for both branches so callers
	 * never double-emit the header.
	 *
	 * @param string $file_path Full file path.
	 */
	private function handle_range_request( string $file_path ): void {
		// Bust PHP stat cache so filesize is fresh (relevant when the file
		// was just written by the upload pipeline / watermarker).
		clearstatcache( true, $file_path );
		$file_size = filesize( $file_path );

		// Validators, so a browser holding this exact file revalidates with a 304
		// instead of downloading it again. The path is part of the tag because
		// content negotiation can serve a WebP or AVIF sibling for the same URL.
		$mtime = (int) filemtime( $file_path );
		$etag  = '"' . md5( $file_path . '|' . $mtime . '|' . $file_size ) . '"';
		header( 'ETag: ' . $etag );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared verbatim, never output.
		$if_none_match = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? trim( wp_unslash( (string) $_SERVER['HTTP_IF_NONE_MATCH'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed by strtotime, never output.
		$if_modified = isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ? strtotime( wp_unslash( (string) $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) ) : false;
		if ( ! isset( $_SERVER['HTTP_RANGE'] )
			&& ( ( '' !== $if_none_match && in_array( $etag, array_map( 'trim', explode( ',', $if_none_match ) ), true ) )
				|| ( '' === $if_none_match && false !== $if_modified && $if_modified >= $mtime ) ) ) {
			status_header( 304 );
			exit;
		}

		// Every decision is made; when the web server has proven it can, it
		// sends the bytes (Range included) and this worker is freed.
		if ( ServerFileOffload::send( $file_path ) ) {
			exit;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$range = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );

			if ( preg_match( '/bytes=(\d+)-(\d*)/', $range, $matches ) ) {
				$start = (int) $matches[1];
				$end   = ! empty( $matches[2] ) ? (int) $matches[2] : $file_size - 1;

				// Clamp to the file. A client asking for bytes=0-999999999 would
				// otherwise get a Content-Length far larger than the body it receives: the
				// read loop stops at feof, so nothing outside the file is ever
				// served, but the header lies and a strict client hangs waiting
				// for bytes that will not come.
				$end = min( $end, $file_size - 1 );

				if ( $start > $end || $start >= $file_size ) {
					status_header( 416 );
					header( "Content-Range: bytes */{$file_size}" );
					exit;
				}

				$length = $end - $start + 1;

				status_header( 206 );
				header( "Content-Range: bytes {$start}-{$end}/{$file_size}" );
				header( "Content-Length: {$length}" );
				header( 'Accept-Ranges: bytes' );

				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				$fp = fopen( $file_path, 'rb' );
				if ( false === $fp ) {
					status_header( 500 );
					exit;
				}
				fseek( $fp, $start );
				// Stream in 8KB chunks + flush so very large ranges don't
				// blow PHP memory and so bytes hit the socket promptly.
				$remaining  = $length;
				$chunk_size = 8192;
				while ( $remaining > 0 && ! feof( $fp ) ) {
					$read = ( $remaining > $chunk_size ) ? $chunk_size : $remaining;
					// Binary file data — escaping not applicable.
					echo fread( $fp, $read ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.Security.EscapeOutput.OutputNotEscaped
					flush();
					$remaining -= $read;
				}
				fclose( $fp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				exit;
			}
		}

		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . $file_size );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		readfile( $file_path );
		exit;
	}
}
