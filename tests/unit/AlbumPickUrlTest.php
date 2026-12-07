<?php
/**
 * The album page's "Choose from your media" link.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\DashboardSections;

/**
 * DashboardSections::album_pick_url() offers the picker to whoever can edit the album, and to no one else.
 */
class AlbumPickUrlTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'mvs_page_dashboard', self::factory()->post->create( array( 'post_type' => 'page' ) ) );
	}

	public function test_owner_gets_the_album_window_for_that_album(): void {
		$owner = self::factory()->user->create();
		$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $owner ) );
		wp_set_current_user( $owner );

		$url = DashboardSections::album_pick_url( $album );

		$this->assertStringContainsString( 'edit_album=' . $album, $url );
		$this->assertSame( DashboardSections::url( 'albums' ), remove_query_arg( 'edit_album', $url ) );
	}

	public function test_another_member_and_a_visitor_get_no_link(): void {
		$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => self::factory()->user->create() ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( '', DashboardSections::album_pick_url( $album ) );

		wp_set_current_user( 0 );
		$this->assertSame( '', DashboardSections::album_pick_url( $album ) );
	}
}
