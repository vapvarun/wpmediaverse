<?php
/**
 * Test double for an image editor that can read HEIC.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

/**
 * Fake editor that reads HEIC and writes a real JPEG, standing in for Imagick with libheif.
 */
class Fake_Heic_Editor extends \WP_Image_Editor {
	public static function test( $args = array() ) {
		return true;
	}
	public static function supports_mime_type( $mime_type ) {
		return in_array( $mime_type, array( 'image/heic', 'image/jpeg' ), true );
	}
	public function load() {
		$this->size = array( 'width' => 10, 'height' => 10 );
		return true;
	}
	public function save( $destfilename = null, $mime_type = null ) {
		copy( dirname( __DIR__ ) . '/fixtures/test-image-1.jpg', $destfilename );
		return array( 'path' => $destfilename, 'mime-type' => 'image/jpeg' );
	}
	public function resize( $max_w, $max_h, $crop = false ) {
		return true;
	}
	public function multi_resize( $sizes ) {
		return array();
	}
	public function crop( $src_x, $src_y, $src_w, $src_h, $dst_w = null, $dst_h = null, $src_abs = false ) {
		return true;
	}
	public function rotate( $angle ) {
		return true;
	}
	public function flip( $horz, $vert ) {
		return true;
	}
	public function stream( $mime_type = null ) {
		return true;
	}
}
