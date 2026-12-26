<?php
/**
 * The activity feed does not list taken-down media.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class ActivityFeedLifecycleTest extends WP_UnitTestCase {

	/**
	 * Media ids in the feed as a viewer.
	 *
	 * @param int $viewer Viewer.
	 * @return int[]
	 */
	private function feed_media_ids( int $viewer ): array {
		wp_set_current_user( $viewer );
		$feed = Plugin::container()->get( 'activity' )->get_feed( array( 'scope' => 'public', 'per_page' => 50 ) );
		return array_map( static fn( $a ) => (int) ( is_array( $a ) ? $a['media_id'] : $a->media_id ), (array) $feed['activities'] );
	}

	public function test_type_lists_only_that_kind_however_many_others_are_newer(): void {
		$owner  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Plugin::container()->get( 'follows' )->follow( $viewer, $owner );
		$media    = Plugin::container()->get( 'media_repository' )->insert( array( 'title' => 'Forest', 'post_author' => $owner, 'status' => 'publish', 'media_type' => 'image', 'privacy' => 'public', 'moderation_status' => 'approved' ) );
		$activity = Plugin::container()->get( 'activity' );
		$activity->record( $owner, 'media_upload', $media, 0, '', '2026-01-01 00:00:00' );
		$activity->record( $owner, 'media_reaction', $media );
		$activity->record( $owner, 'media_comment', $media );
		wp_set_current_user( $viewer );

		$ask = static function ( array $params ): \WP_REST_Response {
			$request = new \WP_REST_Request( 'GET', '/mvs/v1/feed' );
			$request->set_query_params( array( 'scope' => 'following', 'per_page' => 1 ) + $params );
			return rest_do_request( $request );
		};
		$uploads = $ask( array( 'type' => 'media_upload' ) );
		$this->assertSame( array( 'media_upload' ), array_column( $uploads->get_data(), 'type' ) );
		$this->assertSame( 1, (int) $uploads->get_headers()['X-WP-Total'] );
		$this->assertNotSame( 'media_upload', $ask( array() )->get_data()[0]['type'], 'Without a type the newest activity comes first.' );
		$this->assertSame( 400, $ask( array( 'type' => 'nonsense' ) )->get_status() );
	}

	public function test_rejected_media_is_not_in_the_feed_but_its_pending_owner_sees_it(): void {
		$owner = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$repo  = Plugin::container()->get( 'media_repository' );

		$rejected = $repo->insert( array( 'title' => 'Rejected', 'post_author' => $owner, 'status' => 'publish', 'media_type' => 'image', 'privacy' => 'public', 'moderation_status' => 'rejected' ) );
		$pending  = $repo->insert( array( 'title' => 'Pending', 'post_author' => $owner, 'status' => 'publish', 'media_type' => 'image', 'privacy' => 'public', 'moderation_status' => 'pending' ) );
		$activity = Plugin::container()->get( 'activity' );
		$activity->record( $owner, 'media_upload', $rejected );
		$activity->record( $owner, 'media_upload', $pending );
		$this->assertNotFalse( $activity->record( $owner, 'media_upload', $repo->insert( array( 'title' => 'Control', 'post_author' => $owner, 'status' => 'publish', 'media_type' => 'image', 'privacy' => 'public', 'moderation_status' => 'approved' ) ) ) );

		$seen = $this->feed_media_ids( $other );
		$this->assertNotContains( $rejected, $seen );
		$this->assertNotContains( $pending, $seen );
		$this->assertContains( $pending, $this->feed_media_ids( $owner ), 'An owner still sees their own pending upload.' );
	}
}
