<?php
/**
 * A bio comes back from the API exactly as typed, stays the same after a second save, and never stores a tag.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;

class BioAsTypedTest extends WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		// A subscriber: WordPress also runs kses on the bio of members without unfiltered_html.
		$this->member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $this->member );
		do_action( 'rest_api_init' );
	}

	private function save( string $bio ): void {
		$req = new WP_REST_Request( 'PUT', '/mvs/v1/me/profile' );
		$req->set_body_params( array( 'description' => $bio ) );
		$res = rest_get_server()->dispatch( $req );
		$this->assertLessThan( 300, $res->get_status(), wp_json_encode( $res->get_data() ) );
	}

	private function public_bio(): string {
		clean_user_cache( $this->member );
		$res = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/users/' . $this->member ) );
		return (string) $res->get_data()['bio'];
	}

	private function own_bio(): string {
		clean_user_cache( $this->member );
		$res  = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/me/profile' ) );
		$data = $res->get_data();
		return (string) ( $data['bio'] ?? $data['profile']['bio'] ?? '' );
	}

	public function test_typed_text_comes_back_as_typed_and_a_second_save_changes_nothing(): void {
		foreach ( array( 'I <3 dogs', 'MV bio a<b & c, <6 and 7> end', 'Type &lt; to show a code', 'Path C:\\photos\\2026', "Line one\nLine two" ) as $typed ) {
			$this->save( $typed );
			$this->assertSame( $typed, $this->public_bio(), 'public profile: ' . $typed );
			$this->assertSame( $typed, $this->own_bio(), 'own profile: ' . $typed );
			$stored = (string) get_user_meta( $this->member, 'description', true );

			$this->save( $this->own_bio() );
			$this->assertSame( $stored, (string) get_user_meta( $this->member, 'description', true ), 'second save: ' . $typed );
		}
	}

	public function test_a_script_tag_is_text_and_never_stored_as_a_tag(): void {
		$this->save( '<script>alert(1)</script> hi' );
		$this->assertStringNotContainsString( '<', (string) get_user_meta( $this->member, 'description', true ) );
		$this->assertSame( '<script>alert(1)</script> hi', $this->public_bio(), 'sent as text, which the app prints as text' );
	}

	public function test_a_bio_saved_before_the_fix_reads_right(): void {
		update_user_meta( $this->member, 'description', sanitize_textarea_field( 'I <3 dogs & cats' ) );
		$this->assertSame( 'I <3 dogs & cats', $this->public_bio() );
	}
}
