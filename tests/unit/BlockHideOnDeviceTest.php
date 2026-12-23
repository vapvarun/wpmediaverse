<?php
/**
 * Hide on Desktop / Tablet / Mobile hides the block at its own screen range (card 10630207138).
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Blocks\MVS_CSS;

class BlockHideOnDeviceTest extends WP_UnitTestCase {

	/** Each toggle writes one rule, for this block only, at the same ranges as the responsive spacing. */
	public function test_each_toggle_hides_the_block_at_its_range(): void {
		$ranges = array(
			'hideOnDesktop' => '@media (min-width: 1025px)',
			'hideOnTablet'  => '@media (min-width: 768px) and (max-width: 1024px)',
			'hideOnMobile'  => '@media (max-width: 767px)',
		);
		foreach ( $ranges as $flag => $media ) {
			$css = MVS_CSS::generate( 'h1', array( $flag => true ) );
			$this->assertStringContainsString( $media . " {\n  .mvs-block-h1 {\n    display: none !important;", $css, $flag );
			$this->assertSame( 1, substr_count( $css, 'display: none' ), "$flag writes only its own range" );
		}
	}

	/** An untouched block, or one with every toggle off, is never hidden. */
	public function test_an_untouched_block_is_never_hidden(): void {
		$this->assertStringNotContainsString( 'display: none', MVS_CSS::generate( 'h2', array() ) );
		$this->assertStringNotContainsString(
			'display: none',
			MVS_CSS::generate(
				'h2',
				array(
					'hideOnDesktop' => false,
					'hideOnTablet'  => false,
					'hideOnMobile'  => false,
				)
			)
		);
	}
}
