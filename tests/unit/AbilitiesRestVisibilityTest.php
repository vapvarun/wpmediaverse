<?php
/**
 * Every MediaVerse ability is listed in the abilities REST API on WordPress 6.9 and 7.0 too.
 *
 * Those versions read `meta.show_in_rest` only; `public` seeds it from 7.1. The exposure filter names both.
 *
 * @package WPMediaVerse
 */

use WPMediaVerse\Core\Abilities;

class AbilitiesRestVisibilityTest extends WP_UnitTestCase {

	public function test_exposure_sets_show_in_rest_next_to_public(): void {
		$args = Abilities::exposure( array( 'meta' => array( 'annotations' => array( 'readonly' => true ) ) ), 'wpmediaverse/list-media' );

		$this->assertTrue( $args['meta']['public'] );
		$this->assertTrue( $args['meta']['show_in_rest'] );
	}

	public function test_explicit_show_in_rest_off_is_kept(): void {
		$args = Abilities::exposure( array( 'meta' => array( 'show_in_rest' => false ) ), 'wpmediaverse/list-media' );

		$this->assertFalse( $args['meta']['show_in_rest'] );
	}

	public function test_other_plugins_abilities_are_untouched(): void {
		$args = Abilities::exposure( array( 'meta' => array() ), 'other/thing' );

		$this->assertArrayNotHasKey( 'show_in_rest', $args['meta'] );
	}

	public function test_registered_ability_is_shown_in_rest(): void {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not available.' );
		}
		$ability = wp_get_ability( 'wpmediaverse/list-media' );
		$this->assertNotNull( $ability );
		$this->assertTrue( (bool) $ability->get_meta_item( 'show_in_rest' ) );
	}
}
