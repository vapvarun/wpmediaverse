<?php
/**
 * An album cover is shown to everyone who sees the album, so it is never a private item.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class AlbumCoverIsPublicTest extends WP_UnitTestCase {

	private function photo( int $author, string $privacy, string $stem ): int {
		return Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => $stem,
				'post_author'       => $author,
				'media_type'        => 'image',
				'file_type'         => 'image/jpeg',
				'file_url'          => content_url( '/uploads/wpmediaverse/' . $stem . '.jpg' ),
				'privacy'           => $privacy,
				'status'            => 'publish',
				'moderation_status' => 'approved',
			)
		);
	}

	public function test_a_private_item_pinned_in_a_public_album_is_not_the_cover(): void {
		$user   = self::factory()->user->create( array( 'role' => 'author' ) );
		$albums = Plugin::container()->get( 'albums' );
		$album  = $albums->create( $user, array( 'title' => 'Mixed', 'privacy' => 'public' ) );
		$open   = $this->photo( $user, 'public', 'open-photo' );
		$secret = $this->photo( $user, 'private', 'secret-photo' );
		$albums->add_items( $album, array( $open, $secret ) );
		// The item was made private AFTER it joined the public album (the album's own rule only applies on the way in).
		Plugin::container()->get( 'media_repository' )->set( $secret, 'privacy', 'private' );
		update_post_meta( $album, \WPMediaVerse\Services\AlbumService::COVER_META_KEY, $secret );

		$url = (string) $albums->get_cover_url( $album );

		$this->assertStringNotContainsString( 'mvs_id=' . $secret . '&', $url . '&' );
		$this->assertStringContainsString( 'mvs_id=' . $open . '&', $url . '&', 'The public item is the cover instead.' );
		$this->assertSame( $secret, (int) get_post_meta( $album, \WPMediaVerse\Services\AlbumService::COVER_META_KEY, true ), 'The owner keeps their pin; it simply is not shown.' );
	}

	public function test_a_public_pinned_item_is_the_cover(): void {
		$user   = self::factory()->user->create( array( 'role' => 'author' ) );
		$albums = Plugin::container()->get( 'albums' );
		$album  = $albums->create( $user, array( 'title' => 'Open', 'privacy' => 'public' ) );
		$first  = $this->photo( $user, 'public', 'first-photo' );
		$pinned = $this->photo( $user, 'public', 'pinned-photo' );
		$albums->add_items( $album, array( $first, $pinned ) );
		update_post_meta( $album, \WPMediaVerse\Services\AlbumService::COVER_META_KEY, $pinned );

		$this->assertStringContainsString( 'mvs_id=' . $pinned . '&', (string) $albums->get_cover_url( $album ) . '&' );
	}

	public function test_choosing_a_private_photo_as_cover_does_not_publish_it(): void {
		$user   = self::factory()->user->create( array( 'role' => 'author' ) );
		$albums = Plugin::container()->get( 'albums' );
		$album  = $albums->create( $user, array( 'title' => 'Open', 'privacy' => 'public' ) );
		$secret = $this->photo( $user, 'private', 'outsider-photo' );

		$result = $albums->set_cover( $album, $secret );

		$this->assertWPError( $result );
		$this->assertSame( 'mvs_cover_would_publish', $result->get_error_code() );
		$this->assertSame( 'private', (string) Plugin::container()->get( 'media_repository' )->get_raw( $secret, 'privacy' ), 'The photo stays private.' );
		$this->assertNotContains( $secret, array_map( 'intval', array_column( $albums->get_items( $album ), 'media_id' ) ), 'It was not added to the album on the way.' );
	}

	public function test_the_rest_cover_id_of_a_private_pin_is_not_shown_to_guests(): void {
		$user   = self::factory()->user->create( array( 'role' => 'author' ) );
		$albums = Plugin::container()->get( 'albums' );
		$album  = $albums->create( $user, array( 'title' => 'Open', 'privacy' => 'public' ) );
		$open   = $this->photo( $user, 'public', 'open2' );
		$secret = $this->photo( $user, 'private', 'secret2' );
		$albums->add_items( $album, array( $open, $secret ) );
		Plugin::container()->get( 'media_repository' )->set( $secret, 'privacy', 'private' );
		update_post_meta( $album, \WPMediaVerse\Services\AlbumService::COVER_META_KEY, $secret );

		wp_set_current_user( 0 );
		$guest = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/albums/' . $album ) )->get_data();
		$this->assertSame( 0, (int) $guest['cover_media_id'], 'A guest does not learn the id of a private photo.' );

		wp_set_current_user( $user );
		$owner = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/albums/' . $album ) )->get_data();
		$this->assertSame( $secret, (int) $owner['cover_media_id'], 'The owner keeps their pin.' );
	}
}
