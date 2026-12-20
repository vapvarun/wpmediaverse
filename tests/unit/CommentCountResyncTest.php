<?php
/**
 * The card's comment count stays right however a comment leaves or returns: wp-admin, moderation, trash, spam,
 * delete. Before 2.8.2 only the REST delete recounted, so the app showed "2 comments" over an empty list.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class CommentCountResyncTest extends WP_UnitTestCase {

	private int $media;
	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();
		$this->media  = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'media_type'  => 'image',
				'post_author' => self::factory()->user->create(),
				'title'       => 'Count resync',
				'slug'        => 'count-resync-' . wp_rand(),
				'file_url'    => 'https://example.com/p.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
		// The stats row is created by the first view; seed it as a viewed item has it.
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . 'mvs_media_stats', array( 'media_id' => $this->media, 'views' => 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function stats_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT comments FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", $this->media ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_every_way_out_and_back_recounts(): void {
		$comments = Plugin::container()->get( 'comments' );
		$a        = $comments->add( $this->media, $this->member, 'Top a' );
		$b        = $comments->add( $this->media, $this->member, 'Top b' );
		$c        = $comments->add( $this->media, $this->member, 'Top c' );
		$d        = $comments->add( $this->media, $this->member, 'Top d' );
		$r1       = $comments->add( $this->media, $this->member, 'Reply one', $a );
		$comments->add( $this->media, $this->member, 'Reply two', $a );

		$this->assertSame( 6, $this->stats_count(), 'Top-level and replies are counted.' );

		wp_set_comment_status( $d, 'hold' );
		$this->assertSame( 5, $this->stats_count(), 'Unapprove' );

		wp_trash_comment( $c );
		$this->assertSame( 4, $this->stats_count(), 'Trash' );

		wp_spam_comment( $b );
		$this->assertSame( 3, $this->stats_count(), 'Spam' );

		wp_delete_comment( $r1, true );
		$this->assertSame( 2, $this->stats_count(), 'Delete outside REST' );

		wp_set_comment_status( $d, 'approve' );
		$this->assertSame( 3, $this->stats_count(), 'Approve again' );
	}
}
