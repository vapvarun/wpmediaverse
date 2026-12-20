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
}
