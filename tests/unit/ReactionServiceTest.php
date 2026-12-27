<?php
/**
 * Test ReactionService.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Social\ReactionService;

class ReactionServiceTest extends WP_UnitTestCase {

	private ReactionService $service;
	private int $user_id;
	private int $media_id;

	public function set_up(): void {
		parent::set_up();

		$this->service  = new ReactionService();
		$this->user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->media_id = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Test Photo',
				'post_author' => $this->user_id,
				'media_type'  => 'image',
			)
		);

		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'mvs_media_stats',
			array(
				'media_id'  => $this->media_id,
				'reactions' => 0,
			)
		);
	}

	/** One answer closes every way of taking part, and what somebody saved before can still be taken out. */
	public function test_a_host_can_make_an_item_look_only(): void {
		$member = self::factory()->user->create();
		wp_set_current_user( $member );
		$post      = function ( string $what, array $params = array() ): int {
			$request = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $this->media_id . '/' . $what );
			$request->set_body_params( $params );
			return rest_do_request( $request )->get_status();
		};
		$favorites = \WPMediaVerse\Core\Plugin::container()->get( 'favorites' );
		$this->assertSame( 200, $post( 'favorite' ) );

		add_filter( 'mvs_can_take_part', fn( bool $can, int $media_id ): bool => $media_id !== $this->media_id && $can, 10, 2 );
		$this->assertSame( 200, $post( 'favorite' ), 'Taking it out still works.' );
		$this->assertFalse( $favorites->is_favorited( $this->media_id, $member ) );
		$this->assertSame( array( 403, 403, 403, 403 ), array( $post( 'favorite' ), $post( 'share' ), $post( 'reactions', array( 'reaction_type' => 'like' ) ), $post( 'comments', array( 'content' => 'Hi' ) ) ) );
		$this->assertFalse( rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/media/' . $this->media_id ) )->get_data()['can_take_part'] );
	}

	/** Every decision stays in the history, and a plugin ends only its own hold. */
	public function test_a_hold_is_released_only_by_its_plugin_and_the_history_stays(): void {
		$service = \WPMediaVerse\Core\Plugin::container()->get( 'moderation' );
		$this->assertTrue( $service->hold( $this->media_id, 'host' ) );
		$this->assertFalse( $service->release( $this->media_id, 'another' ) );
		$this->assertTrue( $service->release( $this->media_id, 'host', 7 ) );
		$this->assertSame( array( 'flagged', 'approved' ), array_column( $service->get_log( $this->media_id ), 'status' ) );

		$service->hold( $this->media_id, 'host' );
		$service->set_status( $this->media_id, 'rejected', 1 );
		$this->assertFalse( $service->release( $this->media_id, 'host' ), 'A moderator decided since.' );
		$this->assertSame( 'rejected', $service->get_status( $this->media_id ) );
		$this->assertFalse( $service->hold( $this->media_id, 'host' ), 'Never replaces somebody else\'s decision.' );
	}

	/**
	 * A host closes an item through one filter: the route refuses, and the item says so to the lightbox and the app.
	 */
	public function test_a_host_can_close_an_item_to_reactions(): void {
		wp_set_current_user( $this->user_id );
		$react = function (): \WP_REST_Response {
			$request = new \WP_REST_Request( 'POST', '/mvs/v1/media/' . $this->media_id . '/reactions' );
			$request->set_param( 'reaction_type', 'like' );
			return rest_do_request( $request );
		};
		$item  = fn(): array => (array) rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/media/' . $this->media_id ) )->get_data();
		$this->assertTrue( $item()['can_react'] );

		$close = fn( bool $can, int $media_id ): bool => $media_id !== $this->media_id && $can;
		add_filter( 'mvs_can_react', $close, 10, 2 );
		add_filter( 'mvs_can_comment', $close, 10, 2 );
		$this->assertSame( 403, $react()->get_status() );
		$this->assertFalse( $item()['can_react'] );
		$this->assertFalse( $item()['can_comment'] );
		remove_filter( 'mvs_can_react', $close, 10 );
		remove_filter( 'mvs_can_comment', $close, 10 );
		$this->assertLessThan( 300, $react()->get_status() );
	}

	/**
	 * Adding a reaction when none exists returns action=added.
	 */
	public function test_toggle_add_reaction(): void {
		$result = $this->service->toggle( $this->media_id, $this->user_id, 'like' );

		$this->assertSame( 'added', $result['action'] );
		$this->assertSame( 'like', $result['reaction_type'] );
	}

	/**
	 * Toggling the same reaction type removes it.
	 */
	public function test_toggle_remove_same_type(): void {
		$this->service->toggle( $this->media_id, $this->user_id, 'like' );
		$result = $this->service->toggle( $this->media_id, $this->user_id, 'like' );

		$this->assertSame( 'removed', $result['action'] );
		$this->assertNull( $result['reaction_type'] );
	}

	/**
	 * Toggling a different reaction type updates it.
	 */
	public function test_toggle_update_different_type(): void {
		$this->service->toggle( $this->media_id, $this->user_id, 'like' );
		$result = $this->service->toggle( $this->media_id, $this->user_id, 'love' );

		$this->assertSame( 'updated', $result['action'] );
		$this->assertSame( 'love', $result['reaction_type'] );
	}

	/**
	 * get_user_reaction returns the current reaction type.
	 */
	public function test_get_user_reaction(): void {
		$this->service->toggle( $this->media_id, $this->user_id, 'haha' );

		$this->assertSame( 'haha', $this->service->get_user_reaction( $this->media_id, $this->user_id ) );
	}

	/**
	 * get_user_reaction returns null when the user has no reaction.
	 */
	public function test_get_user_reaction_none(): void {
		$this->assertNull( $this->service->get_user_reaction( $this->media_id, $this->user_id ) );
	}

	/**
	 * get_counts returns per-type breakdown for multiple reactions.
	 */
	public function test_get_counts(): void {
		$user2 = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$user3 = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->service->toggle( $this->media_id, $this->user_id, 'like' );
		$this->service->toggle( $this->media_id, $user2, 'like' );
		$this->service->toggle( $this->media_id, $user3, 'love' );

		$counts = $this->service->get_counts( $this->media_id );

		$this->assertSame( 2, $counts['like'] );
		$this->assertSame( 1, $counts['love'] );
		$this->assertSame( 0, $counts['haha'] );
		$this->assertSame( 0, $counts['wow'] );
		$this->assertSame( 0, $counts['sad'] );
		$this->assertSame( 0, $counts['angry'] );
	}

	/**
	 * get_total returns the total reaction count.
	 */
	public function test_get_total(): void {
		$user2 = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->service->toggle( $this->media_id, $this->user_id, 'like' );
		$this->service->toggle( $this->media_id, $user2, 'wow' );

		$this->assertSame( 2, $this->service->get_total( $this->media_id ) );
	}

	/**
	 * remove() returns true when a reaction exists.
	 */
	public function test_remove(): void {
		$this->service->toggle( $this->media_id, $this->user_id, 'sad' );

		$this->assertTrue( $this->service->remove( $this->media_id, $this->user_id ) );
		$this->assertNull( $this->service->get_user_reaction( $this->media_id, $this->user_id ) );
	}

	/**
	 * remove() returns false when no reaction exists.
	 */
	public function test_remove_nonexistent(): void {
		$this->assertFalse( $this->service->remove( $this->media_id, $this->user_id ) );
	}

	/**
	 * Adding a reaction syncs the count to mvs_media_stats.
	 */
	public function test_stats_sync_on_add(): void {
		$this->service->toggle( $this->media_id, $this->user_id, 'like' );

		global $wpdb;
		$reactions = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT reactions FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d",
				$this->media_id
			)
		);

		$this->assertSame( 1, $reactions );
	}

	/**
	 * Removing a reaction decrements the stats count.
	 */
	public function test_stats_sync_on_remove(): void {
		// Add two reactions from different users so we can verify decrement.
		$user2 = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->service->toggle( $this->media_id, $this->user_id, 'like' );
		$this->service->toggle( $this->media_id, $user2, 'love' );

		// Remove one reaction (toggle same type).
		$this->service->toggle( $this->media_id, $this->user_id, 'like' );

		global $wpdb;
		$reactions = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT reactions FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d",
				$this->media_id
			)
		);

		$this->assertSame( 1, $reactions );
	}

	/**
	 * Two requests for the same member and item (a double tap) race past the "already reacted?" check.
	 * The second write must be a quiet no-op: no database error, one row, the "added" action fired once.
	 */
	public function test_a_lost_race_is_not_a_database_error(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'mvs_reactions';

		// The competing request got there first.
		$wpdb->insert(
			$table,
			array(
				'media_id'      => $this->media_id,
				'user_id'       => $this->user_id,
				'reaction_type' => 'like',
			)
		);

		// Make this request's check miss the row, as it does when both requests read before either writes.
		$blind = static function ( $query ) use ( $table ) {
			return 0 === strpos( $query, "SELECT id, reaction_type FROM {$table}" )
				? "SELECT id, reaction_type FROM {$table} WHERE 1 = 0"
				: $query;
		};
		add_filter( 'query', $blind );

		$fired = 0;
		$count = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'mvs_reaction_added', $count );

		$wpdb->last_error = '';
		$result           = $this->service->toggle( $this->media_id, $this->user_id, 'like' );

		remove_filter( 'query', $blind );
		remove_action( 'mvs_reaction_added', $count );

		$this->assertSame( '', $wpdb->last_error, 'The unique key refusal must not surface as a database error.' );
		$this->assertSame( 'added', $result['action'] );
		$this->assertSame( 'like', $result['reaction_type'] );
		$this->assertSame( 0, $fired, 'The request that lost the race announces nothing; the winner already did.' );
		$this->assertSame(
			1,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE media_id = %d AND user_id = %d", $this->media_id, $this->user_id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
