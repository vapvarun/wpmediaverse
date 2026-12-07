<?php
/**
 * Replace swaps a file for another of the same kind; it never turns an audio post into a photo.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\REST\Controller\MediaController;

class ReplaceKeepsKindTest extends WP_UnitTestCase {

	public function test_an_audio_item_refuses_a_photo_and_stays_audio(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		update_option( 'mvs_allowed_file_types', 'image/jpeg,audio/mp4' );

		$audio = wp_tempnam( 'mvs-audio' );
		file_put_contents( $audio, pack( 'N', 24 ) . 'ftypM4A ' . "\0\0\0\0" . 'M4A isom' . str_repeat( "\0", 64 ) );
		$id = Plugin::container()->get( 'upload' )->handle(
			array( 'tmp_name' => $audio, 'name' => 'memo.m4a', 'size' => filesize( $audio ), 'type' => 'audio/mp4', 'error' => 0 ),
			get_current_user_id()
		);
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$repo = Plugin::container()->get( 'media_repository' );
		$path = $repo->get( $id, 'file_path' );

		$photo = wp_tempnam( 'mvs-photo' );
		copy( dirname( __DIR__ ) . '/fixtures/test-image-1.jpg', $photo );
		$req = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $id . '/replace' );
		$req->set_file_params( array( 'file' => array( 'tmp_name' => $photo, 'name' => 'photo.jpg', 'size' => filesize( $photo ), 'type' => 'image/jpeg', 'error' => 0 ) ) );
		$res = rest_do_request( $req );

		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mvs_replace_kind_mismatch', $res->get_data()['code'] );
		$this->assertSame( 'audio', $repo->get( $id, 'media_type' ) );
		$this->assertSame( $path, $repo->get( $id, 'file_path' ), 'A refused replace leaves the file alone.' );
	}

	public function test_same_kind_passes(): void {
		$this->assertNull( MediaController::reject_kind_change( 'image', 'image' ) );
		$this->assertNull( MediaController::reject_kind_change( '', 'image' ), 'An item with no recorded kind is not blocked.' );
		$this->assertStringContainsString( 'Audio', MediaController::reject_kind_change( 'audio', 'image' )->get_error_message() );
	}
}
