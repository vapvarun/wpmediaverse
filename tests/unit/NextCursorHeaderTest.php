<?php
/**
 * X-MVS-Next-Cursor on /feed, /me/notifications and /media (card 9667082301).
 *
 * A client that follows the header page by page gets every row once, in order,
 * even when many rows share one second, and an empty header at the end.
 *
 * @package WPMediaVerse\Tests
 */

class NextCursorHeaderTest extends WP_UnitTestCase {

	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->member = self::factory()->user->create();
		wp_set_current_user( $this->member );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
	}

	/**
	 * Seven times, five of them the same second, so a page boundary falls inside the tie.
	 *
	 * @return string[]
	 */
	private function times(): array {
		return array( '2026-01-01 09:00:00', '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-02 10:00:00', '2026-01-03 11:00:00' );
	}

	private function insert( string $table, array $row ): int {
		global $wpdb;
		$wpdb->insert( $wpdb->prefix . $table, $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Walk a route by following the header; return the ids in the order read and the headers seen.
	 */
	private function walk( string $route, array $params, string $id_key ): array {
		$seen    = array();
		$headers = array();
		$after   = 0;
		for ( $guard = 0; $guard < 20; $guard++ ) {
			$request = new WP_REST_Request( 'GET', $route );
			$request->set_query_params( $params + array( 'per_page' => 2 ) + ( $after ? array( 'after' => $after ) : array() ) );
			$response  = rest_do_request( $request );
			$this->assertSame( 200, $response->get_status(), $route );
			$seen      = array_merge( $seen, array_map( 'intval', wp_list_pluck( $response->get_data(), $id_key ) ) );
			$header    = $response->get_headers()['X-MVS-Next-Cursor'] ?? null;
			$headers[] = $header;
			$this->assertNotNull( $header, "$route sends the header on every page." );
			if ( '' === $header ) {
				break;
			}
			$after = (int) $header;
		}
		return array( $seen, $headers );
	}

	/**
	 * Newest first, ties by id descending: the order the queries use.
	 */
	private function expected( array $ids_by_time ): array {
		uasort( $ids_by_time, static fn( $a, $b ) => strcmp( $b, $a ) );
		$groups = array();
		foreach ( $ids_by_time as $id => $at ) {
			$groups[ $at ][] = $id;
		}
		$out = array();
		foreach ( $groups as $ids ) {
			rsort( $ids );
			$out = array_merge( $out, $ids );
		}
		return $out;
	}

	public function test_feed_walk_reads_every_row_once_across_a_tie(): void {
		$rows = array();
		foreach ( $this->times() as $at ) {
			$rows[ $this->insert( 'mvs_activity', array( 'user_id' => $this->member, 'type' => 'follow', 'media_id' => 0, 'album_id' => 0, 'content' => '', 'created_at' => $at ) ) ] = $at;
		}
		list( $seen, $headers ) = $this->walk( '/mvs/v1/feed', array( 'scope' => 'public' ), 'id' );
		$this->assertSame( $this->expected( $rows ), $seen );
		$this->assertSame( '', end( $headers ), 'The last page says nothing follows.' );
	}

	public function test_notifications_walk_reads_every_row_once_across_a_tie(): void {
		$rows  = array();
		$actor = self::factory()->user->create();
		foreach ( $this->times() as $at ) {
			$rows[ $this->insert( 'mvs_notifications', array( 'user_id' => $this->member, 'type' => 'follow', 'actor_id' => $actor, 'media_id' => 0, 'comment_id' => 0, 'created_at' => $at ) ) ] = $at;
		}
		list( $seen, $headers ) = $this->walk( '/mvs/v1/me/notifications', array(), 'id' );
		$this->assertSame( $this->expected( $rows ), $seen );
		$this->assertSame( '', end( $headers ) );
	}

	public function test_media_walk_reads_every_item_once_across_a_tie(): void {
		global $wpdb;
		$repo  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$rows  = array();
		$table = $repo->index_table();
		foreach ( $this->times() as $at ) {
			$id = (int) $repo->insert( array( 'title' => 'Kiln shot', 'post_author' => $this->member, 'media_type' => 'image', 'status' => 'publish', 'moderation_status' => 'approved', 'privacy' => 'public' ) );
			$wpdb->update( $table, array( 'created_at' => $at ), array( 'media_id' => $id ) );
			$rows[ $id ] = $at;
		}
		list( $seen, $headers ) = $this->walk( '/mvs/v1/media', array( 'author' => $this->member, 'orderby' => 'date', 'order' => 'desc' ), 'id' );
		$this->assertSame( $this->expected( $rows ), $seen );
		$this->assertSame( '', end( $headers ) );
	}

	public function test_media_in_another_order_sends_no_cursor(): void {
		$request = new WP_REST_Request( 'GET', '/mvs/v1/media' );
		$request->set_query_params( array( 'orderby' => 'title' ) );
		$this->assertArrayNotHasKey( 'X-MVS-Next-Cursor', rest_do_request( $request )->get_headers(), 'No cursor where after is refused: the client keeps page.' );
	}
}
