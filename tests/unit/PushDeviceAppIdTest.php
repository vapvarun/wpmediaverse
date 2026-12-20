<?php
/**
 * PF-07: one push row per app install, and a push says where it leads and which community sent it.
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
	}

	private function tokens(): array {
		return wp_list_pluck( $this->push->tokens_for( $this->member ), 'token' );
	}

	public function test_a_rotated_token_from_the_same_install_replaces_the_old_row(): void {
		$install = wp_generate_uuid4();

		$this->assertTrue( $this->push->register_token( $this->member, 'ios', 'ExponentPushToken[old]', $install ) );
		$this->assertTrue( $this->push->register_token( $this->member, 'ios', 'ExponentPushToken[new]', $install ) );

		$this->assertSame( array( 'ExponentPushToken[new]' ), $this->tokens() );
	}

	public function test_other_installs_and_rows_without_an_app_id_are_kept(): void {
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[legacy]' );
		$this->push->register_token( $this->member, 'android', 'ExponentPushToken[tablet]', wp_generate_uuid4() );
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[phone]', wp_generate_uuid4() );

		$this->assertEqualsCanonicalizing(
			array( 'ExponentPushToken[legacy]', 'ExponentPushToken[tablet]', 'ExponentPushToken[phone]' ),
			$this->tokens()
		);
	}

	public function test_a_value_that_is_not_a_uuid_is_ignored_not_stored(): void {
		global $wpdb;
		$this->push->register_token( $this->member, 'ios', 'ExponentPushToken[x]', "x' OR 1=1 --" );

		$this->assertNull(
			$wpdb->get_var( $wpdb->prepare( "SELECT app_id FROM {$wpdb->prefix}mvs_device_tokens WHERE token = %s", 'ExponentPushToken[x]' ) )
		);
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
}
