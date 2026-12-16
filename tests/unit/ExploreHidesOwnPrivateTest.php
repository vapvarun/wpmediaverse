<?php
/**
 * Explore lists only what other members can see; a member's own non-public
 * items stay in My Media and on their own author-scoped listings
 * (owner ruling 2026-12-16, Basecamp 10603050976).
 *
 * @package WPMediaVerse
 */

use WPMediaVerse\Core\Plugin;

class ExploreHidesOwnPrivateTest extends WP_UnitTestCase {

	private int $owner;
	private int $public_id;
	private int $private_id;

	public function set_up(): void {
		parent::set_up();
		$this->owner      = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->public_id  = $this->media( 'public' );
		$this->private_id = $this->media( 'private' );
	}

	private function media( string $privacy ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'             => "Own {$privacy}",
				'post_author'       => $this->owner,
				'media_type'        => 'image',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => $privacy,
				'file_path'         => "2026/12/{$privacy}.jpg",
			)
		);
	}

	private function explore_ids( array $extra = array() ): array {
		$rows = Plugin::container()->get( 'media_repository' )->query(
			array_merge(
				array(
					'status'            => 'publish',
					'moderation_status' => 'approved',
					'privacy'           => 'explore',
					'viewer_id'         => $this->owner,
					'per_page'          => 100,
				),
				$extra
			)
		);
		return array_map( static fn( $row ) => (int) ( is_object( $row ) ? $row->media_id : $row['media_id'] ), (array) $rows );
	}

	public function test_explore_hides_the_viewers_own_private_item(): void {
		$ids = $this->explore_ids();

		$this->assertContains( $this->public_id, $ids, 'The owner\'s public item belongs in Explore.' );
		$this->assertNotContains( $this->private_id, $ids, 'An Only me item must not be listed in the shared Explore feed.' );
	}

	public function test_a_listing_scoped_to_the_owner_keeps_it(): void {
		$ids = $this->explore_ids( array( 'author_id' => $this->owner ) );

		$this->assertContains( $this->private_id, $ids, 'The owner\'s own listing still shows their private item.' );
	}

	public function test_the_member_rule_still_includes_own_items_by_default(): void {
		list( $sql, $params ) = Plugin::container()->get( 'media_repository' )->member_privacy_clause( 'm', $this->owner );

		$this->assertStringContainsString( 'post_author = %d', $sql, 'Stories bar and member lists keep the owner grant.' );
		$this->assertContains( $this->owner, $params );
	}
}
