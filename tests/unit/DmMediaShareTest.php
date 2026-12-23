<?php
/**
 * A DM that points at a media item: the story-reply contract (MVA-PF-04), and what a viewer who may not
 * see that media gets.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * A story reply is a message with media_id (the story) and metadata.story_media_id: both come back in the
 * message list. Any member can put any media id in a message, so the shared item's details (title, type,
 * links) go only to a viewer the privacy rules let see it now; before 2.8.2 a thread kept showing the title of
 * an item its owner had since made private.
 */
class DmMediaShareTest extends WP_UnitTestCase {

	private int $alice;
	private int $ben;
	private int $conv;
	private $messaging;

	public function set_up(): void {
		parent::set_up();
		$this->alice     = self::factory()->user->create();
		$this->ben       = self::factory()->user->create();
		$this->messaging = Plugin::container()->get( 'messaging' );
		$this->conv      = (int) $this->messaging->find_or_create_conversation( $this->alice, $this->ben )['conversation_id'];
	}

	private function media( int $owner, string $privacy, string $title ): int {
		return (int) Plugin::container()->get( 'media_repository' )->insert(
			array(
				'media_type'  => 'image',
				'post_author' => $owner,
				'title'       => $title,
				'slug'        => 'dm-share-' . wp_rand(),
				'file_url'    => 'https://example.com/p.jpg',
				'file_type'   => 'image/jpeg',
				'file_size'   => 10,
				'privacy'     => $privacy,
			)
		);
	}

	private function sent_as_seen_by( int $viewer, int $media_id, array $metadata = array() ): object {
		$sent = $this->messaging->send_message(
			$this->conv,
			$this->alice,
			array(
				'content'  => 'Look',
				'media_id' => $media_id,
				'metadata' => $metadata,
			)
		);
		$this->assertTrue( (bool) ( $sent['success'] ?? false ), (string) wp_json_encode( $sent ) );
		$rows = $this->messaging->get_messages( $this->conv, $viewer );
		return end( $rows );
	}

	public function test_a_story_reply_comes_back_with_its_story_reference(): void {
		$story = $this->media( $this->ben, 'public', 'Ben at the beach' );

		$msg = $this->sent_as_seen_by( $this->ben, $story, array( 'story_media_id' => $story ) );

		$this->assertSame( $story, (int) $msg->media_id );
		$this->assertSame( array( 'story_media_id' => $story ), $msg->metadata );
		$this->assertSame( $story, $msg->media_share['id'] );
	}

	public function test_a_shared_item_its_owner_made_private_tells_the_viewer_nothing(): void {
		$carol = self::factory()->user->create();
		$photo = $this->media( $carol, 'public', 'Carol private title' );
		$this->sent_as_seen_by( $this->ben, $photo );

		// Carol hides the photo after Alice shared it.
		Plugin::container()->get( 'media_repository' )->set_many( $photo, array( 'privacy' => 'private' ) );
		$rows = $this->messaging->get_messages( $this->conv, $this->ben );
		$msg  = end( $rows );

		$this->assertNull( $msg->media_share ?? null, 'The private item\'s title reached a member who may not see it.' );
		$this->assertStringNotContainsString( 'Carol private title', (string) wp_json_encode( $msg ) );
	}
}
