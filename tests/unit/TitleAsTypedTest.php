<?php
/**
 * A title and a description keep everything the member typed, formatting stays, and no script gets in.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\TemplateHelpers;
use WP_REST_Request;
use WP_UnitTestCase;

class TitleAsTypedTest extends WP_UnitTestCase {

	private const TYPED = 'Sizes: a<b and 5>3, price < 10 & up';

	private int $media;

	public function set_up(): void {
		parent::set_up();
		// A subscriber: WordPress also runs kses on the posts (albums) of members without unfiltered_html.
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $member );
		kses_init();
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

	/** @return array<string, array{string, string}> */
	public static function routes(): array {
		return array(
			'photo'      => array( '', '' ),
			'album'      => array( '/albums', 'PUT' ),
			'collection' => array( '/collections', 'PUT' ),
		);
	}

	/** @dataProvider routes */
	public function test_text_comes_back_as_typed_and_a_second_save_changes_nothing( string $route, string $method ): void {
		$body = array( 'title' => self::TYPED, 'description' => self::TYPED );
		if ( '' === $route ) {
			$path   = "/media/{$this->media}";
			$method = 'PATCH';
			$first  = $this->send( $method, $path, $body );
		} else {
			$first = $this->send( 'POST', $route, $body );
			$path  = $route . '/' . $first['id'];
		}
		foreach ( array( 'title', 'description' ) as $field ) {
			$this->assertSame( self::TYPED, TemplateHelpers::as_typed( $first[ $field ] ), $field );
			$this->assertStringNotContainsString( '<', $first[ $field ], 'No tag is stored.' );
		}

		// The edit field holds the text as typed; an app sends "<" as "&lt;". Both store the same again.
		$again = $this->send( $method, $path, array( 'title' => TemplateHelpers::as_typed( $first['title'] ), 'description' => TemplateHelpers::as_typed( $first['description'] ) ) );
		$app   = $this->send( $method, $path, array( 'title' => str_replace( '<', '&lt;', self::TYPED ), 'description' => str_replace( '<', '&lt;', self::TYPED ) ) );
		foreach ( array( 'title', 'description' ) as $field ) {
			$this->assertSame( $first[ $field ], $again[ $field ], $field );
			$this->assertSame( $first[ $field ], $app[ $field ], $field );
		}
	}

	public function test_formatting_in_a_description_stays_and_a_script_cannot_run(): void {
		$clean = TemplateHelpers::description_to_save( '<strong>Bold</strong> <a href="https://example.org">link</a> 1<2 <script>alert(1)</script><img src=x onerror=alert(1)>' );
		$this->assertStringContainsString( '<strong>Bold</strong> <a href="https://example.org">link</a> 1&lt;2', $clean );
		$this->assertStringNotContainsString( '<script', $clean );
		$this->assertStringNotContainsString( 'onerror', $clean );
		$this->assertSame( $clean, TemplateHelpers::description_to_save( $clean ) );
		$this->assertStringNotContainsString( '<', TemplateHelpers::title_to_save( '<script>alert(1)</script>' ) );
	}

	public function test_a_list_is_not_a_title(): void {
		$this->assertSame( '', TemplateHelpers::title_to_save( array( 'x' ) ) );
		$this->assertSame( '', TemplateHelpers::description_to_save( array( 'x' ) ) );
	}
}
