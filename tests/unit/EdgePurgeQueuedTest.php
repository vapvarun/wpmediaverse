<?php
/**
 * One CDN purge contract for every cloud delete: the request's deleted paths are collected and queued as one job
 * per chunk, the job asks the driver once per chunk, and a purge the CDN refuses is logged.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Jobs;
use WPMediaVerse\Services\CloudOps;
use WPMediaVerse\Services\EdgePurgeInterface;
use WPMediaVerse\Services\LoggerService;
use WPMediaVerse\Services\StorageDriverInterface;
use WPMediaVerse\Services\StorageService;

/**
 * @covers \WPMediaVerse\Services\StorageService::queue_purge
 * @covers \WPMediaVerse\Services\StorageService::flush_purges
 * @covers \WPMediaVerse\Services\StorageService::purge_edge
 */
class EdgePurgeQueuedTest extends WP_UnitTestCase {

	/**
	 * Each purge() call's paths.
	 *
	 * @var array<int, string[]>
	 */
	public static array $calls = array();

	/** @var bool What the fake CDN answers. */
	public static bool $accepts = true;

	/** @var bool Whether the fake driver's purge is set up. */
	public static bool $set_up = true;

	public function set_up(): void {
		parent::set_up();
		self::$calls   = array();
		self::$accepts = true;
		self::$set_up  = true;
		update_option( 'mvs_storage_driver', 'fakecdn' );
		add_filter(
			'mvs_storage_driver',
			static function ( $driver, $slug ) {
				if ( 'fakecdn' !== $slug ) {
					return $driver;
				}
				return new class() implements StorageDriverInterface, EdgePurgeInterface {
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
					public function can_purge(): bool {
						return EdgePurgeQueuedTest::$set_up; }
					public function purge( array $paths ): bool {
						EdgePurgeQueuedTest::$calls[] = $paths;
						return EdgePurgeQueuedTest::$accepts;
					}
				};
			},
			10,
			2
		);
	}

	public function tear_down(): void {
		delete_option( 'mvs_storage_driver' );
		parent::tear_down();
	}

	public function test_a_batch_of_deletes_queues_one_purge_job_not_one_per_file(): void {
		$storage = new StorageService();
		$paths   = array( '2026/12/1-photo.jpg', '2026/12/1-photo-300x300.jpg', '2026/12/1-photo-1024x768.jpg' );
		foreach ( $paths as $path ) {
			$this->assertTrue( $storage->delete_everywhere( $path ) );
		}
		$this->assertSame( array(), self::$calls, 'No outside call inside the request.' );

		$storage->flush_purges();
		$this->assertTrue( Jobs::is_queued( StorageService::PURGE_HOOK, array( $paths, 'fakecdn' ) ), 'One job holds the whole batch.' );
		$this->assertFalse( Jobs::is_queued( StorageService::PURGE_HOOK, array( $paths[0], 'fakecdn' ) ) );

		$storage->purge_edge( $paths, 'fakecdn' );
		$this->assertSame( array( $paths ), self::$calls, 'The driver is asked once for the chunk.' );
	}

	public function test_a_mass_delete_writes_a_few_jobs(): void {
		$storage = new StorageService();
		$paths   = array();
		for ( $i = 0; $i < 3000; $i++ ) {
			$paths[] = "2026/12/{$i}-photo-300x300.jpg";
			$storage->queue_purge( 'fakecdn', CloudOps::resolve_driver( 'fakecdn' ), $paths[ $i ] );
		}
		$chunks = Jobs::pack( $paths );
		$this->assertLessThan( 30, count( $chunks ) );

		$storage->flush_purges();
		foreach ( $chunks as $chunk ) {
			$this->assertTrue( Jobs::is_queued( StorageService::PURGE_HOOK, array( $chunk, 'fakecdn' ) ) );
		}
	}

	public function test_a_migration_delete_queues_its_purge_through_the_same_contract(): void {
		$storage = \WPMediaVerse\Core\Plugin::container()->get( 'storage' );
		$this->assertSame( 2, CloudOps::delete_stale_objects( 'fakecdn', array( '2026/12/a.jpg', '2026/12/b.jpg' ) ) );
		$this->assertSame( array(), self::$calls, 'No purge call inside the migration batch.' );

		$storage->flush_purges();
		$this->assertTrue( Jobs::is_queued( StorageService::PURGE_HOOK, array( array( '2026/12/a.jpg', '2026/12/b.jpg' ), 'fakecdn' ) ) );
	}

	public function test_no_job_when_purging_is_not_set_up(): void {
		self::$set_up = false;
		$storage      = new StorageService();
		$storage->delete_everywhere( '2026/12/a.jpg' );
		$storage->flush_purges();

		$this->assertFalse( Jobs::is_queued( StorageService::PURGE_HOOK, array( array( '2026/12/a.jpg' ), 'fakecdn' ) ) );
	}

	public function test_a_refused_purge_is_logged(): void {
		self::$accepts = false;
		( new StorageService() )->purge_edge( array( '2026/12/a.jpg' ), 'fakecdn' );

		$logs = LoggerService::get_logs(
			array(
				'context' => 'storage',
				'level'   => 'warning',
			)
		);
		$this->assertSame( 1, $logs['total'] );
		$this->assertStringContainsString( 'The CDN did not clear 1 deleted file(s)', (string) ( (array) $logs['items'][0] )['message'] );
	}
}
