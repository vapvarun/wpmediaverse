<?php
/**
 * A shortcode a member typed never runs: not in MediaVerse blocks or shortcodes,
 * not after a page builder's second pass, not in an album or collection description.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Blocks\BlockOutput;
use WPMediaVerse\Core\TemplateHelpers;

class TypedShortcodeStaysTextTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		add_shortcode( 'probe', static fn() => 'PROBE-RAN' );
		// Stands in for any mvs_ shortcode that prints member text.
		add_shortcode( 'mvs_probe_out', static fn() => '<p>Sunset over the bay [probe] by Alex</p>' );
		BlockOutput::hook_content();
	}

	public function tear_down(): void {
		remove_shortcode( 'probe' );
		remove_shortcode( 'mvs_probe_out' );
		parent::tear_down();
	}

	public function test_shortcode_output_survives_a_second_pass(): void {
		$html = do_shortcode( do_shortcode( '[mvs_probe_out]' ) );
		$this->assertStringNotContainsString( 'PROBE-RAN', $html );
		$this->assertStringContainsString( 'Sunset over the bay &#x5B;probe] by Alex', $html );
	}

	public function test_page_own_shortcodes_still_run(): void {
		$html = apply_filters( 'the_content', "[probe]\n\n[mvs_probe_out]" );
		$this->assertSame( 1, substr_count( $html, 'PROBE-RAN' ) );
	}

	public function test_member_description_keeps_the_shortcode_as_text(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$album  = self::factory()->post->create_and_get( array( 'post_author' => $member, 'post_content' => 'Beach trip [probe] photos' ) );
		$html   = TemplateHelpers::description_html( $album );
		$this->assertStringNotContainsString( 'PROBE-RAN', $html );
		$this->assertStringContainsString( 'Beach trip &#x5B;probe] photos', $html );
	}

	public function test_trusted_author_description_runs_shortcodes(): void {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( ! user_can( $admin, 'unfiltered_html' ) ) {
			$this->markTestSkipped( 'unfiltered_html is off on this install.' );
		}
		$album = self::factory()->post->create_and_get( array( 'post_author' => $admin, 'post_content' => 'Beach trip [probe] photos' ) );
		$this->assertStringContainsString( 'PROBE-RAN', TemplateHelpers::description_html( $album ) );
	}

	public function test_member_description_never_renders_a_block(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$album  = self::factory()->post->create_and_get( array( 'post_author' => $member, 'post_content' => 'Beach <!-- wp:shortcode -->[probe]<!-- /wp:shortcode --> trip' ) );
		$html   = TemplateHelpers::description_html( $album );
		$this->assertStringNotContainsString( 'PROBE-RAN', $html );
		$this->assertStringNotContainsString( 'wp:', $html );
		$this->assertStringContainsString( '&#x5B;probe]', $html );
	}

	public function test_password_protected_description_shows_the_form(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$album  = self::factory()->post->create_and_get( array( 'post_author' => $member, 'post_content' => 'Secret beach', 'post_password' => 'sand' ) );
		$html   = TemplateHelpers::description_html( $album );
		$this->assertStringNotContainsString( 'Secret beach', $html );
		$this->assertStringContainsString( 'post_password', $html );
	}

	public function test_nested_block_comment_leaves_no_working_block(): void {
		$member = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$album  = self::factory()->post->create_and_get( array( 'post_author' => $member, 'post_content' => 'Beach <!-<!-- wp:x -->- wp:shortcode -->[probe]<!-- /wp:shortcode --> trip' ) );
		$html   = TemplateHelpers::description_html( $album );
		$this->assertStringNotContainsString( 'PROBE-RAN', apply_filters( 'the_content', $html ) );
		$this->assertDoesNotMatchRegularExpression( '#<!--\s*/?wp:#', $html );
	}
}
