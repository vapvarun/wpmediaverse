<?php
/**
 * The admin page-header helper emits the one header every MediaVerse admin page opens with.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

/**
 * Title, icon, badge, description and actions land in the `.mvs-page-header`
 * slots admin.css styles, escaped, and the header ends in `.wp-header-end`.
 */
class AdminPageHeaderTest extends WP_UnitTestCase {

	public function test_full_header_fills_every_slot_and_ends_in_the_notice_anchor(): void {
		$html = Plugin::container()->get( 'template_helpers' )->render_admin_page_header(
			array(
				'title'       => 'Tags <b>',
				'icon'        => 'tags',
				'badge'       => 'v1.0',
				'description' => 'Clean up tags.',
				'actions'     => '<a class="page-title-action" href="https://example.org/new">Add New Tag</a>',
			)
		);

		$this->assertStringStartsWith( '<div class="mvs-page-header">', $html );
		$this->assertStringContainsString( '<i data-lucide="tags" aria-hidden="true"></i><span>Tags &lt;b&gt;</span>', $html );
		$this->assertStringContainsString( '<span class="mvs-page-header__badge">v1.0</span>', $html );
		$this->assertStringContainsString( '<p class="mvs-page-header__desc">Clean up tags.</p>', $html );
		$this->assertStringContainsString( '<div class="mvs-page-header__actions"><a class="page-title-action" href="https://example.org/new">Add New Tag</a></div>', $html );
		$this->assertStringEndsWith( '</div><hr class="wp-header-end">', $html );
	}

	public function test_title_only_prints_no_empty_slots(): void {
		$html = Plugin::container()->get( 'template_helpers' )->render_admin_page_header( array( 'title' => 'Stories' ) );

		$this->assertStringNotContainsString( 'data-lucide', $html );
		$this->assertStringNotContainsString( '__badge', $html );
		$this->assertStringNotContainsString( '__desc', $html );
		$this->assertStringNotContainsString( '__actions', $html );
	}
}
