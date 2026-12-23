<?php
/**
 * Deactivating unhooks our bundled Action Scheduler's shutdown dispatch, so
 * `wp plugin uninstall --deactivate` (one process) never loads a class from the deleted files.
 *
 * @package WPMediaVerse\Tests
 */

class DeactivateQueueRunnerTest extends WP_UnitTestCase {

	public function test_bundled_queue_runner_no_longer_dispatches_on_shutdown(): void {
		$file = wp_normalize_path( (string) ( new ReflectionClass( 'ActionScheduler_QueueRunner' ) )->getFileName() );
		if ( ! str_starts_with( $file, wp_normalize_path( MVS_PLUGIN_DIR . 'libs/' ) ) ) {
			$this->markTestSkipped( 'Another plugin\'s Action Scheduler is loaded; ours is not the one to unhook.' );
		}
		$runner = ActionScheduler_QueueRunner::instance();
		add_action( 'shutdown', array( $runner, 'maybe_dispatch_async_request' ) );

		do_action( 'deactivate_' . MVS_PLUGIN_BASENAME ); // as WordPress deactivates

		$this->assertFalse( has_action( 'shutdown', array( $runner, 'maybe_dispatch_async_request' ) ) );
	}
}
