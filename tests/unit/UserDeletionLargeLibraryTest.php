<?php
/**
 * Deleting a member with a large library queues a small job and removes everything.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\AccountDeletionService;

/**
 * Deleting a member with a large library queues a small job and removes everything.
 */
class UserDeletionLargeLibraryTest extends WP_UnitTestCase {

	public function test_member_with_1500_media_is_deleted_in_batches(): void {
		global $wpdb;

		$user  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$index = $wpdb->prefix . 'mvs_media_index';
		$now   = current_time( 'mysql', true );
		for ( $i = 0; $i < 1500; $i++ ) {
			$wpdb->insert(
				$index,
				array(
					'title'       => 'Big ' . $i,
					'slug'        => 'big-' . $user . '-' . $i,
					'post_author' => $user,
					'status'      => 'publish',
					'media_type'  => 'image',
					'privacy'     => 'public',
					'created_at'  => $now,
					'updated_at'  => $now,
				)
			);
		}

		as_unschedule_all_actions( AccountDeletionService::ERASE_HOOK );
		Plugin::container()->get( 'user_deletion' )->handle_user_deletion( $user );

		$job = as_get_scheduled_actions(
			array(
				'hook'   => AccountDeletionService::ERASE_HOOK,
				'status' => 'pending',
			),
			'ids'
		);
		$this->assertCount( 1, $job );
		$this->assertSame( array( $user, get_current_blog_id() ), \ActionScheduler::store()->fetch_action( reset( $job ) )->get_args() );

		// Run the job chain the way Action Scheduler would: one pending job at a time.
		for ( $run = 0; $run < 40 && as_next_scheduled_action( AccountDeletionService::ERASE_HOOK ); $run++ ) {
			$this->assertCount(
				1,
				as_get_scheduled_actions(
					array(
						'hook'   => AccountDeletionService::ERASE_HOOK,
						'status' => 'pending',
					),
					'ids'
				)
			);
			Plugin::container()->get( 'account_deletion' )->run_job( $user, get_current_blog_id() );
			\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
		}
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$index} WHERE post_author = %d", $user ) ) );
	}
}
