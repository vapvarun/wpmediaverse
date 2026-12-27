<?php
/**
 * An expired link to members-only media still shows for a signed-in member (a page left open
 * for hours, a cached page, a link passed on), checked as that member; a guest or someone who
 * may not see the item is still refused. Before 2.8.2 every expired non-public link was refused.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\SignedUrlService;

class ExpiredLinkViewerTest extends \WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// refuse() exits after status_header(): stop there and report the status instead.
		add_filter(
			'status_header',
			static function ( $header, $code ) {
				throw new \RuntimeException( (string) $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- test sentinel.
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		parent::tear_down();
	}

	/** Status serve() answers an hour-expired link with, for whoever holds the given login cookie. */
	private function serve_expired( int $media_id, int $cookie_user ): string {
		$signed = Plugin::container()->get( 'signed_urls' );
		$params = array(
			SignedUrlService::PARAM_MEDIA_ID => $media_id,
			SignedUrlService::PARAM_USER     => 0,
			SignedUrlService::PARAM_EXPIRES  => time() - HOUR_IN_SECONDS,
		);
		$sign   = new \ReflectionMethod( $signed, 'sign' );
		$params[ SignedUrlService::PARAM_SIGNATURE ] = $sign->invoke( $signed, $params );

		if ( $cookie_user ) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $cookie_user, time() + HOUR_IN_SECONDS, 'logged_in' );
		}
		wp_set_current_user( 0 ); // As a REST <img> fetch: cookie present, no nonce.
		try {
			$signed->serve( $params );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'served';
	}

	/** Status serve() answers a guest with, for an unexpired link signed for the owner. */
	private function serve_as_guest( int $media_id, int $signed_for, int $expires ): string {
		$signed = Plugin::container()->get( 'signed_urls' );
		$params = array(
			SignedUrlService::PARAM_MEDIA_ID => $media_id,
			SignedUrlService::PARAM_USER     => $signed_for,
			SignedUrlService::PARAM_EXPIRES  => $expires,
		);
		$params[ SignedUrlService::PARAM_SIGNATURE ] = ( new \ReflectionMethod( $signed, 'sign' ) )->invoke( $signed, $params );
		wp_set_current_user( 0 );
		try {
			$signed->serve( $params );
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return 'served';
	}

	private function expiry( int $media_id, int $ttl = HOUR_IN_SECONDS ): int {
		$signed = Plugin::container()->get( 'signed_urls' );
		return (int) ( new \ReflectionMethod( $signed, 'resolve_expiry' ) )->invoke( $signed, $media_id, $ttl );
	}

	public function test_a_link_made_while_public_is_no_pass_once_private(): void {
		$repo  = Plugin::container()->get( 'media_repository' );
		$id    = $this->item( 'public' );
		$owner = (int) $repo->get( $id, 'post_author' );
		$exp   = $this->expiry( $id );
		$this->assertGreaterThan( time() + MONTH_IN_SECONDS, $exp, 'A public link is long lived.' );

		$repo->set( $id, 'privacy', 'private' );
		$this->assertSame( '403', $this->serve_as_guest( $id, $owner, $exp ), 'The saved link still opened the private photo.' );
		// The same link in its last days is still a link made while public.
		$this->assertSame( '403', $this->serve_as_guest( $id, $owner, $exp - 12 * MONTH_IN_SECONDS ) );
	}

	public function test_a_short_link_still_works_without_a_session(): void {
		// The mobile apps load images with no cookie: the link alone names the viewer.
		$id    = $this->item( 'private' );
		$owner = (int) Plugin::container()->get( 'media_repository' )->get( $id, 'post_author' );
		$this->assertNotSame( '403', $this->serve_as_guest( $id, $owner, $this->expiry( $id ) ) );
	}

	public function test_an_owner_keeps_their_public_item_while_it_is_held(): void {
		$repo  = Plugin::container()->get( 'media_repository' );
		$id    = $this->item( 'public' );
		$repo->set( $id, 'moderation_status', 'pending' );
		$owner = (int) $repo->get( $id, 'post_author' );
		$exp   = $this->expiry( $id );
		$this->assertLessThanOrEqual( time() + HOUR_IN_SECONDS + 1, $exp, 'An item visitors may not open must not get a year-long link.' );
		$this->assertNotSame( '403', $this->serve_as_guest( $id, $owner, $exp ) );
	}

	private function item( string $privacy ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Expired link',
				'post_author'       => self::factory()->user->create(),
				'status'            => 'publish',
				'privacy'           => $privacy,
				'moderation_status' => 'approved',
				'media_type'        => 'image',
				'file_type'         => 'image/jpeg',
				'file_path'         => '2026/12/expired-link-missing.jpg',
			)
		);
	}

	public function test_a_member_still_gets_past_the_access_check(): void {
		// Past the access check the missing test file answers 404; a refusal would be 403.
		$this->assertNotSame( '403', $this->serve_expired( $this->item( 'members' ), self::factory()->user->create() ) );
	}

	public function test_a_guest_and_a_stranger_are_still_refused(): void {
		$this->assertSame( '403', $this->serve_expired( $this->item( 'members' ), 0 ), 'A guest got an expired members-only link.' );
		$this->assertSame( '403', $this->serve_expired( $this->item( 'private' ), self::factory()->user->create() ), 'Someone else got a private item.' );
	}
}
