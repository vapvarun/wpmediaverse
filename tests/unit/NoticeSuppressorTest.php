<?php
/**
 * Other plugins' admin notices stay off MediaVerse's own pages on a Free-only site; the filter turns that off.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\NoticeSuppressor;

/**
 * Free's NoticeSuppressor.
 */
class NoticeSuppressorTest extends WP_UnitTestCase {

	public function tear_down(): void {
		unset( $_GET['page'] );
		set_current_screen( 'front' );
		remove_all_actions( 'admin_notices' );
		remove_all_filters( 'mvs_suppress_foreign_admin_notices' );
		parent::tear_down();
	}

	public function test_foreign_notice_is_removed_on_a_mediaverse_page_and_ours_stays(): void {
		$_GET['page'] = 'mvs-settings';
		add_action( 'admin_notices', 'mvs_test_foreign_notice' );
		$ours = array( new NoticeSuppressor(), 'init' );
		add_action( 'admin_notices', $ours );

		( new NoticeSuppressor() )->maybe_suppress();

		$this->assertFalse( has_action( 'admin_notices', 'mvs_test_foreign_notice' ) );
		$this->assertSame( 10, has_action( 'admin_notices', $ours ) );
	}

	public function test_other_admin_pages_are_left_alone(): void {
		$_GET['page'] = 'some-other-plugin';
		add_action( 'admin_notices', 'mvs_test_foreign_notice' );

		( new NoticeSuppressor() )->maybe_suppress();

		$this->assertSame( 10, has_action( 'admin_notices', 'mvs_test_foreign_notice' ) );
	}

	public function test_the_filter_keeps_every_notice(): void {
		$_GET['page'] = 'mvs-settings';
		add_action( 'admin_notices', 'mvs_test_foreign_notice' );
		add_filter( 'mvs_suppress_foreign_admin_notices', '__return_false' );

		( new NoticeSuppressor() )->maybe_suppress();

		$this->assertSame( 10, has_action( 'admin_notices', 'mvs_test_foreign_notice' ) );
	}

	public function test_album_and_collection_screens_count_as_ours(): void {
		set_current_screen( 'mvs_album' );
		add_action( 'admin_notices', 'mvs_test_foreign_notice' );

		( new NoticeSuppressor() )->maybe_suppress();

		$this->assertFalse( has_action( 'admin_notices', 'mvs_test_foreign_notice' ), 'The CSS rule that used to hide foreign notices on album screens is gone; the server must do it.' );
	}
}
