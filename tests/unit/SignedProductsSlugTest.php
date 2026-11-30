<?php
/**
 * Update-signature products are registered under the STORE slugs.
 *
 * The signing step and the licence edge name a product by its store slug (mediaverse, mediaverse-pro). Registered
 * under the plugin folder name, a signed package never matched and the check never verified anything.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

/**
 * The slugs the signature guard knows MediaVerse by.
 */
class SignedProductsSlugTest extends WP_UnitTestCase {

	public function test_products_are_registered_under_their_store_slugs(): void {
		$names = array_map(
			static function ( $product ) {
				return (string) ( $product['product'] ?? '' );
			},
			(array) ( $GLOBALS['package_signatures_products'] ?? array() )
		);

		$this->assertContains( 'mediaverse', $names );
		$this->assertContains( 'mediaverse-pro', $names );
		$this->assertNotContains( 'wpmediaverse', $names, 'The plugin folder name is not a store slug.' );
		$this->assertNotContains( 'wpmediaverse-pro', $names );
	}
}
