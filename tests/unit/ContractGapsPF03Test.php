<?php
/**
 * MVA-PF-03: a comment says when its text was changed, and the blocked list pages.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Social\CommentService;

/**
 * The app showed no "Edited" mark because no comment shape carried one, and it
 * loaded every block a member ever made in one unpaged response.
 */
class ContractGapsPF03Test extends WP_UnitTestCase {

	private int $member;
	private int $media;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();
		$this->media  = (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'media_type'  => 'image',
				'post_author' => $this->member,
				'title'       => 'PF-03',
				'slug'        => 'pf03-' . wp_rand(),
				'file_url'    => 'https://example.com/p.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
		add_filter( 'mvs_comment_rate_limit', static fn() => 1000 );
	}

	private function edit( int $comment_id, string $text ): array {
		$req = new WP_REST_Request( 'PUT', '/mvs/v1/media/' . $this->media . '/comments/' . $comment_id );
		$req->set_param( 'content', $text );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		return $res->get_data();
	}

	private function listed( int $comment_id ): array {
		$res = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/media/' . $this->media . '/comments' ) );
		foreach ( (array) $res->get_data() as $row ) {
			if ( (int) $row['id'] === $comment_id ) {
				return $row;
			}
		}
		$this->fail( 'Comment not in the list.' );
	}

	public function test_a_changed_comment_says_edited_and_when_everywhere(): void {
		wp_set_current_user( $this->member );
		$id = (int) Plugin::container()->get( 'comments' )->add( $this->media, $this->member, 'First words' );

		$fresh = $this->listed( $id );
		$this->assertFalse( $fresh['edited'] );
		$this->assertSame( '', $fresh['edited_gmt'] );

		$same = $this->edit( $id, 'First words' );
		$this->assertFalse( $same['edited'], 'Saving the same text is not an edit.' );

		$changed = $this->edit( $id, 'Second words' );
		$this->assertTrue( $changed['edited'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $changed['edited_gmt'] );

		$row = $this->listed( $id );
		$this->assertTrue( $row['edited'], 'The list must carry the mark too.' );
		$this->assertSame( $changed['edited_gmt'], $row['edited_gmt'] );
		$this->assertSame( $changed['edited_gmt'], get_comment_meta( $id, CommentService::EDITED_META, true ) );
	}

	public function test_the_blocked_list_pages_newest_first_with_totals(): void {
		$reports = Plugin::container()->get( 'reports' );
		$others  = self::factory()->user->create_many( 3 );
		foreach ( $others as $uid ) {
			$this->assertTrue( $reports->block_user( $this->member, $uid ) );
		}
		wp_set_current_user( $this->member );

		$req = new WP_REST_Request( 'GET', '/mvs/v1/me/blocked' );
		$req->set_query_params( array( 'per_page' => 2 ) );
		$one = rest_do_request( $req );
		$this->assertSame( array( $others[2], $others[1] ), wp_list_pluck( $one->get_data(), 'id' ) );
		$this->assertSame( '3', $one->get_headers()['X-WP-Total'] );
		$this->assertSame( '2', $one->get_headers()['X-WP-TotalPages'] );

		$req->set_query_params(
			array(
				'per_page' => 2,
				'page'     => 2,
			)
		);
		$this->assertSame( array( $others[0] ), wp_list_pluck( rest_do_request( $req )->get_data(), 'id' ) );

		// An app that sends no paging still gets everyone, as before.
		$all = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/me/blocked' ) );
		$this->assertCount( 3, $all->get_data() );
	}
}
