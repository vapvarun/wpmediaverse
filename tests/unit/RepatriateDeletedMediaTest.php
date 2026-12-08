<?php
/**
 * A repatriation queued for media that has since been deleted ends quietly.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Jobs;
use WPMediaVerse\Services\UploadService;

/**
 * UploadService::run_cloud_repatriation() for a media row that no longer exists.
 */
class RepatriateDeletedMediaTest extends WP_UnitTestCase {

	public function tear_down(): void {
		as_unschedule_all_actions( 'mvs_cloud_repatriate_media' );
		delete_option( 'mvs_storage_driver' );
		parent::tear_down();
	}

	public function test_a_deleted_media_is_not_retried_or_reported_as_leaking(): void {
		update_option( 'mvs_storage_driver', 'bunnycdn' );

		UploadService::run_cloud_repatriation( 987654321, array( '2026/12/gone.jpg' ), false, 1, false );

		$this->assertFalse( Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'A deleted media was queued for five more tries.' );
	}

	public function test_a_delete_only_retry_still_runs_without_the_row(): void {
		// The objects an exact retry holds are pre-rotation names the delete never knew about; they still go.
		update_option( 'mvs_storage_driver', 'no-such-driver' );

		UploadService::run_cloud_repatriation( 987654321, array( '2026/12/old-name.jpg' ), false, 1, true );

		$this->assertTrue( Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'An unresolved delete-only retry must keep trying.' );
	}
}
