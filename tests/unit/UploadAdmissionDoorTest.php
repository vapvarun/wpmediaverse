<?php
/**
 * One reader for the allowed types and the size ceiling, and one admission check.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\SettingsHelper;

/**
 * Fails on the old code: the album picker, the dashboard and the upload check each read the option on their own.
 */
class UploadAdmissionDoorTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'mvs_allowed_file_types' );
		delete_option( 'mvs_max_upload_size' );
		remove_all_filters( 'mvs_allowed_file_types' );
		parent::tear_down();
	}

	public function test_the_code_filter_reaches_every_reader(): void {
		add_filter(
			'mvs_allowed_file_types',
			static function ( $types ) {
				$types[] = 'video/quicktime';
				return $types;
			}
		);
		$this->assertContains( 'video/quicktime', SettingsHelper::get_allowed_file_types() );
		$this->assertContains( 'video/quicktime', \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->get_allowed_types_public() );
	}

	public function test_a_site_that_never_saved_the_types_gets_the_default_list(): void {
		delete_option( 'mvs_allowed_file_types' );
		$this->assertSame(
			explode( ',', SettingsHelper::DEFAULT_ALLOWED_FILE_TYPES ),
			SettingsHelper::get_allowed_file_types()
		);
	}

	public function test_the_size_limit_never_exceeds_the_server(): void {
		update_option( 'mvs_max_upload_size', 500 * MB_IN_BYTES );
		$two_mb = static function () {
			return 2 * MB_IN_BYTES;
		};
		add_filter( 'upload_size_limit', $two_mb );
		$max = SettingsHelper::get_max_upload_size();
		remove_filter( 'upload_size_limit', $two_mb );
		$this->assertSame( 2 * MB_IN_BYTES, $max );
	}

	public function test_an_unsaved_size_follows_the_server_when_it_is_below_100_mb(): void {
		delete_option( 'mvs_max_upload_size' );
		$two_mb = static function () {
			return 2 * MB_IN_BYTES;
		};
		add_filter( 'upload_size_limit', $two_mb );
		$default = SettingsHelper::default_max_upload_size();
		remove_filter( 'upload_size_limit', $two_mb );
		$this->assertSame( 2 * MB_IN_BYTES, $default );
	}

	public function test_an_empty_file_is_refused_with_its_own_message(): void {
		$tmp = wp_tempnam( 'mvs-empty' );
		$res = \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->handle(
			array(
				'tmp_name' => $tmp,
				'name'     => 'a.jpg',
			),
			1
		);
		wp_delete_file( $tmp );
		$this->assertWPError( $res );
		$this->assertSame( 'mvs_empty_file', $res->get_error_code() );
	}

	public function test_a_type_off_the_owner_list_is_refused_by_the_one_type_check(): void {
		update_option( 'mvs_allowed_file_types', 'image/jpeg' );
		$upload = \WPMediaVerse\Core\Plugin::container()->get( 'upload' );
		$this->assertNull( $upload->reject_disallowed_type( 'image/jpeg', 1 ) );
		$err = $upload->reject_disallowed_type( 'video/mp4', 1 );
		$this->assertWPError( $err );
		$this->assertSame( 'mvs_invalid_type', $err->get_error_code() );
	}

	public function test_replace_has_no_type_check_of_its_own(): void {
		$src = (string) file_get_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a source file in a test.
			dirname( __DIR__, 2 ) . '/includes/REST/Controller/MediaController.php'
		);
		$this->assertStringNotContainsString( "'mvs_invalid_type'", $src );
		$this->assertStringContainsString( 'reject_disallowed_type(', $src );
	}

	public function test_an_avatar_is_judged_by_its_content_not_its_name(): void {
		$tmp = wp_tempnam( 'mvs-avatar' );
		file_put_contents( $tmp, 'plain text, not a picture' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- test fixture.
		$res = \WPMediaVerse\Core\Plugin::container()->get( 'profile' )->upload_avatar(
			1,
			array(
				'name'     => 'me.png',
				'tmp_name' => $tmp,
				'size'     => filesize( $tmp ),
				'type'     => 'image/png',
				'error'    => 0,
			)
		);
		wp_delete_file( $tmp );
		$this->assertWPError( $res );
		$this->assertSame( 'mvs_invalid_avatar_type', $res->get_error_code() );
	}

	public function test_replace_and_a_new_upload_share_the_empty_file_check(): void {
		$tmp = wp_tempnam( 'mvs-empty2' );
		$res = \WPMediaVerse\Core\Plugin::container()->get( 'upload' )->reject_empty_file( array( 'tmp_name' => $tmp ) );
		wp_delete_file( $tmp );
		$this->assertWPError( $res );
		$this->assertSame( 'mvs_empty_file', $res->get_error_code() );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/REST/Controller/MediaController.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a source file in a test.
		$this->assertStringContainsString( 'reject_empty_file(', $src );
	}

	public function test_the_album_picker_uses_the_shared_accept_list(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/templates/album.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a source file in a test.
		$this->assertStringContainsString( 'UploadService::accept_attribute(', $src );
	}
}
