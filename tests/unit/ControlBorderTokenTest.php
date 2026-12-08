<?php
/**
 * The control edge token.
 *
 * Controls (fields, selects, outlined buttons) draw their edge with
 * --mvs-border-control, a mix of the text colour that clears WCAG 1.4.11's 3:1
 * on light and dark surfaces. --mvs-border stays the faint frame colour for
 * cards and dividers. These pin that the token exists in every place it has to
 * be declared, and that the controls QA measured at 1.4:1 use it.
 *
 * The full check is the browser crawler, bin/control-contrast-crawler.js.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class ControlBorderTokenTest extends WP_UnitTestCase {

	private function css( string $file ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/' . $file );
	}

	/**
	 * Body of the first rule whose selector list is exactly $selector.
	 */
	private function rule( string $css, string $selector ): string {
		// Comments may hold braces ("select { width: 100% }").
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$this->assertSame( 1, preg_match( '/(?:^|\})\s*' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/m', $css, $m ), "rule {$selector} not found" );
		return $m[1];
	}

	public function test_token_is_declared_for_light_dark_and_old_browsers(): void {
		$css = $this->css( 'frontend.css' );

		// Light :root and the dark block both declare it: a dark wrapper below
		// <html> redefines --mvs-text, and the mix must follow it there.
		$this->assertGreaterThanOrEqual( 2, preg_match_all( '/--mvs-border-control:\s*color-mix\(in oklab, var\(--mvs-text\)/', $css ) );
		// A browser without color-mix() gets a hex edge, not an invalid one.
		$this->assertMatchesRegularExpression( '/@supports not \(color: color-mix\([^)]*\)\)\s*\{[^@]*--mvs-border-control:\s*#[0-9a-f]{6}/i', $css );

		$this->assertStringContainsString( '--mvs-border-control: color-mix(', $this->css( 'admin.css' ) );
	}

	public function test_the_controls_qa_measured_use_the_control_edge(): void {
		$css = $this->css( 'frontend.css' );

		foreach ( array( '.mvs-btn.mvs-btn--secondary', '.mvs-panel-toolbar__search', '.mvs-panel-toolbar__select' ) as $selector ) {
			$this->assertStringContainsString( 'var(--mvs-border-control)', $this->rule( $css, $selector ), $selector );
		}
	}

	/**
	 * A primary fill and its label come from the one button pair, whose label is
	 * picked by the fill's luminance, not taken from the theme: white on Twenty
	 * Twenty-Five's #1d7cd5 is 4.29:1. A raw var(--mvs-primary) fill drifted from
	 * .mvs-btn--primary beside it (2.8.0 member walk).
	 */
	public function test_primary_fills_use_the_button_pair(): void {
		$css = $this->css( 'frontend.css' );

		$this->assertMatchesRegularExpression( '/--mvs-btn-primary-fg:\s*var\(--mvs-on-primary-auto/', $css );
		$this->assertMatchesRegularExpression( '/--mvs-on-primary-auto:\s*oklch\(from var\(--mvs-primary-fill\)/', $css );
		foreach ( array( '.mvs-dashboard-tabs .mvs-dashboard-tab.active .mvs-dashboard-tab__count', '.mvs-tag-cloud-item.active', '.mvs-follow-btn', '.mvs-btn--primary' ) as $selector ) {
			$rule = $this->rule( $css, $selector );
			$this->assertStringContainsString( 'var(--mvs-btn-primary-bg)', $rule, $selector );
			$this->assertStringContainsString( 'var(--mvs-btn-primary-fg)', $rule, $selector );
		}
	}

	/**
	 * A pressed or focused link button keeps its label: core's a:active
	 * (0,1,1) outranks a one-class colour (#183ad6 on #2271b1, 1.55:1).
	 */
	public function test_admin_link_buttons_pin_their_label_in_every_state(): void {
		$rule = $this->rule( $this->css( 'admin.css' ), ".wp-admin a.mvs-btn--primary:focus,\n.wp-admin a.mvs-btn--primary:active,\n.wp-admin a.mvs-btn--primary:visited" );
		// The same label the fill picks in its resting state, so it follows the admin colour scheme.
		$this->assertStringContainsString( 'var(--mvs-btn-primary-fg)', $rule );
	}

	public function test_tag_remove_is_not_faded_and_the_fab_has_a_focus_ring(): void {
		$css = $this->css( 'frontend.css' );
		// Faded to 0.8 the x measured 3.89:1 on the filled pill (TT25).
		$this->assertStringNotContainsString( 'opacity', $this->rule( $css, '.mvs-tag-pill-remove' ) );
		// Reign sets outline: none on buttons: the upload FAB (a button.mvs-fab) needs a ring that outranks it,
		// which the one class-based ring gives every MediaVerse button at (0,2,0).
		$this->assertMatchesRegularExpression( '/\[class\*="mvs-"\]:where\(button,[^{]*\):focus-visible \{\s*outline: 2px solid var\(--mvs-focus-ring, var\(--mvs-primary\)\)/', $css );
	}
}
