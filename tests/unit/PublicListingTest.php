<?php
/**
 * Core listings (sitemap, feed) show only public albums and collections.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_Query;
use WP_UnitTestCase;

/**
 * Core listings (sitemap, feed) show only public albums and collections.
 */
class PublicListingTest extends WP_UnitTestCase {

	public function test_sitemap_query_lists_only_public_albums_and_no_favorites(): void {
		$public   = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_status' => 'publish' ) );
		$private  = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_status' => 'publish' ) );
		$unset    = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_status' => 'publish' ) );
		$favorite = self::factory()->post->create( array( 'post_type' => 'mvs_collection', 'post_status' => 'publish' ) );
		update_post_meta( $public, '_mvs_privacy', 'public' );
		update_post_meta( $private, '_mvs_privacy', 'private' );
		update_post_meta( $favorite, '_mvs_favorites_collection', 1 );

		$albums = ( new WP_Query( apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_type' => 'mvs_album', 'fields' => 'ids', 'posts_per_page' => 50 ), 'mvs_album' ) ) )->posts;
		$this->assertContains( $public, $albums );
		$this->assertContains( $unset, $albums, 'No stored privacy means public.' );
		$this->assertNotContains( $private, $albums );

		$collections = ( new WP_Query( apply_filters( 'wp_sitemaps_posts_query_args', array( 'post_type' => 'mvs_collection', 'fields' => 'ids', 'posts_per_page' => 50 ), 'mvs_collection' ) ) )->posts;
		$this->assertNotContains( $favorite, $collections );
	}

	public function test_a_feed_of_named_members_keeps_to_them_when_someone_is_hidden(): void {
		$album = static fn( int $author ): int => self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_status' => 'publish', 'post_author' => $author ) );
		$users = self::factory()->user->create_many( 3 );
		$one   = $album( $users[0] );
		$two   = $album( $users[1] );
		$three = $album( $users[2] );
		$feed  = static function ( array $args ): array {
			$ids = wp_list_pluck( ( new WP_Query( $args + array( 'post_type' => 'mvs_album', 'feed' => 'rss2' ) ) )->posts, 'ID' );
			sort( $ids );
			return $ids;
		};
		$hide = static fn( array $ids ): array => array_merge( $ids, array( $users[2] ) );
		add_filter( 'mvs_blocked_either_way_ids', $hide );
		\WPMediaVerse\Core\Plugin::container()->get( 'reports' );

		$this->assertSame( array( $one, $two ), $feed( array() ), 'Everyone but the hidden member.' );
		$this->assertSame( array( $one ), $feed( array( 'author' => $users[0] ) ) );
		$this->assertSame( array( $one ), $feed( array( 'author__in' => array( $users[0], $users[2] ) ) ) );
		$this->assertSame( array(), $feed( array( 'author' => $users[2] ) ), 'A hidden member lists nothing.' );
		$this->assertSame( array( $two ), $feed( array( 'author' => '-' . $users[0] ) ), 'Leaving someone out still works.' );
		foreach ( array( ',-' . $users[1], ',', ',0', ' ' ) as $tail ) {
			$this->assertSame( array( $one ), $feed( array( 'author' => $users[0] . $tail ) ), "One member named as \"ID{$tail}\"." );
		}
		remove_filter( 'mvs_blocked_either_way_ids', $hide );
	}

	public function test_a_paused_member_leaves_core_rest_users_but_not_for_themselves_or_admins(): void {
		$member = self::factory()->user->create();
		$other  = self::factory()->user->create();
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		self::factory()->post->create( array( 'post_author' => $member ) );
		self::factory()->post->create( array( 'post_author' => $other ) );
		update_user_option( $member, \WPMediaVerse\Services\AccountDeletionService::PAUSE_OPTION, time() + DAY_IN_SECONDS );
		$memo = new \ReflectionProperty( \WPMediaVerse\Services\AccountDeletionService::class, 'paused_memo' );
		$memo->setAccessible( true );
		$memo->setValue( null, null );

		$get = static fn( string $route ) => rest_do_request( new \WP_REST_Request( 'GET', $route ) );
		$ids = static fn() => array_column( $get( '/wp/v2/users' )->get_data(), 'id' );

		wp_set_current_user( $other );
		$this->assertNotContains( $member, $ids() );
		$this->assertContains( $other, $ids() );
		$this->assertSame( 404, $get( '/wp/v2/users/' . $member )->get_status() );
		$this->assertSame( 200, $get( '/wp/v2/users/' . $other )->get_status() );
		$by_query = new \WP_REST_Request( 'GET', '/wp/v2/users/' . $other );
		$by_query->set_query_params( array( 'id' => $member ) );
		$this->assertSame( 404, rest_do_request( $by_query )->get_status(), 'A ?id= query cannot fetch them through another path.' );
		$this->assertSame( 404, rest_do_request( new \WP_REST_Request( 'HEAD', '/wp/v2/users/' . $member ) )->get_status() );
		$named = new \WP_REST_Request( 'GET', '/wp/v2/users' );
		$named->set_query_params( array( 'include' => array( $member ) ) );
		$this->assertSame( array(), array_column( rest_do_request( $named )->get_data(), 'id' ), 'include= cannot name them.' );
		$sitemap = new \WP_User_Query( apply_filters( 'wp_sitemaps_users_query_args', array( 'include' => array( $member ), 'fields' => 'ID' ) ) );
		$this->assertSame( array(), $sitemap->get_results() );

		wp_set_current_user( $member );
		$this->assertSame( 200, $get( '/wp/v2/users/' . $member )->get_status(), 'The member still reads their own account.' );

		wp_set_current_user( $admin );
		$this->assertContains( $member, $ids() );
		$this->assertSame( 200, $get( '/wp/v2/users/' . $member )->get_status() );
	}
}
