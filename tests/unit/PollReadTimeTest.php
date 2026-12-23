<?php
/**
 * The chat poll says when each other member last read the chat, so a client can
 * refresh "Seen" without reading the conversation again on every tick, and a
 * blocked pair never sees each other's read time on any route.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class PollReadTimeTest extends WP_UnitTestCase {

	private int $alice;
	private int $bob;
	private int $convo;

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->alice = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->bob   = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->convo = (int) Plugin::container()->get( 'messaging' )->find_or_create_conversation( $this->alice, $this->bob )['conversation_id'];
		do_action( 'rest_api_init' );

		// Bob has read the chat, so he has a read time to show (or to hide).
		wp_set_current_user( $this->bob );
		rest_do_request( new WP_REST_Request( 'POST', '/mvs/v1/conversations/' . $this->convo . '/read' ) );
	}

	/**
	 * A request as a client gets it: with rest_post_dispatch, where the *_gmt fields are added.
	 *
	 * @param string $method Method.
	 * @param string $route  Route.
	 * @param array  $params Query params.
	 * @return array<string,mixed>
	 */
	private function call( string $method, string $route, array $params = array() ): array {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );
		return json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true );
	}

	/** Bob's row as Alice's poll returns it. */
	private function bob_in_poll(): array {
		$poll = $this->call(
			'GET',
			'/mvs/v1/messages/poll',
			array(
				'since'           => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				'conversation_id' => $this->convo,
			)
		);
		return (array) ( $poll['online_users'][ (string) $this->bob ] ?? array() );
	}

	/** Bob's row as Alice's GET /conversations/{id} returns it. */
	private function bob_in_conversation(): array {
		$conv = $this->call( 'GET', '/mvs/v1/conversations/' . $this->convo );
		foreach ( (array) ( $conv['participants'] ?? array() ) as $p ) {
			if ( (int) ( $p['id'] ?? 0 ) === $this->bob ) {
				return $p;
			}
		}
		return array();
	}

	public function test_the_poll_carries_the_other_members_read_time_as_the_conversation_does(): void {
		wp_set_current_user( $this->alice );
		$poll = $this->bob_in_poll();
		$conv = $this->bob_in_conversation();

		$this->assertNotEmpty( $conv['last_read_at'] ?? null, 'fixture: Bob should have a read time' );
		$this->assertSame( $conv['last_read_at'], $poll['last_read_at'] ?? null, 'the poll gave no read time, or another one than the conversation' );
		$this->assertSame( str_replace( ' ', 'T', $conv['last_read_at'] ) . 'Z', $poll['last_read_at_gmt'] ?? null, 'the poll read time has no UTC ISO twin' );
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public static function block_directions(): array {
		return array(
			'Alice blocked Bob' => array( 'alice' ),
			'Bob blocked Alice' => array( 'bob' ),
		);
	}

	/**
	 * @dataProvider block_directions
	 *
	 * @param string $blocker Who blocks.
	 */
	public function test_a_blocked_pair_gets_no_read_time_on_either_route( string $blocker ): void {
		$reports = Plugin::container()->get( 'reports' );
		'alice' === $blocker ? $reports->block_user( $this->alice, $this->bob ) : $reports->block_user( $this->bob, $this->alice );

		wp_set_current_user( $this->alice );
		foreach ( array( 'poll' => $this->bob_in_poll(), 'conversation' => $this->bob_in_conversation() ) as $route => $row ) {
			$this->assertNotEmpty( $row, "{$route}: Bob's row is missing" );
			foreach ( array( 'last_read_at', 'last_read_at_gmt' ) as $field ) {
				// Present and null: a client tells "hidden" from an older plugin that never sent it.
				$this->assertArrayHasKey( $field, $row, "{$route}: {$field} is missing" );
				$this->assertNull( $row[ $field ], "{$route}: {$field} crossed the block" );
			}
		}
	}

	/**
	 * @covers-existing A non-participant learns nothing about the chat from the poll.
	 */
	public function test_a_non_participant_gets_no_one_from_the_poll(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$poll = $this->call(
			'GET',
			'/mvs/v1/messages/poll',
			array(
				'since'           => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
				'conversation_id' => $this->convo,
			)
		);
		$this->assertSame( array(), $poll['online_users'] ?? null );
	}
}
