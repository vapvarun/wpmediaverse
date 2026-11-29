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
}
