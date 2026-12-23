<?php
/**
 * The Explore Feed block on a block theme, which renders the page before `wp_enqueue_scripts`.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * Before the fix the block's Load More stylesheet was enqueued before anything registered it,
 * so it never loaded; the BuddyNext sweep then stripped the block's own stylesheet; and a type
 * that matched nothing had no empty panel to show.
 */
class ExploreFeedBlockAssetsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_deregister_style( 'mvs-load-more' );
		wp_dequeue_style( 'mvs-explore-feed-style' );
		Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Item',
				'post_author'       => self::factory()->user->create(),
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'public',
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'mvs_buddynext_active', '__return_true', 99 );
		wp_dequeue_style( 'mvs-load-more' );
		wp_dequeue_style( 'mvs-explore-feed-style' );
		parent::tear_down();
	}

	private function render(): string {
		return render_block( parse_blocks( '<!-- wp:mvs/explore-feed /-->' )[0] );
	}

	public function test_the_load_more_style_loads_when_the_block_renders_first(): void {
		$this->render();

		$this->assertTrue( wp_style_is( 'mvs-load-more', 'enqueued' ) );
	}

	public function test_the_buddynext_sweep_keeps_the_styles_of_a_block_on_the_page(): void {
		add_filter( 'mvs_buddynext_active', '__return_true', 99 );
		$this->render();
		$this->assertTrue( Plugin::frontend_ui_suppressed(), 'The sweep runs on this request.' );

		Plugin::enforce_frontend_presence();

		$this->assertTrue( wp_style_is( 'mvs-explore-feed-style', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'mvs-load-more', 'enqueued' ) );
	}

	public function test_a_type_with_no_media_has_the_explore_type_panel_ready(): void {
		$html = $this->render();

		$this->assertStringContainsString( 'data-wp-bind--hidden="!context.typeEmpty"', $html );
		$this->assertStringContainsString( 'Nothing of this type yet', $html );
	}
}
