<?php
/**
 * The admin empty-state helper emits the markup admin.css styles.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * The helper emits titles with classes a stylesheet defines, so screens call it
 * instead of hand-rolling their own empty state.
 */
class AdminEmptyStateTest extends WP_UnitTestCase {

	public function test_markup_is_the_icon_h3_p_shape_admin_css_styles(): void {
		$html = Plugin::container()->get( 'template_helpers' )->render_admin_empty_state(
			array(
				'icon'    => 'flag',
				'title'   => 'Nothing here',
				'message' => 'No reports with this status.',
			)
		);

		$this->assertStringContainsString( 'class="mvs-empty-state-admin"', $html );
		$this->assertStringContainsString( 'data-lucide="flag"', $html );
		$this->assertStringContainsString( '<h3>Nothing here</h3>', $html );
		$this->assertStringContainsString( '<p>No reports with this status.</p>', $html );
	}

	public function test_actions_print_under_the_message_and_tone_colours_the_icon(): void {
		$html = Plugin::container()->get( 'template_helpers' )->render_admin_empty_state(
			array(
				'icon'    => 'check-circle',
				'tone'    => 'success',
				'message' => 'Nothing needs attention.',
				'actions' => '<a class="button" href="https://example.org/x">Clear filters</a>',
			)
		);

		$this->assertStringContainsString( '<div class="mvs-empty-state-admin__actions"><a class="button" href="https://example.org/x">Clear filters</a></div>', $html );
		$this->assertStringContainsString( 'data-lucide="check-circle" class="mvs-empty-state-admin__success"', $html );
		$this->assertGreaterThan( strpos( $html, '<p>Nothing needs attention.</p>' ), strpos( $html, 'mvs-empty-state-admin__actions' ) );
	}

	public function test_no_actions_and_no_tone_print_nothing_extra(): void {
		$html = Plugin::container()->get( 'template_helpers' )->render_admin_empty_state(
			array(
				'icon'  => 'image',
				'title' => 'No media yet',
				'tone'  => 'anything-else',
			)
		);

		$this->assertStringNotContainsString( '__actions', $html );
		$this->assertStringNotContainsString( '__success', $html );
	}

	public function test_media_list_filtered_empty_state_uses_the_helper_with_clear_filters(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET = array(
			'page' => 'mvs-media',
			's'    => 'no-such-media-' . wp_rand(),
		);
		ob_start();
		\WPMediaVerse\Admin\MediaListPage::render();
		$html = (string) ob_get_clean();
		$_GET = array();

		$this->assertStringContainsString( '<tr class="no-items">', $html );
		$this->assertMatchesRegularExpression( '#<div class="mvs-empty-state-admin__actions"><a class="button" href="[^"]*page=mvs-media[^"]*">Clear filters</a></div>#', $html );
	}
}
