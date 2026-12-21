<?php
/**
 * PF-02: since / after on the list routes, ETag + 304, and /me/counts.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class DeltaCursorETagTest extends WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();
		wp_set_current_user( $this->member );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	private function activity( string $at ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'mvs_activity',
			array(
				'user_id'    => $this->member,
				'type'       => 'follow',
				'media_id'   => 0,
				'album_id'   => 0,
				'content'    => '',
				'created_at' => $at,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function notification( string $at ): int {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'mvs_notifications',
			array(
				'user_id'    => $this->member,
				'type'       => 'follow',
				'actor_id'   => self::factory()->user->create(),
				'media_id'   => 0,
				'comment_id' => 0,
				'created_at' => $at,
			)
		);
		return (int) $wpdb->insert_id;
	}

	private function get( string $route, array $params = array(), array $headers = array() ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );
		foreach ( $headers as $k => $v ) {
			$request->set_header( $k, $v );
		}
		// The server applies rest_post_dispatch only when serving HTTP, so apply it here the same way.
		return apply_filters( 'rest_post_dispatch', rest_ensure_response( rest_do_request( $request ) ), rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	private function ids( \WP_REST_Response $r ): array {
		return array_map( 'intval', wp_list_pluck( $r->get_data(), 'id' ) );
	}

	public function test_feed_since_includes_its_own_second_and_after_continues_past_the_cursor(): void {
		$old = $this->activity( '2026-01-01 10:00:00' );
		$mid = $this->activity( '2026-01-02 10:00:00' );
		$new = $this->activity( '2026-01-03 10:00:00' );

		// A second row in the same second, stored after the app's last fetch, must arrive.
		$late = $this->activity( '2026-01-02 10:00:00' );
		$this->assertSame(
			array( $new, $late, $mid ),
			$this->ids(
				$this->get(
					'/mvs/v1/feed',
					array(
						'scope' => 'public',
						'since' => '2026-01-02T10:00:00Z',
					)
				)
			)
		);
		$this->assertSame(
			array( $old ),
			$this->ids(
				$this->get(
					'/mvs/v1/feed',
					array(
						'scope' => 'public',
						'after' => $mid,
					)
				)
			)
		);
	}

	public function test_notifications_since_and_after(): void {
		$old = $this->notification( '2026-01-01 10:00:00' );
		$mid = $this->notification( '2026-01-02 10:00:00' );
		$new = $this->notification( '2026-01-03 10:00:00' );

		$late = $this->notification( '2026-01-02 10:00:00' );
		$this->assertSame( array( $new, $late, $mid ), $this->ids( $this->get( '/mvs/v1/me/notifications', array( 'since' => '2026-01-02T10:00:00Z' ) ) ) );
		$this->assertSame( array( $new ), $this->ids( $this->get( '/mvs/v1/me/notifications', array( 'since' => '2026-01-02T10:00:01Z' ) ) ) );
		$this->assertSame( array( $old ), $this->ids( $this->get( '/mvs/v1/me/notifications', array( 'after' => $mid ) ) ) );
	}

	public function test_a_bad_since_and_a_cursor_on_a_ranked_order_are_refused(): void {
		$this->assertSame( 400, $this->get( '/mvs/v1/feed', array( 'since' => 'yesterday-ish' ) )->get_status() );
		$this->assertSame(
			400,
			$this->get(
				'/mvs/v1/media',
				array(
					'orderby' => 'popular',
					'after'   => 5,
				)
			)->get_status()
		);
	}

	public function test_counts_route_and_its_etag_answers_304_until_something_changes(): void {
		$first = $this->get( '/mvs/v1/me/counts' );
		$this->assertSame( array( 'notifications', 'messages', 'requests' ), array_keys( $first->get_data() ) );
		$tag = $first->get_headers()['ETag'];

		$again = $this->get( '/mvs/v1/me/counts', array(), array( 'If-None-Match' => $tag ) );
		$this->assertSame( 304, $again->get_status() );

		\WPMediaVerse\Core\Plugin::container()->get( 'notifications' )->create( $this->member, 'new_follower', self::factory()->user->create() );
		$changed = $this->get( '/mvs/v1/me/counts', array(), array( 'If-None-Match' => $tag ) );
		$this->assertSame( 200, $changed->get_status() );
		$this->assertNotSame( $tag, $changed->get_headers()['ETag'] );
	}

	public function test_a_route_outside_the_list_gets_no_etag(): void {
		$this->assertArrayNotHasKey( 'ETag', $this->get( '/mvs/v1/me/notifications/count' )->get_headers() );
	}

	public function test_a_cursor_on_a_row_the_viewer_cannot_see_lends_no_time(): void {
		global $wpdb;
		$early = $this->activity( '2026-01-03 10:00:00' );
		// A row about media the viewer cannot see (no such item), created earliest.
		$wpdb->insert(
			$wpdb->prefix . 'mvs_activity',
			array(
				'user_id'    => $this->member,
				'type'       => 'media_upload',
				'media_id'   => 999999,
				'album_id'   => 0,
				'content'    => '',
				'created_at' => '2026-01-01 10:00:00',
			)
		);
		$hidden = (int) $wpdb->insert_id;
		$this->activity( '2026-01-02 10:00:00' );

		// Its time would give an empty page; id order gives the earlier-id visible row.
		$this->assertSame(
			array( $early ),
			$this->ids(
				$this->get(
					'/mvs/v1/feed',
					array(
						'scope' => 'public',
						'after' => $hidden,
					)
				)
			)
		);
	}
}
