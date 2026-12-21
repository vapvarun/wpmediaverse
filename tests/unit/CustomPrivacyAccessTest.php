<?php
/**
 * "Specific People" (custom) privacy opens the item to the people listed, and only them.
 *
 * The list is stored as JSON meta; a fresh request reads it back as a string, which the
 * check used to refuse, so every listed person got a 404.
 *
 * @package WPMediaVerse\Tests
 */

use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Repository\MediaRepository;

class CustomPrivacyAccessTest extends WP_UnitTestCase {

	public function test_listed_people_can_view_and_no_one_else(): void {
		$owner    = self::factory()->user->create();
		$listed   = self::factory()->user->create();
		$unlisted = self::factory()->user->create();
		$repo     = Plugin::container()->get( 'media_repository' );
		$media_id = $repo->insert(
			array(
				'title'       => 'Specific people',
				'post_author' => $owner,
				'privacy'     => 'custom',
			)
		);
		$repo->set( $media_id, 'custom_access', array( $listed ) );

		// A new request: the list comes back from the database, not from this request's cache.
		MediaRepository::reset_test_cache();
		$privacy = Plugin::container()->get( 'privacy' );
		$privacy->flush_cache();

		$this->assertTrue( $privacy->can_view( $media_id, $owner ), 'The owner sees it.' );
		$this->assertTrue( $privacy->can_view( $media_id, $listed ), 'A listed person sees it.' );
		$this->assertFalse( $privacy->can_view( $media_id, $unlisted ), 'An unlisted member does not.' );
		$this->assertFalse( $privacy->can_view( $media_id, 0 ), 'A guest does not.' );
	}
}
