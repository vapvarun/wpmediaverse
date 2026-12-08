<?php
/**
 * Making a big cloud album private re-points only a few rows inside the request; the repatriation job does the rest.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\StorageService;

/**
 * StorageService::sync_urls_on_privacy_change() inline budget.
 */
class AlbumPrivacyRelocalizeBudgetTest extends WP_UnitTestCase {

	private const CDN = 'https://media.example-cdn.net/wpmediaverse/';

	/** @var int[] */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		StorageService::reset_inline_relocalize();
		$repo   = Plugin::container()->get( 'media_repository' );
		$author = self::factory()->user->create();
		for ( $i = 0; $i < StorageService::INLINE_RELOCALIZE + 5; $i++ ) {
			$id = (int) $repo->insert(
				array(
					'title'       => 'Cloud photo ' . $i,
					'post_author' => $author,
					'media_type'  => 'image',
					'status'      => 'publish',
					'privacy'     => 'public',
					'file_path'   => "2026/12/p{$i}.jpg",
				)
			);
			$repo->set( $id, 'file_url', self::CDN . "2026/12/p{$i}.jpg" );
			$this->ids[] = $id;
		}
	}

	public function tear_down(): void {
		StorageService::reset_inline_relocalize();
		parent::tear_down();
	}

	private function still_on_cdn(): int {
		$repo = Plugin::container()->get( 'media_repository' );
		return count( array_filter( $this->ids, static fn( $id ) => 0 === strpos( (string) $repo->get_raw( $id, 'file_url' ), self::CDN ) ) );
	}

	public function test_a_cloud_album_made_private_leaves_all_but_the_first_rows_to_the_job(): void {
		update_option( 'mvs_storage_driver', 'bunnycdn' );

		Plugin::container()->get( 'media_repository' )->set_privacy_many( $this->ids, 'private' );

		$this->assertSame( 5, $this->still_on_cdn(), 'Only the first ' . StorageService::INLINE_RELOCALIZE . ' rows are re-pointed in the request.' );
		$this->assertTrue( \WPMediaVerse\Core\Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'The job that re-points the rest is queued.' );
	}

	public function test_on_local_storage_every_row_is_re_pointed_in_the_request(): void {
		update_option( 'mvs_storage_driver', 'local' );

		Plugin::container()->get( 'media_repository' )->set_privacy_many( $this->ids, 'private' );

		$this->assertSame( 0, $this->still_on_cdn(), 'No job would run on local storage, so nothing may be left behind.' );
	}
}
