<?php
/**
 * Deleting a post deletes every photo or file in it, and their activity.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class DeleteWholePostTest extends WP_UnitTestCase {

	private int $owner;

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->owner = self::factory()->user->create( array( 'role' => 'author' ) );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
	}

	public function tear_down(): void {
		\WPMediaVerse\Repository\MediaRepository::reset_test_cache();
		parent::tear_down();
	}

	private function item( int $author, string $group, int $position ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'title'             => 'Post item',
				'post_author'       => $author,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'public',
				'file_path'         => '2026/12/post.jpg',
				'file_type'         => 'image/jpeg',
				'slug'              => 'post-' . wp_generate_password( 8, false, false ),
			)
		);
		if ( '' !== $group ) {
			$repo->set( $id, 'media_group', $group );
			$repo->set( $id, 'group_position', (string) $position );
		}
		Plugin::container()->get( 'activity' )->record( $author, 'media_upload', $id );
		return $id;
	}

	private function activity_count( array $ids ): int {
		global $wpdb;
		$in = implode( ',', array_map( 'intval', $ids ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_activity WHERE media_id IN ($in)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	private ?\WP_REST_Response $last = null;

	private function delete( int $id, bool $whole ): int {
		$req = new WP_REST_Request( 'DELETE', '/mvs/v1/media/' . $id );
		if ( $whole ) {
			$req->set_param( 'whole_post', true );
		}
		$this->last = rest_do_request( $req );
		return $this->last->get_status();
	}

	public function test_deleting_a_post_deletes_every_item_and_its_activity(): void {
		$a    = $this->item( $this->owner, 'g-whole', 0 );
		$b    = $this->item( $this->owner, 'g-whole', 1 );
		$solo = $this->item( $this->owner, '', 0 );
		$this->assertSame( 2, $this->activity_count( array( $a, $b ) ) );

		wp_set_current_user( $this->owner );
		$this->assertSame( 200, $this->delete( $a, true ) );
		$this->assertSame( array( $a, $b ), $this->last->get_data()['deleted'], 'The page is told every tile of the post to take away.' );

		$repo = Plugin::container()->get( 'media_repository' );
		$this->assertFalse( $repo->exists( $a ) );
		$this->assertFalse( $repo->exists( $b ), 'The second photo of the post is deleted with it.' );
		$this->assertSame( 0, $this->activity_count( array( $a, $b ) ) );
		$this->assertTrue( $repo->exists( $solo ), 'Another post stays.' );
	}

	public function test_deleting_one_item_keeps_the_rest_and_drops_its_activity(): void {
		$a = $this->item( $this->owner, 'g-one', 0 );
		$b = $this->item( $this->owner, 'g-one', 1 );

		wp_set_current_user( $this->owner );
		$this->assertSame( 204, $this->delete( $a, false ) );

		$repo = Plugin::container()->get( 'media_repository' );
		$this->assertFalse( $repo->exists( $a ) );
		$this->assertSame( 0, $this->activity_count( array( $a ) ) );
		$this->assertTrue( $repo->exists( $b ) );
		$this->assertSame( 1, $this->activity_count( array( $b ) ) );
	}

	public function test_a_post_never_reaches_another_authors_item(): void {
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$a      = $this->item( $this->owner, 'g-shared', 0 );
		$theirs = $this->item( $other, 'g-shared', 1 );

		wp_set_current_user( $this->owner );
		$this->assertSame( 200, $this->delete( $a, true ) );
		$this->assertSame( array( $a ), $this->last->get_data()['deleted'], 'Another author\'s item is never named as deleted.' );
		$this->assertTrue( Plugin::container()->get( 'media_repository' )->exists( $theirs ) );
	}

	public function test_group_ids_by_status_and_author_in_position_order(): void {
		$other  = self::factory()->user->create( array( 'role' => 'author' ) );
		$b      = $this->item( $this->owner, 'g-ids', 1 );
		$a      = $this->item( $this->owner, 'g-ids', 0 );
		$draft  = $this->item( $this->owner, 'g-ids', 2 );
		$theirs = $this->item( $other, 'g-ids', 3 );
		$repo   = Plugin::container()->get( 'media_repository' );
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'mvs_media_index', array( 'status' => 'draft' ), array( 'media_id' => $draft ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( array( $a, $b, $theirs ), $repo->get_group_media_ids( 'g-ids' ), 'Default: published, any author, by position.' );
		$this->assertSame( array( $a, $b, $draft ), $repo->get_group_media_ids( 'g-ids', '', $this->owner ), 'Any status, one author.' );
		$this->assertSame( array( $b, $a, $draft ), $repo->post_media_ids( $b ), 'The post: the item first, then its own gallery.' );
	}
}
