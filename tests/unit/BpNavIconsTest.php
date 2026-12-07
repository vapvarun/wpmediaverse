<?php
/**
 * MediaVerse's BuddyPress sub-tabs tell icon-drawing themes which icon to show.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Integrations\BuddyPress\ProfileTabIntegration;

class BpNavIconsTest extends WP_UnitTestCase {

	public function test_documents_gets_its_icon_and_other_tabs_are_kept(): void {
		$icons = ( new ProfileTabIntegration() )->nav_icons( array( 'hashtag' => 'hash' ) );

		$this->assertSame( 'file-text', $icons['documents'] );
		$this->assertSame( 'hash', $icons['hashtag'] );
	}

	public function test_the_common_all_slug_is_not_claimed_off_the_media_screen(): void {
		$icons = ( new ProfileTabIntegration() )->nav_icons( array() );

		$this->assertArrayNotHasKey( 'all', $icons );
	}
}
