<?php
/**
 * A site moderator acts on what needs a decision, never on a private item nobody reported, and a hidden
 * member is hidden on every list.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\PrivacyService;

/**
 * PrivacyService::staff_sees() and may_remove_space(), and the lists that leave hidden members out.
 */
class ModeratorScopeTest extends WP_UnitTestCase {

	private int $owner;
	private int $viewer;
	private int $moderator;

	/** @var int[] Items that need a decision. */
	private array $reported = array();

	public function set_up(): void {
		parent::set_up();
		( new \WPMediaVerse\Core\Migrator() )->run();
		$this->owner     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->viewer    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->moderator = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		// What a community plugin answers for its site moderators: yes in general, per item when one is named.
		add_filter(
			'user_has_cap',
			function ( $caps, $needed, $args ) {
				if ( 'moderate_mvs_media' === $args[0] && $this->moderator === (int) $args[1] ) {
					$caps['moderate_mvs_media'] = ! isset( $args[2] ) || in_array( (int) $args[2], $this->reported, true );
				}
				return $caps;
			},
			10,
			3
		);
		do_action( 'rest_api_init' );
	}

	private function repo() {
		return Plugin::container()->get( 'media_repository' );
	}

	private function media( string $privacy, string $type = 'image' ): int {
		return (int) $this->repo()->insert(
			array(
				'title'             => 'Scope ' . $privacy,
				'post_author'       => $this->owner,
				'media_type'        => $type,
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'privacy'           => $privacy,
				'file_path'         => '2026/12/scope.jpg',
				'file_type'         => 'image/jpeg',
				'slug'              => 'scope-' . wp_generate_password( 8, false, false ),
			)
		);
	}

	private function album( string $privacy ): int {
		$id = self::factory()->post->create( array( 'post_type' => 'mvs_album', 'post_status' => 'publish', 'post_author' => $this->owner ) );
		update_post_meta( $id, '_mvs_privacy', $privacy );
		return $id;
	}

	private function call( string $method, string $route ): \WP_REST_Response {
		return rest_do_request( new WP_REST_Request( $method, '/mvs/v1/' . $route ) );
	}

	public function test_a_private_item_nobody_reported_cannot_be_decided_or_opened(): void {
		$id = $this->media( 'private' );
		wp_set_current_user( $this->moderator );
		foreach ( array( 'approve', 'reject', 'analyze' ) as $action ) {
			$this->assertSame( 404, $this->call( 'POST', "moderation/{$id}/{$action}" )->get_status(), $action );
		}
		$this->assertSame( 'approved', $this->repo()->get( $id, 'moderation_status' ) );
		$this->assertFalse( Plugin::container()->get( 'privacy' )->can_view( $id, $this->moderator ) );

		$this->reported = array( $id );
		$this->assertSame( 200, $this->call( 'POST', "moderation/{$id}/reject" )->get_status(), 'A reported one is decided as before.' );
	}

	public function test_the_media_screen_lists_no_private_items_to_a_site_moderator(): void {
		$private = $this->media( 'private' );
		$public  = $this->media( 'public' );
		$ids     = fn( bool $open_only ): array => array_map( static fn( $row ): int => (int) ( (array) $row )['media_id'], $this->repo()->admin_media_list( array( 'open_only' => $open_only, 'per_page' => 50 ) )['items'] );

		$this->assertContains( $private, $ids( false ) );
		$this->assertNotContains( $private, $ids( true ) );
		$this->assertContains( $public, $ids( true ) );
	}

	public function test_an_album_is_removed_only_by_someone_who_can_see_it(): void {
		$private = $this->album( 'private' );
		$public  = $this->album( 'public' );
		$this->assertTrue( PrivacyService::may_remove_space( $private, $this->owner ) );
		$this->assertFalse( PrivacyService::may_remove_space( $private, $this->moderator ) );
		$this->assertTrue( PrivacyService::may_remove_space( $public, $this->moderator ) );
		$this->assertFalse( PrivacyService::may_remove_space( $public, $this->viewer ) );
		$this->assertFalse( PrivacyService::may_remove_space( $public, 0 ) );

		wp_set_current_user( $this->moderator );
		$this->assertContains( $this->call( 'DELETE', "albums/{$private}" )->get_status(), array( 403, 404 ) );
		$this->assertSame( 'publish', get_post_status( $private ) );
		$this->assertLessThan( 300, $this->call( 'DELETE', "albums/{$public}" )->get_status() );
	}

