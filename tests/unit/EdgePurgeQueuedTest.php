<?php
/**
 * A cloud delete hands the CDN edge purge to a job instead of calling out inside the request.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Services\StorageDriverInterface;
use WPMediaVerse\Services\StorageService;

/**
 * @covers \WPMediaVerse\Services\StorageService::delete_everywhere
 * @covers \WPMediaVerse\Services\StorageService::purge_edge
 */
class EdgePurgeQueuedTest extends WP_UnitTestCase {

	/**
	 * Paths the fake driver was asked to purge.
	 *
	 * @var string[]
	 */
	public static array $purged = array();

	public function set_up(): void {
		parent::set_up();
		self::$purged = array();
		add_filter(
			'mvs_storage_driver',
			static function () {
				return new class() implements StorageDriverInterface {
					public function store( string $source_path, string $dest_path ): bool {
						return true; }
					public function delete( string $path ): bool {
						return true; }
					public function url( string $path ): string {
						return 'https://cdn.example/' . $path; }
					public function exists( string $path ): bool {
						return false; }
					public function get_full_path( string $path ): string {
						return $path; }
					public function download( string $path, string $local_dest ): bool {
						return false; }
					public function purge( string $path ): bool {
						EdgePurgeQueuedTest::$purged[] = $path;
						return true;
					}
				};
			}
		);
	}

	public function test_the_purge_is_queued_not_called_in_the_request(): void {
		$storage = new StorageService();
		$this->assertTrue( $storage->delete_everywhere( '2026/12/1-photo-300x300.jpg' ) );

		$this->assertSame( array(), self::$purged, 'No outside call inside the request.' );
		$this->assertTrue( \WPMediaVerse\Core\Jobs::is_queued( StorageService::PURGE_HOOK, array( '2026/12/1-photo-300x300.jpg' ) ) );

		// The job itself purges through the active driver.
		$storage->purge_edge( '2026/12/1-photo-300x300.jpg' );
		$this->assertSame( array( '2026/12/1-photo-300x300.jpg' ), self::$purged );
	}
}
