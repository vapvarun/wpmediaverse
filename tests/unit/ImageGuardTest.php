<?php
/**
 * ImageGuard looks for a PHP tag where a payload can hide, and never in compressed pixels.
 *
 * Before this guard existed in this form, a plain search for the three bytes "<?=" ran over the whole file and
 * refused about 4% of real phone photos: the sequence turns up by chance in compressed pixel data.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\ImageGuard;
use WPMediaVerse\Core\Plugin;

class ImageGuardTest extends WP_UnitTestCase {

	private string $dir;

	public function set_up(): void {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/mvs-guard-' . wp_generate_password( 6, false );
		mkdir( $this->dir );
	}

	public function tear_down(): void {
		array_map( 'unlink', (array) glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
		parent::tear_down();
	}

	private function file( string $bytes ): string {
		$path = $this->dir . '/f' . wp_generate_password( 8, false );
		file_put_contents( $path, $bytes );
		return $path;
	}

	private function jpeg(): string {
		ob_start();
		imagejpeg( imagecreatetruecolor( 40, 30 ) );
		return (string) ob_get_clean();
	}

	/** Offsets of the scan data and of the end-of-image marker in a GD JPEG. */
	private function jpeg_scan( string $jpeg ): array {
		$sos = strpos( $jpeg, "\xFF\xDA" );
		$len = ( ord( $jpeg[ $sos + 2 ] ) << 8 ) | ord( $jpeg[ $sos + 3 ] );
		return array( $sos + 2 + $len, strlen( $jpeg ) - 2 );
	}

	private function guard( string $bytes, string $mime ): bool {
		return ImageGuard::carries_php_tag( $this->file( $bytes ), $mime );
	}

	public function test_a_short_tag_inside_compressed_pixels_is_not_a_payload(): void {
		$jpeg          = $this->jpeg();
		list( $a, $b ) = $this->jpeg_scan( $jpeg );
		$with          = substr( $jpeg, 0, $b ) . '<?=' . substr( $jpeg, $b );

		$this->assertFalse( $this->guard( $with, 'image/jpeg' ), 'Three bytes in the scan data are chance, not a payload.' );
	}

	public function test_a_short_tag_where_a_payload_hides_is_refused(): void {
		$jpeg          = $this->jpeg();
		list( $a, $b ) = $this->jpeg_scan( $jpeg );

		$payload = '<?= `id`; ?> ';
		$comment = "\xFF\xFE" . pack( 'n', 2 + strlen( $payload ) ) . $payload;
		$this->assertTrue( $this->guard( substr( $jpeg, 0, 2 ) . $comment . substr( $jpeg, 2 ), 'image/jpeg' ), 'A COM segment.' );
		$this->assertFalse( $this->guard( $jpeg . "\n<?= system(\$_GET[0]); ?>", 'image/jpeg' ), 'Bytes after the image are an appended photo or a camera preview: the short tag is not searched there.' );
		$this->assertTrue( $this->guard( $jpeg . "\n<?php system(\$_GET[0]); ?>", 'image/jpeg' ), 'The long tag is refused there.' );
		$exif = 'Exif<?=  ';
		$app1 = "\xFF\xE1" . pack( 'n', 2 + strlen( $exif ) ) . $exif;
		$this->assertTrue( $this->guard( substr( $jpeg, 0, 2 ) . $app1 . substr( $jpeg, 2 ), 'image/jpeg' ), 'An APPn segment.' );
	}

	public function test_a_long_tag_is_refused_anywhere_including_across_a_read_boundary(): void {
		$jpeg          = $this->jpeg();
		list( $a, $b ) = $this->jpeg_scan( $jpeg );
		$inside        = substr( $jpeg, 0, $b ) . '<?PHP echo 1;' . substr( $jpeg, $b );
		$this->assertTrue( $this->guard( $inside, 'image/jpeg' ), 'Case-insensitive, in the pixels.' );

		$padding = str_repeat( 'A', 1048576 - 2 );
		$split   = substr( $jpeg, 0, $b ) . $padding . '<?php ' . substr( $jpeg, $b );
		$this->assertTrue( $this->guard( $split, 'image/jpeg' ), 'A tag that straddles the 1 MiB read boundary.' );
	}

	public function test_png_idat_is_pixels_and_text_chunks_are_not(): void {
		ob_start();
		imagepng( imagecreatetruecolor( 20, 20 ) );
		$png = (string) ob_get_clean();

		$chunk = static function ( string $type, string $data ): string {
			return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', crc32( $type . $data ) );
		};
		$iend = strlen( $png ) - 12;

		$text = substr( $png, 0, $iend ) . $chunk( 'tEXt', 'Comment' . "\0" . '<?= x ?>' ) . substr( $png, $iend );
		$this->assertTrue( $this->guard( $text, 'image/png' ), 'A text chunk.' );
		$this->assertFalse( $this->guard( $png . '<?= x ?>', 'image/png' ), 'Bytes after IEND: not searched for the short tag.' );
		$this->assertTrue( $this->guard( $png . '<?php x ?>', 'image/png' ) );

		$idat = substr( $png, 0, $iend ) . $chunk( 'IDAT', 'xx<?=xx' ) . substr( $png, $iend );
		$this->assertFalse( $this->guard( $idat, 'image/png' ), 'Three bytes inside an IDAT chunk are pixels.' );
		$this->assertFalse( $this->guard( $png, 'image/png' ) );
	}

	public function test_gif_extensions_and_trailing_bytes_are_looked_at(): void {
		ob_start();
		imagegif( imagecreatetruecolor( 20, 20 ) );
		$gif = (string) ob_get_clean();
		$end = strlen( $gif ) - 1;
		$this->assertSame( "\x3B", $gif[ $end ] );

		$comment = "\x21\xFE" . chr( 8 ) . '<?= x ?>' . "\x00";
		$this->assertTrue( $this->guard( substr( $gif, 0, $end ) . $comment . substr( $gif, $end ), 'image/gif' ), 'A comment extension.' );
		$this->assertFalse( $this->guard( $gif . '<?= x ?>', 'image/gif' ), 'Bytes after the trailer: not searched for the short tag.' );
		$this->assertTrue( $this->guard( $gif . '<?php x ?>', 'image/gif' ) );
		$this->assertFalse( $this->guard( $gif, 'image/gif' ) );
	}

	public function test_webp_metadata_chunks_are_looked_at_and_image_chunks_are_not(): void {
		if ( ! function_exists( 'imagewebp' ) ) {
			$this->markTestSkipped( 'GD has no WebP support here.' );
		}
		ob_start();
		imagewebp( imagecreatetruecolor( 20, 20 ) );
		$webp = (string) ob_get_clean();

		$add = static function ( string $webp, string $fourcc, string $data ): string {
			$chunk = $fourcc . pack( 'V', strlen( $data ) ) . $data . ( strlen( $data ) & 1 ? "\0" : '' );
			$body  = substr( $webp, 8 ) . $chunk;
			return 'RIFF' . pack( 'V', strlen( $body ) ) . $body;
		};

		$this->assertTrue( $this->guard( $add( $webp, 'EXIF', 'ab<?=cd' ), 'image/webp' ), 'A metadata chunk.' );
		$this->assertFalse( $this->guard( $webp . '<?= x ?>', 'image/webp' ), 'Bytes after the declared end: not searched for the short tag.' );
		$this->assertTrue( $this->guard( $webp . '<?php x ?>', 'image/webp' ) );
		$this->assertFalse( $this->guard( $webp, 'image/webp' ) );
	}

	/**
	 * Real photos: a high-entropy scan, a third of them with the three bytes present, all accepted.
	 */
	public function test_high_entropy_photos_are_never_refused(): void {
		$jpeg          = $this->jpeg();
		list( $a, $b ) = $this->jpeg_scan( $jpeg );
		$head          = substr( $jpeg, 0, $a );

		for ( $i = 0; $i < 30; $i++ ) {
			$scan = str_replace( "\xFF", "\xFF\x00", random_bytes( 1024 * 512 + $i * 50000 ) ); // FF is always escaped in scan data.
			$scan = str_replace( '<?php', '<?ph', $scan );
			if ( 0 === $i % 3 ) {
				$scan = substr( $scan, 0, 1000 ) . '<?=' . substr( $scan, 1000 );
			}
			$this->assertFalse( $this->guard( $head . $scan . "\xFF\xD9", 'image/jpeg' ), "Photo $i was refused." );
		}
	}

	public function test_a_structure_that_cannot_be_read_gets_only_the_long_tag_test(): void {
		$this->assertFalse( $this->guard( "\xFF\xD8junk<?=junk", 'image/jpeg' ), 'Unreadable structure: the short tag is not enough to refuse.' );
		$this->assertTrue( $this->guard( "\xFF\xD8junk<?php junk", 'image/jpeg' ) );
		$this->assertFalse( $this->guard( 'plain <?= text', 'image/avif' ), 'A type with no parser: only the long tag.' );
	}

	/** The same function guards every door: upload, replace, avatar and the video cover image. */
	public function test_every_door_refuses_a_polyglot_and_asks_the_host(): void {
		$upload = Plugin::container()->get( 'upload' );
		$jpeg   = $this->jpeg() . "\n<?php system(\$_GET['c']); ?>";
		$path   = $this->file( $jpeg );

		$this->assertSame( 'mvs_invalid_image', $upload->reject_hostile_image( $path, 'image/jpeg' )->get_error_code(), 'Upload and replace.' );

		$poster = new \WPMediaVerse\Services\PosterService();
		$this->assertNull( $poster->stage_client_frame( 1, $path ), 'The cover image sent with a video.' );

		$user = self::factory()->user->create( array( 'role' => 'author' ) );
		$av   = Plugin::container()->get( 'profile' )->upload_avatar(
			$user,
			array(
				'name'     => 'a.jpg',
				'tmp_name' => $path,
				'size'     => filesize( $path ),
				'type'     => 'image/jpeg',
				'error'    => 0,
			)
		);
		$this->assertWPError( $av );
		$this->assertSame( 'mvs_invalid_image', $av->get_error_code(), 'Avatar.' );

		add_filter( 'mvs_can_upload', '__return_false' );
		$clean = $this->file( $this->jpeg() );
		$av    = Plugin::container()->get( 'profile' )->upload_avatar(
			$user,
			array(
				'name'     => 'a.jpg',
				'tmp_name' => $clean,
				'size'     => filesize( $clean ),
				'type'     => 'image/jpeg',
				'error'    => 0,
			)
		);
		remove_all_filters( 'mvs_can_upload' );
		$this->assertSame( 'mvs_upload_forbidden', is_wp_error( $av ) ? $av->get_error_code() : '', 'A stopped member cannot set an avatar.' );
	}

	/**
	 * Real cameras append a second photo (dual-image phones), a preview (Nikon) or a video (motion photos) after the
	 * first image ends, and put a thumbnail inside EXIF. Those are compressed data, where "<?=" turns up by chance.
	 */
	public function test_an_appended_photo_a_preview_and_an_exif_thumbnail_are_not_refused(): void {
		$jpeg          = $this->jpeg();
		list( $a, $b ) = $this->jpeg_scan( $jpeg );
		$second        = substr( $jpeg, 0, $a ) . str_replace( "\xFF", "\xFF\x00", random_bytes( 300000 ) ) . '<?=' . "\xFF\xD9";
		$this->assertFalse( $this->guard( $jpeg . $second, 'image/jpeg' ), 'A second image after EOI.' );
		$this->assertFalse( $this->guard( $jpeg . 'ftypmp42' . random_bytes( 2000 ) . '<?=', 'image/jpeg' ), 'A motion-photo video after EOI.' );

		$thumb = str_repeat( 'x', 6000 ) . '<?=' . str_repeat( 'y', 4000 );
		$exif  = "Exif\0\0" . $thumb;
		$app1  = "\xFF\xE1" . pack( 'n', 2 + strlen( $exif ) ) . $exif;
		$this->assertFalse( $this->guard( substr( $jpeg, 0, 2 ) . $app1 . substr( $jpeg, 2 ), 'image/jpeg' ), 'A tag past the first 4 KB of an APPn segment (a thumbnail).' );
	}

	/**
	 * Memory and time stay bounded whatever the structure: one-byte GIF sub-blocks, 100,000 JPEG segments, many PNG
	 * and WebP chunks. A first version kept an array entry per GIF sub-block and exhausted memory on a 5 MB file.
	 */
	public function test_hostile_structure_costs_bounded_memory_and_time(): void {
		$gif = 'GIF89a' . pack( 'vvCCC', 1, 1, 0x00, 0, 0 ) . "\x2C" . pack( 'vvvvC', 0, 0, 1, 1, 0 ) . "\x08" . str_repeat( "\x01X", 2500000 ) . "\x00" . "\x3B";
		$jpg = "\xFF\xD8" . str_repeat( "\xFF\xFE\x00\x03a", 150000 ) . "\xFF\xD9";
		$chunk = static function ( string $type, string $data ): string {
			return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'N', 0 );
		};
		$png  = "\x89PNG\r\n\x1A\n" . str_repeat( $chunk( 'tEXt', 'k' ), 150000 ) . $chunk( 'IEND', '' );
		$body = 'WEBP' . str_repeat( 'JUNK' . pack( 'V', 1 ) . "a\0", 150000 );
		$webp = 'RIFF' . pack( 'V', strlen( $body ) ) . $body;

		foreach ( array(
			'gif'  => array( $gif, 'image/gif' ),
			'jpeg' => array( $jpg, 'image/jpeg' ),
			'png'  => array( $png, 'image/png' ),
			'webp' => array( $webp, 'image/webp' ),
		) as $name => $case ) {
			$path   = $this->file( $case[0] );
			$before = memory_get_usage();
			$t      = microtime( true );
			ImageGuard::carries_php_tag( $path, $case[1] );
			$spent = microtime( true ) - $t;
			$grew  = memory_get_peak_usage() - $before;

			$this->assertLessThan( 10.0, $spent, "$name took too long." );
			$this->assertLessThan( 16 * 1048576, max( 0, $grew - strlen( $case[0] ) ), "$name used memory in proportion to its structure." );
		}
	}

	/**
	 * PHP opens a tag only when whitespace (or the end of the file) follows "<?php". The five bytes alone occur by
	 * chance in compressed pixels: 2 of 4,119 real photos held "<?pHP" followed by a byte that is not whitespace.
	 */
	public function test_the_long_tag_counts_only_as_php_reads_it(): void {
		$jpeg          = $this->jpeg();
		list( $a, $b ) = $this->jpeg_scan( $jpeg );
		$at            = static function ( string $tag ) use ( $jpeg, $b ): string {
			return substr( $jpeg, 0, $b ) . $tag . substr( $jpeg, $b );
		};

		$this->assertFalse( $this->guard( $at( "<?pHP\xEA:" ), 'image/jpeg' ), 'The five bytes by chance in pixel data.' );
		$this->assertFalse( $this->guard( $at( '<?phpx' ), 'image/jpeg' ), 'Not an opening tag.' );
		foreach ( array( "<?php\n", '<?PHP ', "<?php\r\n", "<?Php\t" ) as $tag ) {
			$this->assertTrue( $this->guard( $at( $tag . 'echo 1;' ), 'image/jpeg' ), 'A real opening tag: ' . json_encode( $tag ) );
		}
		$this->assertTrue( $this->guard( $jpeg . '<?php', 'image/jpeg' ), 'The tag at the very end of the file.' );

		$boundary = substr( $jpeg, 0, $b ) . str_repeat( 'A', 1048576 - 5 ) . "<?php\nsystem(1);" . substr( $jpeg, $b );
		$this->assertTrue( $this->guard( $boundary, 'image/jpeg' ), 'A tag whose newline falls in the next read.' );
		$boundary = substr( $jpeg, 0, $b ) . str_repeat( 'A', 1048576 - 5 ) . "<?phpQ" . substr( $jpeg, $b );
		$this->assertFalse( $this->guard( $boundary, 'image/jpeg' ), 'The same split with a non-whitespace byte after it.' );
	}

	/**
	 * Hundreds of thousands of tiny segments make the EXIF reader burn minutes and gigabytes. Refused before
	 * anything reads the metadata, in negligible time.
	 */
	public function test_a_jpeg_with_an_absurd_number_of_segments_is_refused_quickly(): void {
		$upload = Plugin::container()->get( 'upload' );
		$make   = function ( int $n ): string {
			return $this->file( "\xFF\xD8" . str_repeat( "\xFF\xFE\x00\x03a", $n ) . "\xFF\xD9" );
		};

		foreach ( array( 2500, 150000, 600000, 1500000 ) as $n ) {
			$t    = microtime( true );
			$path = $make( $n );
			$res  = $upload->reject_hostile_image( $path, 'image/jpeg' );
			$this->assertWPError( $res, "$n segments" );
			$this->assertSame( 'mvs_invalid_image', $res->get_error_code() );
			$this->assertLessThan( 5.0, microtime( true ) - $t, "$n segments took too long." );
		}

		$ok = $upload->reject_hostile_image( $this->file( $this->jpeg() ), 'image/jpeg' );
		$this->assertNull( $ok, 'A normal photo is untouched.' );
		$this->assertFalse( ImageGuard::has_too_many_segments( $make( 100 ), 'image/jpeg' ), 'A hundred segments is still a plausible file.' );
	}
}
