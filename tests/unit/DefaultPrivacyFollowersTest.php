<?php
/**
 * Default Privacy Level offers every level the upload pickers offer, Followers included.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Admin\Settings\Sanitizers;
use WPMediaVerse\Core\TemplateHelpers;

class DefaultPrivacyFollowersTest extends WP_UnitTestCase {

	public function test_followers_is_offered_and_saved_not_turned_into_public(): void {
		$this->assertSame( 'followers', Sanitizers::sanitize_default_privacy( 'followers' ) );
		$this->assertSame( array_keys( TemplateHelpers::privacy_choices() ), Sanitizers::get_whitelist( 'mvs_default_privacy' ) );
		$this->assertSame( 'public', Sanitizers::sanitize_default_privacy( 'nonsense' ) );
	}

	public function test_the_settings_field_offers_the_picker_levels(): void {
		global $wp_settings_fields;
		$page = \WPMediaVerse\Admin\Settings\SettingsPage::PAGE_SLUG . '-general';
		$wp_settings_fields[ $page ] = array();
		( new \WPMediaVerse\Admin\Settings\GeneralSettingsRegistrar() )->register();

		$field = $wp_settings_fields[ $page ]['mvs_general']['mvs_default_privacy'] ?? null;
		$this->assertNotNull( $field );
		$this->assertArrayHasKey( 'followers', $field['args']['choices'] );
	}
}
