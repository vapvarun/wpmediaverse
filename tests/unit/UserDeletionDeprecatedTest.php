<?php
/**
 * Methods removed from UserDeletionService in 2.8.3 stay callable, forwarding to the one erase job.
 *
 * @package WPMediaVerse
 */

use WPMediaVerse\Services\AccountDeletionService;
use WPMediaVerse\Services\UserDeletionService;

/**
 * Covers the deprecated purge_member_rows(), process_cascade_batch() and cascade_pending().
 */
class UserDeletionDeprecatedTest extends WP_UnitTestCase {

	/**
	 * Every member holds data, so queue_erase() queues a job.
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'mvs_member_has_data', '__return_true' );
		as_unschedule_all_actions( AccountDeletionService::ERASE_HOOK );
	}

	/**
	 * Clean up.
	 */
	public function tear_down(): void {
		as_unschedule_all_actions( AccountDeletionService::ERASE_HOOK );
		remove_filter( 'mvs_member_has_data', '__return_true' );
		parent::tear_down();
	}

	/**
	 * Each old entry point queues the member's erase job, and cascade_pending() sees it.
	 */
	public function test_old_methods_queue_the_erase_job(): void {
		$this->setExpectedDeprecated( UserDeletionService::class . '::purge_member_rows' );
		$this->setExpectedDeprecated( UserDeletionService::class . '::process_cascade_batch' );
		$this->setExpectedDeprecated( UserDeletionService::class . '::cascade_pending' );
		$svc = \WPMediaVerse\Core\Plugin::container()->get( 'user_deletion' );
		$one = self::factory()->user->create();
		$two = self::factory()->user->create();

		$this->assertFalse( UserDeletionService::cascade_pending( $one ) );
		$svc->purge_member_rows( $one );
		$svc->process_cascade_batch( $two, array( 5, 6 ) );

		$this->assertTrue( UserDeletionService::cascade_pending( $one ) );
		$this->assertTrue( UserDeletionService::cascade_pending( $two ) );
	}
}
