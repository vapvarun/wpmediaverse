<?php
/**
 * An album of photos a viewer may not open costs one chat-share lookup for the
 * whole list, not one per photo, and the answers stay the same.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class AlbumGrantBatchTest extends WP_UnitTestCase {

	private int $owner;
	private int $viewer;

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->owner  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * An album of $hidden private photos; the first one is shared with the viewer in a chat.
	 *
	 * @return array{0:int,1:int[]} Album id, item ids.
	 */
	private function album( int $hidden ): array {
		$repo  = Plugin::container()->get( 'media_repository' );
		$album = (int) self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_author' => $this->owner,
				'post_status' => 'publish',
			)
		);
		$ids   = array();
		for ( $i = 0; $i < $hidden; $i++ ) {
			$ids[] = (int) $repo->insert(
				array(
					'title'       => 'Hidden ' . $i,
					'post_author' => $this->owner,
					'status'      => 'publish',
					'media_type'  => 'image',
					'privacy'     => 'private',
				)
			);
		}
		wp_set_current_user( 0 );
		Plugin::container()->get( 'albums' )->add_items( $album, $ids );
		foreach ( $ids as $id ) {
			$repo->set( $id, 'privacy', 'private' );
		}

		$messaging = Plugin::container()->get( 'messaging' );
		$conv      = $messaging->find_or_create_conversation( $this->owner, $this->viewer );
		$sent      = $messaging->send_message(
			(int) $conv['conversation_id'],
			$this->owner,
			array(
				'message_type' => 'media_share',
				'media_id'     => $ids[0],
			)
		);
		$this->assertTrue( $sent['success'], 'Fixture: the owner shares the first photo in a chat.' );

		return array( $album, $ids );
	}

	private function chat_lookups( callable $run ): int {
		$n     = 0;
		$count = static function ( $sql ) use ( &$n ) {
			if ( false !== strpos( (string) $sql, 'mvs_messages' ) ) {
				++$n;
			}
			return $sql;
		};
		Plugin::container()->get( 'privacy' )->flush_cache();
		add_filter( 'query', $count );
		$run();
		remove_filter( 'query', $count );
		return $n;
	}

	public function test_hidden_items_cost_one_chat_lookup_and_answer_the_same(): void {
		$albums = Plugin::container()->get( 'albums' );
		$repo   = Plugin::container()->get( 'media_repository' );

		foreach ( array( 4, 12 ) as $hidden ) {
			list( $album, $ids ) = $this->album( $hidden );
			wp_set_current_user( $this->viewer );

			$seen    = array();
			$lookups = $this->chat_lookups(
				function () use ( $albums, $album, &$seen ) {
					$seen = $albums->viewable_item_ids( $album, $this->viewer );
				}
			);
			$this->assertSame( 1, $lookups, "{$hidden} hidden photos: one chat lookup for the album." );
			$this->assertSame( array( $ids[0] ), array_map( 'intval', $seen ), 'Only the photo shared in the chat is listed.' );

			// The same answers item by item, with nothing primed.
			$privacy = Plugin::container()->get( 'privacy' );
			$privacy->flush_cache();
			$repo->prefetch( $ids );
			foreach ( $ids as $i => $id ) {
				$this->assertSame( 0 === $i, $privacy->can_list( $id, $this->viewer ) );
			}
		}
	}
}
