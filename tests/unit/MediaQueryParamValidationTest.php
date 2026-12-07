<?php
/**
 * GET /mvs/v1/media refuses an unknown media_type, orderby or order with
 * WordPress's standard 400 rest_invalid_param, instead of answering 200 with
 * the whole feed. A comma list of known types (the Media Player picker sends
 * "video,audio") stays valid.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;

class MediaQueryParamValidationTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	private function status( string $route, array $query ): array {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $query );
		$response = rest_get_server()->dispatch( $request );
		$data     = $response->get_data();
		return array( $response->get_status(), is_array( $data ) ? ( $data['code'] ?? '' ) : '' );
	}

	/**
	 * @dataProvider invalid_params
	 */
	public function test_invalid_value_is_refused( array $query ): void {
		$this->assertSame( array( 400, 'rest_invalid_param' ), $this->status( '/mvs/v1/media', $query ) );
	}

	public function invalid_params(): array {
		return array(
			'unknown type'          => array( array( 'media_type' => 'bogus' ) ),
			'upper-case type'       => array( array( 'media_type' => 'IMAGE' ) ),
			'one bad name in list'  => array( array( 'media_type' => 'video,bogus' ) ),
			'array type'            => array( array( 'media_type' => array( 'image' ) ) ),
			'unknown orderby'       => array( array( 'orderby' => 'bogus' ) ),
			'unknown order'         => array( array( 'order' => 'sideways' ) ),
		);
	}

	/**
	 * @dataProvider valid_params
	 */
	public function test_valid_value_is_served( array $query ): void {
		$this->assertSame( 200, $this->status( '/mvs/v1/media', $query )[0] );
	}

	public function valid_params(): array {
		return array(
			'no params'           => array( array() ),
			'one type'            => array( array( 'media_type' => 'image' ) ),
			'media player list'   => array( array( 'media_type' => 'video,audio' ) ),
			'list with spaces'    => array( array( 'media_type' => 'video, audio' ) ),
			'empty type'          => array( array( 'media_type' => '' ) ),
			'trending'            => array( array( 'orderby' => 'trending' ) ),
			'oldest first'        => array(
				array(
					'orderby' => 'created_at',
					'order'   => 'asc',
				),
			),
		);
	}

	public function test_document_type_still_reaches_the_handler_refusal(): void {
		$this->assertSame( array( 400, 'mvs_document_route' ), $this->status( '/mvs/v1/media', array( 'media_type' => 'document' ) ) );
	}

	public function test_my_media_route_shares_the_rule(): void {
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 400, $this->status( '/mvs/v1/me/media', array( 'orderby' => 'bogus' ) )[0] );
		$this->assertSame( 200, $this->status( '/mvs/v1/me/media', array( 'orderby' => 'views' ) )[0] );
	}
}
