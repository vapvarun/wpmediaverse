<?php
/**
 * What a member's Media tab lists and counts, per viewer. One rule for the tiles and the count.
 *
 * Visitors and other members see only published AND approved items their privacy allows; the owner and moderators
 * also see the owner's published items that are pending or rejected. A draft has no page to open, so it is never listed. BuddyNext's calls (status publish, a viewer id) are unchanged.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * query_by_author() and count_visible_by_author().
 */
class AuthorListingScopeTest extends WP_UnitTestCase {

	private int $owner;

	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->owner = self::factory()->user->create( array( 'role' => 'author' ) );
		$repo        = Plugin::container()->get( 'media_repository' );
		$make        = function ( string $key, array $over ) use ( $repo ) {
			$this->ids[ $key ] = (int) $repo->insert(
				array_merge(
					array(
						'title'             => $key,
						'post_author'       => $this->owner,
						'status'            => 'publish',
						'privacy'           => 'public',
						'moderation_status' => 'approved',
						'media_type'        => 'image',
						'file_type'         => 'image/jpeg',
						'file_path'         => '2026/11/' . $key . '.jpg',
					),
					$over
				)
			);
		};
		$make( 'open', array() );
		$make(
			'held',
			array(
				'status'            => 'draft',
				'moderation_status' => 'pending',
			)
		);
		$make( 'rejected', array( 'moderation_status' => 'rejected' ) );
		$make( 'private', array( 'privacy' => 'private' ) );
	}

	private function listed( int $viewer ): array {
		$repo = Plugin::container()->get( 'media_repository' );
		$rows = $repo->query_by_author(
			$this->owner,
			array(
				'viewer_id' => $viewer,
				'limit'     => 50,
				'status'    => 'publish',
			)
		);
		$keys = array_flip( $this->ids );
		$list = array_map( static fn( $r ) => $keys[ (int) $r['media_id'] ] ?? 'other', $rows );
		sort( $list );
		$count = $repo->count_visible_by_author( $this->owner, $viewer, array( 'status' => 'publish' ) );
		$this->assertSame( count( $list ), $count, 'The count must equal the tiles.' );
		return $list;
	}

	public function test_a_visitor_and_another_member_see_only_what_is_open_to_them(): void {
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertSame( array( 'open' ), $this->listed( 0 ), 'A visitor: public, published and approved only.' );
		$this->assertSame( array( 'open' ), $this->listed( $other ), 'Another member: no held, rejected or private item.' );
	}

	public function test_the_owner_and_a_moderator_also_see_rejected_and_private_but_never_a_draft(): void {
		$moderator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$all       = array( 'open', 'private', 'rejected' );

		$this->assertSame( $all, $this->listed( $this->owner ), 'The owner sees every published item of theirs; the held draft stays in the moderation queue.' );
		$this->assertSame( $all, $this->listed( $moderator ), 'A moderator sees the same.' );
	}

	/**
	 * The REST list (profile Load More) must use the same rule as the server-rendered tiles, or page 2 starts a row late.
	 */
	public function test_the_rest_author_list_matches_the_tiles_for_a_moderator_and_a_visitor(): void {
		$ids_for = function ( int $viewer ): array {
			wp_set_current_user( $viewer );
			$req = new \WP_REST_Request( 'GET', '/mvs/v1/media' );
			$req->set_param( 'author', $this->owner );
			$req->set_param( 'per_page', 50 );
			$data = rest_do_request( $req )->get_data();
			$keys = array_flip( $this->ids );
			$out  = array_map( static fn( $r ) => $keys[ (int) ( $r['id'] ?? 0 ) ] ?? 'other', (array) $data );
			sort( $out );
			return $out;
		};

		$moderator = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertContains( 'rejected', $ids_for( $moderator ), 'A moderator sees the rejected published item, like the tiles.' );
		$this->assertNotContains( 'rejected', $ids_for( 0 ), 'A visitor does not.' );
		$this->assertContains( 'rejected', $ids_for( $this->owner ), 'The owner does.' );
	}
}
