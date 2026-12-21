<?php
/**
 * Feed items carry one preview comment: the newest top-level comment the viewer may see.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class PreviewCommentTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		do_action( 'rest_api_init' );
	}

	private function media( int $author ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'PC ' . wp_generate_password( 8, false, false ),
				'post_author' => $author,
				'media_type'  => 'image',
				'file_type'   => 'image/jpeg',
				'file_path'   => '2026/12/pc.jpg',
				'privacy'     => 'public',
			)
		);
	}

	/** @return array<int, mixed> media id => preview_comment, from the GET /mvs/v1/media listing. */
	private function previews( int $viewer, int $author ): array {
		wp_set_current_user( $viewer );
		$r = new WP_REST_Request( 'GET', '/mvs/v1/media' );
		$r->set_query_params(
			array(
				'author'   => $author,
				'per_page' => 20,
				'orderby'  => 'date',
			)
		);
		$out = array();
		foreach ( (array) rest_do_request( $r )->get_data() as $row ) {
			$this->assertArrayHasKey( 'preview_comment', $row, 'Every feed item carries the field.' );
			$out[ (int) $row['id'] ] = $row['preview_comment'];
		}
		return $out;
	}

	public function test_newest_visible_comment_with_blocks_skipped_and_trimmed(): void {
		$author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$viewer   = self::factory()->user->create( array( 'role' => 'author' ) );
		$friend   = self::factory()->user->create(
			array(
				'role'         => 'author',
				'display_name' => 'Friend',
			)
		);
		$blocked  = self::factory()->user->create( array( 'role' => 'author' ) );
		$comments = Plugin::container()->get( 'comments' );

		$with    = $this->media( $author );
		$without = $this->media( $author );
		$comments->add( $with, $friend, str_repeat( 'Long words here. ', 20 ) );
		sleep( 1 ); // Newest by comment_date_gmt.
		$comments->add( $with, $blocked, 'From a blocked member' );
		Plugin::container()->get( 'reports' )->block_user( $viewer, $blocked );

		$got = $this->previews( $viewer, $author );
		$this->assertNull( $got[ $without ], 'No comment: null.' );
		$this->assertSame( 'Friend', $got[ $with ]['author_name'], 'The blocked member is skipped for the next newest.' );
		$this->assertLessThanOrEqual( 141, mb_strlen( $got[ $with ]['content'] ), 'Trimmed to 140 plus the ellipsis.' );

		// The block hides both ways: the blocked member does not see the blocker's comment either.
		$comments->add( $with, $viewer, 'From the blocker' );
		$this->assertNotSame( 'From the blocker', $this->previews( $blocked, $author )[ $with ]['content'] ?? null );

		// Someone who did not block anyone sees the newest one.
		$other = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->assertSame( 'From the blocker', $this->previews( $other, $author )[ $with ]['content'] );
	}
}
