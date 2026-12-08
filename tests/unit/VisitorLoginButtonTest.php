<?php
/**
 * A visitor's member-only action is the same primary button and the same login door everywhere.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\TemplateHelpers;

/**
 * @covers \WPMediaVerse\Core\TemplateHelpers::visitor_login_button
 */
class VisitorLoginButtonTest extends \WP_UnitTestCase {

	public function test_primary_button_through_the_login_door_with_its_bindings(): void {
		$html = TemplateHelpers::visitor_login_button(
			'Log in to vote',
			array(
				'class'                 => 'mvs-btn--sm',
				'data-wp-bind--hidden'  => '!context.item.isVoting',
				'href'                  => 'http://evil.example/',
			),
			'http://example.org/compete/'
		);

		$this->assertStringContainsString( 'class="mvs-btn mvs-btn--primary mvs-btn--sm"', $html );
		$this->assertStringContainsString( '>Log in to vote</a>', $html );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( 'http://example.org/compete/' ), $html );
		$this->assertStringContainsString( 'data-wp-bind--hidden="!context.item.isVoting"', $html );
		$this->assertStringNotContainsString( 'evil.example', $html, 'The caller cannot replace the login door.' );
	}

	public function test_label_and_attributes_are_escaped(): void {
		$html = TemplateHelpers::visitor_login_button( '<b>x</b>', array( 'data-x' => '"><script>' ), 'http://example.org/' );

		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( '<script>', $html );
	}
}
