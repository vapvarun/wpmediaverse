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
use WPMediaVerse\Social\CommentService;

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
		$wpdb->insert(
			$wpdb->prefix . 'mvs_media_stats',
			array(
				'media_id' => $this->media,
				'views'    => 1,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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

	private function set_stored( int $media_id, int $count ): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'mvs_media_stats', array( 'comments' => $count ), array( 'media_id' => $media_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function stored( int $media_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT comments FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", $media_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_the_repair_fixes_counts_left_stale_before_the_fix_across_batches(): void {
		$comments = Plugin::container()->get( 'comments' );
		$parent   = $comments->add( $this->media, $this->member, 'Top' );
		$comments->add( $this->media, $this->member, 'Reply', $parent );
		$held = $comments->add( $this->media, $this->member, 'Held' );
		wp_set_comment_status( $held, 'hold' );

		// A second item with no comments, after the first in id order.
		$other = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'media_type'  => 'image',
				'post_author' => $this->member,
				'title'       => 'Empty',
				'slug'        => 'empty-' . wp_rand(),
				'file_url'    => 'https://example.com/e.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'mvs_media_stats',
			array(
				'media_id' => $other,
				'views'    => 1,
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// What a site carries from before 2.8.2: counts no recount touched.
		$this->set_stored( $this->media, 7 );
		$this->set_stored( $other, 1 );

		// Batch size 1 proves the cursor carries across batches.
		$cursor = $this->media - 1;
		$fixed  = 0;
		do {
			$batch  = CommentService::recount_batch( $cursor, 1 );
			$fixed += $batch['fixed'];
			$cursor = $batch['last_id'];
		} while ( $cursor < $other && 1 === $batch['scanned'] );

		$this->assertSame( 2, $this->stored( $this->media ), 'Approved top-level comment plus reply; the held one is not counted.' );
		$this->assertSame( 0, $this->stored( $other ), 'The empty-list item no longer says 1 comment.' );
		$this->assertSame( 2, $fixed );

		$again = CommentService::recount_batch( $this->media - 1, 2 );
		$this->assertSame( 0, $again['fixed'], 'A re-run writes nothing on healthy rows.' );
	}

	public function test_the_job_repairs_every_batch_when_run(): void {
		$this->set_stored( $this->media, 9 );

		CommentService::recount_job( $this->media - 1 );

		$this->assertSame( 0, $this->stored( $this->media ) );
	}

	public function test_a_never_viewed_item_gets_its_count_on_the_first_comment(): void {
		global $wpdb;
		$wpdb->delete( $wpdb->prefix . 'mvs_media_stats', array( 'media_id' => $this->media ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		Plugin::container()->get( 'comments' )->add( $this->media, $this->member, 'First' );

		$this->assertSame( 1, $this->stored( $this->media ) );
	}

	public function test_the_repair_creates_the_missing_row_of_a_never_viewed_item_with_comments(): void {
		$comments = Plugin::container()->get( 'comments' );
		$comments->add( $this->media, $this->member, 'One' );
		$comments->add( $this->media, $this->member, 'Two' );
		global $wpdb;
		// What a site carries from before 2.8.2: comments, but no stats row.
		$wpdb->delete( $wpdb->prefix . 'mvs_media_stats', array( 'media_id' => $this->media ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$batch = CommentService::recount_batch( $this->media - 1, 1 );

		$this->assertSame( 1, $batch['fixed'] );
		$this->assertSame( 2, $this->stored( $this->media ) );
	}

	public function test_a_failed_query_writes_nothing_and_says_so(): void {
		global $wpdb;
		$wpdb->replace( $wpdb->prefix . 'mvs_media_stats', array( 'media_id' => $this->media, 'comments' => 7 ) );
		$stored = fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT comments FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", $this->media ) );
		$break  = static fn( $sql ) => str_contains( $sql, 'COUNT(*) AS total' ) ? 'SELECT nope FROM mvs_no_such_table' : $sql;

		$quiet = $wpdb->suppress_errors();
		add_filter( 'query', $break );
		$batch = CommentService::recount_batch( $this->media - 1, 1 );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $quiet );

		$this->assertNotEmpty( $batch['error'] );
		$this->assertSame( 7, $stored(), 'A failed count must not be stored as 0.' );
		$this->assertContains( CommentService::RECOUNT_HOOK, \WPMediaVerse\Core\Deactivator::STATE_JOB_HOOKS, 'The one-time repair must survive a deactivate.' );

		CommentService::recount_batch( $this->media - 1, 1 );
		$this->assertNotSame( 7, $stored(), 'With the database back, the count is repaired.' );
	}
}
