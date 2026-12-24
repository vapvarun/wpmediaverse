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
use WPMediaVerse\Services\PrivacyService;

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

	/**
	 * Every media write that takes a privacy saves the people list, refuses "custom" without one, and clears it after.
	 */
	public function test_media_writes_store_require_and_clear_the_people(): void {
		$owner  = self::factory()->user->create( array( 'role' => 'author' ) );
		$listed = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$repo   = Plugin::container()->get( 'media_repository' );
		$ids    = array();
		foreach ( array( 'One', 'Two' ) as $title ) {
			$ids[] = $repo->insert(
				array(
					'title'       => $title,
					'post_author' => $owner,
					'privacy'     => 'public',
					'media_type'  => 'image',
				)
			);
		}
		wp_set_current_user( $owner );
		$send  = static function ( string $method, string $route, array $body ) {
			$request = new WP_REST_Request( $method, $route );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
			return rest_do_request( $request );
		};
		$sees  = static function ( int $media_id, int $user_id ): bool {
			$privacy = Plugin::container()->get( 'privacy' );
			$privacy->flush_cache();
			return $privacy->can_view( $media_id, $user_id );
		};
		$route = '/mvs/v1/media/' . $ids[0];

		$refused = $send( 'PUT', $route, array( 'privacy' => 'custom' ) );
		$this->assertSame( array( 400, 'mvs_privacy_people_required' ), array( $refused->get_status(), $refused->get_data()['code'] ) );
		$this->assertSame( 400, $send( 'PUT', $route, array( 'privacy' => 'custom', 'custom_users' => array( 99999999 ) ) )->get_status(), 'Nobody who exists.' );
		$this->assertSame( 'public', $repo->get( $ids[0], 'privacy' ), 'A refusal changes nothing.' );

		$this->assertSame( 200, $send( 'PUT', $route, array( 'privacy' => 'custom', 'custom_users' => array( $listed ) ) )->get_status() );
		$this->assertSame( array( true, false, false ), array( $sees( $ids[0], $listed ), $sees( $ids[0], $other ), $sees( $ids[0], 0 ) ) );

		$this->assertSame( 200, $send( 'PUT', $route, array( 'title' => 'Renamed', 'privacy' => 'custom' ) )->get_status(), 'An edit screen sends the current level back.' );
		$this->assertTrue( $sees( $ids[0], $listed ) );

		$send( 'PUT', $route, array( 'privacy' => 'custom', 'custom_users' => array( $other ) ) );
		$this->assertSame( array( false, true ), array( $sees( $ids[0], $listed ), $sees( $ids[0], $other ) ) );

		update_option( 'mvs_allow_user_privacy', '0' );
		$this->assertSame( 403, $send( 'PUT', $route, array( 'privacy' => 'custom', 'custom_users' => array( $listed ) ) )->get_status(), 'Locked by the owner: the list is privacy too.' );
		$this->assertSame( 200, $send( 'PUT', $route, array( 'privacy' => 'custom', 'custom_users' => array( $other ) ) )->get_status() );
		update_option( 'mvs_allow_user_privacy', '1' );

		$send( 'PUT', $route, array( 'privacy' => 'private' ) );
		$this->assertSame( array(), PrivacyService::custom_access_ids( $ids[0] ) );

		$bulk = array(
			'action'    => 'change_privacy',
			'media_ids' => $ids,
			'privacy'   => 'custom',
		);
		$this->assertSame( 400, $send( 'POST', '/mvs/v1/media/bulk', $bulk )->get_status() );
		$this->assertSame( 2, $send( 'POST', '/mvs/v1/media/bulk', $bulk + array( 'custom_users' => array( $listed ) ) )->get_data()['processed'] );
		$this->assertSame( array( true, true ), array( $sees( $ids[0], $listed ), $sees( $ids[1], $listed ) ) );
	}
}
