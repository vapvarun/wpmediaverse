<?php
/**
 * The optional cover image sent with an upload is checked like any other file.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * PosterService::stage_client_frame().
 */
class ClientPosterIsCheckedTest extends WP_UnitTestCase {

	private function tmp( string $bytes ): string {
		$path = wp_tempnam( 'mvs-poster' );
		file_put_contents( $path, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $path;
	}

	public function test_only_a_small_image_is_staged(): void {
		$poster = Plugin::container()->get( 'poster' );

		$this->assertNull( $poster->stage_client_frame( 1, $this->tmp( "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n" ) ), 'A PDF is not a cover.' );
		$this->assertNull( $poster->stage_client_frame( 1, $this->tmp( "MZ\x90\x00\x03\x00\x00\x00" . str_repeat( "\0", 200 ) ) ), 'An executable is not a cover.' );

		$img = imagecreatetruecolor( 40, 30 );
		ob_start();
		imagejpeg( $img );
		$jpeg   = (string) ob_get_clean();
		$staged = $poster->stage_client_frame( 1, $this->tmp( $jpeg ) );

		$this->assertIsString( $staged, 'A real image is staged.' );
		$this->assertFileExists( $staged );
		wp_delete_file( $staged );
	}
}
