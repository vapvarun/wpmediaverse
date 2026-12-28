<?php
/**
 * "Delete my account" follows the Account Deletion Standard.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Repository\MediaRepository;
use WPMediaVerse\Services\AccountDeletionService;

/**
 * The password (or an emailed link), a 7-day pause with Cancel, then one paged job deletes everything and the account.
 */
class AccountDeletionWaitTest extends WP_UnitTestCase {

	/** @var int */
	private int $member;

	/** @var int */
	private int $friend;

	public function set_up(): void {
		parent::set_up();
		self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->member = self::factory()->user->create(
			array(
				'role'      => 'subscriber',
				'user_pass' => 'pw-12345',
			)
		);
		$this->friend = self::factory()->user->create(
			array(
				'role'      => 'subscriber',
				'user_pass' => 'pw-12345',
			)
		);
		as_unschedule_all_actions( AccountDeletionService::ERASE_HOOK );
		add_filter( 'mvs_account_delete_gap', '__return_zero' );
		// The test store is Action Scheduler's hybrid store, which skips the unique check. A live site's DB store
		// refuses a unique copy while one with the same arguments is pending or running: enforce that here too.
		add_filter(
			'pre_as_schedule_single_action',
			static function ( $pre, $timestamp, $hook, $args, $group, $priority, $unique ) {
				if ( null !== $pre || ! $unique || AccountDeletionService::ERASE_HOOK !== $hook ) {
					return $pre;
				}
				$copies = as_get_scheduled_actions(
					array(
						'hook'     => $hook,
						'args'     => $args,
						'status'   => array( 'pending', 'in-progress' ),
						'per_page' => 1,
					),
					'ids'
				);
				return $copies ? 0 : null;
			},
			10,
			7
		);
		reset_phpmailer_instance();
	}

	public function tear_down(): void {
		as_unschedule_all_actions( AccountDeletionService::ERASE_HOOK );
		MediaRepository::reset_test_cache();
		parent::tear_down();
	}

	private function service(): AccountDeletionService {
		return Plugin::container()->get( 'account_deletion' );
	}

	private function pending_jobs( int $uid ): array {
		return as_get_scheduled_actions(
			array(
				'hook'     => AccountDeletionService::ERASE_HOOK,
				'args'     => array( $uid, get_current_blog_id() ),
				'status'   => 'pending',
				'per_page' => -1,
			),
			'ids'
		);
	}

	/** Move the member's wait into the past and run their one job the way Action Scheduler does, page by page. */
	private function run_job( int $uid, int $max_runs = 500 ): int {
		update_user_option( $uid, AccountDeletionService::PAUSE_OPTION, time() - 1 );
		$runs = 0;
		while ( $this->pending_jobs( $uid ) && $runs < $max_runs ) {
			$this->assertCount( 1, $this->pending_jobs( $uid ), 'More than one pending job for the member.' );
			$this->run_through_scheduler( $uid );
			++$runs;
			MediaRepository::reset_test_cache();
		}
		return $runs;
	}

	/**
	 * Run the member's pending job through Action Scheduler itself, so the job is "in progress" while it queues its
	 * next page, the way a real queue runner sees it.
	 */
	private function run_through_scheduler( int $uid ): void {
		$ids = $this->pending_jobs( $uid );
		\ActionScheduler::runner()->process_action( (int) reset( $ids ), 'phpunit' );
	}

