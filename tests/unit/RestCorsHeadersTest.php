<?php
/**
 * A browser client on another origin can send and read every header MediaVerse uses (card 10625705815).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\REST\Cors;

/**
 * Before 2.8.2 a standalone MediaVerse site never allowed Idempotency-Key or If-None-Match in a preflight,
 * so the browser refused those requests; it only worked with BuddyNext active, which adds the same names.
 */
class RestCorsHeadersTest extends WP_UnitTestCase {

	/** Core's own lists, as rest_send_cors_headers() passes them. */
	private const CORE_ALLOWED = array( 'Authorization', 'X-WP-Nonce', 'Content-Disposition', 'Content-MD5', 'Content-Type' );
	private const CORE_EXPOSED = array( 'X-WP-Total', 'X-WP-TotalPages', 'Link' );

	public function test_the_plugin_boot_registers_both_filters(): void {
		$this->assertNotFalse( has_filter( 'rest_allowed_cors_headers', array( Cors::class, 'allow_request_headers' ) ) );
		$this->assertNotFalse( has_filter( 'rest_exposed_cors_headers', array( Cors::class, 'expose_response_headers' ) ) );
	}

	public function test_a_standalone_site_allows_and_exposes_every_mediaverse_header(): void {
		// Standalone: nothing but MediaVerse on these filters (no BuddyNext copy to lean on).
		remove_all_filters( 'rest_allowed_cors_headers' );
		remove_all_filters( 'rest_exposed_cors_headers' );
		Cors::register();

		$allowed = array_map( 'strtolower', apply_filters( 'rest_allowed_cors_headers', self::CORE_ALLOWED, null ) );
		foreach ( array( 'idempotency-key', 'if-none-match', 'if-modified-since', 'range', 'authorization' ) as $name ) {
			$this->assertContains( $name, $allowed );
		}
		$exposed = array_map( 'strtolower', apply_filters( 'rest_exposed_cors_headers', self::CORE_EXPOSED, null ) );
		foreach ( array( 'etag', 'x-mvs-next-cursor', 'x-mvs-newer-cursor', 'x-wp-total' ) as $name ) {
			$this->assertContains( $name, $exposed );
		}
	}

	public function test_a_name_another_plugin_already_added_is_not_doubled(): void {
		$out = Cors::allow_request_headers( array( 'Content-Type', 'idempotency-key', 'If-None-Match' ) );
		$this->assertSame( 1, count( array_keys( array_map( 'strtolower', $out ), 'idempotency-key', true ) ) );
		$this->assertSame( 1, count( array_keys( array_map( 'strtolower', $out ), 'if-none-match', true ) ) );
		$this->assertSame( Cors::ALLOWED, Cors::allow_request_headers( 'not an array' ) );
	}
}
