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

	private function css(): string {
		MVS_CSS::output();
		return implode( "\n", (array) wp_styles()->get_data( 'mvs-block-styles', 'after' ) );
	}

	/** A block that returns early (signed out: "Log in to upload") still carries its class and hide rule. */
	public function test_early_output_still_hides(): void {
		wp_set_current_user( 0 );
		$html = render_block(
			array(
				'blockName'    => 'mvs/media-upload',
				'attrs'        => array(
					'uniqueId'     => 'early1',
					'hideOnMobile' => true,
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
		$tags = new \WP_HTML_Tag_Processor( $html );
		$this->assertTrue( $tags->next_tag(), 'the sign-in prompt renders' );
		$this->assertTrue( $tags->has_class( 'mvs-block-early1' ), 'its first element carries the block class' );
		$this->assertTrue( $tags->has_class( 'mvs-hide-mobile' ) );
		$this->assertStringContainsString( "@media (max-width: 767px) {\n  .mvs-block-early1 {\n    display: none !important;", $this->css() );
	}

	/** Output that already has the class is returned byte for byte; a leading style tag is skipped. */
	public function test_full_output_is_untouched_and_style_tags_are_skipped(): void {
		$block = array(
			'blockName' => 'mvs/media-grid',
			'attrs'     => array(
				'uniqueId'     => 'full1',
				'hideOnTablet' => true,
			),
		);
		$full  = '<style>.x{}</style><div class="wp-block-mvs-media-grid mvs-block-full1">grid</div>';
		$this->assertSame( $full, \WPMediaVerse\Blocks\StandardAttributes::mark_output( $full, $block ) );

		$block['attrs']['uniqueId'] = 'late1';
		$out  = \WPMediaVerse\Blocks\StandardAttributes::mark_output( '<style>.x{}</style><p class="note">empty</p>', $block );
		$this->assertStringContainsString( '<style>.x{}</style>', $out );
		$this->assertMatchesRegularExpression( '/<p class="note mvs-block-late1 mvs-hide-tablet">/', $out );

		$this->assertSame( '<p>x</p>', \WPMediaVerse\Blocks\StandardAttributes::mark_output( '<p>x</p>', array( 'blockName' => 'core/paragraph', 'attrs' => array( 'uniqueId' => 'n1' ) ) ), 'other blocks are left alone' );
	}
}
