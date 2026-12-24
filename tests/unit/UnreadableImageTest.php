<?php
/**
 * An image whose pixels no decoder can read is refused, not stored as a broken tile.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\ImageMetadataStripper;

class UnreadableImageTest extends WP_UnitTestCase {

	/**
	 * A 64x64 PNG with a valid chunk structure (right lengths and CRCs) but garbage in IDAT.
	 */
	private function png_with_corrupt_pixels(): string {
		$ihdr = pack( 'NNCCCCC', 64, 64, 8, 2, 0, 0, 0 );
		$idat = str_repeat( "\xAB\xCD", 64 );
		$out  = "\x89PNG\r\n\x1a\n";
		foreach ( array( 'IHDR' => $ihdr, 'IDAT' => $idat, 'IEND' => '' ) as $type => $data ) {
			$out .= pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		}
		return $out;
	}

	private function upload( string $bytes ) {
		$path = wp_tempnam( 'mvs-unreadable' ) . '.png';
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		$result = Plugin::container()->get( 'upload' )->handle(
			array( 'name' => 'corrupt.png', 'type' => 'image/png', 'tmp_name' => $path, 'error' => 0, 'size' => strlen( $bytes ) ),
			$admin
		);
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		return $result;
	}

	public function test_corrupt_pixel_data_is_refused_with_location_removal_off(): void {
		update_option( 'mvs_strip_exif', '' );
		$result = $this->upload( $this->png_with_corrupt_pixels() );
		delete_option( 'mvs_strip_exif' );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_unreadable_image', $result->get_error_code() );
	}

	public function test_a_site_with_no_image_editor_is_not_refused(): void {
		$path = wp_tempnam( 'mvs-unreadable' ) . '.png';
		file_put_contents( $path, $this->png_with_corrupt_pixels() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents
		add_filter( 'wp_image_editors', '__return_empty_array' );
		$refusal = ImageMetadataStripper::refusal( $path, 'image/png' );
		remove_filter( 'wp_image_editors', '__return_empty_array' );

		$this->assertNull( $refusal, 'No editor means nothing to judge by: the upload goes on as before.' );
	}

	public function test_a_good_image_passes(): void {
		$img = imagecreatetruecolor( 8, 8 );
		ob_start();
		imagepng( $img );
		$path = wp_tempnam( 'mvs-unreadable' ) . '.png';
		file_put_contents( $path, (string) ob_get_clean() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents

		$this->assertNull( ImageMetadataStripper::refusal( $path, 'image/png' ) );
	}

	/**
	 * Importers hand over a wp_tempnam() copy, which WordPress names .tmp. ImageMagick reads the type from the name,
	 * so it needs the type told; the stand-in below does the same where the test site only has GD.
	 */
	public function test_a_good_image_under_a_tmp_name_passes(): void {
		$img = imagecreatetruecolor( 8, 8 );
		ob_start();
		imagepng( $img );
		$path = wp_tempnam( 'mvs-seed-photo.png' );
		file_put_contents( $path, (string) ob_get_clean() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents

		$this->assertStringEndsWith( '.tmp', $path );
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
		$editor = get_class(
			new class( $path ) extends \WP_Image_Editor_GD {
				/** @var string|null */
				private static $told = null;

				public static function test( $args = array() ) {
					self::$told = $args['mime_type'] ?? null;
					return true;
				}

				public function load() {
					return self::$told ? parent::load() : new \WP_Error( 'invalid_image', 'no decode delegate for .tmp' );
				}
			}
		);
		$only = static fn() => array( $editor );
		add_filter( 'wp_image_editors', $only );
		$refusal = ImageMetadataStripper::refusal( $path, 'image/png' );
		remove_filter( 'wp_image_editors', $only );

		$this->assertNull( $refusal );
	}
}
