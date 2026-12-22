<?php
/**
 * The comments and downloads switches can be set at upload, with the same rules as an edit.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class UploadSwitchesTest extends WP_UnitTestCase {

	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		$this->tmp_dir = sys_get_temp_dir() . '/mvs-sw-' . wp_generate_password( 6, false );
		mkdir( $this->tmp_dir );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		delete_option( 'mvs_allow_downloads' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir );
		parent::tear_down();
	}

	private function upload( array $params ): int {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		imagejpeg( imagecreatetruecolor( 30, 20 ), $tmp );
		$req = new WP_REST_Request( 'POST', '/mvs/v1/media' );
		foreach ( $params as $key => $value ) {
			$req->set_param( $key, $value );
		}
		$req->set_file_params(
			array(
				'file' => array(
					'name'     => 'p.jpg',
					'tmp_name' => $tmp,
					'type'     => 'image/jpeg',
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $tmp ),
				),
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 201, $res->get_status(), wp_json_encode( $res->get_data() ) );
		return (int) $res->get_data()['id'];
	}

	public function test_switches_sent_at_upload_are_stored(): void {
		$repo = Plugin::container()->get( 'media_repository' );
		// Multipart bodies arrive as strings.
		$id = $this->upload(
			array(
				'allow_comments' => 'false',
				'allow_download' => '0',
			)
		);
		$this->assertSame( '0', (string) $repo->get( $id, 'allow_comments' ) );
		$this->assertSame( '0', (string) $repo->get( $id, 'allow_download' ) );
		$this->assertFalse( $repo->comments_allowed( $id ) );
		$this->assertFalse( $repo->downloads_allowed( $id ) );
	}

	public function test_an_upload_without_them_keeps_the_defaults(): void {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = $this->upload( array() );
		$this->assertTrue( $repo->comments_allowed( $id ) );
		$this->assertTrue( $repo->downloads_allowed( $id ) );
	}

	public function test_the_download_flag_is_not_stored_while_the_site_switch_is_off(): void {
		// '0', not false: with no row yet, update_option( false ) matches the missing value and stores nothing.
		update_option( 'mvs_allow_downloads', '0' );
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = $this->upload(
			array(
				'allow_download' => 'false',
				'allow_comments' => 'true',
			)
		);
		$this->assertSame( '', (string) $repo->get( $id, 'allow_download' ) );
		$this->assertSame( '1', (string) $repo->get( $id, 'allow_comments' ) );

		// Back on, the item follows the site again, not a flag saved while it was off.
		update_option( 'mvs_allow_downloads', '1' );
		$this->assertTrue( $repo->downloads_allowed( $id ) );
	}
}
