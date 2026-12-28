<?php
/**
 * A message opens a media item for a moderator only when it carries that media item, never a WordPress
 * attachment that happens to have the same number.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * MessagingService::messages_carry_media() compares media ids with media ids only.
 */
class MessageCarriesMediaTest extends WP_UnitTestCase {

	/**
	 * A message whose legacy chat file is attachment N does not carry media item N; one that shares media N does.
	 */
	public function test_attachment_id_never_counts_as_a_media_id(): void {
		global $wpdb;

		$a = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$b = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$service = Plugin::container()->get( 'messaging' );
		$convo   = (int) $service->find_or_create_conversation( $a, $b )['conversation_id'];
		$file    = (int) $service->send_message( $convo, $a, array( 'content' => 'a chat file' ) )['message_id'];
		$shared  = (int) $service->send_message( $convo, $a, array( 'content' => 'a shared photo' ) )['message_id'];

		$number = 987654;
		$wpdb->update( $wpdb->prefix . 'mvs_messages', array( 'attachment_id' => $number ), array( 'id' => $file ) );

		$this->assertFalse( $service->messages_carry_media( array( $file ), $number ), 'Attachment N opened media item N.' );

		$wpdb->update( $wpdb->prefix . 'mvs_messages', array( 'media_id' => $number ), array( 'id' => $shared ) );
		$this->assertTrue( $service->messages_carry_media( array( $file, $shared ), $number ) );
		$this->assertFalse( $service->messages_carry_media( array( $file, $shared ), $number + 1 ) );
		$this->assertFalse( $service->messages_carry_media( array(), $number ) );
	}
}
