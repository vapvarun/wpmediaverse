<?php
/**
 * REST API rate limiter.
 *
 * Uses transients for per-user/IP rate limiting on write endpoints.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\REST;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * REST API rate limiter using transients.
 */
class RateLimiter {

	/**
	 * Default requests per window.
	 */
	const DEFAULT_LIMIT = 60;

	/**
	 * Default window in seconds.
	 */
	const DEFAULT_WINDOW = 60;

	/**
	 * wp_cache group for rate-limit counters.
	 *
	 * @since 2.6.0
	 */
	const CACHE_GROUP = 'mvs_rate_limit';

	/**
	 * Check if the current request is rate limited.
	 *
	 * Every write endpoint calls this, keyed per user/IP — the highest
	 * cardinality read/write path in the plugin. On a site with an external
	 * object cache (Redis/Memcached) this reads/writes `wp_cache_*` only, so
	 * a busy site never touches `wp_options`. Sites without one keep the
	 * original transient behaviour unchanged.
	 *
	 * @param string $action  Action identifier (e.g. 'media_create').
	 * @param int    $limit   Max requests per window.
	 * @param int    $window  Window in seconds.
	 * @param bool   $by_ip   Count by client address even when someone is signed in. For doors where the caller
	 *                        is not yet who they claim (sign-in), so a stray session cookie cannot pick the bucket.
	 * @return true|WP_Error True if allowed, WP_Error if rate limited.
	 */
	public static function check( string $action, int $limit = self::DEFAULT_LIMIT, int $window = self::DEFAULT_WINDOW, bool $by_ip = false ) {
		$key        = self::get_key( $action, $by_ip );
		$use_object_cache = wp_using_ext_object_cache();

		$data = $use_object_cache ? wp_cache_get( $key, self::CACHE_GROUP ) : get_transient( $key );

		if ( false === $data ) {
			$data = array(
				'count' => 0,
				'start' => time(),
			);
		}

		// Reset if window expired.
		if ( ( time() - $data['start'] ) >= $window ) {
			$data = array(
				'count' => 0,
				'start' => time(),
			);
		}

		++$data['count'];

		if ( $data['count'] > $limit ) {
			$retry_after = $window - ( time() - $data['start'] );
			return new WP_Error(
				'mvs_rate_limited',
				__( 'Too many requests. Please try again later.', 'wpmediaverse' ),
				array(
					'status'      => 429,
					'retry_after' => max( 1, $retry_after ),
					'limit'       => $limit,
				)
			);
		}

		if ( $use_object_cache ) {
			wp_cache_set( $key, $data, self::CACHE_GROUP, $window );
		} else {
			set_transient( $key, $data, $window );
		}

		return true;
	}

	/**
	 * Hook the 429 header filter.
	 *
	 * @since 2.8.0
	 */
	public static function register(): void {
		add_filter( 'rest_post_dispatch', array( self::class, 'add_limit_headers' ), 10, 1 );
	}

	/**
	 * Add Retry-After and X-RateLimit-* headers to a rate-limited response.
	 *
	 * One seam at dispatch so every caller of check() (Free and Pro, ~50 sites)
	 * gets the standard headers a client can back off on. The retry_after body
	 * field stays: hosts read it from the WP_Error data. The app login lockout (mvs_too_many_attempts) gets the same
	 * Retry-After.
	 *
	 * @since 2.8.0
	 *
	 * @param mixed $result Response about to be served.
	 * @return mixed
	 */
	public static function add_limit_headers( $result ) {
		if ( ! $result instanceof \WP_REST_Response || 429 !== $result->get_status() ) {
			return $result;
		}
		$body = $result->get_data();
		if ( ! is_array( $body ) || ! in_array( $body['code'] ?? '', array( 'mvs_rate_limited', 'mvs_too_many_attempts' ), true ) ) {
			return $result;
		}
		$data = (array) ( $body['data'] ?? array() );
		$result->header( 'Retry-After', (string) max( 1, (int) ( $data['retry_after'] ?? self::DEFAULT_WINDOW ) ) );
		$result->header( 'X-RateLimit-Remaining', '0' );
		if ( isset( $data['limit'] ) ) {
			$result->header( 'X-RateLimit-Limit', (string) (int) $data['limit'] );
		}
		return $result;
	}

	/**
	 * Build a transient key from action + user/IP.
	 *
	 * @param string $action Action identifier.
	 * @param bool   $by_ip  Key on the client address even for a signed-in caller.
	 * @return string
	 */
	private static function get_key( string $action, bool $by_ip = false ): string {
		$user_id = $by_ip ? 0 : get_current_user_id();
		if ( $user_id ) {
			$identifier = 'u' . $user_id;
		} else {
			$identifier = 'ip' . md5( self::get_client_ip() );
		}
		return 'mvs_rl_' . $action . '_' . $identifier;
	}

	/**
	 * Get the client IP address.
	 *
	 * @return string
	 */
	public static function get_client_ip(): string {
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		return '127.0.0.1';
	}
}
