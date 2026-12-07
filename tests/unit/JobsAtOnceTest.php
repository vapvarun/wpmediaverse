<?php
/**
 * Jobs::at_once(): one waiting copy even when two requests schedule at the same moment.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Jobs;

/**
 * The check-then-schedule race, replayed by inserting a competing row just before our own insert runs.
 */
class JobsAtOnceTest extends WP_UnitTestCase {

	private const HOOK = 'mvs_test_at_once';

	/**
	 * The store a migrated site runs. The test bootstrap's hybrid store does "unique" as a read then a write, so it
	 * would hide the atomic insert this class relies on.
	 *
	 * @var \ActionScheduler_Store|null
	 */
	private $was;

	public function set_up(): void {
		parent::set_up();
		$slot      = new \ReflectionProperty( \ActionScheduler_Store::class, 'store' );
		$this->was = $slot->getValue();
		$slot->setValue( null, new \ActionScheduler_DBStore() );
	}

	public function tear_down(): void {
		remove_all_filters( 'query' );
		as_unschedule_all_actions( self::HOOK );
		( new \ReflectionProperty( \ActionScheduler_Store::class, 'store' ) )->setValue( null, $this->was );
		parent::tear_down();
	}

	/**
	 * Before our INSERT reaches the database, another request's copy lands (once).
	 */
	public static function race_with_another_request( string $hook ): void {
		$fired = false;
		add_filter(
			'query',
			static function ( $sql ) use ( &$fired, $hook ) {
				global $wpdb;
				if ( ! $fired && 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, $wpdb->prefix . 'actionscheduler_actions' ) && false !== strpos( $sql, $hook ) ) {
					$fired = true;
					as_schedule_single_action( time() + HOUR_IN_SECONDS, $hook, array(), Jobs::GROUP );
				}
				return $sql;
			}
		);
	}

	private function pending(): int {
		return count( as_get_scheduled_actions( array( 'hook' => self::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => -1 ), 'ids' ) );
	}

	public function test_two_requests_scheduling_at_once_leave_one_copy(): void {
		self::race_with_another_request( self::HOOK );

		$this->assertTrue( Jobs::at_once( time() + HOUR_IN_SECONDS, self::HOOK ) );

		$this->assertSame( 1, $this->pending(), 'Both requests queued a copy.' );
	}

	public function test_the_old_check_then_schedule_shape_double_queues(): void {
		self::race_with_another_request( self::HOOK );

		if ( ! Jobs::is_pending( self::HOOK ) ) {
			Jobs::at( time() + HOUR_IN_SECONDS, self::HOOK );
		}

		$this->assertSame( 2, $this->pending(), 'The race this test replays did not happen; the test above proves nothing.' );
	}

	public function test_a_job_can_re_arm_itself_while_its_own_copy_runs(): void {
		$id = as_schedule_single_action( time() - 1, self::HOOK, array(), Jobs::GROUP );
		\ActionScheduler::store()->log_execution( $id );

		$this->assertTrue( Jobs::at_once( time() + HOUR_IN_SECONDS, self::HOOK ) );
		$this->assertSame( 1, $this->pending() );
	}
}
