<?php
/**
 * The ImageMagick header read is for HEIC only: any other image type that PHP cannot size never reaches it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Services\UploadService;

/**
 * Runs in its own process: it stands in a recording Imagick class, which must not leak into other tests.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class ImageSizeHeicOnlyTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The stand-in cannot replace a loaded extension, and the real one cannot count its calls.
		if ( extension_loaded( 'imagick' ) ) {
			$this->markTestSkipped( 'Needs a PHP without the imagick extension, as on the CI image.' );
		}
	}

	private function size_of( string $mime ) {
		if ( ! class_exists( 'Imagick', false ) ) {
			// phpcs:ignore Squiz.PHP.Eval.Discouraged -- a recording stand-in for the extension, this process only.
			eval( 'class Imagick { public static $pinged = 0; public function pingImage( $p ) { self::$pinged++; } public function getImageWidth() { return 300; } public function getImageHeight() { return 200; } }' );
		}
		\Imagick::$pinged = 0;
		$path             = wp_tempnam( 'mvs-size' );
		file_put_contents( $path, "\x89PNG\r\n\x1a\n" ); // A truncated PNG: PHP cannot read its size.
		$method = new \ReflectionMethod( UploadService::class, 'image_size' );
		$size   = $method->invoke( null, $path, $mime );
		wp_delete_file( $path );
		return $size;
	}

	public function test_a_truncated_png_never_reaches_imagemagick(): void {
		$this->assertFalse( $this->size_of( 'image/png' ) );
		$this->assertSame( 0, \Imagick::$pinged, 'A PNG must not be handed to ImageMagick.' );
	}

	public function test_a_heic_is_sized_by_imagemagick(): void {
		$this->assertSame( array( 300, 200 ), $this->size_of( 'image/heic' ) );
		$this->assertSame( 1, \Imagick::$pinged );
	}
}
