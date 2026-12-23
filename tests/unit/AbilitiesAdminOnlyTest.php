<?php
/**
 * Every MediaVerse ability is for site administrators only.
 *
 * @package WPMediaVerse\Tests
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

class AbilitiesAdminOnlyTest extends WP_UnitTestCase {

	public function test_only_administrators_pass_every_ability(): void {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			$this->markTestSkipped( 'The Abilities API needs WordPress 6.9 or later.' );
		}
		$ours = array_filter( wp_get_abilities(), static fn( $a ) => (bool) preg_match( '#^(wpmediaverse|mvs)(-pro)?/#', $a->get_name() ) );
		$this->assertNotEmpty( $ours );
		$users = array(
			'visitor'    => 0,
			'subscriber' => self::factory()->user->create( array( 'role' => 'subscriber' ) ),
		);
		foreach ( $users as $who => $user ) {
			wp_set_current_user( $user );
			foreach ( $ours as $ability ) {
				$result = $ability->check_permissions( array() );
				$this->assertWPError( $result, $ability->get_name() . ' for ' . $who );
				$this->assertSame( 'mvs_forbidden', $result->get_error_code(), $ability->get_name() );
			}
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( $ours as $ability ) {
			$result = $ability->check_permissions( array() );
			$this->assertFalse( is_wp_error( $result ) && 'mvs_forbidden' === $result->get_error_code(), $ability->get_name() );
		}
	}
}
