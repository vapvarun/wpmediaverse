<?php
/**
 * Daily housekeeping is one recurring row: the old per-sweep events are retired on upgrade, and the one job still
 * fires every sweep under its old hook name.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Maintenance;
use WPMediaVerse\Core\Migrator;
use WPMediaVerse\Services\AccountDeletionService;

/**
 * Core\Maintenance and Migrator v48.
 */
class DailyMaintenanceJobTest extends WP_UnitTestCase {

	private const OLD = array( 'mvs_prune_logs', 'mvs_purge_old_views', AccountDeletionService::CRON_HOOK );

	public function tear_down(): void {
		as_unschedule_all_actions( Maintenance::HOOK );
		foreach ( self::OLD as $hook ) {
			wp_unschedule_hook( $hook );
		}
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_upgrade_retires_the_old_events_and_arms_one_daily_row(): void {
		foreach ( self::OLD as $hook ) {
			wp_schedule_event( time() + 60, 'daily', $hook );
		}
		as_unschedule_all_actions( Maintenance::HOOK );
		update_option( Migrator::VERSION_OPTION, 47 );

		( new Migrator() )->run(); // On a visitor's request: nothing may be scheduled here.
		Maintenance::maybe_arm();
		$this->assertCount(
			0,
			as_get_scheduled_actions(
				array(
					'hook'   => Maintenance::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'A visitor request scheduled.'
		);

		set_current_screen( 'dashboard' ); // The next admin page load arms it.
		Maintenance::maybe_arm();

		foreach ( self::OLD as $hook ) {
			$this->assertFalse( wp_next_scheduled( $hook ), "$hook still polls on its own." );
		}
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => Maintenance::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			)
		);

		Maintenance::arm();
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				array(
					'hook'   => Maintenance::HOOK,
					'status' => \ActionScheduler_Store::STATUS_PENDING,
				),
				'ids'
			),
			'Arming twice made a second row.'
		);
	}

	public function test_the_daily_job_runs_every_sweep(): void {
		$fired = array();
		foreach ( array( 'mvs_prune_logs', 'mvs_purge_old_views' ) as $hook ) {
			add_action(
				$hook,
				static function () use ( &$fired, $hook ) {
					$fired[] = $hook;
				}
			);
		}
		$member = self::factory()->user->create();
		update_user_meta( $member, AccountDeletionService::META_SCHEDULED, time() - 60 );

		do_action( Maintenance::HOOK );

		$this->assertSame( array( 'mvs_prune_logs', 'mvs_purge_old_views' ), $fired );
		// A deletion asked for before 2.8.3 moves to the wait, keeping its date: the delete job is queued.
		$this->assertGreaterThan( 0, AccountDeletionService::delete_after( $member ), 'A deletion that fell due was not carried on.' );
		$this->assertNotFalse( as_next_scheduled_action( AccountDeletionService::ERASE_HOOK, array( $member, get_current_blog_id() ) ) );
	}
}
