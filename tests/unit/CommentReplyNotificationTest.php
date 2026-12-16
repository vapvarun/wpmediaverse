<?php
/**
 * A reply tells the member whose comment it answers, once, and never the media owner twice.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class CommentReplyNotificationTest extends WP_UnitTestCase {

	private int $owner;
	private int $commenter;
	private int $replier;
	private int $media;

	public function set_up(): void {
		parent::set_up();
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
		$this->owner     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->commenter = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->replier   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->media     = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Reply probe',
				'post_author'       => $this->owner,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'public',
				'file_path'         => '2026/12/reply.jpg',
				'file_type'         => 'image/jpeg',
				'slug'              => 'reply-probe-' . wp_generate_password( 10, false, false ),
			)
		);
	}

	private function notices( int $user_id, string $type ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications WHERE user_id = %d AND type = %s AND media_id = %d", $user_id, $type, $this->media ) );
	}

	public function test_a_reply_notifies_the_parent_comment_author(): void {
		$comments = Plugin::container()->get( 'comments' );
		$parent   = (int) $comments->add( $this->media, $this->commenter, 'First!' );
		$comments->add( $this->media, $this->replier, 'Nice point', $parent );

		$this->assertSame( 1, $this->notices( $this->commenter, 'comment_reply' ), 'The commenter hears about the reply.' );
		$this->assertSame( 2, $this->notices( $this->owner, 'media_comment' ), 'The owner hears about both comments as comments.' );
		$this->assertSame( 0, $this->notices( $this->owner, 'comment_reply' ), 'The owner is never told twice.' );
	}

	public function test_no_reply_notice_for_self_or_owner(): void {
		$comments = Plugin::container()->get( 'comments' );
		$own      = (int) $comments->add( $this->media, $this->commenter, 'Mine' );
		$comments->add( $this->media, $this->commenter, 'Replying to myself', $own );
		$by_owner = (int) $comments->add( $this->media, $this->owner, 'Owner here' );
		$comments->add( $this->media, $this->replier, 'Hi owner', $by_owner );

		$this->assertSame( 0, $this->notices( $this->commenter, 'comment_reply' ) );
		$this->assertSame( 0, $this->notices( $this->owner, 'comment_reply' ) );
	}
}
