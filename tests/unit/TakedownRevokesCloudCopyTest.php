<?php
/**
 * A taken-down item loses its CDN copy, not only its local file names.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

/**
 * Rejecting, flagging or trashing a public cloud item queues the trip home that deletes the CDN copy.
 */
class TakedownRevokesCloudCopyTest extends WP_UnitTestCase {

	private const JOB = 'mvs_cloud_repatriate_media';

	/**
	 * Whether a repatriation job for the media is pending (its arguments also carry the original paths and the rotate flag).
	 *
	 * @param int $media_id Media id.
	 * @return bool
	 */
	private function job_queued( int $media_id ): bool {
		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => self::JOB,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		) as $action_id ) {
			$args = \ActionScheduler::store()->fetch_action( $action_id )->get_args()[0] ?? array();
			if ( (int) ( $args['media_id'] ?? 0 ) === $media_id && ! empty( $args['rotate'] ) === true ) {
				return true;
			}
		}
		return false;
	}

	public function test_takedown_queues_cloud_repatriation_only_on_a_cloud_driver(): void {
		update_option( 'mvs_storage_driver', 'local' );
		do_action( 'mvs_moderation_changed', 9101, 'rejected', 'approved', 1 );
		$this->assertFalse( $this->job_queued( 9101 ), 'Local storage has no cloud copy to bring home.' );

		update_option( 'mvs_storage_driver', 'bunnycdn' );
		do_action( 'mvs_moderation_changed', 9102, 'rejected', 'approved', 1 );
		do_action( 'mvs_media_flagged', 9103, array() );
		do_action( 'mvs_media_trashed', 9104, 1, '' );
		do_action( 'mvs_moderation_changed', 9105, 'rejected', 'pending', 1 );

		$this->assertTrue( $this->job_queued( 9102 ), 'A rejected approved item is brought home.' );
		$this->assertTrue( $this->job_queued( 9103 ), 'A flagged item is brought home.' );
		$this->assertTrue( $this->job_queued( 9104 ), 'A trashed item is brought home.' );
		$this->assertFalse( $this->job_queued( 9105 ), 'An item that was never approved was never public.' );
	}

	/**
	 * What Action Scheduler really hands the hook: it spreads the stored arguments (do_action_ref_array), so the job
	 * must be stored as ONE array. Before 2.7.1 was fixed the handler received the media id alone, and the paths,
	 * the rotate flag and the attempt number were lost: the CDN copy kept its old names and the retry never ended.
	 */
	public function test_the_job_arrives_with_its_paths_rotate_and_attempt(): void {
		update_option( 'mvs_storage_driver', 'bunnycdn' );
		do_action( 'mvs_moderation_changed', 9201, 'rejected', 'approved', 1 );

		$stored = null;
		foreach ( as_get_scheduled_actions(
			array(
				'hook'     => self::JOB,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			),
			'ids'
		) as $action_id ) {
			$args = \ActionScheduler::store()->fetch_action( $action_id )->get_args();
			if ( 9201 === (int) ( $args[0]['media_id'] ?? 0 ) ) {
				$stored = $args;
			}
		}
		$this->assertNotNull( $stored, 'The job must be stored as one array argument.' );

		// Exactly what ActionScheduler_Action::execute() does.
		$seen = null;
		add_action(
			self::JOB,
			static function () use ( &$seen ) {
				$seen = func_get_args();
			},
			1,
			10
		);
		remove_all_actions( self::JOB, 10 );
		do_action_ref_array( self::JOB, array_values( $stored ) );

		$job = \WPMediaVerse\Services\UploadService::repatriation_job_args( ...$seen );
		$this->assertSame( 9201, $job['media_id'] );
		$this->assertTrue( $job['rotate'], 'A take-down rotates the local names.' );
		$this->assertSame( 1, $job['attempt'] );
		$this->assertIsArray( $job['paths'] );
	}

	public function test_a_job_queued_by_the_earlier_build_still_runs(): void {
		$job = \WPMediaVerse\Services\UploadService::repatriation_job_args( 77, array( 'a/b.jpg' ), true, 2 );

		$this->assertSame( 77, $job['media_id'] );
		$this->assertSame( array( 'a/b.jpg' ), $job['paths'] );
		$this->assertTrue( $job['rotate'] );
		$this->assertSame( 2, $job['attempt'] );
	}

	/**
	 * A delete the old storage refuses is not "done": a later try is scheduled with a longer wait each time, six tries
	 * in all, and the last one logs instead of looping for ever.
	 */
	public function test_a_refused_cloud_delete_is_retried_later_and_the_tries_are_bounded(): void {
		$cloud = new class() extends \WPMediaVerse\Services\LocalDriver {
			/**
			 * A storage that refuses every delete.
			 *
			 * @param string $path Path.
			 * @return bool
			 */
			public function delete( string $path ): bool {
				return false;
			}
		};
		add_filter(
			'mvs_storage_driver',
			static function ( $driver, $slug ) use ( $cloud ) {
				return 'fakecloud' === $slug ? $cloud : $driver;
			},
			10,
			2
		);
		update_option( 'mvs_storage_driver', 'fakecloud' );

		$pending = function () {
			$out = array();
			foreach ( as_get_scheduled_actions(
				array(
					'hook'     => self::JOB,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				),
				'ids'
			) as $id ) {
				$out[] = \ActionScheduler::store()->fetch_action( $id )->get_args()[0] ?? array();
			}
			return $out;
		};

		\WPMediaVerse\Services\UploadService::run_cloud_repatriation( 9301, array( 'old/name.jpg' ), false, 1, true );
		$jobs = array_values(
			array_filter(
				$pending(),
				static function ( $j ) {
					return 9301 === (int) ( $j['media_id'] ?? 0 );
				}
			)
		);
		$this->assertCount( 1, $jobs, 'The refused delete is queued for another try.' );
		$this->assertSame( 2, $jobs[0]['attempt'] );
		$this->assertTrue( $jobs[0]['exact'], 'The retry deletes exactly the objects still there.' );
		$this->assertSame( array( 'old/name.jpg' ), $jobs[0]['paths'] );

		\WPMediaVerse\Services\UploadService::run_cloud_repatriation( 9302, array( 'old/name.jpg' ), false, 6, true );
		$more = array_filter(
			$pending(),
			static function ( $j ) {
				return 9302 === (int) ( $j['media_id'] ?? 0 );
			}
		);
		$this->assertCount( 0, $more, 'After the sixth try nothing more is queued.' );
	}
}
