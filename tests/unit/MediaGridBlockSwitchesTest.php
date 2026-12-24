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

	/** The page links under a block turn its own pages, and no other grid's. */
	public function test_the_page_links_of_a_block_turn_its_pages(): void {
		$this->go_to( get_permalink( self::factory()->post->create() ) );
		$author = 987654; // No account: only this test's photos belong to it.
		$ids    = array();
		foreach ( array( 'Oldest', 'Middle', 'Newest' ) as $i => $title ) {
			$ids[] = (int) Plugin::container()->get( 'media_repository' )->insert(
				array(
					'title'             => $title . ' grid page photo',
					'post_author'       => $author,
					'media_type'        => 'image',
					'status'            => 'publish',
					'moderation_status' => 'approved',
					'privacy'           => 'public',
					'created_at'        => '2026-10-0' . ( $i + 1 ) . ' 10:00:00',
				)
			);
		}
		$attrs = '{"uniqueId":"abc12","perPage":2,"userId":' . $author . '}';

		$first = $this->grid( $attrs );
		$this->assertStringContainsString( 'Newest', $first );
		$this->assertStringNotContainsString( 'Oldest', $first );
		$this->assertStringContainsString( 'mvs-page-abc12=2', $first, 'The link names this grid.' );

		$_GET['mvs-page-abc12'] = '2';
		$second                 = $this->grid( $attrs );
		$other                  = $this->grid( str_replace( 'abc12', 'xyz99', $attrs ) );
		unset( $_GET['mvs-page-abc12'] );
		$this->assertStringContainsString( 'Oldest', $second );
		$this->assertStringNotContainsString( 'Newest', $second );
		$this->assertStringContainsString( 'Newest', $other, 'Another grid on the page stays where it was.' );

		update_option( 'mvs_items_per_page', 2 );
		set_query_var( 'paged', 2 );
		$shortcode = do_shortcode( '[mvs_gallery user_id="' . $author . '" layout="grid"]' );
		set_query_var( 'paged', '' );
		delete_option( 'mvs_items_per_page' );
		foreach ( $ids as $id ) {
			Plugin::container()->get( 'media_repository' )->delete_cascade( $id );
		}
		$this->assertStringContainsString( 'Oldest', $shortcode, 'Old /page/2/ links of a shortcode grid still work.' );
	}
}
