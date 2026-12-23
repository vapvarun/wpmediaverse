<?php
/**
 * Cross-origin headers for MediaVerse's REST routes.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\REST;

defined( 'ABSPATH' ) || exit;

/**
 * A browser client on another origin (the app's web build, a headless site) may only send the request
 * headers the preflight allows and read the response headers the site exposes. WordPress core allows
 * neither list for MediaVerse's own headers, so without this a standalone site blocks those clients;
 * with BuddyNext active it only worked because BuddyNext adds the same names.
 */
final class Cors {

	/** Request headers MediaVerse reads: Idempotency, ETag, and the signed /serve route's conditional and range reads. */
	public const ALLOWED = array( Idempotency::HEADER, 'If-None-Match', 'If-Modified-Since', 'Range' );

	/** Response headers a client must read: ETag (sent back as If-None-Match) and the messaging cursors. */
	public const EXPOSED = array( 'ETag', 'X-MVS-Next-Cursor', 'X-MVS-Newer-Cursor' );

	/**
	 * Hook both lists.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_allowed_cors_headers', array( self::class, 'allow_request_headers' ) );
		add_filter( 'rest_exposed_cors_headers', array( self::class, 'expose_response_headers' ) );
	}

	/**
	 * Add MediaVerse's request headers to the preflight's Access-Control-Allow-Headers.
	 *
	 * @param mixed $headers Allowed request headers.
	 * @return array<int, string>
	 */
	public static function allow_request_headers( $headers ): array {
		return self::add( $headers, self::ALLOWED );
	}

	/**
	 * Add MediaVerse's response headers to Access-Control-Expose-Headers.
	 *
	 * @param mixed $headers Exposed response headers.
	 * @return array<int, string>
	 */
	public static function expose_response_headers( $headers ): array {
		return self::add( $headers, self::EXPOSED );
	}

	/**
	 * Append names not already present (case-insensitive), so BuddyNext's copy of the same names is not doubled.
	 *
	 * @param mixed              $headers Current list.
	 * @param array<int, string> $names   Names to add.
	 * @return array<int, string>
	 */
	private static function add( $headers, array $names ): array {
		$headers = is_array( $headers ) ? $headers : array();
		$have    = array_map( 'strtolower', $headers );
		foreach ( $names as $name ) {
			if ( ! in_array( strtolower( $name ), $have, true ) ) {
				$headers[] = $name;
				$have[]    = strtolower( $name );
			}
		}
		return $headers;
	}
}
