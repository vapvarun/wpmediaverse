<?php
/**
 * The back link on an album or collection page: the owner goes back to their own list in My Media, anyone else to
 * the author's profile.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\DashboardSections;
use WPMediaVerse\Core\Plugin;

/**
 * TemplateHelpers::get_parent_route() for album and collection.
 */
class AlbumBackLinkTest extends WP_UnitTestCase {

	public function test_owner_goes_back_to_their_list_and_others_to_the_profile(): void {
		$owner   = self::factory()->user->create();
		$visitor = self::factory()->user->create();
		$helpers = Plugin::container()->get( 'template_helpers' );

		wp_set_current_user( $owner );
		$this->assertSame( DashboardSections::url( 'albums' ), $helpers->get_parent_route( 'album', array( 'author_id' => $owner ) )['url'] );
		$this->assertSame( DashboardSections::url( 'collections' ), $helpers->get_parent_route( 'collection', array( 'author_id' => $owner ) )['url'] );

		wp_set_current_user( $visitor );
		$this->assertSame( $helpers->get_user_profile_url( $owner ), $helpers->get_parent_route( 'album', array( 'author_id' => $owner ) )['url'] );
	}
}
