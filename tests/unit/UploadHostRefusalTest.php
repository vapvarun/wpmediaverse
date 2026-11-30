<?php
/**
 * A host plugin can stop a member from uploading through mvs_can_upload.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_Error;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class UploadHostRefusalTest extends WP_UnitTestCase {

	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		$this->tmp_dir = sys_get_temp_dir() . '/mvs-host-' . wp_generate_password( 6, false );
		mkdir( $this->tmp_dir );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'mvs_can_upload' );
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir );
		parent::tear_down();
	}

	private function photo(): array {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		imagejpeg( imagecreatetruecolor( 30, 20 ), $tmp );
		return array(
			'name'     => 'p.jpg',
			'tmp_name' => $tmp,
			'type'     => 'image/jpeg',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		);
	}

	public function test_false_gives_the_stock_refusal(): void {
		add_filter( 'mvs_can_upload', '__return_false' );

		$result = Plugin::container()->get( 'upload' )->handle( $this->photo(), self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_upload_forbidden', $result->get_error_code() );
		$this->assertSame( 403, $result->get_error_data()['status'] );
	}

	public function test_a_wp_error_carries_the_hosts_own_sentence(): void {
		add_filter(
			'mvs_can_upload',
			static function () {
				return new WP_Error( 'account_suspended', 'Your account is suspended.', array( 'status' => 403 ) );
			}
		);

		$result = Plugin::container()->get( 'upload' )->handle( $this->photo(), self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertSame( 'account_suspended', $result->get_error_code() );
		$this->assertSame( 'Your account is suspended.', $result->get_error_message() );
	}

	public function test_without_a_host_filter_nothing_changes(): void {
		$result = Plugin::container()->get( 'upload' )->handle( $this->photo(), self::factory()->user->create( array( 'role' => 'author' ) ) );

		$this->assertNotWPError( $result );
	}

	public function test_a_chat_attachment_asks_the_filter_too(): void {
		$seen = null;
		add_filter(
			'mvs_can_upload',
			static function ( $allowed, $user_id, $file, $args ) use ( &$seen ) {
				$seen = $args;
				return false;
			},
			10,
			4
		);

		$result = Plugin::container()->get( 'upload' )->handle( $this->photo(), self::factory()->user->create( array( 'role' => 'author' ) ), array( '_dm_context' => true ) );

		$this->assertSame( 'mvs_upload_forbidden', is_wp_error( $result ) ? $result->get_error_code() : '', 'A stopped member leaves no orphan chat file.' );
		$this->assertTrue( ! empty( $seen['_dm_context'] ), 'The host can tell a chat attachment from a library upload.' );
	}
}
