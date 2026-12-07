<?php
/**
 * Admin lists show a draft or trashed item as not visible, never by its stored privacy.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WPMediaVerse\Core\TemplateHelpers;
use WP_UnitTestCase;

/**
 * Covers TemplateHelpers::admin_visibility().
 */
class AdminVisibilityTest extends WP_UnitTestCase {

	/**
	 * A published item reads its privacy.
	 */
	public function test_published_reads_its_privacy(): void {
		$v = TemplateHelpers::admin_visibility( 'public', 'publish' );

		$this->assertSame( TemplateHelpers::privacy_label( 'public' ), $v['label'] );
		$this->assertSame( 'public', $v['modifier'] );
		$this->assertSame( 'Public', $v['short'] );
	}

	/**
	 * A public draft or trashed item is not visible, so it must not read "Public".
	 */
	public function test_draft_and_trash_are_not_visible(): void {
		$draft = TemplateHelpers::admin_visibility( 'public', 'draft' );
		$trash = TemplateHelpers::admin_visibility( 'public', 'trash' );

		$this->assertSame( 'hidden', $draft['modifier'] );
		$this->assertStringContainsString( 'draft', $draft['label'] );
		$this->assertStringContainsString( 'trash', $trash['label'] );
		$this->assertNotSame( TemplateHelpers::privacy_label( 'public' ), $draft['label'] );
	}
}
