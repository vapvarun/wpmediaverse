<?php
/**
 * Moderation reads a message the way its reader does.
 *
 * The page and the app show a stored message as text, so "b&#97;d" reads as "bad". The content
 * check must see that text, or a word filter passes a word written as character references.
 *
 * @package WPMediaVerse\Tests\Unit
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class MessageModerationTextTest extends WP_UnitTestCase {

	public function test_the_content_check_sees_the_text_a_reader_sees(): void {
		$service           = \WPMediaVerse\Core\Plugin::container()->get( 'messaging' );
		list( $ann, $bob ) = self::factory()->user->create_many( 2 );
		$group             = $service->create_group_conversation( $ann, array( $bob ), 'Walk' );

		$seen  = array();
		$check = static function ( $result, $content ) use ( &$seen ) {
			$seen[] = $content;
			return false !== strpos( $content, 'bad' ) ? new \WP_Error( 'content_blocked', 'No.' ) : $result;
		};
		add_filter( 'mvs_message_content_check', $check, 10, 2 );

		$blocked = $service->send_message( $group, $ann, array( 'content' => 'so b&#97;d' ) );
		$sent    = $service->send_message( $group, $ann, array( 'content' => 'if a&lt;b then c &amp; R&amp;D<br />next' ) );
		$linked  = $service->send_message( $group, $ann, array( 'content' => '<a href="https://b&#97;d.example" title="t&#105;p">x</a>' ) );
		remove_filter( 'mvs_message_content_check', $check, 10 );

		$this->assertFalse( $blocked['success'], 'a word written as character references is still the word' );
		$this->assertTrue( $sent['success'] );
		$this->assertFalse( $linked['success'], 'a link address a reader never sees is still checked' );
		$this->assertSame( array( 'so bad', "if a<b then c & R&D\nnext", 'x https://bad.example tip' ), $seen );
	}
}
