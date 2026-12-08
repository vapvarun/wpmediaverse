<?php
/**
 * Media and documents follow different download rules: Allow Downloads and the per-item opt-out cover photos, video
 * and audio; documents follow their own switch (answered by mvs_document_downloads_allowed).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * MediaRepository::downloads_allowed() and the update route's per-item flag.
 */
class DocumentDownloadRuleTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'mvs_allow_downloads' );
		remove_all_filters( 'mvs_document_downloads_allowed' );
		parent::tear_down();
	}

	private function item( string $type ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Download rule ' . $type,
				'slug'        => 'download-rule-' . $type . '-' . wp_rand( 100000, 999999 ),
				'post_author' => 1,
				'status'      => 'publish',
				'privacy'     => 'public',
				'media_type'  => $type,
				'file_path'   => '2026/12/rule.' . ( 'document' === $type ? 'pdf' : 'jpg' ),
			)
		);
	}

	public function test_the_media_switch_and_per_item_flag_do_not_reach_documents(): void {
		$repo  = Plugin::container()->get( 'media_repository' );
		$photo = $this->item( 'image' );
		$doc   = $this->item( 'document' );
		$repo->set( $doc, 'allow_download', '0' );

		update_option( 'mvs_allow_downloads', '0' );

		$this->assertFalse( $repo->downloads_allowed( $photo ), 'The media switch stopped covering photos.' );
		$this->assertTrue( $repo->downloads_allowed( $doc ), 'Media\'s Allow Downloads or the per-item flag still gates a document.' );

		add_filter( 'mvs_document_downloads_allowed', '__return_false' );
		$this->assertFalse( $repo->downloads_allowed( $doc ), 'The documents switch is not consulted.' );
	}

	public function test_editing_a_document_never_writes_the_per_item_flag(): void {
		wp_set_current_user( 1 );
		$doc     = $this->item( 'document' );
		$request = new \WP_REST_Request( 'PUT', '/mvs/v1/media/' . $doc );
		$request->set_param( 'allow_download', false );

		rest_get_server()->dispatch( $request );

		$this->assertSame( '', (string) Plugin::container()->get( 'media_repository' )->get( $doc, 'allow_download' ) );
	}
}
