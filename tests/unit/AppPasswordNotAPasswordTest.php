<?php
/**
 * The password field takes the account password only, never an application password.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Auth\AppCredentials;

class AppPasswordNotAPasswordTest extends WP_UnitTestCase {

	public function test_an_application_password_in_the_password_field_is_refused_and_mints_nothing(): void {
		$user = self::factory()->user->create_and_get( array( 'user_pass' => 'pw-123456' ) );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'mvs_app_enabled', '__return_true' );
		// As in a real REST request, where core accepts application passwords during authentication.
		add_filter( 'application_password_is_api_request', '__return_true' );
		list( $key ) = \WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => 'Leaked phone' ) );

		$result = AppCredentials::exchange( $user->user_login, $key, 'MediaVerse', wp_generate_uuid4() );

		$this->assertWPError( $result );
		$this->assertSame( 401, $result->get_error_data()['status'] ?? 0 );
		$this->assertCount( 1, \WP_Application_Passwords::get_user_application_passwords( $user->ID ) );

		// The account password still works.
		$this->assertIsArray( AppCredentials::exchange( $user->user_login, 'pw-123456', 'MediaVerse', wp_generate_uuid4() ) );
		remove_filter( 'application_password_is_api_request', '__return_true' );
	}
}
