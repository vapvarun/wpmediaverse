<?php
/**
 * "Who can see this post" holds for an update with no media: the audience the member picked
 * is saved on the activity, which ActivityPrivacyFilter enforces. Before 2.8.2 a text-only
 * post returned before any save, so it was public whatever the member chose.
 *
 * BuddyPress is not loaded in this suite; its meta call is caught in the integration's
 * namespace, so nothing global changes.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Integrations\BuddyPress;

function bp_activity_update_meta( $activity_id, $key, $value ) {
	\WPMediaVerse\Tests\Unit\TextPostPrivacyTest::$meta[ $activity_id ][ $key ] = $value;
	return true;
}

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Integrations\BuddyPress\ActivityFormIntegration;
use WPMediaVerse\Integrations\BuddyPress\ActivitySyncIntegration;

class TextPostPrivacyTest extends \WP_UnitTestCase {

	/** @var array<int, array<string, string>> */
	public static array $meta = array();

	public function set_up(): void {
		parent::set_up();
		self::$meta = array();
		update_option( 'mvs_allow_user_privacy', true );
		unset( $_POST['mvs_activity_media_ids'] );
	}

	public function tear_down(): void {
		unset( $_POST['mvs_activity_privacy'] );
		parent::tear_down();
	}

	public function test_a_text_post_keeps_the_audience_the_member_picked(): void {
		$_POST['mvs_activity_privacy'] = 'members';
		( new ActivityFormIntegration() )->attach_media_to_activity( 'Hello', 1, 77 );

		$this->assertSame( 'members', self::$meta[77]['_mvs_activity_privacy'] ?? null, 'The pick was not saved.' );
		$this->assertSame( (string) ActivitySyncIntegration::privacy_to_level( 'members' ), self::$meta[77]['_mvs_activity_privacy_level'] ?? null );
	}

	public function test_the_audience_shows_before_any_file_is_attached(): void {
		wp_set_current_user( self::factory()->user->create() );
		ob_start();
		( new ActivityFormIntegration() )->activity_post_media_button();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<select id="mvs-activity-privacy"[^>]*>/', $html );
		preg_match( '/<select id="mvs-activity-privacy"[^>]*>/', $html, $m );
		$this->assertStringNotContainsString( 'display:none', $m[0], 'The audience is hidden until a file is attached.' );
	}

	public function test_public_a_group_post_and_a_closed_choice_save_nothing(): void {
		$_POST['mvs_activity_privacy'] = 'public';
		( new ActivityFormIntegration() )->attach_media_to_activity( 'Hello', 1, 78 );

		$_POST['mvs_activity_privacy'] = 'members';
		( new ActivityFormIntegration() )->attach_media_to_activity( 'Hello', 1, 79, 'group' );

		update_option( 'mvs_allow_user_privacy', false );
		wp_set_current_user( self::factory()->user->create() );
		( new ActivityFormIntegration() )->attach_media_to_activity( 'Hello', 1, 80 );

		$this->assertSame( array(), self::$meta );
	}
}
