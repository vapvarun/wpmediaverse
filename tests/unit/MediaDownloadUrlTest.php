<?php
/**
 * GET /media/{id} carries a download_url (a signed link that saves the file) only
 * for someone who may download it: signed in, may view, downloads allowed.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class MediaDownloadUrlTest extends WP_UnitTestCase {

	private int $owner;

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->owner = self::factory()->user->create( array( 'role' => 'author' ) );
		do_action( 'rest_api_init' );
	}

	private function media( string $allow_download ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'media_type'  => 'image',
				'post_author' => $this->owner,
				'title'       => 'Harbour at dawn',
				'slug'        => 'harbour-' . wp_rand(),
				'file_url'    => 'https://example.com/harbour.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => 'public',
			)
		);
		$this->assertGreaterThan( 0, $id );
		$repo->set( $id, 'allow_download', $allow_download );
		return $id;
	}

	private function read( int $id ): array {
		return (array) rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/media/' . $id ) )->get_data();
	}

	public function test_member_who_may_download_gets_a_saving_link(): void {
		$id = $this->media( '1' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$data = $this->read( $id );
		$this->assertArrayHasKey( 'allow_download', $data, wp_json_encode( $data ) );
		$this->assertTrue( $data['allow_download'] );
		$this->assertStringContainsString( 'mvs_dl=1', (string) ( $data['download_url'] ?? '' ) );
	}

	public function test_visitor_gets_no_link(): void {
		$id = $this->media( '1' );
		wp_set_current_user( 0 );
		$data = $this->read( $id );
		$this->assertSame( $id, (int) ( $data['id'] ?? 0 ), 'The visitor can read the item.' );
		$this->assertArrayNotHasKey( 'download_url', $data );
	}

	public function test_owner_turned_downloads_off_no_link(): void {
		$id = $this->media( '0' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$data = $this->read( $id );
		$this->assertFalse( $data['allow_download'] );
		$this->assertArrayNotHasKey( 'download_url', $data );
	}
}
