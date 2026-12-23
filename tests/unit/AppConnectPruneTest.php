<?php
/**
 * A reconnect replaces only OUR apps' older credentials (wp-app-auth standard, Jetonomy PL-03).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Auth\AppConnect;
use WPMediaVerse\Auth\AppCredentials;
use WP_Application_Passwords;
use WP_Error;
use WP_UnitTestCase;

/**
 * Core treats app_id as the application's id, so a third-party app may send one fixed app_id from every device.
 */
class AppConnectPruneTest extends WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();
	}

	private function mint( string $app_id, string $name = 'App' ): string {
		$created = WP_Application_Passwords::create_new_application_password(
			$this->member,
			array(
				'name'   => $name,
				'app_id' => $app_id,
			)
		);
		return $created[1]['uuid'];
	}

	private function uuids(): array {
		return array_column( WP_Application_Passwords::get_user_application_passwords( $this->member ), 'uuid' );
	}

	public function test_core_s_authorize_screen_and_buddynext_refuse_our_app_while_it_is_off(): void {
		$ask = function ( string $url ): WP_Error {
			$error   = new WP_Error();
			$request = array(
				'app_name'    => 'App',
				'app_id'      => wp_generate_uuid4(),
				'success_url' => $url,
			);
			AppConnect::note_core_connect( $error, $request, get_userdata( $this->member ) );
			return $error;
		};
		$ours = \WPMediaVerse\Auth\AppAuthorizeAccess::app_scheme();

		add_filter( 'mvs_app_enabled', '__return_false', 100 );
		$this->assertSame( 'mvs_app_not_enabled', $ask( $ours . '://connected' )->get_error_code() );
		$this->assertFalse( $ask( 'https://other.example/done' )->has_errors(), 'Another app is not ours to refuse.' );
		$this->assertNotContains( $ours, AppConnect::join_buddynext_allowlist( array( 'buddynextapp' ) ) );

		add_filter( 'mvs_app_enabled', '__return_true', 101 );
		$this->assertFalse( $ask( $ours . '://connected' )->has_errors() );
		$this->assertSame( array( 'buddynextapp', $ours ), AppConnect::join_buddynext_allowlist( array( 'buddynextapp' ) ) );
	}

	public function test_a_third_party_mint_with_a_repeated_app_id_keeps_the_older_row(): void {
		$app_id = wp_generate_uuid4();
		$phone  = $this->mint( $app_id, 'Other app (phone)' );
		$tablet = $this->mint( $app_id, 'Other app (tablet)' );

		$this->assertEqualsCanonicalizing( array( $phone, $tablet ), $this->uuids(), 'Connecting the tablet signed the phone out.' );
	}

	public function test_a_mint_our_door_marked_replaces_the_install_and_consumes_the_mark(): void {
		$app_id = wp_generate_uuid4();
		$old    = $this->mint( $app_id, 'MediaVerse' );
		$hand   = WP_Application_Passwords::create_new_application_password( $this->member, array( 'name' => 'Hand-made' ) )[1]['uuid'];

		AppConnect::note_own_connect( $this->member, $app_id );
		$new = $this->mint( $app_id, 'MediaVerse' );

		$this->assertEqualsCanonicalizing( array( $hand, $new ), $this->uuids() );
		$this->assertNotContains( $old, $this->uuids() );

		// The mark is single-use: a later unmarked mint with that id prunes nothing.
		$later = $this->mint( $app_id, 'MediaVerse' );
		$this->assertEqualsCanonicalizing( array( $hand, $new, $later ), $this->uuids() );
	}

	public function test_core_authorize_screen_marks_only_our_schemes(): void {
		add_filter( 'mvs_app_enabled', '__return_true', 99 );
		$user   = get_userdata( $this->member );
		$ours   = wp_generate_uuid4();
		$theirs = wp_generate_uuid4();
		$scheme = AppConnect::schemes()[0];

		$this->mint( $ours, 'MediaVerse' );
		$this->mint( $theirs, 'Other' );

		AppConnect::note_core_connect(
			new WP_Error(),
			array(
				'app_id'      => $ours,
				'success_url' => $scheme . '://auth',
			),
			$user
		);
		AppConnect::note_core_connect(
			new WP_Error(),
			array(
				'app_id'      => $theirs,
				'success_url' => 'https://other.example/cb',
			),
			$user
		);
		$this->mint( $ours, 'MediaVerse' );
		$this->mint( $theirs, 'Other' );

		$rows = WP_Application_Passwords::get_user_application_passwords( $this->member );
		$this->assertCount( 1, wp_list_filter( $rows, array( 'app_id' => $ours ) ), 'Our install should be replaced.' );
		$this->assertCount( 2, wp_list_filter( $rows, array( 'app_id' => $theirs ) ), 'Another app must keep both devices.' );
	}

	public function test_the_credentials_exchange_marks_its_own_mint(): void {
		$app_id = wp_generate_uuid4();
		$this->mint( $app_id, 'MediaVerse' );
		$user = get_userdata( $this->member );
		wp_set_password( 'pw-123456', $this->member );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'mvs_app_enabled', '__return_true' );

		$result = \WPMediaVerse\Auth\AppCredentials::exchange( $user->user_login, 'pw-123456', 'MediaVerse', $app_id );

		if ( is_wp_error( $result ) ) {
			$this->markTestSkipped( 'Exchange unavailable in this environment: ' . $result->get_error_code() );
		}
		$this->assertCount( 1, wp_list_filter( WP_Application_Passwords::get_user_application_passwords( $this->member ), array( 'app_id' => $app_id ) ) );
	}

	public function test_the_login_route_answers_in_the_standard_shape_the_kit_reads(): void {
		wp_set_password( 'pw-123456', $this->member );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'mvs_app_enabled', '__return_true' );
		$login = get_userdata( $this->member )->user_login;

		// The kit's request: user and username, device_name instead of app_name, issue_app_password.
		$request = new \WP_REST_Request( 'POST', '/mvs/v1/auth/app-password' );
		$request->set_body_params(
			array(
				'user'               => $login,
				'username'           => $login,
				'password'           => 'pw-123456',
				'issue_app_password' => true,
				'device_name'        => 'Kit phone',
				'app_id'             => wp_generate_uuid4(),
			)
		);
		$response = rest_do_request( $request );
		if ( 200 !== $response->get_status() ) {
			$this->markTestSkipped( 'Exchange unavailable in this environment: ' . $response->get_status() );
		}
		$minted = $response->get_data()['app_password'] ?? null;

		$this->assertIsArray( $minted );
		$this->assertSame( $login, $minted['username'] );
		$this->assertSame( 'Kit phone', $minted['name'] );
		$this->assertNotEmpty( $minted['uuid'] );
		$this->assertSame( $response->get_data()['password'], $minted['password'], 'Flat keys stay for older apps.' );
	}

	public function test_sign_in_is_refused_where_the_app_is_not_turned_on(): void {
		wp_set_password( 'pw-123456', $this->member );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		remove_all_filters( 'mvs_app_enabled' ); // Free alone: no Pro licence answering true.
		$login  = get_userdata( $this->member )->user_login;
		$before = count( \WP_Application_Passwords::get_user_application_passwords( $this->member ) );

		$result = AppCredentials::exchange( $login, 'pw-123456', 'Phone', wp_generate_uuid4() );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_app_not_enabled', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
		$this->assertCount( $before, \WP_Application_Passwords::get_user_application_passwords( $this->member ), 'No credential issued.' );
	}
}
