<?php
/**
 * A cloud photo made private comes home under a new file name.
 *
 * Without the rotation the file returned under its old random name, so the
 * old site-origin URL served it again after the CDN copy was gone (#43084).
 *
 * @package WPMediaVerse
 */

use WPMediaVerse\Core\Plugin;

class PrivacyRepatriationRotatesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'mvs_storage_driver', 'bunnycdn' );
	}

	public function tear_down(): void {
		as_unschedule_all_actions( 'mvs_cloud_repatriate_media' );
		delete_option( 'mvs_storage_driver' );
		parent::tear_down();
	}

	private function photo( string $privacy ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Cloud photo',
				'post_author' => self::factory()->user->create(),
				'media_type'  => 'image',
				'status'      => 'publish',
				'privacy'     => $privacy,
				'file_path'   => '2026/12/a1b2c3d4e5f60718.jpg',
			)
		);
	}

	/**
	 * The queued repatriation jobs for one media item.
	 *
	 * @return array<int, array> Job args.
	 */
	private function queued_jobs( int $media_id ): array {
		$jobs = array();
		foreach ( as_get_scheduled_actions( array( 'hook' => 'mvs_cloud_repatriate_media', 'status' => 'pending' ) ) as $action ) {
			$args = $action->get_args();
			$job  = is_array( $args[0] ?? null ) ? $args[0] : array();
			if ( (int) ( $job['media_id'] ?? 0 ) === $media_id ) {
				$jobs[] = $job;
			}
		}
		return $jobs;
	}

	public function test_public_to_private_queues_a_rotating_repatriation(): void {
		$id = $this->photo( 'private' );

		do_action( 'mvs_media_privacy_changed', $id, 'private', 'public' );

		$jobs = $this->queued_jobs( $id );
		$this->assertCount( 1, $jobs, 'Making a public cloud photo private must bring it home.' );
		$this->assertTrue( ! empty( $jobs[0]['rotate'] ), 'The file must come home under a new name, or its old origin URL serves again.' );
	}

	public function test_a_widening_change_queues_nothing(): void {
		$id = $this->photo( 'public' );

		do_action( 'mvs_media_privacy_changed', $id, 'public', 'private' );

		$this->assertSame( array(), $this->queued_jobs( $id ), 'Private to public has no URL to revoke.' );
	}
}
