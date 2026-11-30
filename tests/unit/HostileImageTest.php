<?php
/**
 * An upload that is too large to decode safely, or that smuggles a PHP tag, is refused up front.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class HostileImageTest extends WP_UnitTestCase {

	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		$this->tmp_dir = sys_get_temp_dir() . '/mvs-img-' . wp_generate_password( 6, false );
		mkdir( $this->tmp_dir );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
	}

	public function tear_down(): void {
		remove_all_filters( 'mvs_max_image_pixels' );
		remove_all_filters( 'mvs_max_image_side' );
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir );
		parent::tear_down();
	}

	private function jpeg( int $w = 30, int $h = 20, string $tail = '' ): array {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		imagejpeg( imagecreatetruecolor( $w, $h ), $tmp );
		if ( '' !== $tail ) {
			file_put_contents( $tmp, $tail, FILE_APPEND );
		}
		return array(
			'name'     => 'p.jpg',
			'tmp_name' => $tmp,
			'type'     => 'image/jpeg',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		);
	}

	private function upload( array $file ) {
		return Plugin::container()->get( 'upload' )->handle( $file, self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function test_a_normal_photo_is_accepted(): void {
		$this->assertNotWPError( $this->upload( $this->jpeg() ) );
	}

	public function test_a_php_tag_after_the_image_is_refused(): void {
		$result = $this->upload( $this->jpeg( 30, 20, "\n<?php system(\$_GET['c']); ?>" ) );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_invalid_image', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	public function test_an_image_over_the_pixel_limit_is_refused_before_it_is_decoded(): void {
		add_filter(
			'mvs_max_image_pixels',
			static function () {
				return 400;
			}
		);

		$result = $this->upload( $this->jpeg( 30, 20 ) );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_image_too_large', $result->get_error_code() );
	}

	public function test_an_image_over_the_side_limit_is_refused(): void {
		add_filter(
			'mvs_max_image_side',
			static function () {
				return 25;
			}
		);

		$result = $this->upload( $this->jpeg( 30, 20 ) );

		$this->assertSame( 'mvs_image_too_large', is_wp_error( $result ) ? $result->get_error_code() : '' );
		$this->assertStringContainsString( 'on a side', $result->get_error_message(), 'The side limit has its own sentence, not the megapixel one.' );
		$this->assertStringNotContainsString( 'megapixels', $result->get_error_message() );
	}

	/**
	 * The regression that matters: a real photo whose compressed pixels happen to hold the three bytes "<?=" (about
	 * 4% of phone photos) is accepted, not refused as a payload.
	 */
	public function test_a_photo_with_the_three_bytes_in_its_pixels_is_accepted(): void {
		$file = $this->jpeg();
		$raw  = (string) file_get_contents( $file['tmp_name'] );
		$sos  = strpos( $raw, "\xFF\xDA" );
		$len  = ( ord( $raw[ $sos + 2 ] ) << 8 ) | ord( $raw[ $sos + 3 ] );
		$cut  = $sos + 2 + $len + 4;
		file_put_contents( $file['tmp_name'], substr( $raw, 0, $cut ) . '<?=' . substr( $raw, $cut ) );

		$result = $this->upload( $file );

		$this->assertNotSame( 'mvs_invalid_image', is_wp_error( $result ) ? $result->get_error_code() : '', 'A real photo was refused for three bytes of pixel data.' );
	}

	public function test_replace_asks_the_host_and_refuses_a_polyglot(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'To replace',
				'post_author' => $owner,
				'media_type'  => 'image',
				'file_type'   => 'image/jpeg',
				'status'      => 'publish',
			)
		);
		wp_set_current_user( $owner );

		$send = function ( array $file ) use ( $id ) {
			$req = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $id . '/replace' );
			$req->set_file_params( array( 'file' => $file ) );
			return rest_do_request( $req );
		};

		$bad = $this->jpeg( 30, 20, "\n<?php system(\$_GET[0]); ?>" );
		$this->assertSame( 'mvs_invalid_image', $send( $bad )->get_data()['code'] ?? '', 'Replace refuses a polyglot.' );

		add_filter( 'mvs_can_upload', '__return_false' );
		$res = $send( $this->jpeg() );
		remove_all_filters( 'mvs_can_upload' );
		$this->assertSame( 'mvs_upload_forbidden', $res->get_data()['code'] ?? '', 'A stopped member cannot replace a file.' );
	}
}
