<?php
/**
 * A group album opens inside its own group.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Integrations\BuddyPress;

// The unit suite runs without BuddyPress: the integration's unqualified call resolves to this namespace first.
if ( ! function_exists( __NAMESPACE__ . '\\groups_get_current_group' ) ) {
	function groups_get_current_group() {
		return $GLOBALS['mvs_test_current_group'] ?? null;
	}
}

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Integrations\BuddyPress\GroupTabIntegration;

/**
 * GroupTabIntegration::album_belongs_to_context() reads the album's group where the group list stores it.
 */
class GroupAlbumContextTest extends WP_UnitTestCase {

	public function tear_down(): void {
		unset( $GLOBALS['mvs_test_current_group'] );
		parent::tear_down();
	}

	private function belongs( \WP_Post $album ): bool {
		$method = new \ReflectionMethod( GroupTabIntegration::class, 'album_belongs_to_context' );
		$method->setAccessible( true );
		return (bool) $method->invoke( new GroupTabIntegration(), $album );
	}

	public function test_an_album_of_this_group_belongs_and_another_groups_does_not(): void {
		$album = get_post( self::factory()->post->create( array( 'post_type' => 'mvs_album' ) ) );
		update_post_meta( $album->ID, '_mvs_group_id', 7 );

		$GLOBALS['mvs_test_current_group'] = (object) array( 'id' => 7 );
		$this->assertTrue( $this->belongs( $album ), 'A group album said "Album not found" inside its own group.' );

		$GLOBALS['mvs_test_current_group'] = (object) array( 'id' => 8 );
		$this->assertFalse( $this->belongs( $album ) );
	}
}
