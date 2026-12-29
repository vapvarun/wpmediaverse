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

	public function test_email_cancel_link_shows_a_form_and_cancels_only_on_post(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$url = AccountDeletionService::cancel_url( $this->member );
		wp_set_current_user( 0 );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		add_filter( 'wp_die_handler', array( $this, 'die_handler' ) );

		// A link scanner (or the member) opens the link: a one-button form, nothing cancelled.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = $args;
		$_REQUEST                  = $args;
		$this->assertStringContainsString( 'method="post"', $this->die_message() );
		$this->assertGreaterThan( time(), AccountDeletionService::delete_after( $this->member ), 'A GET cancelled the deletion.' );

		// The button posts the key: cancelled.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET                      = array();
		$_POST                     = $args;
		$_REQUEST                  = $args;
		$this->die_message();
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );
		$this->assertCancelEmail();
		$_REQUEST                  = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	/** Run the cancel handler and return what wp_die() was given. */
	private function die_message(): string {
		try {
			$this->service()->handle_cancel_post();
		} catch ( \WPDieException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function die_handler(): callable {
		return static function ( $message = '' ) {
			throw new \WPDieException( is_string( $message ) ? $message : 'died' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test reads it back.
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

	public function test_paused_member_can_finish_onboarding_so_the_app_does_not_loop(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'POST', '/mvs/v1/me/onboarding/complete' ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( '1', (string) get_user_meta( $this->member, 'mvs_onboarded', true ) );
	}

	public function test_paused_member_can_revoke_the_app_password_to_sign_out(): void {
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$created = \WP_Application_Passwords::create_new_application_password( $this->member, array( 'name' => 'app' ) );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$response = rest_get_server()->dispatch( new WP_REST_Request( 'DELETE', '/wp/v2/users/me/application-passwords/' . $created[1]['uuid'] ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertEmpty( \WP_Application_Passwords::get_user_application_passwords( $this->member ) );
	}

	/** Every registered eraser, the way Tools > Erase Personal Data runs them, then core completes the request. */
	private function erase_in_tools( int $request_id ): array {
		$email    = get_userdata( $this->member )->user_email;
		$messages = array();
		foreach ( apply_filters( 'wp_privacy_personal_data_erasers', array() ) as $eraser ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
			for ( $page = 1; $page < 50; $page++ ) {
				$result   = call_user_func( $eraser['callback'], $email, $page );
				$messages = array_merge( $messages, (array) $result['messages'] );
				if ( $result['done'] ) {
					break;
				}
			}
		}
		_wp_privacy_completed_request( $request_id );
		return $messages;
	}

	public function test_erase_in_tools_during_the_wait_erases_nothing_and_the_job_still_deletes(): void {
		global $wpdb;
		$seeded = $this->seed( 3 );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$request_id = (int) get_option( 'mvs_erase_' . $this->member )['request'];

		$messages = $this->erase_in_tools( $request_id );

		$this->assertSame( 3, $this->count_rows( 'mvs_media_index', 'post_author', $this->member ), 'Media went before the wait ended.' );
		$this->assertSame( (string) $this->member, (string) $wpdb->get_var( $wpdb->prepare( "SELECT sender_id FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $seeded['sent'] ) ), 'Messages went before the wait ended.' );
		$this->assertCount( 1, array_filter( $messages, static fn( $m ) => false !== strpos( $m, 'asked to delete their own account' ) ), 'The owner is told the date once.' );
		$this->assertGreaterThan( time(), AccountDeletionService::delete_after( $this->member ) );

		// After the wait the job still deletes everything and the account: never unpauses.
		$this->run_job( $this->member );
		$this->assertFalse( get_userdata( $this->member ), 'The account was left behind.' );
		$this->assertSame( 0, $this->count_rows( 'mvs_media_index', 'post_author', $this->member ) );
	}

	public function test_email_link_needs_the_member_signed_in(): void {
		wp_set_current_user( $this->member );
		$this->service()->send_link( $this->member );
		$request_id = (int) get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-pending',
				'fields'      => 'ids',
			)
		)[0];
		add_filter( 'wp_die_handler', array( $this, 'die_handler' ) );
		foreach ( array( 0, $this->friend ) as $visitor ) {
			wp_set_current_user( $visitor );
			try {
				do_action( 'user_request_action_confirmed', $request_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
				$this->fail( 'No sign-in page.' );
			} catch ( \WPDieException $e ) {
				$this->assertStringContainsString( 'Sign in', $e->getMessage() );
			}
			$this->assertSame( 'request-pending', get_post_status( $request_id ) );
			$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );
		}
	}

	public function test_email_link_counts_only_for_the_current_address(): void {
		global $wpdb;
		wp_set_current_user( $this->member );
		$this->service()->send_link( $this->member );
		$pending = static fn() => get_posts(
			array(
				'post_type'   => 'user_request',
				'post_status' => 'request-pending',
				'fields'      => 'ids',
			)
		);
		$this->assertCount( 1, $pending() );

		// The member changes their address: the link sent to the old one is withdrawn.
		wp_update_user(
			array(
				'ID'         => $this->member,
				'user_email' => 'new-address@example.org',
			)
		);
		$this->assertCount( 0, $pending(), 'The old address\'s link still stands.' );

		// An address changed without the profile hook: the old link opens, but no wait starts.
		$this->service()->send_link( $this->member );
		$request_id = (int) $pending()[0];
		$wpdb->update( $wpdb->users, array( 'user_email' => 'third@example.org' ), array( 'ID' => $this->member ) );
		clean_user_cache( $this->member );
		do_action( 'user_request_action_confirmed', $request_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertSame( 0, AccountDeletionService::delete_after( $this->member ) );
	}

	public function test_the_batch_filter_reaches_every_table(): void {
		global $wpdb;
		$this->seed( 0 );
		$friend_media = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mvs_media_index WHERE post_author = %d", $this->friend ) );
		for ( $i = 2; $i < 7; $i++ ) {
			$wpdb->insert(
				$wpdb->prefix . 'mvs_favorites',
				array(
					'media_id'   => $friend_media + $i,
					'user_id'    => $this->member,
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}
		$this->assertSame( 5, $this->count_rows( 'mvs_favorites', 'user_id', $this->member ) );
		add_filter( 'mvs_account_delete_batch', static fn() => 2 );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		update_user_option( $this->member, AccountDeletionService::PAUSE_OPTION, time() - 1 );
		$this->run_through_scheduler( $this->member );
		$this->assertSame( 3, $this->count_rows( 'mvs_favorites', 'user_id', $this->member ), 'One page took more than the batch.' );
	}

	public function test_the_job_sweeps_only_the_members_own_emptied_threads(): void {
		global $wpdb;
		$seeded = $this->seed( 0 );
		// Somebody else's thread with nobody left: not the member's job to delete.
		$wpdb->insert(
			$wpdb->prefix . 'mvs_conversations',
			array(
				'type'       => 'direct',
				'created_by' => $this->friend,
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$stranger = (int) $wpdb->insert_id;
		// The friend already left the member's thread, so the member leaving empties it.
		$thread = (int) $wpdb->get_var( $wpdb->prepare( "SELECT conversation_id FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $seeded['sent'] ) );
		$wpdb->delete(
			$wpdb->prefix . 'mvs_conversation_participants',
			array(
				'conversation_id' => $thread,
				'user_id'         => $this->friend,
			)
		);

		wp_delete_user( $this->member );
		$this->run_job( $this->member );

		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_conversations WHERE id = %d", $stranger ) ), 'Another member\'s thread was swept.' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_conversations WHERE id = %d", $thread ) ), 'The thread the member emptied stayed.' );
	}

	/** An avatar attachment of this site, by $author, set as the member's custom avatar. */
	private function avatar( int $author ): int {
		$id = self::factory()->attachment->create(
			array(
				'post_author'    => $author,
				'post_mime_type' => 'image/jpeg',
				'file'           => 'avatar-' . $author . '.jpg',
			)
		);
		update_user_meta( $this->member, \WPMediaVerse\Services\ProfileService::AVATAR_META_KEY, $id );
		return $id;
	}

	public function test_wp_admin_delete_with_attribute_to_deletes_the_avatar(): void {
		$file  = $this->avatar( $this->member );
		$admin = (int) get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		)[0];
		wp_delete_user( $this->member, $admin );
		$this->assertNull( get_post( $file ), 'The member\'s avatar was handed to the admin.' );
	}

	public function test_avatar_meta_naming_someone_elses_attachment_deletes_no_file(): void {
		// Multisite: the network-wide meta holds an id of another site; here that id is someone else's file.
		$file = $this->avatar( $this->friend );
		Plugin::container()->get( 'profile' )->delete_avatar( $this->member );
		$this->assertNotNull( get_post( $file ), 'Another member\'s file was deleted.' );
		$this->assertSame( '', get_user_meta( $this->member, \WPMediaVerse\Services\ProfileService::AVATAR_META_KEY, true ) );
	}

	public function test_users_sitemap_leaves_out_a_paused_member(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$args = apply_filters( 'wp_sitemaps_users_query_args', array( 'fields' => 'ID' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook.
		$this->assertNotContains( $this->member, array_map( 'intval', ( new \WP_User_Query( $args ) )->get_results() ) );
	}
	/** The friend's thread with the member, after the member's own deletion has run. */
	private function delete_member_with_a_thread(): int {
		$seeded = $this->seed( 0 );
		global $wpdb;
		$thread = (int) $wpdb->get_var( $wpdb->prepare( "SELECT conversation_id FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $seeded['sent'] ) );
		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'status' => 'active' ), array( 'conversation_id' => $thread ) );
		$wpdb->update( $wpdb->prefix . 'mvs_conversations', array( 'last_message_id' => $seeded['sent'] ), array( 'id' => $thread ) );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$this->run_job( $this->member );
		$this->assertFalse( get_userdata( $this->member ) );
		return $thread;
	}

	public function test_after_the_deletion_the_friends_chat_is_with_a_deleted_account(): void {
		$thread    = $this->delete_member_with_a_thread();
		$messaging = Plugin::messaging_service();
		wp_set_current_user( $this->friend );

		$conv   = $messaging->get_conversation( $thread, $this->friend );
		$others = array_values( array_filter( $conv->participants, fn( $p ) => (int) $p['id'] !== $this->friend ) );
		$this->assertCount( 1, $others, 'The chat has nobody but the friend in it: every client names it after the friend.' );
		$this->assertSame( 'Deleted account', $others[0]['display_name'] );
		$this->assertSame( get_avatar_url( 0, array( 'size' => 96 ) ), $others[0]['avatar_url'] );

		$listed = wp_json_encode( $messaging->get_conversations( $this->friend ) );
		$this->assertStringContainsString( 'Deleted account', $listed, 'The inbox row names the friend.' );

		$messages = $messaging->get_messages( $thread, $this->friend );
		$this->assertSame( 'Deleted account', $messages[0]->sender_name ?? '', 'The kept message has no sender name.' );

		$sent = $messaging->send_message( $thread, $this->friend, array( 'content' => 'anyone there?' ) );
		$this->assertFalse( $sent['success'], 'A message went to an account that is gone.' );
	}

	public function test_paused_member_is_hidden_on_album_collection_follow_lists_and_member_pages(): void {
		$seeded     = $this->seed( 0 );
		$collection = self::factory()->post->create(
			array(
				'post_type'   => 'mvs_collection',
				'post_author' => $this->member,
			)
		);
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$privacy = Plugin::container()->get( 'privacy' );
		$follows = Plugin::container()->get( 'follows' );

		// The member still sees their own.
		$this->assertTrue( $privacy->can_view( $seeded['album'], $this->member, \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) );

		// Others, and visitors, do not.
		foreach ( array( $this->friend, 0 ) as $viewer ) {
			wp_set_current_user( $viewer );
			$this->assertFalse( $privacy->can_view( $seeded['album'], $viewer, \WPMediaVerse\Services\PrivacyService::SPACE_CPT ), 'Album shown to ' . $viewer );
			$this->assertFalse( $privacy->can_view( $collection, $viewer, \WPMediaVerse\Services\PrivacyService::SPACE_CPT ), 'Collection shown to ' . $viewer );
			$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/albums/' . $seeded['album'] ) )->get_status() );
			$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/collections/' . $collection ) )->get_status() );
			$this->assertNotContains( $this->member, $follows->get_followers( $this->friend )['users'] );
			$this->assertNotContains( $this->member, $follows->get_following( $this->friend )['users'] );
			$this->assertSame(
				array(
					'followers' => 0,
					'following' => 0,
				),
				$follows->get_counts( $this->friend )
			);

			$this->go_to( '/?author=' . $this->member );
			\WPMediaVerse\PostTypes\PublicListing::hide_paused_member_page();
			$this->assertTrue( is_404(), 'The author page of a paused member was served to ' . $viewer );
		}

		// Cancel: back everywhere.
		$this->service()->cancel( $this->member );
		wp_set_current_user( $this->friend );
		$this->assertContains( $this->member, Plugin::container()->get( 'follows' )->get_followers( $this->friend )['users'] );
		$this->assertTrue( ( new \WPMediaVerse\Services\PrivacyService() )->can_view( $seeded['album'], $this->friend, \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) );
	}

	public function test_a_member_waiting_on_deletion_through_another_plugin_is_hidden_from_others(): void {
		// Another plugin (BuddyNext, say) paused them with its own marker; the confirmed core request is what we see.
		$request = wp_create_user_request( get_userdata( $this->member )->user_email, 'remove_personal_data', array( 'other_plugin_delete_account' => true ) );
		wp_update_post(
			array(
				'ID'          => $request,
				'post_status' => 'request-confirmed',
			)
		);
		// Another member's request hides only them.
		$other  = self::factory()->user->create();
		$theirs = wp_create_user_request( get_userdata( $other )->user_email, 'remove_personal_data' );
		wp_update_post(
			array(
				'ID'          => $theirs,
				'post_status' => 'request-confirmed',
			)
		);

		foreach ( array( $this->friend, 0 ) as $viewer ) {
			wp_set_current_user( $viewer );
			$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/users/' . $this->member ) )->get_status(), 'Profile served to ' . $viewer );
			$this->go_to( '/?author=' . $this->member );
			\WPMediaVerse\PostTypes\PublicListing::hide_paused_member_page();
			$this->assertTrue( is_404(), 'Author page served to ' . $viewer );
		}
		wp_set_current_user( $this->friend );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/users/' . $this->friend ) )->get_status(), 'A member with no request is shown' );

		// The member themself still reads their own profile.
		wp_set_current_user( $this->member );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/users/' . $this->member ) )->get_status() );

		// The other plugin's Cancel deletes the request: shown again.
		wp_delete_post( $request, true );
		wp_set_current_user( $this->friend );
		$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/mvs/v1/users/' . $this->member ) )->get_status() );
	}

	public function test_the_deletion_recounts_the_likes_the_member_gave(): void {
		global $wpdb;
		$seeded = $this->seed( 0 );
		$wpdb->insert(
			$wpdb->prefix . 'mvs_reactions',
			array(
				'media_id'      => $seeded['friend_media'],
				'user_id'       => $this->friend,
				'reaction_type' => 'like',
				'created_at'    => current_time( 'mysql', true ),
			)
		);
		$wpdb->replace(
			$wpdb->prefix . 'mvs_media_stats',
			array(
				'media_id'  => $seeded['friend_media'],
				'reactions' => 2,
			)
		);
		$wpdb->update( $wpdb->prefix . 'mvs_media_index', array( 'reaction_count' => 2 ), array( 'media_id' => $seeded['friend_media'] ) );

		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$this->run_job( $this->member );

		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT reaction_count FROM {$wpdb->prefix}mvs_media_index WHERE media_id = %d", $seeded['friend_media'] ) ), 'The like count still counts the deleted member.' );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( "SELECT reactions FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", $seeded['friend_media'] ) ) );
	}

	public function test_wp_admin_delete_keeps_the_members_messages_from_a_deleted_account(): void {
		global $wpdb;
		$messaging = Plugin::messaging_service();
		$thread    = (int) $messaging->find_or_create_conversation( $this->friend, $this->member )['conversation_id'];
		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'status' => 'active' ), array( 'conversation_id' => $thread ) );
		$messaging->send_message( $thread, $this->friend, array( 'content' => 'from the friend' ) );
		$messaging->send_message( $thread, $this->member, array( 'content' => 'last word of the member' ) );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->member );
		$this->run_job( $this->member );

		$this->assertSame( 0, $this->count_rows( 'mvs_messages', 'sender_id', $this->member ) );
		$kept = $wpdb->get_row( $wpdb->prepare( "SELECT sender_id FROM {$wpdb->prefix}mvs_messages WHERE conversation_id = %d AND content = %s", $thread, 'last word of the member' ) );
		$this->assertNotNull( $kept, 'The message stays in the friend\'s conversation, whoever deletes the account.' );
		$this->assertSame( 0, (int) $kept->sender_id, 'It is from a deleted account.' );
		$this->assertSame( 'Deleted account', $messaging->get_messages( $thread, $this->friend )[1]->sender_name ?? '' );
	}
	public function test_paused_members_own_follow_lists_answer_not_found(): void {
		$this->seed( 0 );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		foreach ( array( 'followers', 'following' ) as $list ) {
			wp_set_current_user( $this->member );
			$this->assertSame( 200, rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/mvs/v1/users/{$this->member}/{$list}" ) )->get_status(), 'The member lost their own ' . $list );
			foreach ( array( $this->friend, 0 ) as $viewer ) {
				wp_set_current_user( $viewer );
				$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/mvs/v1/users/{$this->member}/{$list}" ) )->get_status(), $list . ' of a paused member answered ' . $viewer );
			}
		}
	}

	public function test_paused_members_author_feed_prints_nothing_of_them(): void {
		wp_update_user(
			array(
				'ID'           => $this->member,
				'display_name' => 'Zed Pausedname',
			)
		);
		self::factory()->post->create(
			array(
				'post_author' => $this->member,
				'post_title'  => 'Secret post title',
				'post_status' => 'publish',
			)
		);
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		wp_set_current_user( $this->friend );

		$this->go_to( '/?feed=rss2&author=' . $this->member );
		$this->assertTrue( is_feed() );
		\WPMediaVerse\PostTypes\PublicListing::hide_paused_member_page();
		$this->assertTrue( is_404() );
		$this->assertFalse( is_feed(), 'The feed still runs.' );

		// The feed body is the loop: what it would print for each item.
		ob_start();
		while ( have_posts() ) {
			the_post();
			the_title_rss();
			the_author();
		}
		$body = (string) ob_get_clean();
		$this->assertSame( 0, $GLOBALS['wp_query']->post_count );
		$this->assertStringNotContainsString( 'Secret post title', $body );
		$this->assertStringNotContainsString( 'Zed Pausedname', $body );
	}
	public function test_an_author_list_with_a_paused_member_leaves_their_posts_out(): void {
		$own   = self::factory()->post->create(
			array(
				'post_author' => $this->member,
				'post_title'  => 'Paused member post',
			)
		);
		$other = self::factory()->post->create(
			array(
				'post_author' => $this->friend,
				'post_title'  => 'Friend post',
			)
		);
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		wp_set_current_user( $this->friend );

		foreach ( array( '/?author=' . $this->friend . ',' . $this->member, '/?feed=rss2&author=' . $this->friend . ',' . $this->member ) as $url ) {
			$this->go_to( $url );
			$ids = wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' );
			$this->assertNotContains( $own, $ids, $url . ' listed the paused member' );
			$this->assertContains( $other, $ids, $url . ' lost the other author' );
		}

		$query = new \WP_Query(
			array(
				'author__in' => array( $this->friend, $this->member ),
				'feed'       => 'rss2',
			)
		);
		$this->assertNotContains( $own, wp_list_pluck( $query->posts, 'ID' ), 'author__in listed the paused member' );

		$this->go_to( '/?author=' . $this->friend );
		$this->assertSame( array( $other ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'A single other author changed' );

		wp_set_current_user( $this->member );
		$this->go_to( '/?author=' . $this->friend . ',' . $this->member );
		$this->assertContains( $own, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'The member lost their own posts' );
	}

	public function test_rest_post_lists_by_author_leave_a_paused_member_out(): void {
		$own   = self::factory()->post->create( array( 'post_author' => $this->member ) );
		$other = self::factory()->post->create( array( 'post_author' => $this->friend ) );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$listed = function ( string $author ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
			$request->set_param( 'author', $author );
			return wp_list_pluck( rest_get_server()->dispatch( $request )->get_data(), 'id' );
		};

		foreach ( array( $this->friend, 0 ) as $viewer ) {
			wp_set_current_user( $viewer );
			$this->assertSame( array(), $listed( (string) $this->member ), "/wp/v2/posts?author=<paused> listed them to {$viewer}" );
			$this->assertSame( array( $other ), $listed( $this->friend . ',' . $this->member ), "author=<friend>,<paused> as {$viewer}" );
		}

		wp_set_current_user( $this->member );
		$this->assertSame( array( $own ), $listed( (string) $this->member ), 'The member lost their own posts' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( $own ), $listed( (string) $this->member ), 'A viewer who may list users lost them' );
	}

	public function test_rest_post_lists_with_author_exclude_or_no_author_leave_a_paused_member_out(): void {
		$third  = self::factory()->user->create();
		$own    = self::factory()->post->create( array( 'post_author' => $this->member ) );
		$other  = self::factory()->post->create( array( 'post_author' => $this->friend ) );
		$thirds = self::factory()->post->create( array( 'post_author' => $third ) );
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$listed = function ( array $params ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $value );
			}
			$ids = wp_list_pluck( rest_get_server()->dispatch( $request )->get_data(), 'id' );
			sort( $ids );
			return $ids;
		};
		wp_set_current_user( $this->friend );
		$this->assertSame(
			array( $other ),
			$listed(
				array(
					'author'         => "{$this->friend},{$this->member},{$third}",
					'author_exclude' => (string) $third,
				)
			),
			'author + author_exclude'
		);
		$this->assertSame( array( $thirds ), $listed( array( 'author_exclude' => (string) $this->friend ) ), 'author_exclude alone' );
		$this->assertNotContains( $own, $listed( array() ), 'no author param' );
		$this->assertContains( $other, $listed( array() ), 'no author param lost the others' );
		wp_set_current_user( $this->member );
		$this->assertContains( $own, $listed( array() ), 'The member lost their own posts' );
	}

	public function test_buddypress_member_lists_leave_a_paused_member_out(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$query = static function ( $exclude ) {
			$bp_query = (object) array( 'query_vars' => array( 'exclude' => $exclude ) );
			do_action( 'bp_pre_user_query_construct', $bp_query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- BuddyPress hook.
			return wp_parse_id_list( $bp_query->query_vars['exclude'] );
		};
		wp_set_current_user( $this->friend );
		$this->assertSame( array( 5, 6, $this->member ), $query( '5,6' ), 'An existing exclude is kept, the paused member added' );
		wp_set_current_user( 0 );
		$this->assertSame( array( $this->member ), $query( false ) );
		wp_set_current_user( $this->member );
		$this->assertSame( array(), $query( false ), 'The member sees themselves' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array(), $query( false ), 'A viewer who may list users sees them' );
	}

	public function test_buddypress_user_ids_lists_leave_a_paused_member_out(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		wp_set_current_user( $this->friend );
		$bp_query = (object) array(
			'query_vars' => array(
				'exclude'  => false,
				'user_ids' => "{$this->friend},{$this->member}",
			),
		);
		do_action( 'bp_pre_user_query_construct', $bp_query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- BuddyPress hook.
		$this->assertSame( array( $this->friend ), $bp_query->query_vars['user_ids'] );
		$bp_query->query_vars['user_ids'] = array( $this->member );
		do_action( 'bp_pre_user_query_construct', $bp_query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- BuddyPress hook.
		$this->assertSame( array( 0 ), $bp_query->query_vars['user_ids'], 'Nobody left: no one, never everyone' );
	}

	public function test_buddypress_single_member_and_sub_routes_answer_not_found(): void {
		wp_set_current_user( $this->member );
		$this->service()->request( $this->member, 'pw-12345' );
		$guard = function ( string $route, array $url_params, array $query = array() ) {
			$request = new WP_REST_Request( 'GET', $route );
			$request->set_url_params( $url_params );
			$request->set_query_params( $query );
			$result = \WPMediaVerse\PostTypes\PublicListing::hide_paused_rest_user( null, array(), $request );
			return is_wp_error( $result ) ? $result->get_error_data()['status'] : 200;
		};
		wp_set_current_user( $this->friend );
		$this->assertSame( 404, $guard( "/buddypress/v1/members/{$this->member}", array( 'id' => $this->member ) ) );
		$this->assertSame( 404, $guard( "/buddypress/v1/members/{$this->member}/avatar", array( 'user_id' => $this->member ) ) );
		$this->assertSame( 404, $guard( "/buddypress/v1/members/{$this->friend}/cover", array( 'user_id' => $this->friend ), array( 'user_id' => $this->member ) ), 'A query user_id beats the path' );
		$this->assertSame( 200, $guard( "/buddypress/v1/members/{$this->friend}", array( 'id' => $this->friend ) ) );
		$this->assertSame( 404, $guard( "/buddypress/v1/xprofile/1/data/{$this->member}", array( 'field_id' => 1 ) ), 'xprofile data, path id' );
		$this->assertSame( 404, $guard( "/buddypress/v1/xprofile/1/data/{$this->friend}", array( 'field_id' => 1 ), array( 'user_id' => $this->member ) ), 'xprofile data, query user_id' );
		$this->assertSame( 404, $guard( '/buddypress/v1/xprofile/fields', array(), array( 'user_id' => $this->member ) ), 'xprofile fields?user_id=' );
		$this->assertSame( 404, $guard( '/buddypress/v1/xprofile/groups', array(), array( 'user_id' => $this->member ) ), 'xprofile groups?user_id=' );
		$this->assertSame( 404, $guard( "/buddypress/v1/members/{$this->member}/some-future-route", array() ), 'any members sub-route' );
		$this->assertSame(
			200,
			$guard(
				"/buddypress/v1/xprofile/1/data/{$this->friend}",
				array(
					'field_id' => 1,
					'user_id'  => $this->friend,
				)
			)
		);
		$this->assertSame( 200, $guard( '/buddypress/v1/xprofile/fields', array() ) );
		wp_set_current_user( $this->member );
		$this->assertSame( 200, $guard( "/buddypress/v1/members/{$this->member}/avatar", array( 'user_id' => $this->member ) ), 'The member sees themselves' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( 200, $guard( "/buddypress/v1/members/{$this->member}", array( 'id' => $this->member ) ) );
	}
}
