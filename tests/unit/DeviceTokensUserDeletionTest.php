<?php
/**
 * A deleted member's push devices go with them: no push may reach a phone of an account that is gone.
 *
 * @package WPMediaVerse
 */

use WPMediaVerse\Social\PushService;

class DeviceTokensUserDeletionTest extends WP_UnitTestCase {

	private function count_for( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_device_tokens WHERE user_id = %d", $user_id ) );
	}

	public function test_deleting_a_member_removes_their_devices_and_only_theirs(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$push  = new PushService();
		$gone  = self::factory()->user->create();
		$stays = self::factory()->user->create();
		$push->register_token( $gone, 'ios', 'ExponentPushToken[gone-a]', PushService::APP_ID );
		$push->register_token( $gone, 'android', 'ExponentPushToken[gone-b]', 'buddynext' );
		$push->register_token( $stays, 'ios', 'ExponentPushToken[stays]', PushService::APP_ID );

		wp_delete_user( $gone );

		$this->assertSame( 0, $this->count_for( $gone ) );
		$this->assertSame( 1, $this->count_for( $stays ) );
	}
}
