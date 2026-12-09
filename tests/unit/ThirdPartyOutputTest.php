<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the test reads SEO plugin and core hooks.
/**
 * MediaVerse never removes another plugin's output.
 *
 * With an SEO plugin active, a media item's share preview goes through that plugin's own filters
 * (Yoast, Rank Math, All in One SEO, SEOPress, The SEO Framework) and MediaVerse prints no tags; with none, MediaVerse prints its own. On Reign, app pages get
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
		foreach ( array( 'mvs_seo_plugin_active', 'wpseo_opengraph_title', 'wpseo_metadesc', 'wpseo_opengraph_type', 'rank_math/opengraph/facebook/og_title', 'wpseo_add_opengraph_images', 'template', 'wpseo_canonical', 'wpseo_robots', 'rank_math/frontend/robots', 'get_canonical_url', 'aioseo_facebook_tags', 'aioseo_twitter_tags', 'aioseo_description', 'aioseo_robots_meta', 'aioseo_canonical_url', 'seopress_social_og_title', 'seopress_social_og_thumb', 'seopress_titles_robots', 'seopress_titles_canonical', 'the_seo_framework_meta_render_data' ) as $hook ) {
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

	public function test_all_in_one_seo_seopress_and_the_seo_framework_get_the_items_values(): void {
		remove_all_actions( 'wp_head' );
		add_filter( 'mvs_seo_plugin_active', '__return_true' );

		TemplateLoader::apply_share_meta( self::SHARE );

		$og = apply_filters(
			'aioseo_facebook_tags',
			array(
				'og:title'        => 'Explore Media',
				'og:image'        => 'https://example.org/logo.png',
				'og:image:width'  => 512,
				'og:image:height' => 512,
			)
		);
		$this->assertSame( 'Sunset over the bay', $og['og:title'] );
		$this->assertSame( self::SHARE['image'], $og['og:image'] );
		$this->assertArrayNotHasKey( 'og:image:width', $og, 'The site logo\'s size must not describe the item\'s image.' );
		$this->assertSame( 'Golden hour.', apply_filters( 'aioseo_description', 'Explore Media' ) );

		$this->assertSame( '<meta property="og:title" content="Sunset over the bay" />' . "\n", apply_filters( 'seopress_social_og_title', '<meta property="og:title" content="Explore Media">' ) );
		$this->assertStringContainsString( 'content="https://example.org/sunset.jpg"', apply_filters( 'seopress_social_og_thumb', '' ) );

		$tsf = apply_filters(
			'the_seo_framework_meta_render_data',
			array(
				'og:title'   => array(
					'attributes' => array(
						'property' => 'og:title',
						'content'  => 'Explore Media',
					),
				),
				'og:image:1' => array(
					'attributes' => array(
						'property' => 'og:image',
						'content'  => 'https://example.org/logo.png',
					),
				),
			)
		);
		$this->assertSame( 'Sunset over the bay', $tsf['og:title']['attributes']['content'] );
		$this->assertArrayNotHasKey( 'og:image:1', $tsf );
		$this->assertSame( self::SHARE['image'], $tsf['og:image']['attributes']['content'] );
		$this->assertSame( '', $this->head() );
	}

	public function test_a_gated_page_is_noindex_with_no_canonical_under_every_seo_plugin(): void {
		remove_all_actions( 'wp_head' );
		add_filter( 'mvs_seo_plugin_active', '__return_true' );

		$this->gate();

		$this->assertSame( 'noindex', apply_filters( 'aioseo_robots_meta', array( 'noindex' => '' ) )['noindex'] );
		$this->assertSame( '', apply_filters( 'aioseo_canonical_url', 'https://example.org/explore-media/' ) );
		$this->assertArrayNotHasKey( 'og:url', apply_filters( 'aioseo_facebook_tags', array( 'og:url' => 'https://example.org/explore-media/' ) ) );
		$this->assertStringContainsString( 'noindex, nofollow', apply_filters( 'seopress_titles_robots', '<meta name="robots" content="index, follow">' ) );
		$this->assertSame( '', apply_filters( 'seopress_titles_canonical', '<link rel="canonical" href="https://example.org/explore-media/">' ) );

		$tsf = apply_filters(
			'the_seo_framework_meta_render_data',
			array(
				'robots'    => array(
					'attributes' => array(
						'name'    => 'robots',
						'content' => 'max-snippet:-1',
					),
				),
				'canonical' => array(
					'tag'        => 'link',
					'attributes' => array(
						'rel'  => 'canonical',
						'href' => 'https://example.org/explore-media/',
					),
				),
				'og:url'    => array(
					'attributes' => array(
						'property' => 'og:url',
						'content'  => 'https://example.org/explore-media/',
					),
				),
			)
		);
		$this->assertSame( 'noindex,nofollow', $tsf['robots']['attributes']['content'] );
		$this->assertArrayNotHasKey( 'canonical', $tsf );
		$this->assertArrayNotHasKey( 'og:url', $tsf );
	}
}
