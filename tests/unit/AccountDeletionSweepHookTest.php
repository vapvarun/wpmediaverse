<?php
/**
 * 2.8.0: due account deletions are swept by the daily maintenance job only.
 *
 * The old `mvs_process_account_deletions` cron hook is no longer scheduled by
 * anything, so its listener was dead; deactivation and uninstall still clear
 * an event a pre-2.8.0 site may have left behind.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Deactivator;
use WPMediaVerse\Core\Maintenance;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\AccountDeletionService;

class AccountDeletionSweepHookTest extends WP_UnitTestCase {

	public function test_sweep_runs_on_the_maintenance_job_only(): void {
		$service = Plugin::container()->get( 'account_deletion' );

		$this->assertNotFalse( has_action( Maintenance::HOOK, array( $service, 'process_due' ) ) );
		$this->assertFalse( has_action( AccountDeletionService::CRON_HOOK, array( $service, 'process_due' ) ) );
	}

	public function test_a_left_over_event_is_still_cleared(): void {
		$this->assertContains( AccountDeletionService::CRON_HOOK, Deactivator::CRON_HOOKS );
	}
}
