<?php
/**
 * A declined message request stays declined (owner decision 2026-12-09).
 *
 * A follow-up used to answer success while the recipient never saw it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class DeclinedRequestTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'mvs_dm_access' );
		parent::tear_down();
	}

	public function test_a_follow_up_after_a_decline_is_refused_and_nothing_is_stored(): void {
		global $wpdb;
		update_option( 'mvs_dm_access', 'followers' );
		$sender    = self::factory()->user->create();
		$recipient = self::factory()->user->create();
		$messaging = Plugin::container()->get( 'messaging' );

		$conv = (int) $messaging->find_or_create_conversation( $sender, $recipient )['conversation_id'];
		$this->assertTrue( $messaging->send_message( $conv, $sender, array( 'content' => 'hello' ) )['success'] );
		$this->assertTrue( $messaging->decline_request( $conv, $recipient ) );

		$count = static fn() => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_messages WHERE conversation_id = %d", $conv ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$before = $count();

		wp_set_current_user( $sender );
		$request = new WP_REST_Request( 'POST', '/mvs/v1/conversations/' . $conv . '/messages' );
		$request->set_param( 'content', 'are you there?' );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'request_declined', $response->get_data()['error'] );
		$this->assertSame( 'This member isn’t accepting messages from you.', $response->get_data()['message'] );
		$this->assertSame( $before, $count(), 'Nothing is stored.' );

		// Starting again from the profile reuses the same conversation, so it is refused too.
		$again = (int) $messaging->find_or_create_conversation( $sender, $recipient )['conversation_id'];
		$this->assertSame( $conv, $again );
		$this->assertSame( 'request_declined', $messaging->send_message( $again, $sender, array( 'content' => 'hi' ) )['error'] );
	}

	public function test_an_accepted_request_still_carries_replies(): void {
		update_option( 'mvs_dm_access', 'followers' );
		$sender    = self::factory()->user->create();
		$recipient = self::factory()->user->create();
		$messaging = Plugin::container()->get( 'messaging' );

		$conv = (int) $messaging->find_or_create_conversation( $sender, $recipient )['conversation_id'];
		$messaging->send_message( $conv, $sender, array( 'content' => 'hello' ) );
		$messaging->accept_request( $conv, $recipient );

		$this->assertTrue( $messaging->send_message( $conv, $sender, array( 'content' => 'thanks' ) )['success'] );
	}
}
