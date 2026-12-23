<?php
/**
 * Outbound notification text (push, the mvs_notification_created mirror) is in the
 * recipient's language, not the language of the member who acted.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class NotificationRecipientLocaleTest extends WP_UnitTestCase {

	/** @var string[] Messages seen on mvs_notification_created. */
	private array $seen = array();

	public function set_up(): void {
		parent::set_up();
		// No language packs in the test site: mark every plugin string rendered while German is active.
		add_filter( 'gettext_wpmediaverse', array( $this, 'mark_german' ), 10, 1 );
		add_action( 'mvs_notification_created', array( $this, 'capture' ), 10, 6 );
	}

	public function tear_down(): void {
		remove_filter( 'gettext_wpmediaverse', array( $this, 'mark_german' ) );
		remove_action( 'mvs_notification_created', array( $this, 'capture' ), 10 );
		parent::tear_down();
	}

	public function mark_german( $text ) {
		return 'de_DE' === determine_locale() ? 'DE:' . $text : $text;
	}

	public function capture( $id, $user_id, $type, $actor_id, $media_id, $message ): void {
		$this->seen[] = (string) $message;
	}

	public function test_the_recipient_reads_it_in_their_language_and_the_actor_keeps_theirs(): void {
		$german  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$english = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $german, 'locale', 'de_DE' );
		wp_set_current_user( $english );

		Plugin::container()->get( 'notifications' )->on_follow( $english, $german );

		$this->assertCount( 1, $this->seen );
		$this->assertStringStartsWith( 'DE:', $this->seen[0] );
		// The request goes back to the actor's language afterwards.
		$this->assertNotSame( 'de_DE', determine_locale() );
	}

	public function test_an_english_recipient_gets_no_german(): void {
		$german  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$english = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		update_user_meta( $german, 'locale', 'de_DE' );
		wp_set_current_user( $german );

		Plugin::container()->get( 'notifications' )->on_follow( $german, $english );

		$this->assertCount( 1, $this->seen );
		$this->assertStringStartsNotWith( 'DE:', $this->seen[0] );
	}
}
