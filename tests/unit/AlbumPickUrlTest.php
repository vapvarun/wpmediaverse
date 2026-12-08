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

	public function test_a_return_address_is_carried_only_when_it_is_this_site(): void {
		$owner = self::factory()->user->create();
		$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => $owner ) );
		wp_set_current_user( $owner );
		$tab = home_url( '/members/owner/media/albums/trip/' );

		parse_str( (string) wp_parse_url( DashboardSections::album_pick_url( $album, $tab ), PHP_URL_QUERY ), $q );
		$this->assertSame( $tab, rawurldecode( $q['return_to'] ?? '' ) );

		parse_str( (string) wp_parse_url( DashboardSections::album_pick_url( $album, 'https://evil.example/x' ), PHP_URL_QUERY ), $q );
		$this->assertArrayNotHasKey( 'return_to', $q );
	}

	public function test_another_member_and_a_visitor_get_no_link(): void {
		$album = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_author' => self::factory()->user->create() ) );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( '', DashboardSections::album_pick_url( $album ) );

		wp_set_current_user( 0 );
		$this->assertSame( '', DashboardSections::album_pick_url( $album ) );
	}
}
