<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the test reads SEO plugin and core hooks.
/**
 * MediaVerse never removes another plugin's output.
 *
 * With an SEO plugin active, a media item's share preview goes through Yoast's and Rank Math's own
 * filters and MediaVerse prints no tags; with none, MediaVerse prints its own. On Reign, app pages get
 * Reign's stored layout meta instead of a filter rewriting it on every read.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\TemplateLoader;

class ThirdPartyOutputTest extends WP_UnitTestCase {

	private const SHARE = array(
		'title'       => 'Sunset over the bay',
		'description' => 'Golden hour.',
		'image'       => 'https://example.org/sunset.jpg',
		'url'         => 'https://example.org/media/sunset/',
		'type'        => 'article',
	);

	public function tear_down(): void {
		foreach ( array( 'mvs_seo_plugin_active', 'wpseo_opengraph_title', 'wpseo_metadesc', 'wpseo_opengraph_type', 'rank_math/opengraph/facebook/og_title', 'wpseo_add_opengraph_images', 'template', 'wpseo_canonical', 'wpseo_robots', 'rank_math/frontend/robots', 'get_canonical_url' ) as $hook ) {
			remove_all_filters( $hook );
		}
		remove_all_actions( 'wp_head' );
		remove_all_actions( 'rank_math/opengraph/facebook/add_images' );
		remove_all_actions( 'rank_math/opengraph/twitter/add_images' );
		parent::tear_down();
	}

	private function head(): string {
		ob_start();
		do_action( 'wp_head' );
		return (string) ob_get_clean();
	}

	public function test_without_an_seo_plugin_mediaverse_prints_its_own_tags(): void {
		remove_all_actions( 'wp_head' );
		add_filter( 'mvs_seo_plugin_active', '__return_false' );

		TemplateLoader::apply_share_meta( self::SHARE );

		$head = $this->head();
		$this->assertStringContainsString( '<meta property="og:title" content="Sunset over the bay" />', $head );
		$this->assertStringContainsString( 'summary_large_image', $head );
		$this->assertSame( 'Yoast', apply_filters( 'wpseo_opengraph_title', 'Yoast' ) );
	}

	public function test_with_an_seo_plugin_the_values_go_through_its_filters_and_nothing_is_printed(): void {
		remove_all_actions( 'wp_head' );
		add_filter( 'mvs_seo_plugin_active', '__return_true' );

		TemplateLoader::apply_share_meta( self::SHARE );

		$this->assertStringNotContainsString( 'og:title', $this->head() );
		$this->assertSame( 'Sunset over the bay', apply_filters( 'wpseo_opengraph_title', 'Explore Media' ) );
		$this->assertSame( 'Sunset over the bay', apply_filters( 'rank_math/opengraph/facebook/og_title', 'Explore Media' ) );
		$this->assertSame( 'Golden hour.', apply_filters( 'wpseo_metadesc', '' ) );
		$this->assertSame( 'article', apply_filters( 'wpseo_opengraph_type', 'website' ) );

		$images = new class() {
			public array $urls = array();
			public function add_image_by_url( string $url ): void {
				$this->urls[] = $url;
			}
		};
		apply_filters( 'wpseo_add_opengraph_images', $images );
		$this->assertSame( array( self::SHARE['image'] ), $images->urls );
	}

	public function test_an_empty_description_leaves_the_seo_plugins_own(): void {
		add_filter( 'mvs_seo_plugin_active', '__return_true' );

		TemplateLoader::apply_share_meta( array_merge( self::SHARE, array( 'description' => '' ) ) );

		$this->assertSame( 'Page description', apply_filters( 'wpseo_metadesc', 'Page description' ) );
	}

	public function test_reign_app_pages_get_the_stored_full_width_layout_and_keep_an_owner_choice(): void {
		$fresh  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$chosen = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $chosen, 'reign_wbcom_metabox_data', array( 'layout' => array( 'site_layout' => 'left_sidebar' ) ) );
		update_option( 'mvs_page_explore', $fresh );
		update_option( 'mvs_page_dashboard', $chosen );
		add_filter(
			'template',
			static function (): string {
				return 'reign-theme';
			}
		);

		TemplateLoader::sync_app_page_templates();

		$this->assertSame( 'full_width', get_post_meta( $fresh, 'reign_wbcom_metabox_data', true )['layout']['site_layout'] );
		$this->assertSame( 'left_sidebar', get_post_meta( $chosen, 'reign_wbcom_metabox_data', true )['layout']['site_layout'] );
		$this->assertFalse( method_exists( TemplateLoader::class, 'force_reign_full_width' ), 'Reign meta is stored, never rewritten on read.' );
	}

	private function gate(): void {
		$method = new \ReflectionMethod( TemplateLoader::class, 'apply_gated_meta' );
		$method->setAccessible( true );
		$method->invoke( null );
	}

	public function test_a_gated_page_is_noindex_with_no_canonical_through_the_seo_plugin(): void {
		remove_all_actions( 'wp_head' );
		add_filter( 'mvs_seo_plugin_active', '__return_true' );
		add_filter( 'wpseo_canonical', static fn() => 'https://example.org/explore-media/', 20 );

		$this->gate();

		$this->assertSame( '', apply_filters( 'wpseo_canonical', 'https://example.org/explore-media/' ) );
		$this->assertSame( 'noindex, nofollow', apply_filters( 'wpseo_robots', 'index, follow' ) );
		$this->assertSame( 'noindex', apply_filters( 'rank_math/frontend/robots', array( 'index' => 'index' ) )['index'] );
		$this->assertStringNotContainsString( 'robots', $this->head() );
	}

	public function test_a_gated_page_is_noindex_in_cores_one_robots_tag_without_an_seo_plugin(): void {
		remove_all_actions( 'wp_head' );
		add_action( 'wp_head', 'wp_robots', 1 );
		add_filter( 'wp_robots', 'wp_robots_max_image_preview_large' );
		add_filter( 'mvs_seo_plugin_active', '__return_false' );

		$this->gate();

		$head = $this->head();
		$this->assertSame( 1, substr_count( $head, 'name=\'robots\'' ) + substr_count( $head, 'name="robots"' ) );
		$this->assertStringContainsString( "content='noindex, nofollow'", $head );
		$this->assertSame( '', apply_filters( 'get_canonical_url', 'https://example.org/media/a/' ) );
	}
}
