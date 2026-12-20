<?php
/**
 * A public story-only item is readable by id only while its story is live.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * GET mvs/v1/media/{id} once served a public story after it expired. The
 * viewable rule is Pro's (StoryService::status_viewable); this test registers
 * the same rule itself so it does not depend on Pro's Stories toggle.
 */
class StoryStatusReadLeakTest extends WP_UnitTestCase {

	private int $author;
	private int $follower;
	private int $media;

	public function set_up(): void {
		parent::set_up();
		$repo           = Plugin::container()->get( 'media_repository' );
		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->follower = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Plugin::container()->get( 'follows' )->follow( $this->follower, $this->author );
		$this->media = (int) $repo->insert(
			array(
				'title'             => 'Leak probe',
				'slug'              => 'leak-probe-' . wp_rand(),
				'post_author'       => $this->author,
				'status'            => 'story',
				'moderation_status' => 'approved',
				'media_type'        => 'image',
				'privacy'           => 'public',
			)
		);
		$repo->set( $this->media, 'is_story', '1' );
		$repo->set( $this->media, 'story_only', '1' );
		add_filter( 'mvs_story_status_viewable', array( $this, 'live_story' ), 10, 2 );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_story_status_viewable', array( $this, 'live_story' ), 10 );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * The same rule Pro answers with: live while is_story=1 and the expiry is ahead.
	 *
	 * @param bool $viewable Incoming.
	 * @param int  $media_id Media id.
	 */
	public function live_story( $viewable, $media_id ): bool {
		$repo = Plugin::container()->get( 'media_repository' );
		return (bool) $viewable || ( '1' === (string) $repo->get( (int) $media_id, 'is_story' ) && strtotime( (string) $repo->get( (int) $media_id, 'story_expires_at' ) ) > time() );
	}

	private function expires_in( int $seconds ): void {
		Plugin::container()->get( 'media_repository' )->set( $this->media, 'story_expires_at', gmdate( 'Y-m-d H:i:s', time() + $seconds ) );
		Plugin::container()->get( 'privacy' )->flush_cache();
	}

	private function status_as( int $user_id ): int {
		wp_set_current_user( $user_id );
		Plugin::container()->get( 'privacy' )->flush_cache();
		return rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/media/' . $this->media ) )->get_status();
	}

	public function test_an_expired_public_story_is_404_for_a_guest_and_a_follower(): void {
		$this->expires_in( -HOUR_IN_SECONDS );

		$this->assertSame( 404, $this->status_as( 0 ), 'A guest read an expired story by id.' );
		$this->assertSame( 404, $this->status_as( $this->follower ), 'A follower read an expired story by id.' );
	}

	public function test_a_live_story_is_readable_by_a_follower(): void {
		$this->expires_in( HOUR_IN_SECONDS );

		$this->assertSame( 200, $this->status_as( $this->follower ) );
	}

	public function test_the_author_reads_their_story_after_expiry(): void {
		$this->expires_in( -HOUR_IN_SECONDS );

		$this->assertSame( 200, $this->status_as( $this->author ) );
	}
}
