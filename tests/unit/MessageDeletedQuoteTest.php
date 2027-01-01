<?php
/**
 * A deleted or unsent message leaves no words behind in a reply that quoted it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * A deleted or unsent message leaves no words behind in a reply that quoted it.
 */
class MessageDeletedQuoteTest extends WP_UnitTestCase {

	/**
	 * Both ways a sender takes a message back.
	 */
	public function kinds(): array {
		return array(
			'delete' => array( 'delete_message' ),
			'unsend' => array( 'unsend_message' ),
		);
	}

	/**
	 * @dataProvider kinds
	 */
	public function test_quote_of_a_removed_message_carries_no_words( string $remove ): void {
		$a = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$words   = 'words the sender takes back';
		$msg     = (int) $service->send_message( $convo, $a, array( 'content' => $words ) )['message_id'];
		$reply   = (int) $service->send_message(
			$convo,
			$b,
			array(
				'content'   => 'a reply',
				'parent_id' => $msg,
			)
		)['message_id'];
		$since   = gmdate( 'Y-m-d H:i:s', time() - 30 );

		$this->assertTrue( $service->$remove( $msg, $a )['success'] );

		// The other member's thread read, and the poll, carry the words nowhere.
		$this->assertStringNotContainsString( $words, (string) wp_json_encode( $service->get_messages( $convo, $b ) ) );
		$this->assertStringNotContainsString( $words, (string) wp_json_encode( $service->poll( $b, $since ) ) );

		$preview = $service->get_message_preview( $msg, $convo );
		$this->assertTrue( $preview['is_deleted'] );
		$this->assertSame( '', $preview['sender'] );
		$this->assertSame( $a, $preview['sender_id'] );

		$quoted = wp_list_filter( $service->get_messages( $convo, $b ), array( 'id' => $reply ) );
		$this->assertTrue( reset( $quoted )->parent_preview['is_deleted'] );

		// Moderators keep the words of a deleted message. Unsend erases the stored text by design.
		$mod = $service->get_message_for_moderation( $msg );
		$this->assertSame( 'delete_message' === $remove ? $words : '', $mod['content'] );
		$this->assertTrue( $mod['deleted'] );
	}

	public function test_delete_reaches_an_open_thread_through_changed_rows(): void {
		global $wpdb;

		$a = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$msg     = (int) $service->send_message( $convo, $a, array( 'content' => 'an old message' ) )['message_id'];

		// Older than the poll's window, so only the changed rows can tell an open thread.
		$old = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$wpdb->update(
			$wpdb->prefix . 'mvs_messages',
			array(
				'created_at' => $old,
				'updated_at' => $old,
			),
			array( 'id' => $msg )
		);
		$since = gmdate( 'Y-m-d H:i:s', time() - 60 );

		$service->delete_message( $msg, $a );

		$rows = wp_list_filter( $service->poll_reaction_updates( $b, $since ), array( 'id' => $msg ) );
		$this->assertCount( 1, $rows );
		$this->assertTrue( reset( $rows )['deleted'] );
	}

	public function test_quote_of_a_live_message_keeps_its_words(): void {
		$a = self::factory()->user->create(
			array(
				'role'         => 'subscriber',
				'display_name' => 'Asha',
			)
		);
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$msg     = (int) $service->send_message( $convo, $a, array( 'content' => 'still here' ) )['message_id'];

		$preview = $service->get_message_preview( $msg, $convo );
		$this->assertSame( 'still here', $preview['content'] );
		$this->assertSame( 'Asha', $preview['sender'] );
		$this->assertFalse( $preview['is_deleted'] );
	}

	/**
	 * @dataProvider kinds
	 */
	public function test_a_removed_message_leaves_the_unread_total_at_once( string $remove ): void {
		$a       = self::factory()->user->create();
		$b       = self::factory()->user->create();
		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$msg     = (int) $service->send_message( $convo, $a, array( 'content' => 'hello' ) )['message_id'];

		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'mvs_conversation_participants', array( 'status' => 'active' ), array( 'conversation_id' => $convo ) );
		delete_transient( 'mvs_dm_unread_' . $b );
		$this->assertSame( 1, $service->get_total_unread( $b ) );
		$service->$remove( $msg, $a );
		$this->assertSame( 0, $service->get_total_unread( $b ) );
	}

	/**
	 * Text after a "<" is kept, and search matches what a reader sees.
	 */
	public function test_typed_signs_are_kept_and_found(): void {
		$a       = self::factory()->user->create();
		$b       = self::factory()->user->create();
		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$service->send_message( $convo, $a, array( 'content' => 'R&D use x<y please' ) );

		foreach ( array( 'R&D', 'x<y please' ) as $typed ) {
			$this->assertCount( 1, $service->search_messages( $convo, $a, $typed ), $typed );
		}
		$this->assertCount( 0, $service->search_messages( $convo, $a, 'amp' ) );
	}
}
