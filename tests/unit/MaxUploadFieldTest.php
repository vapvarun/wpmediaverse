<?php
/**
 * The Max Upload Size field never shows a value the server cannot take.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\Settings\FieldRenderer;

/**
 * Stored size above the host limit.
 */
class MaxUploadFieldTest extends WP_UnitTestCase {

	private function field(): string {
		ob_start();
		FieldRenderer::render_size_field( array( 'option' => 'mvs_max_upload_size' ) );
		return (string) ob_get_clean();
	}

	public function test_a_stored_size_above_the_host_limit_is_shown_as_the_host_limit(): void {
		update_option( 'mvs_max_upload_size', 104857600 );
		$two_mb = static function () {
			return 2 * MB_IN_BYTES;
		};
		add_filter( 'upload_size_limit', $two_mb );
		$html = $this->field();
		remove_filter( 'upload_size_limit', $two_mb );

		$this->assertStringContainsString( 'value="2"', $html, 'The field value must pass its own max check.' );
		$this->assertStringContainsString( 'max="2"', $html );
		$this->assertStringContainsString( 'The saved value is 100 MB', $html, 'The owner is told why the field shows less than was saved.' );
	}

	public function test_a_size_within_the_host_limit_is_shown_as_stored(): void {
		update_option( 'mvs_max_upload_size', 8 * MB_IN_BYTES );
		$sixty_four = static function () {
			return 64 * MB_IN_BYTES;
		};
		add_filter( 'upload_size_limit', $sixty_four );
		$html = $this->field();
		remove_filter( 'upload_size_limit', $sixty_four );

		$this->assertStringContainsString( 'value="8"', $html );
		$this->assertStringNotContainsString( 'The saved value is', $html, 'No note when the saved size fits.' );
	}
}
