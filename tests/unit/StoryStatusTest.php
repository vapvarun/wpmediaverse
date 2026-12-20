<?php
/**
 * A story-only upload is stored with status 'story': listings hide it, its
 * audience reads it only while the story is live.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * Free's half of the story status. The viewable rule is Pro's; the test
 * registers the same rule (live while is_story=1 and the expiry is ahead).
 */
class StoryStatusTest extends WP_UnitTestCase {

	private int $author;
	private int $follower;
	private string $tmp_dir;

	public function set_up(): void {
		parent::set_up();
		$this->author   = self::factory()->user->create( array( 'role' => 'author' ) );
		$this->follower = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Plugin::container()->get( 'follows' )->follow( $this->follower, $this->author );
		add_filter( 'mvs_story_status_viewable', array( $this, 'live_story' ), 10, 2 );
		add_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		$this->tmp_dir = get_temp_dir() . 'mvs-story-' . wp_generate_password( 6, false );
		wp_mkdir_p( $this->tmp_dir );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_story_status_viewable', array( $this, 'live_story' ), 10 );
		remove_filter( 'mvs_upload_skip_move_uploaded_file_check', '__return_true' );
		array_map( 'unlink', (array) glob( $this->tmp_dir . '/*' ) );
		rmdir( $this->tmp_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Pro's rule, registered here so the test does not depend on the Stories toggle.
	 *
	 * @param bool $viewable Incoming.
	 * @param int  $media_id Media id.
	 */
	public function live_story( $viewable, $media_id ): bool {
		$repo = Plugin::container()->get( 'media_repository' );
		return (bool) $viewable || ( '1' === (string) $repo->get( (int) $media_id, 'is_story' ) && strtotime( (string) $repo->get( (int) $media_id, 'story_expires_at' ) ) > time() );
	}

	private function item( string $status, string $privacy = 'public', int $expires_in = HOUR_IN_SECONDS ): int {
		$repo = Plugin::container()->get( 'media_repository' );
		$id   = (int) $repo->insert(
			array(
				'title'             => 'Story probe',
				'slug'              => 'story-probe-' . wp_rand(),
				'post_author'       => $this->author,
				'status'            => $status,
				'moderation_status' => 'approved',
				'media_type'        => 'image',
				'privacy'           => $privacy,
				'file_hash'         => 'hash-' . $status . '-' . wp_rand(),
			)
		);
		if ( 'story' === $status ) {
			$repo->set( $id, 'is_story', '1' );
			$repo->set( $id, 'story_only', '1' );
			$repo->set( $id, 'story_expires_at', gmdate( 'Y-m-d H:i:s', time() + $expires_in ) );
		}
		return $id;
	}

	private function list_ids( array $params = array() ): array {
		$req = new WP_REST_Request( 'GET', '/mvs/v1/media' );
		foreach ( $params as $key => $value ) {
			$req->set_param( $key, $value );
		}
		return array_map( 'intval', wp_list_pluck( (array) rest_do_request( $req )->get_data(), 'id' ) );
	}

	public function test_a_story_is_absent_from_the_public_list_and_the_profile_listing(): void {
		$story = $this->item( 'story' );
		$post  = $this->item( 'publish' );

		$public = $this->list_ids();
		$this->assertContains( $post, $public, 'The control item is missing, so the list proves nothing.' );
		$this->assertNotContains( $story, $public, 'A story appeared in the public media list.' );

		wp_set_current_user( $this->author );
		$this->assertNotContains( $story, $this->list_ids( array( 'author' => $this->author ) ), 'A story appeared in its author\'s own profile listing.' );
		$rows = Plugin::container()->get( 'media_repository' )->query_by_author( $this->author );
		$this->assertNotContains( $story, array_map( 'intval', wp_list_pluck( $rows, 'media_id' ) ) );
	}

	public function test_a_story_is_absent_from_the_activity_feed(): void {
		$story    = $this->item( 'story' );
		$activity = Plugin::container()->get( 'activity' );

		$activity->on_upload( $story, array() );
		$activity->record( $this->follower, 'media_reaction', $story, 0, 'like' );

		$feed = $activity->get_feed( array( 'scope' => 'public' ) );
		$ids  = array_map( 'intval', wp_list_pluck( (array) $feed['activities'], 'media_id' ) );
		$this->assertNotContains( $story, $ids, 'A story reached the activity feed.' );
	}

	public function test_the_audience_reads_a_live_story_and_nobody_reads_it_after_expiry(): void {
		$privacy  = Plugin::container()->get( 'privacy' );
		$stranger = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$blocked  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Plugin::container()->get( 'follows' )->follow( $blocked, $this->author );
		Plugin::container()->get( 'reports' )->block_user( $this->author, $blocked );

		$live = $this->item( 'story', 'followers' );
		$privacy->flush_cache();
		$this->assertTrue( $privacy->can_view( $live, $this->follower ), 'A follower could not see a live followers story.' );
		$this->assertFalse( $privacy->can_view( $live, $stranger ), 'A non-follower saw a followers story.' );
		$this->assertFalse( $privacy->can_view( $live, $blocked ), 'A blocked follower saw the story.' );
		$this->assertTrue( $privacy->can_view( $live, $this->author ) );

		$expired = $this->item( 'story', 'followers', -HOUR_IN_SECONDS );
		$this->assertFalse( $privacy->can_view( $expired, $this->follower ), 'A follower saw an expired story.' );
		$this->assertTrue( $privacy->can_view( $expired, $this->author ), 'The author lost their own story.' );

		remove_filter( 'mvs_story_status_viewable', array( $this, 'live_story' ), 10 );
		$privacy->flush_cache();
		$this->assertFalse( $privacy->can_view( $live, $this->follower ), 'Without the stories plugin a story must stay hidden.' );
	}

	public function test_favorites_collections_and_albums_refuse_a_story(): void {
		$story = $this->item( 'story' );
		wp_set_current_user( $this->follower );

		$res = rest_do_request( new WP_REST_Request( 'POST', '/mvs/v1/media/' . $story . '/favorite' ) );
		$this->assertSame( 404, $res->get_status(), 'A story was favourited.' );
		$this->assertFalse( Plugin::container()->get( 'favorites' )->is_favorited( $story, $this->follower ) );

		$this->assertFalse( Plugin::container()->get( 'collections' )->may_contain( $story, $this->author ), 'A story may join a collection.' );

		$albums = Plugin::container()->get( 'albums' );
		$album  = (int) $albums->create( $this->author, array( 'title' => 'No stories' ) );
		wp_set_current_user( $this->author );
		$this->assertSame( 0, $albums->add_items( $album, array( $story ) ), 'A story was filed in an album.' );
		$this->assertSame( array(), $albums->albums_for_media( $story ) );
	}

	public function test_upload_listeners_do_nothing_for_a_story(): void {
		global $wpdb;
		$story = $this->item( 'story' );
		$post  = $this->item( 'publish' );
		$repo  = Plugin::container()->get( 'media_repository' );

		// BuddyPress activity flag: a story never joins an activity post.
		$_GET['context'] = 'activity';
		$sync            = new \WPMediaVerse\Integrations\BuddyPress\ActivitySyncIntegration();
		$sync->flag_activity_upload( $story );
		$sync->flag_activity_upload( $post );
		unset( $_GET['context'] );
		$this->assertSame( '', (string) $repo->get( $story, 'activity_upload' ), 'A story was flagged into an activity post.' );
		$this->assertSame( '1', (string) $repo->get( $post, 'activity_upload' ), 'The control item was not flagged.' );

		// ActivityService: no upload row.
		Plugin::container()->get( 'activity' )->on_upload( $story, array() );
		$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_activity WHERE media_id = %d", $story ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $rows, 'A story got an activity row.' );

		// Webhook: nothing sent or queued for a story; the control item is.
		update_option(
			'mvs_webhooks',
			array(
				array(
					'url'    => 'https://hooks.example.test/x',
					'events' => array( '*' ),
				),
			)
		);
		$sent = 0;
		$spy  = static function ( $pre ) use ( &$sent ) {
			++$sent;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};
		add_filter( 'pre_http_request', $spy );
		$pending = array(
			'hook'   => 'mvs_deliver_webhook',
			'status' => 'pending',
		);
		$queued  = static fn() => function_exists( 'as_get_scheduled_actions' ) ? count( as_get_scheduled_actions( $pending, 'ids' ) ) : 0;
		$hooks   = new \WPMediaVerse\Integrations\WebhookService();
		$before  = $queued();
		$hooks->on_media_uploaded( $story );
		$this->assertSame( 0, $sent + $queued() - $before, 'A story was sent to a webhook.' );
		$hooks->on_media_uploaded( $post );
		$this->assertGreaterThan( 0, $sent + $queued() - $before, 'The control upload was not dispatched, so the check proves nothing.' );
		remove_filter( 'pre_http_request', $spy );

		// Mentions: a story's caption notifies nobody.
		$named = self::factory()->user->create( array( 'user_login' => 'storynamed' ) );
		$repo->set( $story, 'description', 'hi @storynamed' );
		$this->assertSame( array(), Plugin::container()->get( 'mentions' )->sync_description( $story ) );
		$this->assertGreaterThan( 0, $named );
	}

	public function test_counts_duplicates_restore_and_admin_list_leave_a_story_out(): void {
		$repo  = Plugin::container()->get( 'media_repository' );
		$story = $this->item( 'story' );

		$this->assertNull( $repo->find_by_hash( (string) $repo->get( $story, 'file_hash' ), $this->author ), 'A story was offered as a duplicate.' );

		$repo->trash( $story );
		add_filter( 'mvs_media_restore_status', $to_story = static fn() => 'story' );
		$repo->restore( $story );
		remove_filter( 'mvs_media_restore_status', $to_story );
		$this->assertSame( 'story', (string) $repo->get( $story, 'status' ), 'The restore filter was not honoured.' );

		$list = $repo->admin_media_list( array() );
		$this->assertNotContains( $story, array_map( 'intval', wp_list_pluck( $list['items'], 'media_id' ) ), 'All listed a story.' );
		$this->assertContains( $story, array_map( 'intval', wp_list_pluck( $repo->admin_media_list( array( 'status' => 'story' ) )['items'], 'media_id' ) ), 'The Story tab missed a story.' );
		$this->assertArrayHasKey( 'story', $list['status_counts'] );
	}

	private function upload( array $params ): \WP_REST_Response {
		$tmp = $this->tmp_dir . '/php' . wp_generate_password( 6, false );
		imagejpeg( imagecreatetruecolor( 30, 20 ), $tmp );
		$req = new WP_REST_Request( 'POST', '/mvs/v1/media' );
		foreach ( $params as $key => $value ) {
			$req->set_param( $key, $value );
		}
		$req->set_file_params(
			array(
				'file' => array(
					'name'     => 'p.jpg',
					'tmp_name' => $tmp,
					'type'     => 'image/jpeg',
					'error'    => UPLOAD_ERR_OK,
					'size'     => filesize( $tmp ),
				),
			)
		);
		return rest_do_request( $req );
	}

	private function index_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_media_index" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_story_upload_without_a_stories_plugin_is_refused_and_a_client_cannot_pick_story(): void {
		wp_set_current_user( $this->author );
		$before = $this->index_count();

		$res = $this->upload( array( 'story' => '1' ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'mvs_stories_unavailable', $res->get_data()['code'] );
		$this->assertSame( $before, $this->index_count(), 'A refused story left a row.' );

		$res = $this->upload( array( 'status' => 'story' ) );
		$this->assertSame( 201, $res->get_status(), (string) wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'publish', (string) Plugin::container()->get( 'media_repository' )->get( (int) $res->get_data()['id'], 'status' ), 'A client set the story status itself.' );
	}

	public function test_a_created_seam_refusal_deletes_the_new_item(): void {
		wp_set_current_user( $this->author );
		$before = $this->index_count();
		$refuse = static fn() => new \WP_Error( 'nope', 'No', array( 'status' => 400 ) );
		add_filter( 'mvs_rest_media_created', $refuse );
		$res    = $this->upload( array() );
		remove_filter( 'mvs_rest_media_created', $refuse );

		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( $before, $this->index_count(), 'A refused upload left its row.' );
	}
}
