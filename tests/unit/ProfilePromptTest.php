<?php
/**
 * My Media's "Complete your profile" prompt asks for what is really missing, and ProfileService::has_avatar()
 * tells a real Gravatar from the placeholder.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\Services\ProfileService;

/**
 * templates/partials/dashboard-content.php and ProfileService::has_avatar().
 */
class ProfilePromptTest extends WP_UnitTestCase {

	/** @var int Requests made to Gravatar. */
	private $asked = 0;

	public function set_up(): void {
		parent::set_up();
		update_option( 'show_avatars', 1 );
		$this->asked = 0;
	}

	private function gravatar_answers( $code ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $code ) {
				if ( false === strpos( $url, 'gravatar.com' ) ) {
					return $pre;
				}
				++$this->asked;
				return is_int( $code )
					? array(
						'response' => array( 'code' => $code ),
						'body'     => '',
						'headers'  => array(),
					)
					: new \WP_Error( 'http_request_failed', 'offline' );
			},
			10,
			3
		);
	}

	public function test_placeholder_only_member_is_asked_for_a_photo_and_the_answer_is_cached(): void {
		$user = self::factory()->user->create( array( 'description' => 'Photographer.' ) );
		wp_set_current_user( $user );
		$this->gravatar_answers( 404 );

		$this->assertStringContainsString( 'Add a photo to complete your profile.', do_shortcode( '[mvs_dashboard]' ) );
		$this->assertFalse( Plugin::container()->get( 'profile' )->has_avatar( $user ) );
		$this->assertSame( 1, $this->asked, 'Gravatar is asked once, then the answer is kept.' );
	}

	public function test_a_real_gravatar_counts_and_only_the_bio_is_asked_for(): void {
		$user = self::factory()->user->create( array( 'description' => '' ) );
		wp_set_current_user( $user );
		$this->gravatar_answers( 200 );

		$html = do_shortcode( '[mvs_dashboard]' );
		$this->assertStringContainsString( 'Add a short bio to complete your profile.', $html );
		$this->assertStringNotContainsString( 'Add a photo', $html );
	}

	public function test_a_failed_check_does_not_nag_and_is_kept_for_an_hour(): void {
		$user    = self::factory()->user->create();
		$profile = Plugin::container()->get( 'profile' );
		$this->gravatar_answers( 'error' );

		$this->assertTrue( $profile->has_avatar( $user ) );
		$this->assertTrue( $profile->has_avatar( $user ) );
		$this->assertSame( 1, $this->asked, 'An unreachable Gravatar is not asked on every load.' );

		$kept       = get_user_meta( $user, ProfileService::GRAVATAR_META, true );
		$kept['at'] = time() - HOUR_IN_SECONDS - 1;
		update_user_meta( $user, ProfileService::GRAVATAR_META, $kept );
		$this->assertTrue( $profile->has_avatar( $user ) );
		$this->assertSame( 2, $this->asked, 'After an hour it is asked again.' );
	}

	public function test_no_request_when_the_site_shows_no_avatars(): void {
		update_option( 'show_avatars', 0 );
		$user = self::factory()->user->create();
		$this->gravatar_answers( 404 );

		$this->assertTrue( Plugin::container()->get( 'profile' )->has_avatar( $user ) );
		$this->assertSame( 0, $this->asked );
	}

	public function test_a_complete_profile_gets_no_prompt(): void {
		$user = self::factory()->user->create( array( 'description' => 'Photographer.' ) );
		wp_set_current_user( $user );
		$this->gravatar_answers( 200 );

		$this->assertStringNotContainsString( 'id="mvs-profile-prompt"', do_shortcode( '[mvs_dashboard]' ) );
	}
}
