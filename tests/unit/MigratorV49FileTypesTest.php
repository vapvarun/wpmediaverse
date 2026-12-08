<?php
/**
 * Migration v49: an upgraded site on the 2.7.x default upload list gets HEIC and M4A; a custom list stays.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Migrator;
use WPMediaVerse\Core\SettingsHelper;

class MigratorV49FileTypesTest extends WP_UnitTestCase {

	/**
	 * Runs the migrator from v48 with the given stored list and returns the list it leaves.
	 *
	 * @param string $stored Stored mvs_allowed_file_types.
	 */
	private function upgrade_from_48( string $stored ): string {
		update_option( 'mvs_allowed_file_types', $stored );
		update_option( Migrator::VERSION_OPTION, 48 );
		( new Migrator() )->run();
		$this->assertSame( Migrator::CURRENT_VERSION, (int) get_option( Migrator::VERSION_OPTION ) );
		return (string) get_option( 'mvs_allowed_file_types' );
	}

	public function test_old_default_list_gains_heic_and_m4a(): void {
		$this->assertSame( SettingsHelper::DEFAULT_ALLOWED_FILE_TYPES, $this->upgrade_from_48( Migrator::PRE_280_FILE_TYPES ) );
	}

	public function test_customised_list_is_left_alone(): void {
		$custom = 'image/jpeg,image/png,video/mp4';
		$this->assertSame( $custom, $this->upgrade_from_48( $custom ) );
	}
}
