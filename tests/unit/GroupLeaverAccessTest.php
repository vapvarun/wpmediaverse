<?php
/**
 * A member who left (or was removed from) a group cannot read it any more; a direct thread the member
 * "deleted for me" still comes back for them, as before.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class GroupLeaverAccessTest extends WP_UnitTestCase {

	/** @var \WPMediaVerse\Messaging\MessagingService */
	private $service;

	public function set_up(): void {
		parent::set_up();
		$this->service = \WPMediaVerse\Core\Plugin::container()->get( 'messaging' );
	}

	public function test_a_group_leaver_cannot_read_what_is_posted_after(): void {
		list( $admin, $leaver, $stayer ) = self::factory()->user->create_many( 3 );
		$group                           = $this->service->create_group_conversation( $admin, array( $leaver, $stayer ), 'Trip' );
		$this->assertGreaterThan( 0, $group );

		$this->assertNotNull( $this->service->get_conversation( $group, $leaver ) );
		$this->service->leave_conversation( $group, $leaver );
		$this->service->send_message( $group, $admin, array( 'content' => 'after you left' ) );

		$this->assertNull( $this->service->get_conversation( $group, $leaver ), 'a former member is refused' );
		$this->assertNotNull( $this->service->get_conversation( $group, $stayer ), 'a member still reads it' );
	}

	public function test_a_direct_thread_deleted_for_me_still_comes_back(): void {
		list( $me, $them ) = self::factory()->user->create_many( 2 );
		$conv              = (int) $this->service->find_or_create_conversation( $me, $them )['conversation_id'];
		$this->service->leave_conversation( $conv, $me );
		$this->service->send_message( $conv, $them, array( 'content' => 'hello again' ) );

		$this->assertNotNull( $this->service->get_conversation( $conv, $me ) );
	}

	public function test_only_people_still_in_the_group_are_told_about_a_message_and_a_request_still_is(): void {
		$messaging = \WPMediaVerse\Core\Plugin::container()->get( 'messaging' );
		list( $ann, $bob, $left, $removed ) = self::factory()->user->create_many( 4 );
		$told = array();
		$grab = static function ( $message_id, $conversation_id, $sender_id, $recipient_ids, $type = 'text' ) use ( &$told ) {
			if ( 'system' !== $type ) {
				$told = $recipient_ids;
			}
		};
		add_action( 'mvs_message_sent', $grab, 10, 5 );

		$group = $messaging->create_group_conversation( $ann, array( $bob, $left, $removed ), 'Trip' );
		$messaging->send_message( $group, $ann, array( 'content' => 'Hi all' ) );
		$this->assertEqualsCanonicalizing( array( $bob, $left, $removed ), $told );

		$messaging->leave_conversation( $group, $left );
		$messaging->remove_participant( $group, $removed );
		$messaging->send_message( $group, $ann, array( 'content' => 'Just us' ) );
		$this->assertSame( array( $bob ), $told );

		// A direct thread the other side deleted reopens for them; a pending request is announced too.
		$direct = (int) $messaging->find_or_create_conversation( $ann, $bob )['conversation_id'];
		$messaging->leave_conversation( $direct, $bob );
		$messaging->send_message( $direct, $ann, array( 'content' => 'Still there?' ) );
		$this->assertSame( array( $bob ), $told );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'status' => 'request_pending' ), array( 'conversation_id' => $direct, 'user_id' => $bob ) );
		$messaging->send_message( $direct, $ann, array( 'content' => 'A request' ) );
		remove_action( 'mvs_message_sent', $grab, 10 );
		$this->assertSame( array( $bob ), $told );
	}
}
