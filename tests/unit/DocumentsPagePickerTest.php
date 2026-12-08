<?php
/**
 * Settings > Pages offers the Explore Documents picker only where documents can show.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\Settings\SettingsPage;
use WPMediaVerse\Admin\Settings\SettingsRegistrar;

class DocumentsPagePickerTest extends WP_UnitTestCase {

	/**
	 * The page fields registered on the settings screen.
	 */
	private function page_fields(): array {
		global $wp_settings_fields, $plugin_page;
		$wp_settings_fields = array();
		$plugin_page        = SettingsPage::PAGE_SLUG;
		( new SettingsRegistrar() )->register_all();
		$plugin_page = null;
		return array_keys( $wp_settings_fields[ SettingsPage::PAGE_SLUG . '-general' ]['mvs_pages'] ?? array() );
	}

	public function test_free_alone_does_not_offer_the_documents_page(): void {
		// The suite loads Pro beside Free; documents off is what Free alone sees.
		add_filter( 'mvs_documents_enabled', '__return_false', 999 );
		$fields = $this->page_fields();
		remove_filter( 'mvs_documents_enabled', '__return_false', 999 );
		$this->assertContains( 'mvs_page_explore', $fields );
		$this->assertNotContains( 'mvs_page_explore_documents', $fields );
		$this->assertArrayHasKey( 'mvs_page_explore_documents', get_registered_settings(), 'A saved page keeps its setting.' );
	}

	public function test_documents_on_offers_it(): void {
		add_filter( 'mvs_documents_enabled', '__return_true' );
		$fields = $this->page_fields();
		remove_filter( 'mvs_documents_enabled', '__return_true' );
		$this->assertContains( 'mvs_page_explore_documents', $fields );
	}
}
