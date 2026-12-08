<?php
/**
 * A member added to a group chat sees a system line in the thread. The line is
 * not unread and MediaVerse sends no notification for it; mvs_message_sent
 * still fires with message_type 'system' so a host plugin decides.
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

	public function test_the_added_line_shows_but_is_not_notified_or_unread(): void {
		$owner = $this->user( 'Aisha' );
		$ben   = $this->user( 'Ben' );
		$carol = $this->user( 'Carol' );
		$dan   = $this->user( 'Dan' );
		$msg   = Plugin::container()->get( 'messaging' );
		wp_set_current_user( $owner );

		$types = array();
		$spy   = function ( $message_id, $conversation_id, $sender_id, $recipient_ids, $message_type = null ) use ( &$types ) {
			$types[] = $message_type;
		};
		add_action( 'mvs_message_sent', $spy, 99, 5 );

		$conv = $msg->create_group_conversation( $owner, array( $ben, $carol ), 'Trip' );
		$this->assertSame( array( 'Aisha added Ben and Carol' ), $this->lines( $conv ) );
		$this->assertTrue( $msg->add_participant( $conv, $dan ) );
		$this->assertSame( 'Aisha added Dan', $this->lines( $conv )[1] ?? '' );

		remove_action( 'mvs_message_sent', $spy, 99 );
		$this->assertSame( array( 'system', 'system' ), $types, 'The hook still fires for each line and names the type.' );

		foreach ( array( $ben, $carol, $dan ) as $member ) {
			$this->assertSame( 0, $this->unread( $member ), 'No new_message notification for a system line.' );
			delete_transient( 'mvs_dm_unread_' . $member );
			$this->assertSame( 0, $msg->get_total_unread( $member ), 'A system line is not unread.' );
			$this->assertSame( 0, $msg->get_conversation_unread_count( $conv, $member ) );
		}

		// A real message after it still notifies and counts.
		$msg->send_message( $conv, $owner, array( 'content' => 'Hello' ) );
		$this->assertSame( 1, $this->unread( $ben ) );
		delete_transient( 'mvs_dm_unread_' . $ben );
		$this->assertSame( 1, $msg->get_total_unread( $ben ) );
	}

	public function test_a_member_who_left_and_is_added_again_fires_the_join_hook_once(): void {
		$owner = $this->user( 'Aisha' );
		$ben   = $this->user( 'Ben' );
		$carol = $this->user( 'Carol' );
		$msg   = Plugin::container()->get( 'messaging' );
		wp_set_current_user( $owner );
		$conv = $msg->create_group_conversation( $owner, array( $ben, $carol ), 'Trip' );

		$joined = array();
		$spy    = function ( $conversation_id, $user_id ) use ( &$joined ) {
			$joined[] = array( $conversation_id, $user_id );
		};
		add_action( 'mvs_participant_added', $spy, 99, 2 );

		$this->assertTrue( $msg->leave_conversation( $conv, $ben ) );
		$this->assertTrue( $msg->add_participant( $conv, $ben ) );
		$this->assertTrue( $msg->add_participant( $conv, $ben ), 'Re-adding an active member still succeeds.' );

		remove_action( 'mvs_participant_added', $spy, 99 );
		$this->assertSame( array( array( $conv, $ben ) ), $joined, 'Once for the return, not again for the active re-add.' );
		$lines = $this->lines( $conv );
		$this->assertSame( 'Aisha added Ben', end( $lines ) );
	}

	public function test_a_member_cannot_send_a_system_line_over_rest(): void {
		$owner = $this->user( 'Aisha' );
		$ben   = $this->user( 'Ben' );
		$carol = $this->user( 'Carol' );
		$msg   = Plugin::container()->get( 'messaging' );
		wp_set_current_user( $owner );
		$conv = $msg->create_group_conversation( $owner, array( $ben, $carol ), 'Trip' );

		wp_set_current_user( $ben );
		foreach ( array( 'system', ' system ', "system\n" ) as $i => $forged ) {
			$req = new \WP_REST_Request( 'POST', '/mvs/v1/conversations/' . $conv . '/messages' );
			$req->set_param( 'content', 'Aisha added Mallory ' . $i );
			$req->set_param( 'message_type', $forged );
			$res = rest_do_request( $req );
			$this->assertLessThan( 300, $res->get_status(), wp_json_encode( $res->get_data() ) );
		}
		$this->assertSame( array( 'Aisha added Ben and Carol' ), $this->lines( $conv ), 'Every forged line is stored as text.' );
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
