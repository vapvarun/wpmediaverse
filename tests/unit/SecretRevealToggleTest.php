<?php
/**
 * Credential fields carry a show/hide (eye) button that never exposes the stored key.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\Settings\FieldRenderer;

/**
 * FieldRenderer password field and webhook secret.
 */
class SecretRevealToggleTest extends WP_UnitTestCase {

	private const SECRET = 'sk-test-reveal-0123456789';

	public function test_password_field_has_a_labelled_toggle_for_its_own_input(): void {
		update_option( 'mvs_openai_api_key', self::SECRET );

		ob_start();
		FieldRenderer::render_password_field( array( 'option' => 'mvs_openai_api_key' ) );
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<button type="button" class="button mvs-secret-reveal" aria-controls="mvs_openai_api_key" aria-pressed="false" aria-label="Show value"/', $html );
		$this->assertStringContainsString( 'data-hide-label="Hide value"', $html );
		$this->assertStringNotContainsString( self::SECRET, $html, 'The stored key must never reach the page.' );
		$this->assertStringContainsString( 'value=""', $html );
	}

	public function test_webhook_secret_has_a_toggle_and_stays_unprinted(): void {
		update_option(
			'mvs_webhooks',
			array(
				array(
					'url'    => 'https://example.com/hook',
					'secret' => self::SECRET,
					'events' => array( '*' ),
				),
			)
		);

		ob_start();
		FieldRenderer::render_webhook_field();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="button mvs-secret-reveal" aria-controls="mvs_webhook_secret_0"', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
	}
}
