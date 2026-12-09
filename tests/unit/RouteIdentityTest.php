<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the test reads core and SEO plugin hooks.
/**
 * Tests for TemplateLoader::align_route_identity().
 *
 * A virtual route (single media, a profile, Messages) has no post, so theme builders that resolve their
 * header and footer from the main query found nothing to apply. The route now reads as the mapped Explore
 * page, and SEO output points at the route itself.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\TemplateLoader;

class RouteIdentityTest extends WP_UnitTestCase {

	private int $explore_id;

	public function set_up(): void {
		parent::set_up();
		$this->explore_id = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Explore Media',
			)
		);
		update_option( 'mvs_page_explore', $this->explore_id );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_option_page_on_front' );
		remove_all_filters( 'get_canonical_url' );
		remove_all_filters( 'wpseo_title' );
		foreach ( array( 'aioseo_title', 'aioseo_canonical_url', 'seopress_titles_title', 'the_seo_framework_pre_get_document_title', 'the_seo_framework_enable_noindex_no_posts' ) as $hook ) {
			remove_all_filters( $hook );
		}
		parent::tear_down();
	}

	private function visit_route( string $var, string $value, string $request ): void {
		global $wp_query, $wp;
		$wp_query->init();
		$wp_query->is_home = true;
		set_query_var( $var, $value );
		$wp->request = $request;
		( new TemplateLoader() )->align_route_identity();
	}

	public function test_a_virtual_route_reads_as_the_explore_page(): void {
		$this->visit_route( 'mvs_media_slug', 'a-photo', 'media/a-photo' );

		$this->assertSame( $this->explore_id, get_queried_object_id() );
		$this->assertTrue( is_page() );
		$this->assertTrue( is_singular() );
		$this->assertFalse( is_home() );
		$this->assertSame( $this->explore_id, $GLOBALS['post']->ID );
	}

	public function test_seo_canonical_and_title_describe_the_route_not_the_page(): void {
		add_filter(
			'document_title_parts',
			static function ( $parts ) {
				$parts['title'] = 'A Photo';
				return $parts;
			}
		);
		$this->visit_route( 'mvs_media_slug', 'a-photo', 'media/a-photo' );

		$this->assertSame( home_url( user_trailingslashit( 'media/a-photo' ) ), apply_filters( 'get_canonical_url', 'x' ) );
		$this->assertStringStartsWith( 'A Photo - ', apply_filters( 'wpseo_title', 'Explore Media' ) );
		$this->assertStringStartsWith( 'A Photo - ', apply_filters( 'aioseo_title', 'Explore Media' ) );
		$this->assertStringStartsWith( 'A Photo - ', apply_filters( 'seopress_titles_title', 'Explore Media' ) );
		$this->assertStringStartsWith( 'A Photo - ', apply_filters( 'the_seo_framework_pre_get_document_title', 'Explore Media' ) );
		$this->assertSame( home_url( user_trailingslashit( 'media/a-photo' ) ), apply_filters( 'aioseo_canonical_url', 'x' ) );
		$this->assertFalse( apply_filters( 'the_seo_framework_enable_noindex_no_posts', true ), 'A route has no posts in the main query; it is not an empty archive.' );
	}

	public function test_an_explore_front_page_does_not_make_every_route_the_front_page(): void {
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $this->explore_id );
		$this->visit_route( 'mvs_profile_user', 'amara', 'media/@amara' );

		$this->assertSame( 0, (int) get_option( 'page_on_front' ) );
		$this->assertFalse( is_front_page() );
	}

	public function test_an_ordinary_request_is_left_alone(): void {
		global $wp_query;
		$wp_query->init();
		$wp_query->is_home = true;
		( new TemplateLoader() )->align_route_identity();

		$this->assertTrue( is_home() );
		$this->assertSame( 0, get_queried_object_id() );
	}

	public function test_without_a_published_explore_page_the_identity_is_skipped(): void {
		wp_update_post(
			array(
				'ID'          => $this->explore_id,
				'post_status' => 'draft',
			)
		);
		$this->visit_route( 'mvs_media_slug', 'a-photo', 'media/a-photo' );

		$this->assertFalse( is_page() );
		$this->assertSame( home_url( user_trailingslashit( 'media/a-photo' ) ), apply_filters( 'get_canonical_url', 'x' ) );
	}
}
