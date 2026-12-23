<?php
/**
 * PF-07 and decision 8: each device row names its app, only the MediaVerse app is pushed by MediaVerse, and a push
 * says where it leads and which community sent it.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Social\PushService;

class PushDeviceAppIdTest extends WP_UnitTestCase {

	private PushService $push;
	private int $member;

	public function set_up(): void {
		parent::set_up();
		$this->push   = new PushService();
		$this->member = self::factory()->user->create();
		add_filter( 'mvs_app_enabled', '__return_true', 99 );
		add_action( 'mvs_push_send', '__return_null' ); // Something delivers.
	}

	public function test_the_app_reaches_nobody_while_it_is_off_or_nothing_delivers(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$sent = 0;
		$grab = static function () use ( &$sent ) {
			++$sent;
		};
		add_action( 'mvs_push_send', $grab );
		$this->push->dispatch( 1, $this->member, 'reaction', 1, 5, 'Liked', 'https://example.test/m/5' );
		$this->assertSame( 1, $sent );
		$this->assertTrue( $this->push->member_has_app( $this->member ) );

		add_filter( 'mvs_app_enabled', '__return_false', 100 );
		$this->push->dispatch( 2, $this->member, 'reaction', 1, 5, 'Liked', 'https://example.test/m/5' );
		$this->assertSame( 1, $sent, 'App off: nothing is pushed.' );
		$this->assertFalse( $this->push->member_has_app( $this->member ), 'App off: the host pushes instead.' );

		remove_filter( 'mvs_app_enabled', '__return_false', 100 );
		remove_all_actions( 'mvs_push_send' );
		$this->assertFalse( $this->push->member_has_app( $this->member ), 'Pro gone, old device rows left: the host pushes instead.' );
	}

	private function tokens(): array {
		return wp_list_pluck( $this->push->tokens_for( $this->member ), 'token' );
	}

	public function test_a_second_phone_with_the_same_app_keeps_the_first(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[phone]', PushService::APP_ID );
		$this->push->register_token( $this->member, 'android', 'ExponentPushToken[tablet]', PushService::APP_ID );

		$this->assertEqualsCanonicalizing( array( 'ExponentPushToken[phone]', 'ExponentPushToken[tablet]' ), $this->tokens() );
	}

	public function test_only_the_mediaverse_app_is_pushed_and_old_rows_still_are(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[legacy]' );
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[host]', 'buddynext' );

		$this->assertEqualsCanonicalizing( array( 'ExponentPushToken[legacy]', 'ExponentPushToken[ours]' ), $this->tokens() );
	}

	public function test_a_member_with_only_another_apps_device_has_no_mediaverse_app(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[host-only]', 'buddynext' );
		$this->assertFalse( $this->push->member_has_app( $this->member ) );

		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$this->assertTrue( $this->push->member_has_app( $this->member ) );
	}

	public function test_the_contract_tells_the_host_whether_mediaverse_pushes_it_itself(): void {
		$without = \WPMediaVerse\Social\CommunityNotificationContract::payload( 1, $this->member, 'media_reaction', 1, 5, 'Liked', 'https://example.test/m/5' );
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$with = \WPMediaVerse\Social\CommunityNotificationContract::payload( 2, $this->member, 'media_reaction', 1, 5, 'Liked', 'https://example.test/m/5' );

		if ( array() === $without ) {
			$this->markTestSkipped( 'media_reaction is not a declared contract type on this setup.' );
		}
		$this->assertFalse( $without['product_app'] );
		$this->assertTrue( $with['product_app'] );
	}

	public function test_an_app_id_that_is_not_a_slug_is_cleaned_not_stored_raw(): void {
		global $wpdb;
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[x]', "x' OR 1=1 --" );

		$stored = $wpdb->get_var( $wpdb->prepare( "SELECT app_id FROM {$wpdb->prefix}mvs_device_tokens WHERE token = %s", 'ExponentPushToken[x]' ) );
		$this->assertSame( 'xor11--', $stored );
	}

	public function test_a_message_push_carries_the_conversation_the_url_and_the_site(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[dm]' );
		$sent = null;
		$grab = static function ( $user_id, $tokens, $payload ) use ( &$sent ) {
			$sent = $payload;
		};
		add_action( 'mvs_push_send', $grab, 10, 3 );

		$this->push->dispatch( 7, $this->member, 'new_message', 1, 0, 'Hi', 'https://example.test/messages/', 42 );
		remove_action( 'mvs_push_send', $grab, 10 );

		$this->assertSame( 42, $sent['conversation_id'] );
		$this->assertSame( 'https://example.test/messages/', $sent['url'] );
		$this->assertSame( home_url(), $sent['site'] );
	}

	public function test_a_media_push_has_no_conversation_id(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[media]' );
		$sent = null;
		$grab = static function ( $user_id, $tokens, $payload ) use ( &$sent ) {
			$sent = $payload;
		};
		add_action( 'mvs_push_send', $grab, 10, 3 );

		$this->push->dispatch( 8, $this->member, 'reaction', 1, 5, 'Liked', 'https://example.test/m/5', 0 );
		remove_action( 'mvs_push_send', $grab, 10 );

		$this->assertArrayNotHasKey( 'conversation_id', $sent );
		$this->assertSame( 5, $sent['media_id'] );
	}

	public function test_a_host_owned_type_still_pushes_to_the_mediaverse_app_with_no_bell_row(): void {
		global $wpdb;
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$actor = self::factory()->user->create();
		$owned = static fn() => array( 'new_message' );
		$sent  = null;
		$grab  = static function ( $user_id, $tokens, $payload ) use ( &$sent ) {
			$sent = $payload;
		};
		add_filter( 'mvs_host_owned_notification_types', $owned );
		add_action( 'mvs_push_send', $grab, 10, 3 );

		$created = \WPMediaVerse\Core\Plugin::container()->get( 'notifications' )->create( $this->member, 'new_message', $actor, 0, 77 );

		remove_filter( 'mvs_host_owned_notification_types', $owned );
		remove_action( 'mvs_push_send', $grab, 10 );
		$this->assertFalse( $created );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications WHERE user_id = %d", $this->member ) ) );
		$this->assertSame( 77, $sent['conversation_id'] );
	}

	public function test_a_blocked_or_muted_send_never_pushes_even_for_a_host_owned_type(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$owned = static fn() => array( 'new_message' );
		$sent  = false;
		$grab  = static function () use ( &$sent ) {
			$sent = true;
		};
		add_filter( 'mvs_host_owned_notification_types', $owned );
		add_filter( 'mvs_should_send_notification', '__return_false' );
		add_action( 'mvs_push_send', $grab );

		\WPMediaVerse\Core\Plugin::container()->get( 'notifications' )->create( $this->member, 'new_message', self::factory()->user->create(), 0, 77 );

		remove_filter( 'mvs_host_owned_notification_types', $owned );
		remove_filter( 'mvs_should_send_notification', '__return_false' );
		remove_action( 'mvs_push_send', $grab );
		$this->assertFalse( $sent );
	}

	public function test_the_host_filter_answers_whether_the_mediaverse_app_reaches_the_member(): void {
		$this->assertFalse( apply_filters( 'mediaverse_app_reaches_user', false, $this->member ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the host's hook.
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$this->assertTrue( apply_filters( 'mediaverse_app_reaches_user', false, $this->member ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the host's hook.
	}

	public function test_a_dm_on_a_buddynext_site_still_pushes_to_the_mediaverse_app_with_no_bell_row(): void {
		global $wpdb;
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[ours]', PushService::APP_ID );
		$sender   = self::factory()->user->create();
		$owned    = static fn() => array( 'new_message' );
		$sent     = null;
		$grab     = static function ( $user_id, $tokens, $payload ) use ( &$sent ) {
			$sent = $payload;
		};
		$listener = new \WPMediaVerse\Messaging\NotificationListener( new \WPMediaVerse\Messaging\MessagingService() );
		add_filter( 'mvs_buddynext_active', '__return_true' );
		add_filter( 'mvs_host_owned_notification_types', $owned );
		add_action( 'mvs_push_send', $grab, 10, 3 );

		$listener->on_message_sent( 901, 88, $sender, array( $this->member ) );

		remove_filter( 'mvs_buddynext_active', '__return_true' );
		remove_filter( 'mvs_host_owned_notification_types', $owned );
		remove_action( 'mvs_push_send', $grab, 10 );
		$this->assertNotNull( $sent, 'BuddyNext active must not stop the push to the MediaVerse app' );
		$this->assertSame( 88, $sent['conversation_id'] );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications WHERE user_id = %d", $this->member ) ) );
	}
}
