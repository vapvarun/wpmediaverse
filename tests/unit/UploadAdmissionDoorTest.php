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
}
