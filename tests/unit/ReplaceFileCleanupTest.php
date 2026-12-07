<?php
/**
 * Replace leaves nothing of the old version behind.
 *
 * @package WPMediaVerse\Tests
 */

declare( strict_types=1 );

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\Plugin;

/**
 * Replace is how a member takes an image down. Since 2.6.1 a size URL is served
 * straight from disk, so every file the old version owned (original, sizes,
 * WebP/AVIF) must be gone after a replace, and the new version's files kept.
 */
class ReplaceFileCleanupTest extends \WP_UnitTestCase {

	/**
	 * A real JPEG in a temp file.
	 *
	 * @param int $w Width.
	 * @param int $h Height.
	 * @return string Path.
	 */
	private function jpeg( int $w, int $h ): string {
		$img = imagecreatetruecolor( $w, $h );
		imagefill( $img, 0, 0, imagecolorallocate( $img, wp_rand( 0, 255 ), 90, 30 ) );
		$path = wp_tempnam( 'mvs-replace' ) . '.jpg';
		imagejpeg( $img, $path, 90 );
		return $path;
	}

	/**
	 * Absolute path for a stored relative path.
	 *
	 * @param string $rel Relative path.
	 * @return string
	 */
	private function abs( string $rel ): string {
		return trailingslashit( wp_upload_dir()['basedir'] ) . 'wpmediaverse/' . ltrim( $rel, '/' );
	}

	/**
	 * Old original and every old size are deleted; the new set exists.
	 *
	 * @return void
	 */
	public function test_replace_deletes_every_old_file_and_keeps_the_new(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $owner );

		$first    = $this->jpeg( 1600, 1200 );
		$media_id = Plugin::container()->get( 'upload' )->handle(
			array(
				'tmp_name' => $first,
				'name'     => 'holiday.jpg',
				'size'     => filesize( $first ),
				'type'     => 'image/jpeg',
			),
			$owner,
			array( 'privacy' => 'public' )
		);
		$this->assertIsInt( $media_id );

		$repo = Plugin::container()->get( 'media_repository' );
		$old  = $repo->get_stored_file_paths( $media_id );
		$this->assertGreaterThan( 1, count( $old ), 'The upload produced sizes to leave behind.' );

		$second = $this->jpeg( 1400, 1000 );
		$req    = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $media_id . '/replace' );
		$req->set_file_params(
			array(
				'file' => array(
					'tmp_name' => $second,
					'name'     => 'replacement.jpg',
					'size'     => filesize( $second ),
					'type'     => 'image/jpeg',
					'error'    => 0,
				),
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );

		$new = $repo->get_stored_file_paths( $media_id );
		foreach ( array_diff( $old, $new ) as $gone ) {
			$this->assertFileDoesNotExist( $this->abs( $gone ), "Old file left on disk: {$gone}" );
		}
		foreach ( $new as $kept ) {
			$this->assertFileExists( $this->abs( $kept ), "New file missing: {$kept}" );
		}

		foreach ( $new as $kept ) {
			wp_delete_file( $this->abs( $kept ) );
		}
	}

	/**
	 * Calls a cloud driver received, by method.
	 *
	 * @var array<string, string[]>
	 */
	public static array $cloud_calls = array();

	/**
	 * Clear the shared storage service's cached driver so the next lookup reads the filter.
	 *
	 * @return void
	 */
	private function reset_storage_driver(): void {
		$prop = new \ReflectionProperty( \WPMediaVerse\Services\StorageService::class, 'driver' );
		$prop->setValue( Plugin::container()->get( 'storage' ), null );
	}

	public function tear_down(): void {
		remove_all_filters( 'mvs_storage_driver' );
		$this->reset_storage_driver();
		parent::tear_down();
	}

	/**
	 * On a cloud site, Replace works like a fresh upload: nothing goes to the cloud inside the member's request.
	 * The new set is stored locally and its cloud copy queued; the old local copies go at once and the old cloud
	 * copies are handed to the storage-cleanup job.
	 *
	 * @return void
	 */
	public function test_replace_on_a_cloud_site_makes_no_cloud_call_in_the_request(): void {
		self::$cloud_calls = array();
		add_filter(
			'mvs_storage_driver',
			static function () {
				return new class() implements \WPMediaVerse\Services\StorageDriverInterface {
					public function store( string $source_path, string $dest_path ): bool {
						ReplaceFileCleanupTest::$cloud_calls['store'][] = $dest_path;
						return true;
					}
					public function delete( string $path ): bool {
						ReplaceFileCleanupTest::$cloud_calls['delete'][] = $path;
						return true;
					}
					public function url( string $path ): string {
						return 'https://cdn.example/' . $path; }
					public function exists( string $path ): bool {
						return true; }
					public function get_full_path( string $path ): string {
						return $path; }
					public function download( string $path, string $local_dest ): bool {
						return false; }
				};
			}
		);
		$this->reset_storage_driver();

		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $owner );
		$first    = $this->jpeg( 1200, 900 );
		$media_id = Plugin::container()->get( 'upload' )->handle(
			array(
				'tmp_name' => $first,
				'name'     => 'cloud.jpg',
				'size'     => filesize( $first ),
				'type'     => 'image/jpeg',
			),
			$owner,
			array( 'privacy' => 'public' )
		);
		$this->assertIsInt( $media_id );
		$repo = Plugin::container()->get( 'media_repository' );
		$old  = $repo->get_stored_file_paths( $media_id );
		\WPMediaVerse\Core\Jobs::cancel( 'mvs_cloud_sync_media', array( 'media_id' => $media_id ) );
		self::$cloud_calls = array();

		$second = $this->jpeg( 1000, 800 );
		$req    = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $media_id . '/replace' );
		$req->set_file_params(
			array(
				'file' => array(
					'tmp_name' => $second,
					'name'     => 'cloud-2.jpg',
					'size'     => filesize( $second ),
					'type'     => 'image/jpeg',
					'error'    => 0,
				),
			)
		);
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );

		$this->assertSame( array(), self::$cloud_calls, 'No cloud store or delete inside the request.' );
		$this->assertStringNotContainsString( 'cdn.example', (string) $repo->get_raw( $media_id, 'file_url' ), 'Served locally until the sync job runs.' );
		$this->assertTrue( \WPMediaVerse\Core\Jobs::is_queued( 'mvs_cloud_sync_media', array( 'media_id' => $media_id ) ), 'Cloud copy queued.' );

		$new     = $repo->get_stored_file_paths( $media_id );
		$dropped = array_values( array_diff( $old, $new ) );
		$this->assertNotEmpty( $dropped );
		foreach ( $dropped as $gone ) {
			$this->assertFileDoesNotExist( $this->abs( $gone ), "Old local copy left: {$gone}" );
		}
		Plugin::container()->get( 'storage_cleanup' )->flush();
		$this->assertTrue( \WPMediaVerse\Core\Jobs::is_queued( \WPMediaVerse\Services\StorageCleanupService::CLEANUP_HOOK ), 'Old cloud copies handed to the cleanup job.' );

		foreach ( $new as $kept ) {
			wp_delete_file( $this->abs( $kept ) );
		}
	}
}
