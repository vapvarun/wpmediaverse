<?php
/**
 * Saved titles and descriptions go back to scripts and edit fields as the member typed them.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\TemplateHelpers;

/**
 * TemplateHelpers::as_typed() undoes the entities the save filters add, and the result stays inert in a context.
 */
class AsTypedTextTest extends WP_UnitTestCase {

	public function test_a_title_saved_through_sanitize_text_field_reads_as_typed(): void {
		$saved = sanitize_text_field( 'Summit & ridge <3 view' );
		$this->assertSame( 'Summit & ridge &lt;3 view', $saved, 'The save keeps a lone "<" as an entity.' );
		$this->assertSame( 'Summit & ridge <3 view', TemplateHelpers::as_typed( $saved ) );
	}

	public function test_a_description_saved_through_wp_kses_post_reads_as_typed(): void {
		$saved = wp_kses_post( "Bread & cheese at the top\nback by 4" );
		$this->assertSame( "Bread &amp; cheese at the top\nback by 4", $saved );
		$this->assertSame( "Bread & cheese at the top\nback by 4", TemplateHelpers::as_typed( $saved ) );
	}

	public function test_saving_the_edit_field_unchanged_does_not_add_another_amp(): void {
		$saved = wp_kses_post( 'Lake District & Fells' );
		$this->assertSame( $saved, wp_kses_post( TemplateHelpers::as_typed( $saved ) ) );
	}

	public function test_a_typed_tag_stays_text_in_an_interactivity_context(): void {
		$typed = TemplateHelpers::as_typed( '&lt;img src=x onerror=alert(1)&gt;' );
		$this->assertSame( '<img src=x onerror=alert(1)>', $typed );
		$attr = wp_interactivity_data_wp_context( array( 'initialTitle' => $typed ) );
		$this->assertStringNotContainsString( '<img', $attr, 'The context attribute carries the text escaped, never as markup.' );
	}
}
