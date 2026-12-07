<?php
/**
 * Counts read as words: no translatable string pluralises with "(s)".
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

/**
 * "1 file(s) uploaded" is wrong in English at one and cannot be translated into languages with more plural forms.
 * Seed a one/many pair with _n() instead (see the viewOne / viewMany pair in templates/partials/shared-ui-frame.php).
 */
class NoBracketPluralsTest extends WP_UnitTestCase {

	public function test_no_translatable_string_uses_bracket_plurals(): void {
		$roots = array( 'includes', 'templates', 'src' );
		$pro   = dirname( MVS_PLUGIN_DIR ) . '/wpmediaverse-pro';
		if ( is_dir( $pro ) ) {
			$roots = array_merge( $roots, array( '../wpmediaverse-pro/includes', '../wpmediaverse-pro/templates' ) );
		}

		$found = array();
		foreach ( $roots as $root ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( MVS_PLUGIN_DIR . $root, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				foreach ( file( $file->getPathname() ) as $n => $line ) {
					if ( preg_match( "/(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e|_x)\\(\\s*'[^']*[a-z]\\(s\\)/", $line ) ) {
						$found[] = str_replace( MVS_PLUGIN_DIR, '', $file->getPathname() ) . ':' . ( $n + 1 );
					}
				}
			}
		}

		$this->assertSame( array(), $found, 'Use a one/many pair with _n() instead of "(s)".' );
	}
}
