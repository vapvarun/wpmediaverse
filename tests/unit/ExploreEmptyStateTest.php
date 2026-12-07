<?php
/**
 * 2.8.0: Explore prints every empty grid through render_block_empty_state().
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class ExploreEmptyStateTest extends WP_UnitTestCase {

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	public function test_after_html_sits_inside_the_panel(): void {
		$html = Plugin::container()->get( 'template_helpers' )->render_block_empty_state(
			array(
				'title' => 'Nothing',
				'after' => '<div class="mvs-empty-state-tags"></div>',
			)
		);

		$this->assertStringEndsWith( '<div class="mvs-empty-state-tags"></div></div>', $html );
	}

	public function test_a_search_with_no_results_prints_the_shared_panel(): void {
		$_GET = array( 's' => 'zz-no-such-media-' . wp_rand() );

		ob_start();
		include MVS_PLUGIN_DIR . 'templates/explore.php';
		$html = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $html, 'class="mvs-empty-state-frontend' ) );
		$this->assertStringContainsString( '<div class="mvs-empty-state-frontend" role="status">', $html );
		$this->assertStringContainsString( '<h3 class="mvs-empty-state-title">No results for &quot;zz-no-such-media-', $html );
		$this->assertStringContainsString( 'Browse all media', $html );
	}
}
