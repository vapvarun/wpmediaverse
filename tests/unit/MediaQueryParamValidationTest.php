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
			'unknown type'         => array( array( 'media_type' => 'bogus' ) ),
			'upper-case type'      => array( array( 'media_type' => 'IMAGE' ) ),
			'one bad name in list' => array( array( 'media_type' => 'video,bogus' ) ),
			'array type'           => array( array( 'media_type' => array( 'image' ) ) ),
			'unknown orderby'      => array( array( 'orderby' => 'bogus' ) ),
			'unknown order'        => array( array( 'order' => 'sideways' ) ),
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
			'no params'         => array( array() ),
			'one type'          => array( array( 'media_type' => 'image' ) ),
			'media player list' => array( array( 'media_type' => 'video,audio' ) ),
			'list with spaces'  => array( array( 'media_type' => 'video, audio' ) ),
			'empty type'        => array( array( 'media_type' => '' ) ),
			'trending'          => array( array( 'orderby' => 'trending' ) ),
			'oldest first'      => array(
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

	/**
	 * Paging values outside the schema get the same 400 on every list route, not a silent clamp.
	 *
	 * @dataProvider bad_paging
	 */
	public function test_bad_paging_is_refused_on_every_list( string $route, array $query ): void {
		$this->assertSame( array( 400, 'rest_invalid_param' ), $this->status( $route, $query ) );
	}

	public function bad_paging(): array {
		$out = array();
		foreach ( array( '/mvs/v1/media', '/mvs/v1/albums', '/mvs/v1/tags' ) as $route ) {
			foreach ( array(
				'per_page zero'     => array( 'per_page' => '0' ),
				'per_page negative' => array( 'per_page' => '-3' ),
				'per_page word'     => array( 'per_page' => 'abc' ),
				'per_page too big'  => array( 'per_page' => '99999' ),
			) as $label => $query ) {
				$out[ "$route $label" ] = array( $route, $query );
			}
		}
		$out['media page zero']  = array( '/mvs/v1/media', array( 'page' => '0' ) );
		$out['albums page zero'] = array( '/mvs/v1/albums', array( 'page' => '0' ) );
		return $out;
	}

	public function test_good_paging_is_served(): void {
		foreach ( array( '/mvs/v1/media', '/mvs/v1/albums', '/mvs/v1/tags' ) as $route ) {
			$this->assertSame(
				200,
				$this->status(
					$route,
					array(
						'per_page' => '100',
						'page'     => '2',
					)
				)[0],
				$route
			);
		}
	}

	/**
	 * An enum that also sanitizes is still checked: QA's 2.8.0 review found scope and album_type answered 200.
	 */
	public function test_enums_that_sanitize_are_still_validated(): void {
		$this->assertSame( array( 400, 'rest_invalid_param' ), $this->status( '/mvs/v1/media', array( 'scope' => 'bogus' ) ) );
		$this->assertSame( array( 400, 'rest_invalid_param' ), $this->status( '/mvs/v1/albums', array( 'album_type' => 'bogus' ) ) );
		$this->assertSame( 200, $this->status( '/mvs/v1/albums', array( 'album_type' => 'playlist' ) )[0] );
	}

	/**
	 * No MediaVerse route argument that declares an enum or a range is left without a validator.
	 */
	public function test_every_bounded_arg_is_validated(): void {
		$missing = array();
		foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
			if ( ! preg_match( '#^/mvs(-pro)?/v1#', $route ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				foreach ( (array) ( $handler['args'] ?? array() ) as $name => $arg ) {
					$bounded = isset( $arg['enum'] ) || isset( $arg['minimum'] ) || isset( $arg['maximum'] );
					if ( $bounded && ! empty( $arg['sanitize_callback'] ) && empty( $arg['validate_callback'] ) ) {
						$missing[] = "$route $name";
					}
				}
			}
		}
		$this->assertSame( array(), $missing );
	}

	/**
	 * Every paging argument declares its range, so a bad page or page size is refused, not ignored.
	 */
	public function test_every_paging_arg_declares_its_range(): void {
		$open = array();
		foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
			if ( ! preg_match( '#^/mvs(-pro)?/v1#', $route ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				foreach ( (array) ( $handler['args'] ?? array() ) as $name => $arg ) {
					if ( in_array( $name, array( 'page', 'per_page', 'offset' ), true ) && ( ! isset( $arg['minimum'] ) || ( 'per_page' === $name && ! isset( $arg['maximum'] ) ) ) ) {
						$open[] = "$route $name";
					}
				}
			}
		}
		$this->assertSame( array(), $open );
	}

	/**
	 * /tags pages: a client can read past the first page, and the totals come back in the headers.
	 */
	public function test_tags_page_past_the_first(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( range( 1, 25 ) as $n ) {
			wp_insert_term( sprintf( 'paged-tag-%02d', $n ), 'mvs_tag' );
		}
		$request = new \WP_REST_Request( 'GET', '/mvs/v1/tags' );
		$request->set_query_params(
			array(
				'per_page' => 10,
				'page'     => 2,
				'search'   => 'paged-tag',
			)
		);
		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'paged-tag-11', $response->get_data()[0]['name'] );
		$this->assertCount( 10, $response->get_data() );
		$this->assertSame( '25', $response->get_headers()['X-WP-Total'] );
		$this->assertSame( '3', $response->get_headers()['X-WP-TotalPages'] );
	}
}