	public function test_a_blocked_members_albums_comments_and_documents_are_left_out(): void {
		$media    = $this->media( 'public' );
		$album    = $this->album( 'public' );
		$document = $this->media( 'public', 'document' );
		$comments = Plugin::container()->get( 'comments' );
		$comments->add( $media, $this->owner, 'Mine' );
		$albums    = fn(): array => wp_list_pluck( PrivacyService::query_listable_spaces( array( 'post_type' => 'mvs_album', 'posts_per_page' => 50 ), $this->viewer )->posts, 'ID' );
		$documents = fn(): array => array_map( static fn( $row ): int => (int) ( (array) $row )['media_id'], $this->repo()->public_documents( array( 'viewer_id' => $this->viewer, 'per_page' => 50 ) )['items'] ?? array() );
		$seen      = fn(): int => $comments->get_for_media( $media, 20, 1, $this->viewer )['total'];

		$this->assertContains( $album, $albums() );
		$this->assertContains( $document, $documents() );
		$this->assertSame( 1, $seen() );

		// Another viewer: the block list is remembered per viewer for the length of a request.
		$this->viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Plugin::container()->get( 'reports' )->block_user( $this->owner, $this->viewer );

		$this->assertNotContains( $album, $albums() );
		$this->assertNotContains( $document, $documents() );
		$this->assertSame( 0, $seen() );
		$this->assertSame( 1, $comments->get_for_media( $media )['total'], 'A caller that filters for itself still gets them all.' );
	}

	public function test_a_block_closes_a_one_to_one_chat_not_a_group(): void {
		$chat  = Plugin::container()->get( 'messaging' );
		$third = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$pair  = (int) $chat->find_or_create_conversation( $this->owner, $this->viewer )['conversation_id'];
		$group = $chat->create_group_conversation( $this->owner, array( $this->viewer, $third ), 'Trio', array( 'bypass' => true ) );
		if ( $group <= 0 ) {
			$this->markTestSkipped( 'Group chats need the Pro plugin.' );
		}
		Plugin::container()->get( 'reports' )->block_user( $this->owner, $this->viewer );
		wp_set_current_user( $this->viewer );
		$send = static function ( int $id ): int {
			$request = new WP_REST_Request( 'POST', "/mvs/v1/conversations/{$id}/messages" );
			$request->set_param( 'content', 'Hello' );
			return rest_do_request( $request )->get_status();
		};
		$this->assertSame( 403, $send( $pair ) );
		$this->assertLessThan( 300, $send( $group ) );

		$react = static function ( int $message ): int {
			$request = new WP_REST_Request( 'POST', "/mvs/v1/messages/{$message}/reactions" );
			$request->set_param( 'emoji', '👍' );
			return rest_do_request( $request )->get_status();
		};
		$theirs = (int) $chat->send_message( $group, $this->owner, array( 'content' => 'From the owner' ) )['message_id'];
		$thirds = (int) $chat->send_message( $group, $third, array( 'content' => 'From the third' ) )['message_id'];
		$this->assertSame( 403, $react( $theirs ), 'Reacting to a member who blocked you stays closed.' );
		$this->assertLessThan( 300, $react( $thirds ) );
	}

	public function test_a_message_request_can_be_reported_and_a_removed_message_is_not_unread(): void {
		global $wpdb;
		$chat   = Plugin::container()->get( 'messaging' );
		$id     = (int) $chat->find_or_create_conversation( $this->owner, $this->viewer )['conversation_id'];
		$sent   = (int) $chat->send_message( $id, $this->owner, array( 'content' => 'Unwelcome' ) )['message_id'];
		$unread = fn(): int => (int) $chat->get_total_unread( $this->viewer );
		$before = $unread();
		$this->assertGreaterThan( 0, $before );

		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'status' => 'request_pending' ), array( 'conversation_id' => $id, 'user_id' => $this->viewer ) );
		$this->assertTrue( $chat->can_read_conversation( $id, $this->viewer ) );
		$this->assertFalse( $chat->can_read_conversation( $id, $this->moderator ) );
		wp_set_current_user( $this->viewer );
		$request = new WP_REST_Request( 'POST', "/mvs/v1/messages/{$sent}/report" );
		$request->set_param( 'reason', 'spam' );
		$this->assertLessThan( 300, rest_do_request( $request )->get_status() );

		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'status' => 'active' ), array( 'conversation_id' => $id, 'user_id' => $this->viewer ) );
		$wpdb->update( $wpdb->prefix . 'mvs_messages', array( 'is_deleted' => 1 ), array( 'id' => $sent ) );
		delete_transient( 'mvs_dm_unread_' . $this->viewer );
		$this->assertSame( $before - 1, $unread() );
	}
}
