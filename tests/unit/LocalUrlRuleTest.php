<?php
/**
 * One rule for "is this file on this server", from where the site's uploads really are.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Services\StorageService;

/**
 * StorageService::is_local_url() and local_url_like().
 */
class LocalUrlRuleTest extends WP_UnitTestCase {

	public function test_a_site_with_its_uploads_elsewhere_is_judged_by_where_they_are(): void {
		$move = static function ( array $dirs ): array {
			$dirs['baseurl'] = 'https://files.example.test/media';
			return $dirs;
		};
		add_filter( 'upload_dir', $move );

		$this->assertTrue( StorageService::is_local_url( 'http://files.example.test/media/wpmediaverse/2026/11/a.jpg' ), 'Under the uploads URL, whatever the scheme.' );
		$this->assertTrue( StorageService::is_local_url( '' ), 'No URL means the file is local.' );
		$this->assertFalse( StorageService::is_local_url( 'https://cdn.example.test/wpmediaverse/2026/11/a.jpg' ) );
		$this->assertFalse( StorageService::is_local_url( 'https://other.example.test/wp-content/uploads/a.jpg' ), 'A look-alike path on another host is not this server.' );

		$like = StorageService::local_url_like();
		$this->assertStringContainsString( 'files.example.test', $like );
		$this->assertStringStartsWith( 'http%://', $like );

		remove_filter( 'upload_dir', $move );
	}
}
