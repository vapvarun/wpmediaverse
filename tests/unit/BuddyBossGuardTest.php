<?php
/**
 * BuddyBoss Platform is not supported, and the BuddyPress integration stays off there.
 *
 * On a BuddyBoss site with its Media component off, our profile tab (slug "media") made BuddyBoss's member template
 * loader pick its own Media template, which calls a function that exists only while that component is on: a fatal
 * error on every profile Media, Albums and Documents page.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Integrations\BuddyPress\BuddyPressManager;

class BuddyBossGuardTest extends WP_UnitTestCase {

	public function tear_down(): void {
		remove_all_filters( 'mvs_buddyboss_active' );
		parent::tear_down();
	}

	public function test_a_site_without_buddyboss_is_not_treated_as_buddyboss(): void {
		$this->assertFalse( BuddyPressManager::is_buddyboss() );
	}

	public function test_buddyboss_is_detected_and_a_developer_can_override_it(): void {
		add_filter( 'mvs_buddyboss_active', '__return_true' );
		$this->assertTrue( BuddyPressManager::is_buddyboss() );

		remove_all_filters( 'mvs_buddyboss_active' );
		add_filter( 'mvs_buddyboss_active', '__return_false' );
		$this->assertFalse( BuddyPressManager::is_buddyboss() );
	}

	/**
	 * The detection is the BuddyBoss version constant (every current release defines it), not only the older
	 * plugin-basename function that BuddyBoss 3.8 no longer has.
	 */
	public function test_the_detection_reads_the_version_constant(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Integrations/BuddyPress/BuddyPressManager.php' );

		$this->assertStringContainsString( "defined( 'BP_PLATFORM_VERSION' )", $src );
	}

	/**
	 * One check, in the one place that boots the integration: init() must stop on BuddyBoss before it starts any
	 * integration or registers any tab.
	 */
	public function test_the_manager_stops_on_buddyboss_before_it_starts_anything(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/Integrations/BuddyPress/BuddyPressManager.php' );
		$init = substr( $src, strpos( $src, 'public function init()' ) );
		$gate = strpos( $init, 'self::is_buddyboss()' );
		$first_start = strpos( $init, 'new ActivitySyncIntegration' );

		$this->assertNotFalse( $gate, 'init() has no BuddyBoss gate.' );
		$this->assertNotFalse( $first_start );
		$this->assertLessThan( $first_start, $gate, 'The BuddyBoss gate must come before any integration starts.' );
	}
}
