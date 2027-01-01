<?php
/**
 * GET /mvs/v1/app/config carries the app contract every Wbcom app reads: product id, contract version, the
 * fail-closed app_enabled bit with its disabled reason, version floor, reactions, time, links and config_version.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPMediaVerse\REST\Controller\ConfigController;

class AppConfigContractTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		remove_all_filters( 'mvs_app_enabled' );
		remove_all_filters( 'mvs_min_app_version' );
	}

	public function tear_down(): void {
		remove_all_filters( 'mvs_app_enabled' );
		remove_all_filters( 'mvs_min_app_version' );
		parent::tear_down();
	}

	private function config( array $headers = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/mvs/v1/app/config' );
		foreach ( $headers as $name => $value ) {
			$request->set_header( $name, $value );
		}
		return rest_do_request( $request );
	}

	public function test_contract_fields_are_present(): void {
		$data = $this->config()->get_data();

		$this->assertSame( 'mediaverse', $data['app'] );
		$this->assertSame( ConfigController::CONTRACT_VERSION, $data['contract_version'] );
		$this->assertSame( '', $data['min_app_version'] );
		$this->assertSame( array( 'site_timezone', 'gmt_offset' ), array_keys( $data['time'] ) );
		$this->assertSame( get_edit_profile_url( 0 ), $data['links']['account'] );
		$this->assertSame(
			array( 'like', 'love', 'haha', 'wow', 'sad', 'angry' ),
			array_column( $data['reaction_types'], 'value' )
		);
		$this->assertNotSame( '', $data['reaction_types'][0]['label'] );
		$this->assertSame( \WPMediaVerse\Social\ReportService::REASONS, array_column( $data['report_reasons'], 'value' ) );
		$this->assertNotSame( '', $data['report_reasons'][0]['label'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $data['config_version'] );
		// The messaging feature key stays as it was.
		$this->assertArrayHasKey( 'messaging', $data['features'] );
	}

	/**
	 * The abuse contact is public, so it is only ever the address the owner typed. Blank sends none, and the app
	 * hides its Report a problem row, rather than publishing the site admin's own address.
	 */
	public function test_abuse_contact_is_the_owners_setting_and_never_the_admin_email(): void {
		update_option( 'admin_email', 'owner-private@example.com' );

		delete_option( 'mvs_abuse_contact_email' );
		$this->assertNull( $this->config()->get_data()['legal']['abuse_contact_email'] );

		update_option( 'mvs_abuse_contact_email', 'abuse@example.com' );
		$this->assertSame( 'abuse@example.com', $this->config()->get_data()['legal']['abuse_contact_email'] );
	}

	/** The Mobile App tab says so while the app is on and no abuse contact is set; only then. */
	public function test_an_empty_abuse_contact_is_flagged_on_the_mobile_app_tab(): void {
		$field = static function (): string {
			ob_start();
			\WPMediaVerse\Admin\Settings\AppSettingsRegistrar::render_abuse_contact_field( array( 'option' => 'mvs_abuse_contact_email' ) );
			return (string) ob_get_clean();
		};
		$note  = 'Your app has no abuse contact';

		delete_option( 'mvs_abuse_contact_email' );
		$this->assertStringNotContainsString( $note, $field(), 'App off: nothing to say' );

		add_filter( 'mvs_app_enabled', '__return_true' );
		$this->assertStringContainsString( $note, $field() );
		$this->assertStringContainsString( 'name="mvs_abuse_contact_email"', $field() );

		update_option( 'mvs_abuse_contact_email', 'abuse@example.com' );
		$this->assertStringNotContainsString( $note, $field() );
	}

	/**
	 * The shared branding block the app's sign-in reads, filled from the same values as the top-level keys.
	 */
	public function test_branding_block_matches_the_shared_shape(): void {
		$data = $this->config()->get_data();

		$this->assertSame( array( 'app_name', 'accent_color', 'logo_url', 'login_bg_url', 'site_icon_url', 'logo_light_url', 'logo_dark_url', 'color_scheme_default' ), array_keys( $data['branding'] ) );
		$this->assertSame( get_bloginfo( 'name' ), $data['branding']['app_name'], 'No app name set: the site title.' );
		$this->assertSame( '', $data['branding']['logo_url'] );
		$this->assertSame( 'auto', $data['branding']['color_scheme_default'] );

		$set  = static fn( $b ) => array_merge(
			$b,
			array(
				'logo_url'          => 'https://example.test/logo.png',
				'accent_color'      => '#7c3aed',
				'dark_mode_default' => true,
				'app_name'          => 'Shutterbugs',
			)
		);
		add_filter( 'mvs_app_config_branding', $set );
		$data = $this->config()->get_data();
		remove_filter( 'mvs_app_config_branding', $set );

		$this->assertSame( 'https://example.test/logo.png', $data['branding']['logo_url'] );
		$this->assertSame( '#7c3aed', $data['branding']['accent_color'] );
		$this->assertSame( 'dark', $data['branding']['color_scheme_default'] );
		$this->assertSame( 'Shutterbugs', $data['branding']['app_name'] );
		$this->assertSame( 'https://example.test/logo.png', $data['logo_url'], 'The top-level key stays for older readers.' );
	}

	/**
	 * The owner's own app logo (Pro Mobile App Branding) is the light logo, and no dark logo is sent.
	 */
	public function test_owners_own_logo_is_the_light_logo_with_no_dark_logo(): void {
		set_theme_mod( 'custom_logo', self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) ) );
		set_theme_mod( 'reign_dark_mode_logo', 'https://example.test/reign-dark.png' );
		$own = static fn( $b ) => array_merge( $b, array( 'logo_url' => 'https://example.test/own-logo.png' ) );
		add_filter( 'mvs_app_config_branding', $own );

		$branding = $this->config()->get_data()['branding'];
		remove_filter( 'mvs_app_config_branding', $own );
		remove_theme_mods();
		$this->assertSame( 'https://example.test/own-logo.png', $branding['logo_light_url'] );
		$this->assertSame( '', $branding['logo_dark_url'] );
	}

	/**
	 * The site's marks: Site Icon, light logo (Custom Logo) and the theme's dark logo (Reign's setting, then the filter).
	 */
	public function test_branding_sends_site_icon_and_light_and_dark_logos(): void {
		$logo_id = self::factory()->attachment->create_object( 'logo.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$dark_id = self::factory()->attachment->create_object( 'logo-dark.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$icon    = static fn() => 'https://example.test/icon-512.png';
		add_filter( 'get_site_icon_url', $icon );
		set_theme_mod( 'custom_logo', $logo_id );
		set_theme_mod( 'reign_dark_mode_logo', $dark_id );

		$branding = $this->config()->get_data()['branding'];
		$this->assertSame( 'https://example.test/icon-512.png', $branding['site_icon_url'] );
		$this->assertSame( wp_get_attachment_url( $logo_id ), $branding['logo_light_url'] );
		$this->assertSame( wp_get_attachment_url( $dark_id ), $branding['logo_dark_url'] );

		$other    = static fn() => 'https://example.test/other-theme-dark.png';
		add_filter( 'mvs_app_dark_logo_url', $other );
		$branding = $this->config()->get_data()['branding'];
		remove_filter( 'mvs_app_dark_logo_url', $other );
		remove_filter( 'get_site_icon_url', $icon );
		remove_theme_mods();
		$this->assertSame( 'https://example.test/other-theme-dark.png', $branding['logo_dark_url'] );
	}

	public function test_free_alone_answers_app_disabled_with_a_reason(): void {
		$data = $this->config()->get_data();

		$this->assertFalse( $data['app_enabled'] );
		$this->assertSame( 'app_not_enabled', $data['disabled']['code'] );
		$this->assertNotSame( '', $data['disabled']['message'] );
	}

	public function test_only_a_strict_true_enables_the_app(): void {
		add_filter( 'mvs_app_enabled', static fn() => 1 );
		$this->assertFalse( $this->config()->get_data()['app_enabled'], 'A truthy non-bool must not open the app.' );

		remove_all_filters( 'mvs_app_enabled' );
		add_filter( 'mvs_app_enabled', '__return_true' );
		$data = $this->config()->get_data();
		$this->assertTrue( $data['app_enabled'] );
		$this->assertNull( $data['disabled'] );
	}

	public function test_config_version_and_etag_follow_the_payload(): void {
		$first = $this->config();
		$etag  = $first->get_headers()['ETag'];

		$this->assertSame( 304, $this->config( array( 'if_none_match' => $etag ) )->get_status() );

		add_filter( 'mvs_min_app_version', static fn() => '1.2.0' );
		$second = $this->config( array( 'if_none_match' => $etag ) );

		$this->assertSame( 200, $second->get_status() );
		$this->assertSame( '1.2.0', $second->get_data()['min_app_version'] );
		$this->assertNotSame( $first->get_data()['config_version'], $second->get_data()['config_version'] );
	}

	public function test_schema_lists_the_contract_fields(): void {
		$schema = ( new ConfigController() )->get_item_schema();

		foreach ( array( 'app', 'contract_version', 'app_enabled', 'disabled', 'min_app_version', 'config_version', 'reaction_types', 'report_reasons', 'time', 'links' ) as $key ) {
			$this->assertArrayHasKey( $key, $schema['properties'], $key );
		}
	}
}
