<?php
/**
 * Deleting or erasing a member removes their media through the cascade, files included.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Privacy\MemberPurger;
use WPMediaVerse\Repository\MediaRepository;
use WPMediaVerse\Services\StorageCleanupService;
use WPMediaVerse\Services\AccountDeletionService;
use WPMediaVerse\Services\UserDeletionService;

/**
 * Deleting or erasing a member removes their media through the cascade, files included.
 */
class MemberDeletionRemovesFilesTest extends WP_UnitTestCase {

	/**
	 * Three media rows with a stored file and meta, owned by a new member.
	 *
	 * @return array{0:int, 1:int[]} User id and media ids.
	 */
	private function member_with_media(): array {
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$repo = Plugin::container()->get( 'media_repository' );
		$ids  = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$id = $repo->insert(
				array(
					'title'       => 'Owned ' . $i,
					'post_author' => $user,
					'status'      => 'publish',
					'media_type'  => 'image',
					'privacy'     => 'public',
					'file_path'   => '2026/10/owned-' . $user . '-' . $i . '.jpg',
				)
			);
			$repo->set( $id, 'original_filename', 'owned-' . $i . '.jpg' );
			$ids[] = $id;
		}
		return array( $user, $ids );
	}

	private function meta_rows( array $ids ): int {
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $ids ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_meta WHERE media_id IN ( {$in} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private function cleanup_queued(): bool {
		// Paths are queued at shutdown, in a few packed actions per request: flush as shutdown would.
		Plugin::container()->get( 'storage_cleanup' )->flush();
		return (bool) as_get_scheduled_actions(
			array(
				'hook'   => StorageCleanupService::CLEANUP_HOOK,
				'status' => 'pending',
			),
			'ids'
		);
	}

	public function test_account_deletion_leaves_media_to_the_cascade_and_queues_file_cleanup(): void {
		list( $user, $ids ) = $this->member_with_media();
		$this->assertGreaterThan( 0, $this->meta_rows( $ids ) );

		as_unschedule_all_actions( AccountDeletionService::ERASE_HOOK );
		as_unschedule_all_actions( StorageCleanupService::CLEANUP_HOOK );
		Plugin::container()->get( 'user_deletion' )->handle_user_deletion( $user );

		// Nothing heavy runs in the delete request itself: the job does it.
		MediaRepository::reset_test_cache();
		$this->assertCount( 3, Plugin::container()->get( 'media_repository' )->author_media_ids( $user ) );

		for ( $run = 0; $run < 10 && as_next_scheduled_action( AccountDeletionService::ERASE_HOOK, array( $user, get_current_blog_id() ) ); $run++ ) {
			Plugin::container()->get( 'account_deletion' )->run_job( $user, get_current_blog_id() );
			MediaRepository::reset_test_cache();
		}

		MediaRepository::reset_test_cache();
		$this->assertSame( array(), Plugin::container()->get( 'media_repository' )->author_media_ids( $user ) );
		$this->assertSame( 0, $this->meta_rows( $ids ), 'Media meta must go with the media.' );
		$this->assertTrue( $this->cleanup_queued(), 'The files must be handed to storage cleanup.' );
	}

	public function test_privacy_erasure_deletes_media_through_the_cascade(): void {
		list( $user, $ids ) = $this->member_with_media();
		as_unschedule_all_actions( UserDeletionService::CASCADE_HOOK );
		as_unschedule_all_actions( StorageCleanupService::CLEANUP_HOOK );

		$purger = new MemberPurger();
		$purger->purge( $user );

		MediaRepository::reset_test_cache();
		$this->assertSame( array(), Plugin::container()->get( 'media_repository' )->author_media_ids( $user ) );
		$this->assertSame( 0, $this->meta_rows( $ids ), 'Media meta must go with the media.' );
		$this->assertTrue( $this->cleanup_queued(), 'The files must be handed to storage cleanup.' );
	}

	public function test_account_deletion_erases_past_the_purge_batch_size(): void {
		global $wpdb;
		$user  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$media = Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Viewed',
				'post_author' => $other,
				'status'      => 'publish',
				'media_type'  => 'image',
				'privacy'     => 'public',
			)
		);
		$views = $wpdb->prefix . 'mvs_media_views';
		for ( $i = 0; $i < 700; $i++ ) {
			$wpdb->insert(
				$views,
				array(
					'media_id' => $media,
					'user_id'  => $user,
					'ip_hash'  => 'h' . $i,
				)
			);
		}

		Plugin::container()->get( 'user_deletion' )->handle_user_deletion( $user );
		for ( $run = 0; $run < 20 && as_next_scheduled_action( AccountDeletionService::ERASE_HOOK, array( $user, get_current_blog_id() ) ); $run++ ) {
			Plugin::container()->get( 'account_deletion' )->run_job( $user, get_current_blog_id() );
			MediaRepository::reset_test_cache();
		}

		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$views} WHERE user_id = %d", $user ) ), 'Every row goes, not just the first purge batch.' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}
}
