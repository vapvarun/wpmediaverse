<?php
/**
 * A member added to a group chat is told: a system line in the thread, which
 * notifies them the way every message does.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * MessagingService::create_group_conversation() and add_participant().
 */
class GroupAddedNoticeTest extends WP_UnitTestCase {

	private function user( string $name ): int {
		return self::factory()->user->create( array( 'display_name' => $name ) );
	}

	private function unread( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications WHERE user_id = %d AND type = 'new_message'", $user_id ) );
	}

	private function lines( int $conv ): array {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}mvs_messages WHERE conversation_id = %d AND message_type = 'system' ORDER BY id", $conv ) );
	}

	public function test_creating_a_group_and_adding_a_member_each_tell_the_added_members(): void {
		$owner = $this->user( 'Aisha' );
		$ben   = $this->user( 'Ben' );
		$carol = $this->user( 'Carol' );
		$dan   = $this->user( 'Dan' );
		$msg   = Plugin::container()->get( 'messaging' );
		wp_set_current_user( $owner );

		$conv = $msg->create_group_conversation( $owner, array( $ben, $carol ), 'Trip' );
		$this->assertSame( array( 'Aisha added Ben and Carol' ), $this->lines( $conv ) );
		$this->assertSame( 1, $this->unread( $ben ), 'Ben is notified that he was added.' );

		$this->assertTrue( $msg->add_participant( $conv, $dan ) );
		$this->assertSame( 'Aisha added Dan', $this->lines( $conv )[1] ?? '' );
		$this->assertSame( 1, $this->unread( $dan ), 'Dan is notified too.' );
	}

	public function test_a_space_chat_or_an_import_posts_no_line(): void {
		$owner = $this->user( 'Aisha' );
		$ben   = $this->user( 'Ben' );
		$msg   = Plugin::container()->get( 'messaging' );
		wp_set_current_user( $owner );

		$space = $msg->create_group_conversation(
			$owner,
			array( $ben ),
			'Space',
			array(
				'container_type' => 'space',
				'container_id'   => 7,
			)
		);
		$this->assertSame( array(), $this->lines( $space ) );
		$import = $msg->create_group_conversation( $owner, array( $ben ), 'Old', array( 'created_at' => '2025-01-01 10:00:00' ) );
		$this->assertSame( array(), $this->lines( $import ) );
	}
}
