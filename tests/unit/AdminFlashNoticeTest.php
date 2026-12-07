<?php
/**
 * A result an admin action reports after its redirect belongs to the admin who ran it.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\Notices;

/**
 * Admin\Notices flash messages.
 */
class AdminFlashNoticeTest extends WP_UnitTestCase {

	public function test_another_admin_neither_sees_nor_uses_up_the_result(): void {
		$runner = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$other  = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $runner );
		Notices::flash(
			'mvs_optimize_notice',
			array(
				'type'    => 'success',
				'message' => 'Optimized media #7.',
			)
		);

		wp_set_current_user( $other );
		ob_start();
		Notices::print_flash( 'mvs_optimize_notice' );
		$this->assertSame( '', (string) ob_get_clean() );

		wp_set_current_user( $runner );
		ob_start();
		Notices::print_flash( 'mvs_optimize_notice' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Optimized media #7.', $html );
		$this->assertStringContainsString( 'notice-success', $html );

		$this->assertNull( Notices::take( 'mvs_optimize_notice' ), 'A message prints once.' );
	}
}
