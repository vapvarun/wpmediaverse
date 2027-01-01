<?php
/**
 * A rate-limited REST response carries the standard back-off headers
 * (Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining) and keeps the
 * retry_after body field hosts already read.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Response;
use WPMediaVerse\REST\RateLimiter;

class RateLimitHeadersTest extends WP_UnitTestCase {

	/**
	 * Run a 429 through the same path WP_REST_Server::serve_request() uses.
	 */
	private function served( $result ): WP_REST_Response {
		$response = rest_ensure_response( $result );
		if ( is_wp_error( $response ) ) {
			$response = rest_convert_error_to_response( $response );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook under test.
		return apply_filters( 'rest_post_dispatch', $response, rest_get_server(), new \WP_REST_Request( 'GET', '/mvs/v1/media' ) );
	}

	public function test_429_carries_retry_after_and_limit_headers(): void {
		wp_set_current_user( self::factory()->user->create() );

		$this->assertTrue( RateLimiter::check( 'hdr_test', 2, 60 ) );
		$this->assertTrue( RateLimiter::check( 'hdr_test', 2, 60 ) );
		$error = RateLimiter::check( 'hdr_test', 2, 60 );
		$this->assertWPError( $error );

		$response = $this->served( $error );
		$headers  = $response->get_headers();

		$this->assertSame( 429, $response->get_status() );
		$this->assertArrayHasKey( 'Retry-After', $headers );
		$this->assertGreaterThanOrEqual( 1, (int) $headers['Retry-After'] );
		$this->assertLessThanOrEqual( 60, (int) $headers['Retry-After'] );
		$this->assertSame( '2', $headers['X-RateLimit-Limit'] ?? null );
		$this->assertSame( '0', $headers['X-RateLimit-Remaining'] ?? null );

		// The body field BuddyNext reads stays.
		$body = $response->get_data();
		$this->assertSame( (int) $headers['Retry-After'], $body['data']['retry_after'] );
	}

	public function test_app_login_lockout_carries_retry_after(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			\WPMediaVerse\Auth\AppCredentials::record_failure( 'typed:locked-member' );
		}
		$request = new \WP_REST_Request( 'POST', '/mvs/v1/auth/app-password' );
		$request->set_param( 'username', 'locked-member' );
		$request->set_param( 'password', 'wrong' );

		$response = $this->served( rest_do_request( $request ) );
		$headers  = $response->get_headers();

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'mvs_too_many_attempts', $response->get_data()['code'] );
		$this->assertArrayHasKey( 'Retry-After', $headers );
		$this->assertGreaterThan( 14 * MINUTE_IN_SECONDS, (int) $headers['Retry-After'] );
		$this->assertLessThanOrEqual( 15 * MINUTE_IN_SECONDS, (int) $headers['Retry-After'] );
	}

	public function test_other_responses_get_no_rate_limit_headers(): void {
		$ok    = $this->served( new WP_REST_Response( array( 'ok' => true ), 200 ) );
		$other = $this->served( new \WP_Error( 'too_busy', 'x', array( 'status' => 429 ) ) );

		$this->assertArrayNotHasKey( 'Retry-After', $ok->get_headers() );
		$this->assertArrayNotHasKey( 'Retry-After', $other->get_headers() );
	}
}
