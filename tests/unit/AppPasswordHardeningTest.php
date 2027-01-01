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

	public function tear_down() {
		unset( $GLOBALS['simba_two_factor_authentication'], $_COOKIE[ AUTH_COOKIE ] );
		foreach ( array( '\\BuddyNext\\Auth\\TwoFactorService' => array( 'enabled', 'required' ), '\\WordfenceLS\\Controller_Users' => array( 'active', 'required' ), '\\WP2FA\\Admin\\Helpers\\User_Helper' => array( 'enforced' ), 'ITSEC_Two_Factor' => array( 'required' ) ) as $class => $props ) {
			if ( class_exists( $class ) ) {
				foreach ( $props as $prop ) {
					if ( property_exists( $class, $prop ) ) {
						$class::$$prop = array();
					}
				}
			}
		}
		if ( class_exists( 'ITSEC_Two_Factor' ) && property_exists( 'ITSEC_Two_Factor', 'broken' ) ) {
			\ITSEC_Two_Factor::$broken = false;
		}
		parent::tear_down();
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
		$variants = array( 'member@example.org&amp;', 'member@example.org&nbsp;', 'member@example.org&#160;', 'member&#039;', 'member%4&a;1@example.org', 'member%4%4&a;11' );
		foreach ( $variants as $variant ) {
			$response = $this->sign_in( $variant );
			$this->assertSame( 401, $response->get_status(), $variant );
			$this->assertSame( 'mvs_login_failed', $response->as_error()->get_error_code(), $variant );
		}
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 200, $this->sign_in( 'member@example.org' )->get_status(), 'The real spellings still sign in.' );
	}

	public function test_a_padded_login_is_trimmed_and_tried_as_the_trimmed_login(): void {
		$this->assertSame( 200, $this->sign_in( ' member ' )->get_status() );
		$this->assertSame( 1, $this->rows() );
	}

	public function test_an_over_long_login_is_refused_before_any_lookup(): void {
		$response = $this->sign_in( str_repeat( 'a', 101 ) );

		$this->assertSame( 401, $response->get_status(), 'The callback answers like a wrong password, not a schema 400.' );
		$this->assertSame( 'mvs_login_failed', $response->as_error()->get_error_code() );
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

	public function test_correct_sign_ins_never_count_against_an_address(): void {
		// Members on shared Wi-Fi: 25 right passwords from one address all succeed.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.200';
		$failed                 = 0;
		for ( $i = 0; $i < 25; $i++ ) {
			$failed += 200 === $this->sign_in( 'member' )->get_status() ? 0 : 1;
		}

		$this->assertSame( 0, $failed );
	}

	public function test_thirty_wrong_tries_from_one_address_lock_it_on_the_thirty_first(): void {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.201';
		$statuses               = array();
		for ( $i = 0; $i < 31; $i++ ) {
			$statuses[] = $this->sign_in( 'nobody' . $i, 'wrong' )->get_status();
		}

		$this->assertSame( 429, $statuses[30] );
		$this->assertCount( 30, array_keys( $statuses, 401, true ) );
		$this->assertSame( 429, $this->sign_in( 'member' )->get_status(), 'A locked address refuses even the right password.' );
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

	/**
	 * Each plugin's own answer, from the stand-ins in tests/fixtures/two-factor-plugins.php.
	 *
	 * @return array<string,array{0:string}>
	 */
	public function second_factor_plugins(): array {
		return array(
			'Wordfence role requirement' => array( 'wordfence' ),
			'WP 2FA enforced'            => array( 'wp2fa' ),
			'Solid Security required'    => array( 'solid' ),
			'All-In-One Security'        => array( 'simba' ),
			'BuddyNext required by role' => array( 'buddynext' ),
			'a plugin that throws'       => array( 'throws' ),
		);
	}

	/**
	 * @dataProvider second_factor_plugins
	 */
	public function test_each_known_two_factor_plugin_sends_the_member_to_the_website( string $plugin ): void {
		require_once dirname( __DIR__ ) . '/fixtures/two-factor-plugins.php';
		require_once dirname( __DIR__ ) . '/fixtures/buddynext-two-factor.php';

		// Nothing wanted: the member signs in, so the plugins below are what changed the answer.
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status() );
		foreach ( WP_Application_Passwords::get_user_application_passwords( $this->user_id ) as $row ) {
			WP_Application_Passwords::delete_application_password( $this->user_id, $row['uuid'] );
		}

		switch ( $plugin ) {
			case 'wordfence':
				\WordfenceLS\Controller_Users::$required = array( $this->user_id );
				break;
			case 'wp2fa':
				\WP2FA\Admin\Helpers\User_Helper::$enforced = array( $this->user_id );
				break;
			case 'solid':
				\ITSEC_Two_Factor::$required = array( $this->user_id );
				break;
			case 'simba':
				$GLOBALS['simba_two_factor_authentication']           = new \Test_Simba_TFA();
				$GLOBALS['simba_two_factor_authentication']->required = array( $this->user_id );
				break;
			case 'buddynext':
				\BuddyNext\Auth\TwoFactorService::$required = array( $this->user_id );
				break;
			case 'throws':
				\ITSEC_Two_Factor::$broken = true;
				break;
		}

		$response = $this->sign_in( 'member' );
		$this->assertSame( 409, $response->get_status(), $plugin );
		$this->assertSame( 'mvs_second_factor', $response->as_error()->get_error_code() );
		$this->assertSame( 0, $this->rows() );
	}

	public function test_a_login_cookie_never_stands_in_for_the_password(): void {
		// Core hooks the cookie check inside wp_signon(); put it where wp-login.php has it, then try "0"/"0", which
		// core's empty() takes to mean "use the cookie".
		add_filter( 'authenticate', 'wp_authenticate_cookie', 30, 3 );
		$_COOKIE[ AUTH_COOKIE ] = wp_generate_auth_cookie( $this->user_id, time() + HOUR_IN_SECONDS, 'auth' );

		foreach ( array( array( '0', '0' ), array( '0', self::PASSWORD ), array( 'member', '0' ) ) as $i => $pair ) {
			$this->assertSame( 401, $this->sign_in( $pair[0], $pair[1] )->get_status(), "case {$i}" );
		}
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 30, has_filter( 'authenticate', 'wp_authenticate_cookie' ), 'The cookie check is back after sign-in.' );

		$this->assertSame( 200, $this->sign_in( 'member' )->get_status() );
		$this->assertSame( 30, has_filter( 'authenticate', 'wp_authenticate_cookie' ) );
		remove_filter( 'authenticate', 'wp_authenticate_cookie', 30 );
	}

	public function test_a_success_mid_run_keeps_the_address_count_and_clears_the_login(): void {
		$_SERVER['REMOTE_ADDR'] = '198.51.100.202';
		for ( $i = 0; $i < 29; $i++ ) {
			$this->sign_in( 'nobody' . $i, 'wrong' );
		}
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status(), 'The 30th try is allowed and right.' );
		$this->assertSame( 401, $this->sign_in( 'nobody-last', 'wrong' )->get_status(), 'The 31st counts...' );

		// ...so the address is now locked: a success did not reset it.
		$this->assertSame( 429, $this->sign_in( 'member' )->get_status() );
	}

	public function test_a_success_clears_the_typed_login_only(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . ( 210 + $i );
			$this->sign_in( 'member', 'wrong-' . $i );
		}
		$_SERVER['REMOTE_ADDR'] = '198.51.100.220';
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status() );

		// The login's three failures are gone: five more wrong tries are needed to lock it again.
		for ( $i = 0; $i < 4; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . ( 230 + $i );
			$this->assertSame( 401, $this->sign_in( 'member', 'wrong-' . $i )->get_status() );
		}
		$_SERVER['REMOTE_ADDR'] = '198.51.100.240';
		$this->assertSame( 200, $this->sign_in( 'member' )->get_status() );
	}

	public function test_the_client_address_follows_a_trusted_proxy_only_when_the_site_opts_in(): void {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 198.51.100.7';

		$this->assertSame( '10.0.0.1', \WPMediaVerse\REST\RateLimiter::get_client_ip(), 'The header is ignored by default.' );

		add_filter( 'mvs_trust_proxy_headers', '__return_true' );
		$this->assertSame( '198.51.100.7', \WPMediaVerse\REST\RateLimiter::get_client_ip(), 'One trusted hop: the entry the proxy appended.' );

		add_filter( 'mvs_trusted_proxy_hops', static fn() => 2 );
		$this->assertSame( '203.0.113.9', \WPMediaVerse\REST\RateLimiter::get_client_ip() );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip, also-not';
		$this->assertSame( '10.0.0.1', \WPMediaVerse\REST\RateLimiter::get_client_ip(), 'An invalid entry falls back to the connection address.' );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	public function test_the_app_config_says_whether_the_password_form_will_be_answered(): void {
		update_option( 'mvs_app_password_login', 0 );
		$this->assertFalse( \WPMediaVerse\Auth\AppConnect::auth_block()['password'] );

		update_option( 'mvs_app_password_login', 1 );
		$this->assertTrue( \WPMediaVerse\Auth\AppConnect::auth_block()['password'] );

		remove_filter( 'mvs_app_enabled', '__return_true' );
		$this->assertFalse( \WPMediaVerse\Auth\AppConnect::auth_block()['password'], 'The app switch closes it too.' );
		add_filter( 'mvs_app_enabled', '__return_true' );

		add_filter( 'wp_is_application_passwords_available', '__return_false', 99 );
		$this->assertFalse( \WPMediaVerse\Auth\AppConnect::auth_block()['password'], 'No secure connection, no password form.' );
	}

	/**
	 * A two-factor plugin whose class is here but whose method is not: asked in vain, so the member goes to the website.
	 *
	 * @dataProvider incomplete_two_factor_plugins
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_two_factor_plugin_we_cannot_ask_counts_as_yes( string $stub ): void {
		require_once dirname( __DIR__ ) . '/fixtures/two-factor-incomplete-' . $stub . '.php';

		$response = $this->sign_in( 'member' );
		$this->assertSame( 409, $response->get_status(), $stub );
		$this->assertSame( 0, $this->rows() );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function incomplete_two_factor_plugins(): array {
		return array(
			'Two Factor without its question'   => array( 'two-factor' ),
			'WP 2FA without its question'       => array( 'wp2fa' ),
			'Wordfence without requires_2fa'    => array( 'wordfence' ),
			'BuddyNext without is_required_for' => array( 'buddynext' ),
		);
	}
}
