<?php
/**
 * A member pins up to MessagingService::MAX_PINNED conversations. One more is refused
 * with its own code and the limit; pinning one that is already pinned is not a new pin.
 *
 * @package WPMediaVerse\Tests
 */

use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Messaging\MessagingService;

class ConversationPinLimitTest extends WP_UnitTestCase {

	public function test_pin_limit_has_its_own_code_and_counts_only_other_conversations(): void {
		$messaging = Plugin::container()->get( 'messaging' );
		$me        = self::factory()->user->create();
		$convs     = array();
		for ( $i = 0; $i <= MessagingService::MAX_PINNED; $i++ ) {
			$convs[] = (int) $messaging->find_or_create_conversation( $me, self::factory()->user->create() )['conversation_id'];
		}

		for ( $i = 0; $i < MessagingService::MAX_PINNED; $i++ ) {
			$this->assertTrue( $messaging->update_participant( $convs[ $i ], $me, array( 'is_pinned' => 1 ) ) );
		}

		$refused = $messaging->update_participant( $convs[ MessagingService::MAX_PINNED ], $me, array( 'is_pinned' => 1 ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'mvs_pin_limit', $refused->get_error_code() );
		$this->assertSame( MessagingService::MAX_PINNED, $refused->get_error_data()['max_pinned'] );

		// Through the route: the controller once answered this refusal with a PHP fatal.
		wp_set_current_user( $me );
		$pin = static function ( int $conv ) {
			$request = new WP_REST_Request( 'PATCH', '/mvs/v1/conversations/' . $conv );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'is_pinned' => true ) ) );
			return rest_do_request( $request );
		};
		$response = $pin( $convs[ MessagingService::MAX_PINNED ] );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'mvs_pin_limit', $response->get_data()['code'] );
		$this->assertSame( MessagingService::MAX_PINNED, $response->get_data()['data']['max_pinned'] );
		$this->assertSame( 200, $pin( $convs[0] )->get_status() );

		// At the limit, pinning one that is already pinned again still succeeds.
		$this->assertTrue( $messaging->update_participant( $convs[0], $me, array( 'is_pinned' => 1 ) ) );
	}
}
