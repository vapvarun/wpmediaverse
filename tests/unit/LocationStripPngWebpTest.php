<?php
/**
 * GPS is removed from PNG and WebP uploads, not only JPEG.
 *
 * exif_read_data() cannot read these containers, so the strip used to decide "no GPS"
 * and keep the coordinates.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Services\ImageMetadataStripper;

class LocationStripPngWebpTest extends WP_UnitTestCase {

	/**
	 * A little-endian TIFF with an IFD0 GPS pointer and a GPS IFD holding a latitude.
	 */
	private function tiff_with_gps(): string {
		$ifd0 = pack( 'v', 1 ) . pack( 'vvVV', 0x8825, 4, 1, 26 ) . pack( 'V', 0 );
		$gps  = pack( 'v', 1 ) . pack( 'vvVV', 0x0002, 5, 3, 44 ) . pack( 'V', 0 ) . pack( 'V6', 51, 1, 30, 1, 0, 1 );
		return 'II*' . "\x00" . pack( 'V', 8 ) . $ifd0 . $gps;
	}

	private function png_with_gps(): string {
		$img = imagecreatetruecolor( 4, 3 );
		ob_start();
		imagepng( $img );
		$png  = (string) ob_get_clean();
		$exif = $this->tiff_with_gps();
		$xmp  = "XML:com.adobe.xmp\x00\x00\x00\x00\x00" . '<x:xmpmeta><exif:GPSLatitude>51,30N</exif:GPSLatitude></x:xmpmeta>';
		$add  = '';
		foreach ( array( 'eXIf' => $exif, 'iTXt' => $xmp ) as $type => $data ) {
			$add .= pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		}
		// After IHDR (8 signature + 25 IHDR bytes).
		return substr( $png, 0, 33 ) . $add . substr( $png, 33 );
	}

	private function webp_with_gps(): string {
		$img = imagecreatetruecolor( 4, 3 );
		ob_start();
		imagewebp( $img );
		$plain = (string) ob_get_clean();
		$image = substr( $plain, 12 ); // The VP8/VP8L chunk.
		$exif  = $this->tiff_with_gps();
		$vp8x  = 'VP8X' . pack( 'V', 10 ) . chr( 0x08 ) . "\x00\x00\x00" . substr( pack( 'V', 3 ), 0, 3 ) . substr( pack( 'V', 2 ), 0, 3 );
		$body  = $vp8x . $image . 'EXIF' . pack( 'V', strlen( $exif ) ) . $exif . ( strlen( $exif ) % 2 ? "\x00" : '' );
		return 'RIFF' . pack( 'V', 4 + strlen( $body ) ) . 'WEBP' . $body;
	}

	private function file( string $bytes, string $ext ): string {
		$path = wp_tempnam( 'mvs-gps' ) . '.' . $ext;
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents
		return $path;
	}

	private function imagick_gps( string $path ): ?bool {
		if ( ! extension_loaded( 'imagick' ) ) {
			return null;
		}
		$im = new \Imagick( $path );
		return (bool) $im->getImageProperties( 'exif:GPS*' );
	}

	public function test_png_loses_its_gps_and_still_opens(): void {
		$path = $this->file( $this->png_with_gps(), 'png' );
		$this->assertNotFalse( $this->imagick_gps( $path ), 'The fixture carries GPS a real decoder reads.' );

		$this->assertTrue( \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->strip_exif( $path ) );

		$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringNotContainsString( 'eXIf', $bytes );
		$this->assertStringNotContainsString( 'GPSLatitude', $bytes );
		$this->assertSame( array( 4, 3 ), array_slice( (array) getimagesize( $path ), 0, 2 ) );
		$this->assertNotFalse( imagecreatefrompng( $path ) );
		$this->assertNotTrue( $this->imagick_gps( $path ) );
	}

	public function test_webp_loses_its_gps_and_its_exif_flag_and_still_opens(): void {
		$path = $this->file( $this->webp_with_gps(), 'webp' );
		$this->assertNotFalse( $this->imagick_gps( $path ), 'The fixture carries GPS a real decoder reads.' );

		$this->assertTrue( \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->strip_exif( $path ) );

		$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringNotContainsString( 'EXIF', $bytes );
		$this->assertSame( 0, ord( $bytes[20] ) & 0x08, 'The VP8X header no longer claims EXIF.' );
		$this->assertSame( strlen( $bytes ) - 8, unpack( 'V', substr( $bytes, 4, 4 ) )[1], 'The RIFF size matches the file.' );
		$this->assertNotFalse( imagecreatefromwebp( $path ) );
		$this->assertNotTrue( $this->imagick_gps( $path ) );
	}

	public function test_a_file_without_location_is_left_byte_for_byte(): void {
		$img = imagecreatetruecolor( 4, 3 );
		ob_start();
		imagepng( $img );
		$png  = (string) ob_get_clean();
		$path = $this->file( $png, 'png' );

		$this->assertFalse( ImageMetadataStripper::strip_location( $path ) );
		$this->assertSame( $png, file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertNull( ImageMetadataStripper::strip_location( $this->file( "\xFF\xD8\xFF\xE0", 'jpg' ) ), 'A JPEG stays with the JPEG path.' );
	}
}
