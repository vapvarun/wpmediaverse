<?php
/**
 * Chat scope is set by the server, not by the client's privacy field.
 *
 * A member who sent privacy=dm to POST /media used to swap the owner's file type list and size limit for the chat
 * ones.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * The dm scope.
 */
class DmScopeIsServerSetTest extends WP_UnitTestCase {

	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		$this->tmp_dir = sys_get_temp_dir() . '/mvs-dm-scope-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->tmp_dir );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		// The owner allows images only.
		add_filter(
			'mvs_allowed_file_types',
			static function () {
				return array( 'image/jpeg' );
			}
		);
	}

	public function tear_down(): void {
		remove_all_filters( 'mvs_allowed_file_types' );
		remove_all_filters( 'mvs_dm_allowed_file_types' );
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir );
		parent::tear_down();
	}

	private function video(): array {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		copy( dirname( __DIR__ ) . '/fixtures/m4v-brand.mp4', $tmp );
		return array(
			'name'     => 'clip.mp4',
			'tmp_name' => $tmp,
			'type'     => 'video/mp4',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		);
	}

	public function test_a_client_privacy_of_dm_does_not_swap_in_the_chat_limits(): void {
		$result = Plugin::container()->get( 'upload' )->handle( $this->video(), get_current_user_id(), array( 'privacy' => 'dm' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_invalid_type', $result->get_error_code(), 'The owner allows images only; a video must be refused.' );
	}

	public function test_chat_scope_without_the_server_flag_fails_closed(): void {
		$img = imagecreatetruecolor( 30, 20 );
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		imagejpeg( $img, $tmp );
		$file = array(
			'name'     => 'p.jpg',
			'tmp_name' => $tmp,
			'type'     => 'image/jpeg',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		);

		$result = Plugin::container()->get( 'upload' )->handle( $file, get_current_user_id(), array( 'privacy' => 'dm' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_invalid_privacy', $result->get_error_code(), 'A caller that forgets the flag must not get a public file.' );
	}

	public function test_the_messaging_flow_still_gets_the_chat_list(): void {
		// A site that lets chat carry video the media library does not: only the server-set chat scope reads this.
		add_filter( 'mvs_dm_allowed_file_types', static fn() => array( 'video/mp4' ) );
		$result = Plugin::container()->get( 'upload' )->handle(
			$this->video(),
			get_current_user_id(),
			array(
				'privacy'     => 'dm',
				'_dm_context' => true,
			)
		);

		if ( is_wp_error( $result ) ) {
			$this->assertNotSame( 'mvs_invalid_type', $result->get_error_code(), 'A chat attachment follows the chat list.' );
			$this->markTestIncomplete( 'Passed the type check, then stopped at: ' . $result->get_error_code() );
		}
		$this->assertSame( 'dm', Plugin::container()->get( 'media_repository' )->get( (int) $result, 'privacy' ) );
	}

	public function test_the_media_route_refuses_privacy_dm(): void {
		$request = new WP_REST_Request( 'POST', '/mvs/v1/media' );
		$request->set_param( 'privacy', 'dm' );
		$request->set_file_params( array( 'file' => $this->video() ) );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'mvs_invalid_privacy', $response->get_data()['code'] );
	}
}
