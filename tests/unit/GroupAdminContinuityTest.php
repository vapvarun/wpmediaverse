<?php
/**
 * A group with members always has an admin, and nobody gets admin rights back that nobody gave them:
 * a member who comes back gets the role they were added with; when the last admin goes (leaves, deletes
 * the chat, is removed, is demoted, or their account is deleted or erased) the member who joined first
 * becomes admin. Direct chats are never touched.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class GroupAdminContinuityTest extends WP_UnitTestCase {

	/** @var \WPMediaVerse\Messaging\MessagingService */
	private $service;

	public function set_up(): void {
		parent::set_up();
		$this->service = \WPMediaVerse\Core\Plugin::container()->get( 'messaging' );
	}

	private function role( int $group, int $user ): string {
		return $this->service->get_participant_role( $group, $user );
	}

	/** Set when members joined (0 = every member of the group). */
	private function joined( int $group, int $user, string $when ): void {
		global $wpdb;
		$where = array( 'conversation_id' => $group );
		if ( $user > 0 ) {
			$where['user_id'] = $user;
		}
		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'joined_at' => $when ), $where );
	}

	public function test_a_removed_admin_added_back_as_member_is_a_member(): void {
		list( $ann, $bob, $cat ) = self::factory()->user->create_many( 3 );
		$group                   = $this->service->create_group_conversation( $ann, array( $bob, $cat ), 'Trip' );
		$this->service->set_participant_role( $group, $bob, 'admin' );

		$this->service->remove_participant( $group, $bob );
		$this->assertTrue( $this->service->add_participant( $group, $bob, 'member' ) );

		$this->assertSame( 'member', $this->role( $group, $bob ) );
	}

	public function test_an_active_admin_added_again_stays_admin(): void {
		list( $ann, $bob ) = self::factory()->user->create_many( 2 );
		$group             = $this->service->create_group_conversation( $ann, array( $bob ), 'Trip' );

		$this->service->add_participant( $group, $ann, 'member' );

		$this->assertSame( 'admin', $this->role( $group, $ann ) );
	}

	public function test_when_the_only_admin_leaves_the_earliest_member_still_there_becomes_admin(): void {
		list( $ann, $early, $mid, $late ) = self::factory()->user->create_many( 4 );
		$group                            = $this->service->create_group_conversation( $ann, array( $early, $mid, $late ), 'Trip' );
		// The earliest joiner left before; the next earliest is $mid, whatever the row order.
		$this->service->leave_conversation( $group, $early );
		$this->joined( $group, $late, '2026-01-01 00:00:00' );
		$this->joined( $group, $early, '2025-01-01 00:00:00' );
		$this->joined( $group, $mid, '2025-06-01 00:00:00' );

		$this->service->leave_conversation( $group, $ann );

		$this->assertSame( 'admin', $this->role( $group, $mid ) );
		$this->assertSame( 'member', $this->role( $group, $late ) );
		$this->assertSame( '', $this->role( $group, $early ), 'a member who left is not picked' );
	}

	public function test_the_same_joining_time_is_broken_by_who_was_added_first(): void {
		list( $ann, $first, $second ) = self::factory()->user->create_many( 3 );
		$group                        = $this->service->create_group_conversation( $ann, array( $first, $second ), 'Trip' );
		$this->joined( $group, 0, '2025-01-01 00:00:00' );

		$this->service->leave_conversation( $group, $ann );

		$this->assertSame( 'admin', $this->role( $group, $first ) );
		$this->assertSame( 'member', $this->role( $group, $second ) );
	}

	public function test_removing_or_demoting_the_last_admin_leaves_the_group_an_admin(): void {
		list( $ann, $bob, $cat ) = self::factory()->user->create_many( 3 );
		$group                   = $this->service->create_group_conversation( $ann, array( $bob, $cat ), 'Trip' );

		$this->service->remove_participant( $group, $ann );
		$this->assertSame( 'admin', $this->role( $group, $bob ) );

		$this->assertTrue( $this->service->is_last_group_admin( $group, $bob ) );
		$this->assertFalse( $this->service->is_last_group_admin( $group, $cat ) );
	}

	public function test_a_deleted_admin_account_leaves_the_group_an_admin(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		list( $ann, $bob ) = self::factory()->user->create_many( 2 );
		$group             = $this->service->create_group_conversation( $ann, array( $bob ), 'Trip' );

		wp_delete_user( $ann );

		$this->assertSame( 'admin', $this->role( $group, $bob ) );
	}

	public function test_an_erased_admin_leaves_the_group_an_admin(): void {
		$ann   = self::factory()->user->create( array( 'user_email' => 'erase-admin@example.org' ) );
		$bob   = self::factory()->user->create();
		$group = $this->service->create_group_conversation( $ann, array( $bob ), 'Trip' );

		( new \WPMediaVerse\Services\GDPRService() )->erase_social( 'erase-admin@example.org' );

		$this->assertSame( 'admin', $this->role( $group, $bob ) );
	}

	public function test_a_group_already_without_an_admin_gets_one_when_opened_and_one_with_an_admin_is_not_written(): void {
		list( $ann, $bob ) = self::factory()->user->create_many( 2 );
		$group             = $this->service->create_group_conversation( $ann, array( $bob ), 'Trip' );
		global $wpdb;
		$table = $wpdb->prefix . 'mvs_conversation_participants';
		// Before 2.8.2: the admin's row was marked left and nobody replaced them.
		$wpdb->update(
			$table,
			array( 'status' => 'left' ),
			array(
				'conversation_id' => $group,
				'user_id'         => $ann,
			)
		);

		$this->assertNotNull( $this->service->get_conversation( $group, $bob ) );
		$this->assertSame( 'admin', $this->role( $group, $bob ) );

		// Opening a group that has an admin changes nothing.
		$queries = $wpdb->num_queries;
		$before  = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, role, status FROM {$table} WHERE conversation_id = %d", $group ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->service->get_conversation( $group, $bob );
		$after = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, role, status FROM {$table} WHERE conversation_id = %d", $group ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertEquals( $before, $after );
		$this->assertGreaterThan( $queries, $wpdb->num_queries );
	}

	/**
	 * Run with Messages switched off: the `messaging` service is then not registered (Plugin::init_messaging),
	 * but stored groups are kept, so deleting or erasing their admin must still work and still pass the role on.
	 *
	 * @param callable $run What to do while Messages is off.
	 */
	private function with_messages_off( callable $run ): void {
		$container = \WPMediaVerse\Core\Plugin::container();
		$saved     = array();
		foreach ( array( 'factories', 'instances' ) as $prop ) {
			$ref = new \ReflectionProperty( $container, $prop );
			$ref->setAccessible( true );
			$list            = $ref->getValue( $container );
			$saved[ $prop ]  = $list;
			unset( $list['messaging'] );
			$ref->setValue( $container, $list );
		}
		try {
			$this->assertFalse( $container->has( 'messaging' ) );
			$run();
		} finally {
			foreach ( $saved as $prop => $list ) {
				$ref = new \ReflectionProperty( $container, $prop );
				$ref->setAccessible( true );
				$ref->setValue( $container, $list );
			}
		}
	}

	public function test_with_messages_off_a_deleted_admin_still_leaves_the_group_an_admin(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		list( $ann, $bob ) = self::factory()->user->create_many( 2 );
		$group             = $this->service->create_group_conversation( $ann, array( $bob ), 'Trip' );

		$this->with_messages_off(
			static function () use ( $ann ) {
				wp_delete_user( $ann );
			}
		);

		$this->assertSame( 'admin', $this->role( $group, $bob ) );
	}

	public function test_with_messages_off_an_erased_admin_still_leaves_the_group_an_admin(): void {
		$ann   = self::factory()->user->create( array( 'user_email' => 'erase-off@example.org' ) );
		$bob   = self::factory()->user->create();
		$group = $this->service->create_group_conversation( $ann, array( $bob ), 'Trip' );

		$this->with_messages_off(
			static function () {
				( new \WPMediaVerse\Services\GDPRService() )->erase_social( 'erase-off@example.org' );
			}
		);

		$this->assertSame( 'admin', $this->role( $group, $bob ) );
	}

	public function test_a_direct_chat_never_gets_an_admin(): void {
		list( $me, $them ) = self::factory()->user->create_many( 2 );
		$conv              = (int) $this->service->find_or_create_conversation( $me, $them )['conversation_id'];

		$this->service->leave_conversation( $conv, $me );
		$this->service->get_conversation( $conv, $them );

		$this->assertNotSame( 'admin', $this->role( $conv, $them ) );
	}
}
