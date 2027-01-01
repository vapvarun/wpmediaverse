<?php
/**
 * The typing list never names a member the viewer blocked, or who blocked the viewer, in a one-to-one or a group chat.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * MessagingService::get_typing_users() follows the presence rule across a block.
 */
class TypingHidesBlockedTest extends WP_UnitTestCase {

	/**
	 * Ids in a typing list.
	 *
	 * @param array<int,array{id:int,name:string}> $typing Typing list.
	 * @return int[]
	 */
	private static function ids( array $typing ): array {
		return array_map( 'intval', wp_list_pluck( $typing, 'id' ) );
	}

	public function test_one_to_one_hides_typing_across_a_block_both_ways(): void {
		$a = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$service->set_typing( $convo, $a );
		$service->set_typing( $convo, $b );
		$this->assertSame( array( $a ), self::ids( $service->get_typing_users( $convo, $b ) ) );

		Plugin::container()->get( 'reports' )->block_user( $a, $b );

		$this->assertSame( array(), self::ids( $service->get_typing_users( $convo, $b ) ), 'The blocked member still sees the blocker type.' );
		$this->assertSame( array(), self::ids( $service->get_typing_users( $convo, $a ) ), 'The blocker still sees the blocked member type.' );
	}

	public function test_group_hides_only_the_blocked_member(): void {
		$a = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$c = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = $service->create_group_conversation( $c, array( $a, $b ), 'Typing' );
		$this->assertGreaterThan( 0, $convo );
		$service->set_typing( $convo, $a );
		$service->set_typing( $convo, $b );

		Plugin::container()->get( 'reports' )->block_user( $c, $a );

		$this->assertSame( array( $b ), array_values( self::ids( $service->get_typing_users( $convo, $c ) ) ) );
		$seen_by_b = self::ids( $service->get_typing_users( $convo, $b ) );
		$this->assertSame( array( $a ), array_values( $seen_by_b ), 'A block between two others hides nobody from a third member.' );
	}

	public function test_typing_follows_the_online_status_setting(): void {
		$a = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$service->set_typing( $convo, $a );
		$this->assertSame( array( $a ), self::ids( $service->get_typing_users( $convo, $b ) ) );

		// A hides their online status: typing says they are here just as much.
		update_user_meta( $a, '_mvs_show_online', 'nobody' );
		$this->assertSame( array(), self::ids( $service->get_typing_users( $convo, $b ) ), 'Typing shows a member whose online status is hidden.' );
		$this->assertTrue( $service->presence_hidden( $b, $a ) );
		$this->assertFalse( $service->presence_hidden( $a, $a ), 'A member always sees their own presence.' );
	}
}
