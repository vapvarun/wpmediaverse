<?php
/**
 * My Media's "Complete your profile" prompt names only what is missing.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;

/**
 * templates/partials/dashboard-content.php, profile prompt.
 */
class ProfilePromptTest extends WP_UnitTestCase {

	public function test_a_member_with_an_avatar_is_asked_only_for_a_bio(): void {
		$user = self::factory()->user->create( array( 'description' => '' ) );
		wp_set_current_user( $user );
		// Core reports a found avatar for any member with an email; make it explicit either way.
		add_filter( 'get_avatar_data', static fn( $args ) => array_merge( $args, array( 'found_avatar' => true ) ) );

		$html = do_shortcode( '[mvs_dashboard]' );

		$this->assertStringContainsString( 'Add a short bio to help others find you.', $html );
		$this->assertStringNotContainsString( 'Add an avatar', $html );
	}

	public function test_a_complete_profile_gets_no_prompt(): void {
		$user = self::factory()->user->create( array( 'description' => 'Photographer.' ) );
		wp_set_current_user( $user );
		add_filter( 'get_avatar_data', static fn( $args ) => array_merge( $args, array( 'found_avatar' => true ) ) );

		$this->assertStringNotContainsString( 'mvs-profile-prompt"', do_shortcode( '[mvs_dashboard]' ) );
	}
}
