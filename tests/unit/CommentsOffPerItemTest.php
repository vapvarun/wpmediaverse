<?php
/**
 * Per-item comments switch (2.8.1, Basecamp 10588822856).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Social\CommentService;

/**
 * The owner turns comments off for one item: the single write refuses new
 * comments, every form asks the same answer, and REST reads and writes it.
 */
class CommentsOffPerItemTest extends WP_UnitTestCase {

	private int $owner;
	private int $member;
	private int $media;

	public function set_up(): void {
		parent::set_up();
		$this->owner  = self::factory()->user->create();
		$this->member = self::factory()->user->create();
		$this->media  = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'media_type'  => 'image',
				'post_author' => $this->owner,
				'title'       => 'Comments switch',
				'slug'        => 'comments-switch-' . wp_rand(),
				'file_url'    => 'https://example.com/p.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
	}

	private function comments(): \WPMediaVerse\Social\CommentService {
		return Plugin::container()->get( 'comments' );
	}

	public function test_comments_are_on_by_default(): void {
		$this->assertTrue( CommentService::can_comment( $this->media, $this->member ) );
		$this->assertIsInt( $this->comments()->add( $this->media, $this->member, 'Hello there' ) );
	}

	public function test_switched_off_the_write_refuses_and_old_comments_stay(): void {
		$kept = $this->comments()->add( $this->media, $this->member, 'Before the switch' );
		Plugin::container()->get( 'media_repository' )->set_many( $this->media, array( 'allow_comments' => '0' ) );

		$this->assertFalse( CommentService::can_comment( $this->media, $this->member ) );
		$refused = $this->comments()->add( $this->media, $this->owner, 'Owner too' );
		$this->assertWPError( $refused );
		$this->assertSame( 'mvs_comments_off', $refused->get_error_code() );
		$this->assertNotNull( get_comment( $kept ), 'Turning comments off removed an existing comment.' );
	}

	public function test_rest_reads_and_writes_the_switch(): void {
		wp_set_current_user( $this->owner );

		$req = new WP_REST_Request( 'PUT', '/mvs/v1/media/' . $this->media );
		$req->set_param( 'allow_comments', false );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );

		$get = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/media/' . $this->media ) );
		$this->assertFalse( $get->get_data()['allow_comments'] );

		wp_set_current_user( $this->member );
		$post = new WP_REST_Request( 'POST', '/mvs/v1/media/' . $this->media . '/comments' );
		$post->set_param( 'content', 'Should be refused' );
		$this->assertSame( 403, rest_do_request( $post )->get_status() );
	}
}
