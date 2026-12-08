<?php
/**
 * A gallery tile knows the kinds of media inside it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Core\TemplateHelpers;

/**
 * MediaRepository::gallery_tile_kinds() and TemplateHelpers::gallery_badge().
 */
class GalleryTileKindsTest extends WP_UnitTestCase {

	private function add( int $author, string $type, int $pos ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'title'             => 'k' . $pos,
				'post_author'       => $author,
				'media_type'        => $type,
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => 'public',
			)
		);
		$repo->set( $id, 'media_group', 'grp_kinds_test' );
		$repo->set( $id, 'group_position', $pos );
		return $id;
	}

	public function test_a_mixed_gallery_names_each_kind_on_its_badge(): void {
		$author = self::factory()->user->create();
		$cover  = $this->add( $author, 'image', 0 );
		$this->add( $author, 'video', 1 );
		$this->add( $author, 'audio', 2 );

		$kinds = Plugin::container()->get( 'media_repository' )->gallery_tile_kinds( array( $cover ), 0 );
		$this->assertSame( array( 'image', 'video', 'audio' ), $kinds[ $cover ] ?? null );

		ob_start();
		TemplateHelpers::gallery_badge( 3, $kinds[ $cover ] );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '3 items: Photo, Video, Audio', $html );
		$this->assertSame( 3, substr_count( $html, 'data-lucide=' ) );
	}

	public function test_a_single_kind_gallery_keeps_the_plain_badge(): void {
		ob_start();
		TemplateHelpers::gallery_badge( 4, array( 'image' ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'title="4 items"', $html );
		$this->assertStringContainsString( 'data-lucide="images"', $html );
	}

	public function test_a_layout_tile_gets_the_badge_only_when_it_covers_a_gallery(): void {
		$author = self::factory()->user->create();
		$cover  = $this->add( $author, 'image', 0 );
		$this->add( $author, 'video', 1 );
		$tpl = Plugin::container()->get( 'template_helpers' );
		$tpl->prime_gallery_badges( array( $cover ) );
		$this->assertStringContainsString( '2 items: Photo, Video', $tpl->gallery_badge_html( $cover ) );

		$repo = Plugin::container()->get( 'media_repository' );
		$solo = (int) $repo->insert( array( 'title' => 'solo', 'post_author' => $author, 'media_type' => 'image', 'status' => 'publish', 'moderation_status' => 'approved', 'privacy' => 'public' ) );
		$this->assertSame( '', $tpl->gallery_badge_html( $solo ) );
	}
}
