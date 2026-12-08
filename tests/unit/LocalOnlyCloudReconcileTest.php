<?php
/**
 * Local-only files (documents) never enter the cloud sync or repatriation jobs.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Jobs;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\UploadService;

/**
 * UploadService::reconcile_cloud() and run_cloud_repatriation() for a file in a local-only tree.
 */
class LocalOnlyCloudReconcileTest extends WP_UnitTestCase {

	private int $doc;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'mvs_local_only_path_prefixes', array( $this, 'prefixes' ) );
		update_option( 'mvs_storage_driver', 'bunnycdn' );
		$this->doc = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Local-only doc',
				'post_author'       => self::factory()->user->create(),
				'media_type'        => 'document',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'members',
				'file_path'         => 'wpmediaverse-documents/abc/2026/12/doc.pdf',
				// A delivery link, not an uploads URL: the shape that read as "on cloud".
				'file_url'          => home_url( '/?mvs_doc=1' ),
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'mvs_local_only_path_prefixes', array( $this, 'prefixes' ) );
		as_unschedule_all_actions( 'mvs_cloud_repatriate_media' );
		as_unschedule_all_actions( 'mvs_cloud_sync_media' );
		delete_option( 'mvs_storage_driver' );
		parent::tear_down();
	}

	public function prefixes(): array {
		return array( 'wpmediaverse-documents' );
	}

	public function test_a_privacy_change_queues_neither_job(): void {
		UploadService::reconcile_cloud( $this->doc );
		Plugin::container()->get( 'media_repository' )->set( $this->doc, 'privacy', 'public' );
		UploadService::reconcile_cloud( $this->doc );

		$this->assertFalse( Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'A local-only document was queued to come home from the cloud.' );
		$this->assertFalse( Jobs::is_pending( 'mvs_cloud_sync_media' ), 'A local-only document was queued for the cloud.' );
	}

	public function test_going_private_and_a_takedown_queue_nothing(): void {
		Plugin::container()->get( 'media_repository' )->set( $this->doc, 'privacy', 'public' );
		as_unschedule_all_actions( 'mvs_cloud_repatriate_media' );

		// The privacy listener and MediaFileRotator::take_down() both call this directly.
		UploadService::queue_cloud_repatriation( $this->doc );
		UploadService::queue_cloud_repatriation( $this->doc, true );

		$this->assertFalse( Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'A local-only document was queued to come home.' );
	}

	public function test_an_ordinary_photo_going_private_still_comes_home(): void {
		$photo = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Cloud photo',
				'post_author' => self::factory()->user->create(),
				'media_type'  => 'image',
				'status'      => 'publish',
				'privacy'     => 'private',
				'file_path'   => '2026/12/photo.jpg',
			)
		);

		UploadService::queue_cloud_repatriation( $photo );

		$this->assertTrue( Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'The local-only guard must not stop a real photo leaving the CDN.' );
	}

	public function test_an_already_queued_repatriation_ends_without_a_retry(): void {
		UploadService::run_cloud_repatriation( $this->doc, array( 'wpmediaverse-documents/abc/2026/12/doc.pdf' ), false, 1, false );

		$this->assertFalse( Jobs::is_pending( 'mvs_cloud_repatriate_media' ), 'skipped-local-only was retried as a cloud failure.' );
	}
}
