<?php
/**
 * The /messages/ rule survives a rewrite flush made while Messages is off.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Core\TemplateLoader;

class MessagesRouteWhileOffTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( 'mvs_messaging_enabled' );
		set_query_var( 'mvs_messages_page', '' );
		parent::tear_down();
	}

	public function test_a_flush_while_messages_is_off_keeps_the_rule(): void {
		global $wp_rewrite;
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'mvs_messaging_enabled', '' ); // What a Settings save stores for off.
		remove_all_actions( 'init' );

		$boot = new \ReflectionMethod( Plugin::class, 'init_messaging' );
		$boot->setAccessible( true );
		$boot->invoke( null );
		$this->assertNotFalse( has_action( 'init', array( Plugin::class, 'register_messages_rule' ) ), 'Off still registers the rule.' );

		$wp_rewrite->extra_rules_top = array();
		do_action( 'init' );
		$wp_rewrite->flush_rules( false );

		$this->assertArrayHasKey( '^' . preg_quote( Plugin::messages_slug() ) . '/?$', (array) get_option( 'rewrite_rules' ) );
	}

	public function test_while_off_messages_is_not_served_as_a_page(): void {
		set_query_var( 'mvs_messages_page', '1' );

		update_option( 'mvs_messaging_enabled', '' ); // What a Settings save stores for off.
		$this->assertFalse( TemplateLoader::is_virtual_route(), 'Off: WordPress may answer 404.' );

		update_option( 'mvs_messaging_enabled', true );
		$this->assertTrue( TemplateLoader::is_virtual_route() );
	}
}
