<?php
/**
 * iPhone photos (HEIC) and voice memos (M4A) upload on a default site.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\MediaTypes;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Core\SettingsHelper;
use WPMediaVerse\Services\UploadService;

class PhoneFormatsUploadTest extends WP_UnitTestCase {

	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->tmp_dir = sys_get_temp_dir() . '/mvs-phone-test-' . wp_generate_password( 8, false );
		wp_mkdir_p( $this->tmp_dir );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		delete_option( 'mvs_allowed_file_types' );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir );
		parent::tear_down();
	}

	/**
	 * An ISO-BMFF file of the given brand, as PHP hands it over (temp name, no extension).
	 *
	 * @param string $brand Four-character ftyp brand.
	 * @param string $name  Name the browser sent.
	 */
	private function upload( string $brand, string $name ): array {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		file_put_contents( $tmp, pack( 'N', 24 ) . 'ftyp' . $brand . "\0\0\0\0" . $brand . 'isom' . str_repeat( "\0", 64 ) );
		return array(
			'name'     => $name,
			'tmp_name' => $tmp,
			'type'     => '',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		);
	}

	public function test_default_allows_m4a_and_heic_and_the_picker_offers_them(): void {
		$allowed = SettingsHelper::get_allowed_file_types();
		$this->assertContains( 'audio/mp4', $allowed );
		$this->assertContains( 'image/heic', $allowed );
		$this->assertSame( 'audio/mp4', MediaTypes::canonical_mime( 'audio/x-m4a' ) );
		$this->assertSame( 'image/heic', MediaTypes::canonical_mime( 'image/heif' ) );

		$accept = UploadService::accept_attribute( $allowed );
		foreach ( array( '.m4a', '.heic', '.heif' ) as $ext ) {
			$this->assertStringContainsString( $ext, $accept );
		}
		$client = UploadService::client_mimes( $allowed );
		$this->assertContains( 'audio/x-m4a', $client, 'Browsers report a voice memo as audio/x-m4a.' );
		$this->assertContains( 'image/heif', $client );
	}

	public function test_voice_memo_uploads_as_audio(): void {
		$id = Plugin::container()->get( 'upload' )->handle( $this->upload( 'M4A ', 'Voice memo.m4a' ), get_current_user_id() );
		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$repo = Plugin::container()->get( 'media_repository' );
		$this->assertSame( 'audio', $repo->get( $id, 'media_type' ) );
	}

	/**
	 * A real 60x40 HEIC (made with macOS sips), as PHP hands it over.
	 */
	private function heic(): array {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		copy( dirname( __DIR__ ) . '/fixtures/tiny.heic', $tmp );
		return array(
			'name'     => 'IMG_0001.HEIC',
			'tmp_name' => $tmp,
			'type'     => 'image/heic',
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $tmp ),
		);
	}

	/**
	 * Skip where nothing can read a HEIC's size: PHP before 8.5 sizes it only through Imagick.
	 */
	private function require_heic_sizer(): void {
		if ( PHP_VERSION_ID < 80500 && ! class_exists( 'Imagick' ) ) {
			$this->markTestSkipped( 'Needs Imagick (or PHP 8.5) to read a HEIC size.' );
		}
	}

	/**
	 * Run with the test editor that reads HEIC and writes a JPEG.
	 *
	 * @param callable $run What to run.
	 * @return mixed
	 */
	private function with_heic_editor( callable $run ) {
		require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
		require_once dirname( __DIR__ ) . '/fixtures/fake-heic-editor.php';
		$fake = static fn() => array( Fake_Heic_Editor::class );
		add_filter( 'wp_image_editors', $fake );
		try {
			return $run();
		} finally {
			remove_filter( 'wp_image_editors', $fake );
		}
	}

	public function test_heic_is_refused_with_steps_where_the_server_cannot_convert(): void {
		$no_heic = static fn() => array( 'WP_Image_Editor_GD' );
		add_filter( 'wp_image_editors', $no_heic );
		$result = Plugin::container()->get( 'upload' )->handle( $this->heic(), get_current_user_id() );
		remove_filter( 'wp_image_editors', $no_heic );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_heic_not_supported', $result->get_error_code() );
		$this->assertStringContainsString( 'Most Compatible', $result->get_error_message() );
	}

	public function test_heic_is_stored_as_a_jpeg_where_the_server_can_convert(): void {
		$this->require_heic_sizer();
		$id = $this->with_heic_editor( fn() => Plugin::container()->get( 'upload' )->handle( $this->heic(), get_current_user_id() ) );

		$this->assertIsInt( $id, is_wp_error( $id ) ? $id->get_error_message() : '' );
		$repo = Plugin::container()->get( 'media_repository' );
		$this->assertSame( 'image', $repo->get( $id, 'media_type' ) );
		$this->assertSame( 'image/jpeg', $repo->get( $id, 'file_type' ) );
		$this->assertStringEndsWith( '.jpg', (string) $repo->get( $id, 'file_path' ) );
	}

	public function test_heic_over_the_pixel_limit_is_refused_before_any_decode(): void {
		$this->require_heic_sizer();
		$cap = static fn() => 100;
		add_filter( 'mvs_max_image_pixels', $cap );
		$result = $this->with_heic_editor( fn() => Plugin::container()->get( 'upload' )->handle( $this->heic(), get_current_user_id() ) );
		remove_filter( 'mvs_max_image_pixels', $cap );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_image_too_large', $result->get_error_code() );
	}

	public function test_heic_whose_size_cannot_be_read_is_refused(): void {
		$result = $this->with_heic_editor( fn() => Plugin::container()->get( 'upload' )->handle( $this->upload( 'heic', 'IMG_0003.HEIC' ), get_current_user_id() ) );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_invalid_image', $result->get_error_code() );
	}

	public function test_replacing_a_file_with_a_heic_stores_a_jpeg(): void {
		$this->require_heic_sizer();
		$first = $this->tmp_dir . '/first.jpg';
		copy( dirname( __DIR__ ) . '/fixtures/test-image-1.jpg', $first );
		$id = Plugin::container()->get( 'upload' )->handle(
			array(
				'tmp_name' => $first,
				'name'     => 'holiday.jpg',
				'size'     => filesize( $first ),
				'type'     => 'image/jpeg',
				'error'    => 0,
			),
			get_current_user_id()
		);
		$this->assertIsInt( $id );

		$req = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $id . '/replace' );
		$req->set_file_params( array( 'file' => $this->heic() ) );
		$res = $this->with_heic_editor( fn() => rest_do_request( $req ) );

		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$repo = Plugin::container()->get( 'media_repository' );
		$this->assertSame( 'image/jpeg', $repo->get( $id, 'file_type' ) );
		$this->assertStringEndsWith( '.jpg', (string) $repo->get( $id, 'file_path' ) );
	}
}
