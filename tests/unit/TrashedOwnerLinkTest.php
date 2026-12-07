<?php
/**
 * A photo in the trash is not handed to its owner with a link that 403s:
 * the owner gets nothing (it reads as missing), a moderator still gets a
 * working link for the admin Trash list, and a document keeps its own trash.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WP_REST_Request;
use WPMediaVerse\Core\Plugin;

class TrashedOwnerLinkTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	private function trashed_photo( int $owner, string $privacy ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'title'       => 'Trashed ' . $privacy,
				'post_author' => $owner,
				'status'      => 'publish',
				'media_type'  => 'image',
				'privacy'     => $privacy,
				'file_path'   => '2026/12/trashed.jpg',
				'file_type'   => 'image/jpeg',
			)
		);
		$this->assertTrue( $repo->trash( $id ) );
		Plugin::container()->get( 'privacy' )->flush_cache();
		return $id;
	}

	private function get( int $id ): \WP_REST_Response {
		return rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/media/' . $id ) );
	}

	/**
	 * @dataProvider privacies
	 */
	public function test_owner_gets_no_link_to_a_trashed_photo( string $privacy ): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = $this->trashed_photo( $owner, $privacy );
		wp_set_current_user( $owner );

		$this->assertSame( 404, $this->get( $id )->get_status() );
	}

	public function privacies(): array {
		return array(
			'public'  => array( 'public' ),
			'private' => array( 'private' ),
		);
	}

	public function test_visitor_gets_nothing_for_a_trashed_public_photo(): void {
		$id = $this->trashed_photo( self::factory()->user->create( array( 'role' => 'author' ) ), 'public' );
		wp_set_current_user( 0 );

		$this->assertSame( 404, $this->get( $id )->get_status() );
	}

	public function test_moderator_still_reads_it_with_a_working_link(): void {
		$owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$id    = $this->trashed_photo( $owner, 'private' );
		$mod   = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $mod );

		$this->assertSame( 200, $this->get( $id )->get_status() );
		$this->assertFalse( Plugin::container()->get( 'signed_urls' )->refuses_trashed( $id, $mod ) );
	}
}
