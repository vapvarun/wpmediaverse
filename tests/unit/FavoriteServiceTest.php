<?php
/**
 * Test FavoriteService operations.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Social\FavoriteService;

class FavoriteServiceTest extends WP_UnitTestCase {

	private FavoriteService $service;
	private int $user_id;
	private int $media_id;

	public function set_up(): void {
		parent::set_up();
		$this->service  = new FavoriteService();
		$this->user_id  = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->media_id = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Test Photo',
				'post_author' => $this->user_id,
				'media_type'  => 'image',
			)
		);
	}

	/**
	 * Toggle adds a favorite and returns the correct response.
	 */
	public function test_toggle_add_favorite(): void {
		$result = $this->service->toggle( $this->media_id, $this->user_id );

		$this->assertSame( 'added', $result['action'] );
		$this->assertTrue( $result['favorited'] );
	}

	/**
	 * Toggling twice removes the favorite and returns the correct response.
	 */
	public function test_toggle_remove_favorite(): void {
		$this->service->toggle( $this->media_id, $this->user_id );
		$result = $this->service->toggle( $this->media_id, $this->user_id );

		$this->assertSame( 'removed', $result['action'] );
		$this->assertFalse( $result['favorited'] );
	}

	/**
	 * is_favorited returns true after a favorite is added.
	 */
	public function test_is_favorited_true(): void {
		$this->service->toggle( $this->media_id, $this->user_id );

		$this->assertTrue( $this->service->is_favorited( $this->media_id, $this->user_id ) );
	}

	/**
	 * is_favorited returns false when no favorite exists.
	 */
	public function test_is_favorited_false(): void {
		$this->assertFalse( $this->service->is_favorited( $this->media_id, $this->user_id ) );
	}

	/**
	 * get_user_favorites returns correct items after adding 3 favorites.
	 */
	public function test_get_user_favorites(): void {
		$media_ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$mid = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
				array(
					'title'       => "Fav Photo {$i}",
					'post_author' => $this->user_id,
					'media_type'  => 'image',
				)
			);
			$this->service->toggle( $mid, $this->user_id );
			$media_ids[] = $mid;
		}

		$result = $this->service->get_user_favorites( $this->user_id );

		$this->assertSame( 3, $result['total'] );
		$this->assertCount( 3, $result['items'] );

		$returned_ids = array_map( 'intval', wp_list_pluck( $result['items'], 'media_id' ) );
		foreach ( $media_ids as $mid ) {
			$this->assertContains( $mid, $returned_ids );
		}
	}

	/**
	 * get_user_favorites respects pagination parameters.
	 */
	public function test_get_user_favorites_pagination(): void {
		for ( $i = 0; $i < 5; $i++ ) {
			$mid = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
				array(
					'title'       => "Paged Photo {$i}",
					'post_author' => $this->user_id,
					'media_type'  => 'image',
				)
			);
			$this->service->toggle( $mid, $this->user_id );
		}

		$page1 = $this->service->get_user_favorites( $this->user_id, null, 2, 1 );
		$page2 = $this->service->get_user_favorites( $this->user_id, null, 2, 2 );
		$page3 = $this->service->get_user_favorites( $this->user_id, null, 2, 3 );

		$this->assertSame( 5, $page1['total'] );
		$this->assertCount( 2, $page1['items'] );
		$this->assertCount( 2, $page2['items'] );
		$this->assertCount( 1, $page3['items'] );

		// Ensure no overlap between page 1 and page 2.
		$ids_p1 = wp_list_pluck( $page1['items'], 'media_id' );
		$ids_p2 = wp_list_pluck( $page2['items'], 'media_id' );
		$this->assertEmpty( array_intersect( $ids_p1, $ids_p2 ) );
	}

	/**
	 * get_count returns the total number of users who favorited a media item.
	 */
	public function test_get_count(): void {
		$user_ids = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$uid        = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			$user_ids[] = $uid;
			$this->service->toggle( $this->media_id, $uid );
		}

		$this->assertSame( 3, $this->service->get_count( $this->media_id ) );
	}

	/**
	 * Toggle with a collection_id stores the collection association.
	 */
	public function test_toggle_with_collection(): void {
		$collection_id = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->insert(
			array(
				'title'       => 'Test Collection',
				'post_author' => $this->user_id,
				'media_type'  => 'collection',
			)
		);

		$result = $this->service->toggle( $this->media_id, $this->user_id, $collection_id );

		$this->assertSame( 'added', $result['action'] );
		$this->assertTrue( $result['favorited'] );

		// Verify the collection_id was persisted by fetching favorites filtered by collection.
		$favs = $this->service->get_user_favorites( $this->user_id, $collection_id );
		$this->assertSame( 1, $favs['total'] );
		$this->assertCount( 1, $favs['items'] );
		$this->assertEquals( $this->media_id, $favs['items'][0]['media_id'] );
		$this->assertEquals( $collection_id, $favs['items'][0]['collection_id'] );
	}

	/**
	 * A double tap races past the "already saved?" check. The second write must be a quiet no-op:
	 * no database error, one row, the "added" action fired once.
	 */
	public function test_a_lost_race_is_not_a_database_error(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'mvs_favorites';

		$wpdb->insert(
			$table,
			array(
				'media_id' => $this->media_id,
				'user_id'  => $this->user_id,
			)
		);

		$blind = static function ( $query ) use ( $table ) {
			return 0 === strpos( $query, "SELECT id FROM {$table}" ) ? "SELECT id FROM {$table} WHERE 1 = 0" : $query;
		};
		add_filter( 'query', $blind );

		$fired = 0;
		$count = static function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'mvs_favorite_added', $count );

		$wpdb->last_error = '';
		$result           = $this->service->toggle( $this->media_id, $this->user_id );

		remove_filter( 'query', $blind );
		remove_action( 'mvs_favorite_added', $count );

		$this->assertSame( '', $wpdb->last_error );
		$this->assertSame( 'added', $result['action'] );
		$this->assertSame( 0, $fired );
		$this->assertSame(
			1,
			(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE media_id = %d AND user_id = %d", $this->media_id, $this->user_id ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
