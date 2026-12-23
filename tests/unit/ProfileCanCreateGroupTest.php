<?php
/**
 * GET /me/profile says whether the member may start a group, from the same check the website uses.
 *
 * A membership plan (or any mvs_can_create_group filter) can refuse groups per member; the app reads
 * can_create_group to hide New group instead of showing a button that always fails.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;

class ProfileCanCreateGroupTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create() );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, registers the routes.
	}

	private function profile(): array {
		$res = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/me/profile' ) );
		$this->assertSame( 200, $res->get_status() );
		return $res->get_data();
	}

	public function test_the_field_follows_the_website_check(): void {
		$this->assertArrayHasKey( 'can_create_group', $this->profile() );
		$this->assertSame(
			\WPMediaVerse\Messaging\MessagingController::can_create_group( get_current_user_id() ),
			$this->profile()['can_create_group']
		);
	}

	public function test_a_filter_that_refuses_the_member_turns_it_off(): void {
		add_filter( 'mvs_can_create_group', '__return_false' );
		$this->assertFalse( $this->profile()['can_create_group'] );
		remove_filter( 'mvs_can_create_group', '__return_false' );
	}
}
