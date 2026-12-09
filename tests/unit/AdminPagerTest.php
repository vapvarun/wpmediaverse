<?php
/**
 * 2.8.0: every MediaVerse admin list prints its pager through one helper, and
 * the Documents screen sits inside the .wpmediaverse-admin scope the pager,
 * no-items and empty-state rules are written for.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\DocumentListPage;
use WPMediaVerse\Core\TemplateHelpers;

class AdminPagerTest extends WP_UnitTestCase {

	/** @var int */
	private static $seq = 0;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$_GET = array();
		parent::tear_down();
	}

	private function document(): int {
		global $wpdb;
		++self::$seq;

		$wpdb->insert(
			$wpdb->prefix . 'mvs_media_index',
			array(
				'title'             => 'Pager doc ' . self::$seq,
				'slug'              => 'pager-doc-' . self::$seq . '-' . wp_rand( 1000, 9999 ),
				'post_author'       => get_current_user_id(),
				'media_type'        => 'document',
				'file_type'         => 'application/pdf',
				'file_path'         => 'x/pager-' . self::$seq . '.pdf',
				'file_size'         => 1024,
				'privacy'           => 'public',
				'status'            => 'publish',
				'moderation_status' => 'approved',
				'created_at'        => current_time( 'mysql', true ),
			)
		);

		return (int) $wpdb->insert_id;
	}

	private function render_documents( array $get = array() ): string {
		$_GET = $get;
		ob_start();
		DocumentListPage::render();
		return (string) ob_get_clean();
	}

	public function test_pager_prints_the_styled_markup(): void {
		$html = TemplateHelpers::render_admin_pager( 45, 3, 2, 'http://example.org/wp-admin/admin.php?page=mvs-logs' );

		$this->assertStringStartsWith( '<div class="tablenav-pages"><span class="displaying-num">45 items</span><span class="pagination-links">', $html );
		// WordPress 7.2 escapes the ampersand as &#38;, earlier versions as &amp;: compare the decoded link.
		$this->assertStringContainsString( 'page=mvs-logs&paged=3', html_entity_decode( $html, ENT_QUOTES ) );
		$this->assertStringNotContainsString( 'mvs-logs&paged', $html, 'The link is escaped in the markup.' );
		$this->assertStringContainsString( 'aria-current="page"', $html );
		$this->assertStringContainsString( 'Previous page', $html );
		$this->assertStringContainsString( 'Next page', $html );
	}

	public function test_pager_uses_the_given_page_arg(): void {
		$html = TemplateHelpers::render_admin_pager( 30, 2, 1, 'http://example.org/wp-admin/admin.php?page=mvs-tags', 'media_paged' );

		$this->assertStringContainsString( 'media_paged=2', $html );
	}

	public function test_one_page_prints_no_pager(): void {
		$this->assertSame( '', TemplateHelpers::render_admin_pager( 5, 1, 1 ) );
	}

	public function test_documents_screen_is_in_the_admin_scope_with_the_shared_empty_state(): void {
		$html = $this->render_documents(
			array(
				'page' => DocumentListPage::SLUG,
				's'    => 'no-such-document-' . wp_rand(),
			)
		);

		$this->assertStringContainsString( 'class="wrap wpmediaverse-admin mvs-documents-admin"', $html );
		$this->assertStringContainsString( 'class="mvs-empty-state-admin"', $html );
		$this->assertStringContainsString( 'Clear filters', $html );
		$this->assertStringNotContainsString( 'mvs-documents-admin__empty', $html );
	}

	public function test_documents_pager_is_the_shared_pager(): void {
		for ( $i = 0; $i < 21; $i++ ) {
			$this->document();
		}

		$html = $this->render_documents( array( 'page' => DocumentListPage::SLUG ) );

		$this->assertStringContainsString( '<div class="tablenav-pages"><span class="displaying-num">', $html );
		$this->assertStringContainsString( '<span class="pagination-links">', $html );
		$this->assertStringContainsString( 'paged=2', $html );
	}
}
