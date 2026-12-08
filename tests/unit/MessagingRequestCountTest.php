<?php
/**
 * The Requests tab count: pending message requests come back beside the unread count.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * GET /mvs/v1/me/messages/unread-count carries 'requests'.
 */
class MessagingRequestCountTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'mvs_dm_access' );
		parent::tear_down();
	}

	private function counts( int $user_id ): array {
		wp_set_current_user( $user_id );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/mvs/v1/me/messages/unread-count' ) );
		$this->assertSame( 200, $response->get_status() );
		return (array) $response->get_data();
	}

	public function test_a_pending_request_counts_on_the_requests_tab_not_in_unread(): void {
		update_option( 'mvs_dm_access', 'followers' );
		$sender    = self::factory()->user->create();
		$recipient = self::factory()->user->create();
		$messaging = Plugin::container()->get( 'messaging' );

		$conv = (int) $messaging->find_or_create_conversation( $sender, $recipient )['conversation_id'];
		$this->assertGreaterThan( 0, $conv );
		$messaging->send_message( $conv, $sender, array( 'content' => 'hello' ) );

		$this->assertSame( 1, $messaging->count_conversations( $recipient, 'requests' ), 'Fixture: a non-follower\'s message is a request.' );

		$counts = $this->counts( $recipient );
		$this->assertSame( 1, $counts['requests'] );
		$this->assertSame( 0, $counts['unread'], 'A request never rings the unread count.' );

		$this->assertSame( 0, $this->counts( $sender )['requests'], 'The sender has no request to answer.' );
	}
}
