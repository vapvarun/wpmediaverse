<?php
/**
 * The deletion wait is a pause of its own: a moderator's suspension is never set or lifted by it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Auth\AppCredentials;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\REST\RestGuards;
use WPMediaVerse\Services\MemberSuspension;

/**
 * The deletion wait is a pause of its own: a moderator's suspension is never set or lifted by it.
 */
class DeletionCancelSuspensionTest extends WP_UnitTestCase {

	private function member(): int {
		return self::factory()->user->create(
			array(
				'role'      => 'subscriber',
				'user_pass' => 'pw-12345',
			)
		);
	}

	public function test_cancel_keeps_a_moderator_suspension(): void {
		$user = $this->member();
		update_user_meta( $user, 'mvs_suspended', 1 ); // Moderator's suspension.

		$service = Plugin::container()->get( 'account_deletion' );
		$this->assertIsArray( $service->request( $user, 'pw-12345' ) );
		$service->cancel( $user );

		$this->assertSame( '1', (string) get_user_meta( $user, 'mvs_suspended', true ) );
	}

	public function test_the_request_pauses_and_cancel_unpauses_without_touching_suspension(): void {
		$user    = $this->member();
		$service = Plugin::container()->get( 'account_deletion' );
		$this->assertIsArray( $service->request( $user, 'pw-12345' ) );
		$this->assertSame( '', (string) get_user_meta( $user, 'mvs_suspended', true ), 'The wait is a pause, not a moderator suspension.' );
		$this->assertTrue( \WPMediaVerse\Services\AccountDeletionService::is_paused( $user ) );

		$service->cancel( $user );
		$this->assertFalse( \WPMediaVerse\Services\AccountDeletionService::is_paused( $user ) );
	}

	public function test_a_repeated_request_keeps_the_date_and_cancel_still_lifts_the_suspension(): void {
		$user    = $this->member();
		$service = Plugin::container()->get( 'account_deletion' );
		$first   = $service->request( $user, 'pw-12345' );
		$second  = $service->request( $user, 'pw-12345' );

		$this->assertSame( $first['scheduled_for'], $second['scheduled_for'], 'A second request does not push the date back.' );

		$service->cancel( $user );
		$this->assertFalse( \WPMediaVerse\Services\AccountDeletionService::is_paused( $user ), 'Cancelling after a double request still unpauses.' );
	}

	/**
	 * The app promises "log in before then to cancel": the member signs in, sees the date, cancels.
	 */
	public function test_a_member_waiting_for_deletion_signs_in_to_cancel_it(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'mvs_app_enabled', '__return_true' );
		$user    = $this->member();
		$login   = get_userdata( $user )->user_login;
		$service = Plugin::container()->get( 'account_deletion' );
		$service->request( $user, 'pw-12345' );

		$sign_in = static function () use ( $login ) {
			RestGuards::flush_cache();
			return AppCredentials::exchange( $login, 'pw-12345', 'MediaVerse', wp_generate_uuid4() );
		};
		$this->assertIsArray( $sign_in() );

		wp_set_current_user( $user );
		$this->assertSame( 'scheduled', rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/me/deletion' ) )->get_data()['status'] );
		$this->assertSame( 403, rest_do_request( new WP_REST_Request( 'POST', '/mvs/v1/me/notifications/read' ) )->get_status(), 'Still suspended for every other write.' );

		// A suspension from anywhere else refuses the sign-in, before or after the request.
		add_filter( 'mvs_user_is_suspended', '__return_true' );
		$this->assertSame( 'mvs_account_suspended', $sign_in()->get_error_code() );
		remove_filter( 'mvs_user_is_suspended', '__return_true' );
		MemberSuspension::set( $user, true );
		$this->assertSame( 'mvs_account_suspended', $sign_in()->get_error_code(), 'A moderator suspended the member since.' );

		$other = $this->member();
		$login = get_userdata( $other )->user_login;
		MemberSuspension::set( $other, true );
		$service->request( $other, 'pw-12345' );
		RestGuards::flush_cache();
		$this->assertSame( 'mvs_account_suspended', AppCredentials::exchange( $login, 'pw-12345', 'MediaVerse', wp_generate_uuid4() )->get_error_code(), 'Already suspended by a moderator.' );

		$third = $this->member();
		$service->request( $third, 'pw-12345' );
		wp_set_current_user( $third );
		RestGuards::flush_cache();
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'DELETE', '/mvs/v1/me/deletion' ) )->get_status() );
		$this->assertSame( 'active', rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/me/deletion' ) )->get_data()['status'] );
	}
}
