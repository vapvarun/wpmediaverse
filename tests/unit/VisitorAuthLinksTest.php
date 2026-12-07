<?php
/**
 * Visitor prompts offer the login door, and the sign-up door only while the site takes registrations.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\TemplateHelpers;

/**
 * @covers \WPMediaVerse\Core\TemplateHelpers::visitor_auth_links
 */
class VisitorAuthLinksTest extends \WP_UnitTestCase {

	public function test_login_always_and_signup_only_when_open(): void {
		$prev = get_option( 'users_can_register' );

		update_option( 'users_can_register', 1 );
		$open = TemplateHelpers::visitor_auth_links( 'http://example.org/compete/' );
		$this->assertStringContainsString( 'Log in', $open );
		$this->assertStringContainsString( 'create an account', $open );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( 'http://example.org/compete/' ), $open );

		update_option( 'users_can_register', 0 );
		$closed = TemplateHelpers::visitor_auth_links( 'http://example.org/compete/' );
		$this->assertStringContainsString( 'Log in', $closed );
		$this->assertStringNotContainsString( 'create an account', $closed );

		update_option( 'users_can_register', $prev );
	}
}
