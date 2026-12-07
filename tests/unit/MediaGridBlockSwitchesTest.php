<?php
/**
 * The media grid block's Show lightbox and Show reactions switches change the front end.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * Mvs/media-grid render.php honours showLightbox and showReactions; defaults keep both on.
 */
class MediaGridBlockSwitchesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => 'Grid switch photo',
				'post_author'       => self::factory()->user->create(),
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'public',
				'file_path'         => '2026/10/grid-switch.jpg',
				'file_type'         => 'image/jpeg',
			)
		);
		wp_set_current_user( 0 );
	}

	private function grid( string $attrs = '' ): string {
		return do_blocks( '<!-- wp:mvs/media-grid ' . ( '' === $attrs ? '' : $attrs . ' ' ) . '/-->' );
	}

	public function test_a_saved_block_with_default_switches_shows_reactions_and_opens_the_lightbox(): void {
		Plugin::enqueue_frontend_assets(); // Registers mvs-load-more, as wp_enqueue_scripts does before content renders.
		$html = $this->grid();

		$this->assertStringContainsString( 'data-lucide="heart"', $html, 'Reactions show by default, as before.' );
		$this->assertStringContainsString( ' data-mvs-grid-container', $html, 'Lightbox on: load-more.js opens tile clicks in the lightbox.' );
		$this->assertTrue( wp_script_is( 'mvs-load-more', 'enqueued' ), 'The click handler is on the page.' );
	}

	public function test_switching_both_off_drops_the_reaction_count_and_the_lightbox_trigger(): void {
		$html = $this->grid( '{"showLightbox":false,"showReactions":false}' );

		$this->assertStringContainsString( 'Grid switch photo', $html, 'The tile still renders.' );
		$this->assertStringNotContainsString( 'data-lucide="heart"', $html );
		$this->assertStringNotContainsString( 'data-mvs-grid-container', $html, 'Lightbox off: the tile is a plain link to the media page.' );
		$this->assertStringContainsString( 'data-lucide="message-circle"', $html, 'Other counts stay.' );
	}
}
