<?php
/**
 * Every upload surface prints the same picked-files list.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\TemplateHelpers;

/**
 * TemplateHelpers::upload_picked_list() binds to the paths its surface passes.
 */
class UploadPickedListTest extends WP_UnitTestCase {

	public function test_the_list_binds_to_the_callers_store_paths(): void {
		ob_start();
		TemplateHelpers::upload_picked_list( 'state.upload.pendingItems', 'state.upload.hasPending' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-wp-each="state.upload.pendingItems"', $html );
		$this->assertStringContainsString( 'data-wp-bind--hidden="!state.upload.hasPending"', $html );
		$this->assertStringContainsString( 'actions.removePending', $html );
		$this->assertStringContainsString( 'context.item.removeLabel', $html );
	}

	public function test_my_media_and_the_upload_block_both_use_it(): void {
		$root = dirname( __DIR__, 2 );
		$this->assertStringContainsString( "upload_picked_list( 'state.upload.pendingItems'", (string) file_get_contents( $root . '/templates/partials/dashboard-content.php' ) );
		$this->assertStringContainsString( "upload_picked_list( 'context.pendingItems'", (string) file_get_contents( $root . '/src/blocks/media-upload/render.php' ) );
	}
}
