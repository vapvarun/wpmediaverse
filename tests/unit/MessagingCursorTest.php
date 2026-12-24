<?php
/**
 * Message-id cursors on the thread read, thread search and shared media.
 *
 * The app pages these lists and jumps from a search hit to the message, so each read takes a
 * message-id cursor and answers with X-MVS-Next-Cursor (older) and, when read forward,
 * X-MVS-Newer-Cursor. Ids only grow, so a message that arrives mid-scroll never shifts a page.
 * A call with only per_page keeps its old body (the BuddyNext app and the website rely on it).
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;

class MessagingCursorTest extends WP_UnitTestCase {

	private $service;
	private int $me;
	private int $them;
	private int $conv;
	/** @var int[] Message ids, oldest first. */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->service = \WPMediaVerse\Core\Plugin::container()->get( 'messaging' );
		$this->me      = self::factory()->user->create();
		$this->them    = self::factory()->user->create();
		$this->conv    = (int) $this->service->find_or_create_conversation( $this->me, $this->them )['conversation_id'];
		for ( $i = 1; $i <= 9; $i++ ) {
			$this->ids[] = $this->send( 0 === $i % 2 ? $this->them : $this->me, "note {$i}" );
		}
		wp_set_current_user( $this->me );
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook, registers the routes.
	}

	private function send( int $sender, string $content ): int {
		$r = $this->service->send_message( $this->conv, $sender, array( 'content' => $content ) );
		$this->assertTrue( (bool) $r['success'] );
		return (int) $r['message_id'];
	}

	/** @return array{0: int[], 1: string, 2: ?string} Ids, next cursor, newer cursor (null when absent). */
	private function read( string $route, array $params ): array {
		$req = new WP_REST_Request( 'GET', "/mvs/v1/conversations/{$this->conv}{$route}" );
		foreach ( $params as $k => $v ) {
			$req->set_param( $k, $v );
		}
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$rows = isset( $data['results'] ) ? $data['results'] : $data;
		$ids  = array_map( static fn( $r ) => (int) ( is_array( $r ) ? ( $r['message_id'] ?? $r['id'] ) : $r->id ), $rows );
		$h    = $res->get_headers();
		return array( $ids, (string) ( $h['X-MVS-Next-Cursor'] ?? 'missing' ), $h['X-MVS-Newer-Cursor'] ?? null );
	}

	public function test_a_plain_read_keeps_its_body_and_names_the_older_cursor(): void {
		[ $ids, $next, $newer ] = $this->read( '/messages', array( 'per_page' => 4 ) );
		$this->assertSame( array_slice( $this->ids, -4 ), $ids, 'The newest page, oldest first, as before.' );
		$this->assertSame( (string) $ids[0], $next );
		$this->assertNull( $newer, 'Only forward reads carry a newer cursor.' );
	}

	public function test_paging_back_has_no_gap_or_duplicate_when_a_message_arrives_mid_scroll(): void {
		[ $page1, $next ] = $this->read( '/messages', array( 'per_page' => 4 ) );
		$late             = $this->send( $this->them, 'arrived mid-scroll' );
		[ $page2, $next ] = $this->read(
			'/messages',
			array(
				'per_page' => 4,
				'before'   => (int) $next,
			)
		);
		[ $page3, $next ] = $this->read(
			'/messages',
			array(
				'per_page' => 4,
				'before'   => (int) $next,
			)
		);

		$seen = array_merge( $page3, $page2, $page1 );
		$this->assertSame( $this->ids, $seen, 'Every older message once, in order.' );
		$this->assertSame( '', $next, 'The oldest page has no older cursor.' );
		$this->assertNotContains( $late, $seen, 'The new message belongs to the newer side, not to an older page.' );
	}

	public function test_around_gives_a_page_centred_on_the_message_and_after_continues_it(): void {
		$target                 = $this->ids[4];
		[ $ids, $next, $newer ] = $this->read(
			'/messages',
			array(
				'per_page' => 5,
				'around'   => $target,
			)
		);
		$this->assertSame( array_slice( $this->ids, 2, 5 ), $ids, 'Two older, the message, two newer.' );
		$this->assertSame( (string) $this->ids[2], $next );
		$this->assertSame( (string) $this->ids[6], $newer );

		[ $rest, , $newer ] = $this->read(
			'/messages',
			array(
				'per_page' => 5,
				'after'    => (int) $newer,
			)
		);
		$this->assertSame( array_slice( $this->ids, 7 ), $rest );
		$this->assertSame( '', $newer, 'The newest message reached.' );
	}

	/** A page read forward that is not full still names the older side, and one row around a message the newer side. */
	public function test_forward_and_one_row_pages_name_the_side_that_has_more(): void {
		[ $ids, $next, $newer ] = $this->read(
			'/messages',
			array(
				'per_page' => 5,
				'after'    => $this->ids[6],
			)
		);
		$this->assertSame( array_slice( $this->ids, 7 ), $ids );
		$this->assertSame( (string) $this->ids[7], $next, 'Seven older messages exist.' );
		$this->assertSame( '', $newer );

		[ $ids, $next ] = $this->read(
			'/messages',
			array(
				'per_page' => 5,
				'after'    => $this->ids[8],
			)
		);
		$this->assertSame( array(), $ids );
		[ $older ] = $this->read(
			'/messages',
			array(
				'per_page' => 1,
				'before'   => (int) $next,
			)
		);
		$this->assertSame( array( $this->ids[8] ), $older, 'An empty page continues back from the message it started at.' );

		[ $ids, $next, $newer ] = $this->read(
			'/messages',
			array(
				'per_page' => 1,
				'around'   => $this->ids[4],
			)
		);
		$this->assertSame( array( $this->ids[4] ), $ids );
		$this->assertSame( array( (string) $this->ids[4], (string) $this->ids[4] ), array( $next, $newer ) );

		[ , $next, $newer ] = $this->read(
			'/messages',
			array(
				'per_page' => 1,
				'around'   => $this->ids[8],
			)
		);
		$this->assertSame( array( (string) $this->ids[8], '' ), array( $next, $newer ), 'Nothing is newer than the last message.' );
	}

	/** Two messages inside 30 seconds make one notification, but both count as unread. */
	public function test_a_second_quick_message_is_counted_as_unread(): void {
		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'last_read_at' => null ), array( 'user_id' => $this->them ) );
		$start = $this->service->get_total_unread( $this->them );
		$this->send( $this->me, 'one more' );
		$this->assertSame( $start + 1, $this->service->get_total_unread( $this->them ) );
		$this->send( $this->me, 'and another' );
		$this->assertSame( $start + 2, $this->service->get_total_unread( $this->them ) );
	}

	public function test_search_pages_newest_first_without_overlap(): void {
		[ $p1, $next ] = $this->read(
			'/messages/search',
			array(
				'q'        => 'note',
				'per_page' => 4,
			)
		);
		[ $p2, $next ] = $this->read(
			'/messages/search',
			array(
				'q'        => 'note',
				'per_page' => 4,
				'before'   => (int) $next,
			)
		);
		[ $p3, $next ] = $this->read(
			'/messages/search',
			array(
				'q'        => 'note',
				'per_page' => 4,
				'before'   => (int) $next,
			)
		);
		$this->assertSame( array_reverse( $this->ids ), array_merge( $p1, $p2, $p3 ) );
		$this->assertSame( '', $next );

		[ $all ] = $this->read( '/messages/search', array( 'q' => 'note' ) );
		$this->assertCount( 9, $all, 'Without a cursor the search answers as before.' );
	}

	public function test_a_stranger_cannot_page_someone_elses_thread(): void {
		wp_set_current_user( self::factory()->user->create() );
		$req = new WP_REST_Request( 'GET', "/mvs/v1/conversations/{$this->conv}/messages" );
		$req->set_param( 'around', $this->ids[4] );
		$this->assertSame( 404, rest_do_request( $req )->get_status() );
	}

	public function test_the_cursor_headers_are_readable_cross_origin(): void {
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter under test.
		$exposed = apply_filters( 'rest_exposed_cors_headers', array( 'X-WP-Total' ) );
		$this->assertContains( 'X-MVS-Next-Cursor', $exposed );
		$this->assertContains( 'X-MVS-Newer-Cursor', $exposed );
		$again = apply_filters( 'rest_exposed_cors_headers', array( 'x-mvs-next-cursor' ) );
		// phpcs:enable
		$this->assertCount( 1, preg_grep( '/^x-mvs-next-cursor$/i', $again ), 'Added once, whatever the case another plugin used.' );
	}
}
