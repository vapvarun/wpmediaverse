<?php
/**
 * The password login door honours the second factor, the app switch and core's login normalisation.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WP_Application_Passwords;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

class AppPasswordHardeningTest extends WP_UnitTestCase {

	private const PASSWORD = 'right-password-123!';

	private int $user_id = 0;

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'mvs_app_enabled', '__return_true' );
		do_action( 'rest_api_init' );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 2, 250 );
		$this->user_id          = (int) self::factory()->user->create(
			array(
				'user_login' => 'member',
				'user_email' => 'member@example.org',
				'user_pass'  => self::PASSWORD,
			)
		);
	}

	private function sign_in( string $who, string $password = self::PASSWORD ): WP_REST_Response {
		$req = new WP_REST_Request( 'POST', '/mvs/v1/auth/app-password' );
		$req->set_header( 'content-type', 'application/json' );
		$req->set_body( (string) wp_json_encode( array( 'username' => $who, 'password' => $password ) ) );
		return rest_do_request( $req );
	}

	private function rows( ?int $id = null ): int {
		return count( WP_Application_Passwords::get_user_application_passwords( $id ?? $this->user_id ) );
	}

	public function test_a_member_with_a_second_factor_is_sent_to_the_website(): void {
		$uses_2fa = fn( $needs, $user ) => $needs || $this->user_id === (int) $user->ID;
		add_filter( 'mvs_app_password_requires_interactive', $uses_2fa, 10, 2 );
		$response = $this->sign_in( 'member' );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'mvs_second_factor', $response->as_error()->get_error_code() );
		$this->assertSame( 0, $this->rows(), 'The password alone mints nothing for a two-factor member.' );
	}

	public function test_app_switched_off_closes_the_password_door_too(): void {
		remove_filter( 'mvs_app_enabled', '__return_true' ); // Free alone, or Pro with a lapsed licence.
		$response = $this->sign_in( 'member' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 0, $this->rows() );
		$this->assertFalse( \WPMediaVerse\Auth\AppCredentials::is_enabled(), 'What /app/config advertises as password_login matches the route.' );

		add_filter( 'mvs_app_enabled', '__return_true' );
		$this->assertTrue( \WPMediaVerse\Auth\AppCredentials::is_enabled() );
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status() );
	}

	public function test_spellings_core_would_rewrite_never_reach_the_account(): void {
		$variants = array( 'member@example.org&amp;', 'member@example.org&nbsp;', 'member@example.org&#160;', ' member ', 'member&#039;', 'member%4&a;1@example.org', 'member%4%4&a;11' );
		foreach ( $variants as $variant ) {
			$response = $this->sign_in( $variant );
			$this->assertSame( 401, $response->get_status(), $variant );
			$this->assertSame( 'mvs_login_failed', $response->as_error()->get_error_code(), $variant );
		}
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 200, $this->sign_in( 'member@example.org' )->get_status(), 'The real spellings still sign in.' );
	}

	public function test_an_over_long_login_is_refused_before_any_lookup(): void {
		$response = $this->sign_in( str_repeat( 'a', 101 ) );

		$this->assertSame( 400, $response->get_status(), 'The route schema caps the login at 100 characters.' );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_administrators_and_editors_are_sent_to_the_website(): void {
		foreach ( array( 'administrator', 'editor' ) as $role ) {
			$id = self::factory()->user->create( array( 'role' => $role, 'user_login' => 'staff-' . $role, 'user_pass' => self::PASSWORD ) );
			$this->assertSame( 409, $this->sign_in( 'staff-' . $role )->get_status(), $role );
			$this->assertSame( 0, $this->rows( $id ), $role );
		}
	}

	public function test_the_bridge_owner_decides_who_may_mint(): void {
		if ( class_exists( '\\BuddyNext\\Auth\\TwoFactorService' ) ) {
			$this->markTestSkipped( 'The BuddyNext stub is already loaded in this process.' );
		}
		$as = fn( string $owner ) => fn( $info ) => array_merge( $info, array( 'owner' => $owner ) );

		add_filter( 'mvs_app_connect_bridge', $as( 'some-login-plugin' ) );
		$this->assertSame( 409, $this->sign_in( 'member' )->get_status(), 'Another plugin owns sign-in.' );
		remove_all_filters( 'mvs_app_connect_bridge' );

		add_filter( 'mvs_app_connect_bridge', $as( 'buddynext' ) );
		$this->assertSame( 409, $this->sign_in( 'member' )->get_status(), 'BuddyNext owns it but its two-factor service cannot be asked.' );
		remove_all_filters( 'mvs_app_connect_bridge' );

		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status(), 'MediaVerse owns sign-in: a plain member mints.' );
	}

	public function test_five_wrong_tries_as_the_typed_login_lock_it(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( 100 + $i );
			$this->assertSame( 401, $this->sign_in( 'member', 'guess-' . $i )->get_status() );
		}
		$_SERVER['REMOTE_ADDR'] = '203.0.113.251';

		$this->assertSame( 429, $this->sign_in( 'member' )->get_status() );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 401, $this->sign_in( 'ghost', 'guess' )->get_status(), 'An unknown login is not locked by it.' );
	}

	public function test_empty_fields_get_the_wrong_password_answer_even_with_a_session_cookie(): void {
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->user_id, time() + HOUR_IN_SECONDS, 'logged_in' );
		foreach ( array( array( '', '' ), array( '', self::PASSWORD ), array( 'member', '   ' ), array( 'member', '' ) ) as $i => $pair ) {
			$response = $this->sign_in( $pair[0], $pair[1] );
			$this->assertSame( 401, $response->get_status(), "case {$i}" );
			$this->assertSame( 'mvs_login_failed', $response->as_error()->get_error_code(), "case {$i}" );
		}
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_the_address_ceiling_does_not_follow_the_signed_in_user(): void {
		// Signed-in callers used to get their own bucket per user, so cycling accounts from one address never met the
		// ceiling. It is per address, 20 an hour.
		$other = self::factory()->user->create();
		$last  = 0;
		for ( $i = 0; $i < 21; $i++ ) {
			wp_set_current_user( 0 === $i % 2 ? $other : $this->user_id );
			$last = $this->sign_in( 'member' )->get_status();
		}

		$this->assertSame( 429, $last );
	}

	public function test_a_minted_credential_is_never_cached(): void {
		$response = $this->sign_in( 'member' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] ?? '' );
	}

	public function test_buddynext_two_factor_is_honoured_when_the_plugin_owns_sign_in(): void {
		require_once dirname( __DIR__ ) . '/fixtures/buddynext-two-factor.php';
		\BuddyNext\Auth\TwoFactorService::$enabled = array( $this->user_id );

		$response = $this->sign_in( 'member' ); // MediaVerse is the bridge owner here (no BuddyNext app service).
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'mvs_second_factor', $response->as_error()->get_error_code() );
		$this->assertSame( 0, $this->rows() );

		\BuddyNext\Auth\TwoFactorService::$enabled = array();
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status(), 'A member without BuddyNext two-factor still mints.' );
	}
}
