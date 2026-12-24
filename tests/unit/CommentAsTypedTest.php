<?php
/**
 * A comment and the text of a report keep everything the member typed, and no tag gets in.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\TemplateHelpers;
use WP_REST_Request;
use WP_UnitTestCase;

class CommentAsTypedTest extends WP_UnitTestCase {

	private const TYPED = array( 'a<b & 5>3', '<script>alert(1)</script>', 'Type &lt; to show a code', 'Path C:\\photos\\2026', "I <3 it\nLine two" );

	private int $media;

	public function set_up(): void {
		parent::set_up();
		// A subscriber: WordPress also runs kses on the comments of members without unfiltered_html.
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member );
		kses_init();
		update_option( 'mvs_enable_reports', true );
		$this->media = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
			array( 'title' => 'Photo', 'post_author' => $member, 'media_type' => 'image', 'privacy' => 'public' )
		);
		do_action( 'rest_api_init' );
	}

	/** @return array<string, mixed> */
	private function send( string $method, string $route, array $body ): array {
		$request = new WP_REST_Request( $method, '/mvs/v1' . $route );
		$request->set_body_params( $body );
		$response = rest_get_server()->dispatch( $request );
		$this->assertLessThan( 300, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return (array) $response->get_data();
	}

	public function test_a_new_and_an_edited_comment_come_back_as_typed(): void {
		$first = $this->send( 'POST', "/media/{$this->media}/comments", array( 'content' => 'First' ) );
		foreach ( self::TYPED as $typed ) {
			$new = $this->send( 'POST', "/media/{$this->media}/comments", array( 'content' => $typed ) );
			$this->assertSame( $typed, TemplateHelpers::as_typed( $new['content'] ), 'new' );
			$edited = $this->send( 'PUT', "/media/{$this->media}/comments/{$first['id']}", array( 'content' => $typed ) );
			$this->assertSame( $typed, TemplateHelpers::as_typed( $edited['content'] ), 'edited' );

			foreach ( array( $new['id'], $first['id'] ) as $id ) {
				$stored = get_comment( $id )->comment_content;
				$this->assertSame( wp_strip_all_tags( $stored ), $stored, 'No tag is stored.' );
				$this->assertSame( $new['content'], $stored, 'Both ways store the same text.' );
			}
		}
	}

	public function test_a_double_post_with_special_characters_is_still_caught(): void {
		$this->send( 'POST', "/media/{$this->media}/comments", array( 'content' => 'a<b & 5>3' ) );
		$request = new WP_REST_Request( 'POST', "/mvs/v1/media/{$this->media}/comments" );
		$request->set_body_params( array( 'content' => 'a<b & 5>3' ) );
		$this->assertSame( 409, rest_get_server()->dispatch( $request )->get_status() );
	}

	public function test_the_text_of_a_report_stays(): void {
		global $wpdb;
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->send( 'POST', "/media/{$this->media}/report", array( 'reason' => 'spam', 'details' => 'a<b & 5>3' ) );
		$this->assertSame( 'a<b & 5>3', TemplateHelpers::as_typed( (string) $wpdb->get_var( "SELECT details FROM {$wpdb->prefix}mvs_reports ORDER BY id DESC LIMIT 1" ) ) );
	}
}
