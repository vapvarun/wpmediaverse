<?php
/**
 * The line under every upload box says what the upload check accepts.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\TemplateHelpers;

class UploadLimitsTextTest extends WP_UnitTestCase {

	public function test_it_names_the_owners_types_and_size(): void {
		update_option( 'mvs_allowed_file_types', 'image/jpeg,image/png,application/pdf' );
		add_filter( 'mvs_max_upload_size', static fn(): int => 3 * MB_IN_BYTES / 2 );
		$this->assertSame( 'JPG, PNG up to 1.5 MB', TemplateHelpers::upload_limits_text(), 'A type every upload refuses is not offered.' );

		update_option( 'mvs_allowed_file_types', 'video/mp4' );
		add_filter( 'mvs_max_upload_size', static fn(): int => 64 * MB_IN_BYTES );
		$this->assertSame( 'MP4, MOV up to 64 MB', TemplateHelpers::upload_limits_text() );

		add_filter( 'mvs_allowed_file_types', '__return_empty_array' );
		$this->assertSame( '', TemplateHelpers::upload_limits_text() );
	}
}
