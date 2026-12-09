<?php
/**
 * The floating chat shows on BuddyNext sites too.
 *
 * BuddyNext owns the /messages/ inbox; MediaVerse's floating chat reads and sends the same
 * conversations on every other page, and the BuddyNext asset sweep keeps its files.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;

class FloatingChatWithBuddyNextTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create() );
		add_filter( 'mvs_buddynext_active', '__return_true', 99 );
		delete_option( 'mvs_chat_panel_visibility' );
	}

	public function tear_down(): void {
		remove_filter( 'mvs_buddynext_active', '__return_true', 99 );
		remove_all_filters( 'mvs_should_render_chat_panel' );
		delete_option( 'mvs_chat_panel_visibility' );
		set_query_var( 'mvs_messages_page', '' );
		wp_dequeue_style( 'mvs-messaging' );
		wp_dequeue_script_module( 'mvs-messaging' );
		parent::tear_down();
	}

	private function panel(): string {
		ob_start();
		Plugin::render_chat_panel();
		return (string) ob_get_clean();
	}

	public function test_the_chat_renders_and_its_files_survive_the_buddynext_sweep(): void {
		$this->assertStringContainsString( 'mvs-chat-root', $this->panel() );

		Plugin::enqueue_messaging_assets();
		$this->assertTrue( Plugin::frontend_ui_suppressed(), 'The sweep runs on this request.' );
		Plugin::enforce_frontend_presence();

		$this->assertTrue( wp_style_is( 'mvs-messaging', 'enqueued' ), 'The sweep must keep the chat stylesheet.' );
	}

	public function test_the_panel_links_to_the_inbox_buddynext_names(): void {
		$url = static fn() => 'https://example.org/community/messages/';
		add_filter( 'mvs_messages_url', $url );
		$html = $this->panel();
		remove_filter( 'mvs_messages_url', $url );

		$this->assertStringContainsString( 'href="https://example.org/community/messages/"', $html );
	}

	public function test_off_where_the_site_or_buddynext_says_so(): void {
		update_option( 'mvs_chat_panel_visibility', 'disabled' );
		$this->assertSame( '', $this->panel(), 'Chat Panel Visibility = disabled turns it off.' );
		delete_option( 'mvs_chat_panel_visibility' );

		add_filter( 'mvs_should_render_chat_panel', '__return_false' );
		$this->assertSame( '', $this->panel(), 'BuddyNext answers false on its own inbox page.' );
		Plugin::enqueue_messaging_assets();
		$this->assertFalse( wp_style_is( 'mvs-messaging', 'enqueued' ), 'No files load where the chat does not show.' );
		remove_all_filters( 'mvs_should_render_chat_panel' );

		set_query_var( 'mvs_messages_page', '1' );
		$this->assertSame( '', $this->panel(), '/messages/ is BuddyNext\'s inbox.' );
		Plugin::enqueue_messaging_assets();
		$this->assertFalse( wp_style_is( 'mvs-messaging', 'enqueued' ) );
	}
}
