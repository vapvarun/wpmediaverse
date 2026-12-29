<?php
/**
 * A host that reports a refused recipient as invalid_recipient gets the answer of a member who does not exist.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Starting a conversation: a refused recipient reported as invalid_recipient answers like a missing one.
 */
class MessagingInvalidRecipientTest extends WP_UnitTestCase {

	public function test_a_host_refusal_reported_as_invalid_recipient_matches_a_missing_member(): void {
		$sender    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$recipient = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $sender );

		$start = static function ( int $to ) {
			$request = new WP_REST_Request( 'POST', '/mvs/v1/conversations' );
			$request->set_param( 'recipient_id', $to );
			$response = rest_get_server()->dispatch( $request );
			return array( $response->get_status(), $response->get_data() );
		};

		// A host (BuddyNext, for a member waiting for deletion) refuses and says the member is not there.
		add_filter( 'mvs_can_send_message', '__return_false' );
		$invalid = static fn() => 'invalid_recipient';
		add_filter( 'mvs_dm_denial_reason', $invalid );

		$this->assertSame( $start( 999999 ), $start( $recipient ) );
		$this->assertSame( 400, $start( $recipient )[0] );

		remove_filter( 'mvs_can_send_message', '__return_false' );
		remove_filter( 'mvs_dm_denial_reason', $invalid );
	}
}