	/** Seed $n media, $n reactions on the friend's media, $n views, follows, comments, a DM both ways. */
	private function seed( int $n ): array {
		global $wpdb;
		$now   = current_time( 'mysql', true );
		$index = $wpdb->prefix . 'mvs_media_index';
		$wpdb->insert(
			$index,
			array(
				'title'       => 'Friend',
				'slug'        => 'friend-' . $this->friend,
				'post_author' => $this->friend,
				'status'      => 'publish',
				'media_type'  => 'image',
				'privacy'     => 'public',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$friend_media = (int) $wpdb->insert_id;
		for ( $i = 0; $i < $n; $i++ ) {
			$wpdb->insert(
				$index,
				array(
					'title'       => 'Mine ' . $i,
					'slug'        => 'mine-' . $this->member . '-' . $i,
					'post_author' => $this->member,
					'status'      => 'publish',
					'media_type'  => 'image',
					'privacy'     => 'public',
					'created_at'  => $now,
					'updated_at'  => $now,
				)
			);
			$wpdb->insert(
				$wpdb->prefix . 'mvs_media_views',
				array(
					'media_id'   => $friend_media,
					'user_id'    => $this->member,
					'created_at' => $now,
				)
			);
		}
		$wpdb->insert(
			$wpdb->prefix . 'mvs_reactions',
			array(
				'media_id'      => $friend_media,
				'user_id'       => $this->member,
				'reaction_type' => 'like',
				'created_at'    => $now,
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'mvs_follows',
			array(
				'follower_id'  => $this->member,
				'following_id' => $this->friend,
				'created_at'   => $now,
			)
		);
		$wpdb->insert(
			$wpdb->prefix . 'mvs_follows',
			array(
				'follower_id'  => $this->friend,
				'following_id' => $this->member,
				'created_at'   => $now,
			)
		);
		$comment      = self::factory()->comment->create(
			array(
				'user_id'         => $this->member,
				'comment_type'    => \WPMediaVerse\Social\CommentService::COMMENT_TYPE,
				'comment_post_ID' => 0,
			)
		);
		$album        = self::factory()->post->create(
			array(
				'post_type'   => 'mvs_album',
				'post_author' => $this->member,
			)
		);
		$page         = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_author' => $this->member,
			)
		);
		$conversation = (int) Plugin::messaging_service()->find_or_create_conversation( $this->member, $this->friend )['conversation_id'];
		$wpdb->insert(
			$wpdb->prefix . 'mvs_messages',
			array(
				'conversation_id' => $conversation,
				'sender_id'       => $this->member,
				'content'         => 'hello',
				'created_at'      => $now,
			)
		);
		$sent = (int) $wpdb->insert_id;
		return compact( 'friend_media', 'comment', 'album', 'page', 'sent' );
	}

	private function count_rows( string $table, string $column, int $uid ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table} WHERE {$column} = %d", $uid ) ); // phpcs:ignore WordPress.DB
	}

	public function test_two_confirmations_pause_then_one_paged_job_deletes_everything(): void {
		global $wpdb;
		$seeded = $this->seed( 5200 );
		wp_set_current_user( $this->member );

		// A wrong password changes nothing.
		$wrong = new WP_REST_Request( 'POST', '/mvs/v1/account/delete' );
		$wrong->set_param( 'password', 'nope' );
		$this->assertSame( 'mvs_bad_password', rest_get_server()->dispatch( $wrong )->get_data()['code'] );
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );

		// The password starts the wait at once.
		$request = new WP_REST_Request( 'POST', '/mvs/v1/account/delete' );
		$request->set_param( 'password', 'pw-12345' );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'scheduled', $response->get_data()['status'] );
		$after = AccountDeletionService::delete_after( $this->member );
		$this->assertEqualsWithDelta( time() + WEEK_IN_SECONDS, $after, 5 );

		// The core request is filed and confirmed by the plugin.
		$requests = get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-confirmed',
				'title'       => get_userdata( $this->member )->user_email,
				'fields'      => 'ids',
			)
		);
		$this->assertCount( 1, $requests );

		// The notice email carries the date and a Cancel link.
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotFalse( $mail );
		$this->assertStringContainsString( 'mvs_cancel_account_deletion', $mail->body );

		// Paused: writes refused, hidden from others, one job queued for the end of the wait.
		$this->assertSame( 'mvs_account_paused', \WPMediaVerse\REST\RestGuards::deny_if_suspended( $this->member )->get_error_code() );
		$this->assertContains( $this->member, Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $this->friend ) );
		$this->assertNotContains( $this->member, Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $this->member ) );
		$this->assertTrue( Plugin::container()->get( 'reports' )->is_blocked_either_way( $this->friend, $this->member ) );
		$this->assertCount( 1, $this->pending_jobs( $this->member ) );
		$this->assertSame( 0, Plugin::container()->get( 'notifications' )->create( $this->member, 'follow', $this->friend ) ? 1 : 0 );

		// A second tap changes nothing.
		rest_get_server()->dispatch( $request );
		$this->assertSame( $after, AccountDeletionService::delete_after( $this->member ) );
		$this->assertCount( 1, $this->pending_jobs( $this->member ) );

		// The job running early (before the wait) deletes nothing.
		$this->service()->run_job( $this->member, get_current_blog_id() );
		$this->assertSame( 5200, $this->count_rows( 'mvs_media_index', 'post_author', $this->member ) );
		$this->assertCount( 1, $this->pending_jobs( $this->member ) );

		// A step killed midway: the retry it queued first runs it again.
		update_user_option( $this->member, AccountDeletionService::PAUSE_OPTION, time() - 1 );
		$kill = static function () {
			throw new \RuntimeException( 'killed' );
		};
		add_filter( 'mvs_erase_user_pass', $kill );
		try {
			$this->service()->run_job( $this->member, get_current_blog_id() );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'killed', $e->getMessage() );
		}
		remove_filter( 'mvs_erase_user_pass', $kill );
		$this->assertCount( 1, $this->pending_jobs( $this->member ), 'A killed step left no retry.' );

		$runs = $this->run_job( $this->member );
		$this->assertGreaterThan( 20, $runs, 'The job did not work in pages.' );

		// Everything the member posted is gone; the account is gone; other site content went to the first admin.
		$this->assertSame( 0, $this->count_rows( 'mvs_media_index', 'post_author', $this->member ) );
		$this->assertSame( 0, $this->count_rows( 'mvs_media_views', 'user_id', $this->member ) );
		$this->assertSame( 0, $this->count_rows( 'mvs_reactions', 'user_id', $this->member ) );
		$this->assertSame( 0, $this->count_rows( 'mvs_follows', 'follower_id', $this->member ) );
		$this->assertSame( 0, $this->count_rows( 'mvs_follows', 'following_id', $this->member ) );
		$this->assertNull( get_comment( $seeded['comment'] ) );
		$this->assertNull( get_post( $seeded['album'] ) );
		$this->assertFalse( get_userdata( $this->member ) );
		$admin = (int) get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'ID',
				'number'  => 1,
				'fields'  => 'ID',
			)
		)[0];
		$this->assertSame( $admin, (int) get_post( $seeded['page'] )->post_author );

		// The message they sent stays in the friend's conversation, from a deleted account.
		$this->assertSame( 'hello', (string) $wpdb->get_var( $wpdb->prepare( "SELECT content FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $seeded['sent'] ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT sender_id FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $seeded['sent'] ) ) );

		$this->assertSame( 'request-completed', get_post_status( $requests[0] ) );
		$this->assertEmpty( $this->pending_jobs( $this->member ) );
		$this->assertFalse( get_option( 'mvs_erase_' . $this->member ) );
	}

	public function test_cancel_restores_the_account(): void {
		$this->seed( 3 );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );

		reset_phpmailer_instance();
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/mvs/v1/account/delete/cancel' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'active', $response->get_data()['status'] );
		$this->assertCancelEmail();
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );
		$this->assertNull( \WPMediaVerse\REST\RestGuards::deny_if_suspended( $this->member ) );
		$this->assertNotContains( $this->member, Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $this->friend ) );
		$this->assertEmpty( $this->pending_jobs( $this->member ) );
		$this->assertSame( 3, $this->count_rows( 'mvs_media_index', 'post_author', $this->member ) );
		$this->assertEmpty(
			get_posts(
				array(
					'post_type'   => 'user_request',
					'post_status' => 'any',
					'title'       => get_userdata( $this->member )->user_email,
				)
			)
		);
	}

	public function test_email_cancel_link_works_signed_out_once(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$url = AccountDeletionService::cancel_url( $this->member );
		wp_set_current_user( 0 );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$_REQUEST = $args;
		$_GET     = $args;
		add_filter( 'wp_die_handler', array( $this, 'die_handler' ) );
		try {
			$this->service()->handle_cancel_post();
		} catch ( \WPDieException $e ) {
			unset( $e );
		}
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );
		$this->assertCancelEmail();
		$_REQUEST = array();
		$_GET     = array();
	}

	public function die_handler(): callable {
		return static function () {
			throw new \WPDieException( 'died' );
		};
	}

	public function test_wp_admin_delete_clears_data_in_pages(): void {
		$this->seed( 300 );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->member );
		$this->assertCount( 1, $this->pending_jobs( $this->member ) );
		$runs = 0;
		while ( $this->pending_jobs( $this->member ) && $runs++ < 50 ) {
			$this->run_through_scheduler( $this->member );
			MediaRepository::reset_test_cache();
		}
		$this->assertSame( 0, $this->count_rows( 'mvs_media_index', 'post_author', $this->member ) );
		$this->assertSame( 0, $this->count_rows( 'mvs_media_views', 'user_id', $this->member ) );
		$this->assertFalse( get_option( 'mvs_erase_' . $this->member ) );
	}

	public function test_member_with_nothing_queues_no_job_and_admin_is_refused(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$empty = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_delete_user( $empty );
		$this->assertEmpty( $this->pending_jobs( $empty ) );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$this->assertSame( 'mvs_delete_forbidden', $this->service()->request( $admin, 'x' )->get_error_code() );
	}

	public function test_password_tries_are_limited_per_member_before_the_check(): void {
		wp_set_current_user( $this->member );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->assertSame( 'mvs_bad_password', $this->service()->request( $this->member, 'guess-' . $i )->get_error_code() );
		}
		// The right password no longer helps: the limit is checked first.
		$this->assertSame( 'mvs_rate_limited', $this->service()->request( $this->member, 'pw-12345' )->get_error_code() );
		wp_set_current_user( $this->friend );
		$this->assertSame( 'scheduled', $this->service()->request( $this->friend, 'pw-12345' )['status'] );
	}

	public function test_member_without_a_password_confirms_by_core_email_link(): void {
		wp_set_current_user( $this->member );
		$request = new WP_REST_Request( 'POST', '/mvs/v1/account/delete' );
		$request->set_param( 'method', 'email' );
		$request->set_param( 'confirm', 'DELETE' ); // A legacy field: ignored.
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'pending', $response->get_data()['status'] );
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ), 'Nothing starts until the link is opened.' );

		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertStringContainsString( 'action=confirmaction', $mail->body, 'Core\'s confirmation link was not emailed.' );

		// Opening core's link: core confirms, then the wait starts.
		$ids = get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-pending',
				'title'       => get_userdata( $this->member )->user_email,
				'fields'      => 'ids',
			)
		);
		$this->assertCount( 1, $ids );
		do_action( 'user_request_action_confirmed', $ids[0] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertGreaterThan( time(), AccountDeletionService::delete_after( $this->member ) );
		$this->assertCount( 1, $this->pending_jobs( $this->member ) );

		// A request someone else filed, confirmed by core, never starts a member's deletion.
		$other = wp_create_user_request( get_userdata( $this->friend )->user_email, 'remove_personal_data' );
		do_action( 'user_request_action_confirmed', $other ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->friend ) );
	}

	public function test_email_requests_are_limited_per_member(): void {
		wp_set_current_user( $this->member );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 'pending', $this->service()->send_link( $this->member )['status'] );
		}
		$this->assertSame( 'mvs_rate_limited', $this->service()->send_link( $this->member )->get_error_code() );
	}

	public function test_an_owner_filed_request_is_never_adopted(): void {
		$owner = wp_create_user_request( get_userdata( $this->member )->user_email, 'remove_personal_data' );
		wp_set_current_user( $this->member );
		$this->assertSame( 'mvs_request_open', $this->service()->request( $this->member, 'pw-12345' )->get_error_code() );
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );

		// Already confirmed, but not the member's own: the email path must not start the wait from it either.
		_wp_privacy_account_request_confirmed( $owner );
		$this->assertSame( 'request-confirmed', get_post_status( $owner ) );
		$this->assertTrue( is_wp_error( $this->service()->send_link( $this->member ) ) );
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );
		$this->assertEmpty( $this->pending_jobs( $this->member ) );
	}

	public function test_admin_post_links_always_load_in_full(): void {
		$paths = ( new \WPMediaVerse\Core\TemplateLoader() )->add_deny_paths( array() );
		$this->assertContains( wp_parse_url( admin_url( '/' ), PHP_URL_PATH ), $paths );
	}

	public function test_app_config_carries_the_plugin_words_for_deletion(): void {
		wp_set_current_user( $this->member );
		$legal = rest_do_request( new \WP_REST_Request( 'GET', '/mvs/v1/app/config' ) )->get_data()['legal'];
		$this->assertIsString( $legal['account_deletion_notice'] );
		$this->assertStringContainsString( '7 days', $legal['account_deletion_notice'] );
	}

	/** The last email went to the member and says the deletion was cancelled, with the change-password advice. */
	private function assertCancelEmail(): void {
		$mailer = tests_retrieve_phpmailer_instance();
		$sent   = $mailer->get_sent( count( $mailer->mock_sent ) - 1 );
		$this->assertNotFalse( $sent, 'No email after the cancel.' );
		$this->assertSame( get_userdata( $this->member )->user_email, $sent->to[0][0] );
		$this->assertStringContainsString( 'deletion was cancelled', $sent->subject );
		$this->assertStringContainsString( "If this wasn't you, change your password", $sent->body );
	}

	public function test_wp_admin_cancel_emails_the_member_too(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		reset_phpmailer_instance();
		$moderation = Plugin::container()->get( 'admin.member_moderation' );
		$cancel     = new \ReflectionMethod( $moderation, 'cancel_deletion' );
		$cancel->setAccessible( true );
		$this->assertTrue( $cancel->invoke( $moderation, $this->member ) );
		$this->assertCancelEmail();
	}

	public function test_paused_credentials_read_but_write_only_deletion_and_sign_out(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$server = rest_get_server();
		foreach ( array( array( 'POST', '/mvs/v1/users/' . $this->friend . '/follow' ), array( 'POST', '/wp/v2/users/me' ), array( 'POST', '/mvs/v1/me/profile' ) ) as $call ) {
			$response = $server->dispatch( new WP_REST_Request( $call[0], $call[1] ) );
			$this->assertSame( 'mvs_account_paused', $response->as_error() ? $response->as_error()->get_error_code() : '', implode( ' ', $call ) );
		}
		$this->assertSame( 200, $server->dispatch( new WP_REST_Request( 'GET', '/wp/v2/users/me' ) )->get_status(), 'Reads stay open.' );
		$this->assertSame( 200, $server->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/account/delete' ) )->get_status() );
		$this->assertSame( 200, $server->dispatch( new WP_REST_Request( 'POST', '/mvs/v1/account/delete/cancel' ) )->get_status() );
		$this->assertSame( 200, $server->dispatch( new WP_REST_Request( 'POST', '/wp/v2/users/me' ) )->get_status(), 'Writes come back after the cancel.' );
	}
}
