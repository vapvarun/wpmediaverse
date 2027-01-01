<?php
/**
 * Mobile App settings registrar.
 *
 * Everything the mobile app reads about this community in one tab: whether
 * members may sign in with their password, and the legal/safety links the app
 * shows (handed over through /mvs/v1/app/config -> legal.*, because App Store
 * guideline 1.2 expects a UGC app to publish its terms and an abuse contact).
 *
 * @package WPMediaVerse
 * @since   2.6.0
 */

namespace WPMediaVerse\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Mobile App settings section.
 */
class AppSettingsRegistrar {

	/**
	 * Register all Mobile App settings + fields.
	 */
	public function register(): void {
		$page  = SettingsPage::PAGE_SLUG . '-app';
		$group = SettingsPage::OPTION_GROUP . '_app';

		add_settings_section( 'mvs_app', __( 'Mobile App', 'wpmediaverse' ), '__return_null', $page );

		// AppCredentials::is_enabled() reads this: the switch that lets members
		// trade their WordPress password for an app credential.
		register_setting(
			$group,
			'mvs_app_password_login',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);
		FieldRenderer::add_field(
			'mvs_app_password_login',
			__( 'App Login', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_checkbox_field' ),
			$page,
			'mvs_app',
			array(
				'option'      => 'mvs_app_password_login',
				'label'       => __( 'Let members log in to a mobile app with their WordPress password.', 'wpmediaverse' ),
				'description' => __( 'Administrators, editors and members with two-factor login (BuddyNext, Two Factor, Wordfence Login Security, WP 2FA, Solid Security, All-In-One Security, Shield, miniOrange or Loginizer) always log in on your website. If you use another two-factor plugin, turn this off. When it is off, every member logs in on your website.', 'wpmediaverse' ),
			)
		);

		// The privacy policy is not asked for: WordPress core already has it.
		// The EULA stays registered without a field - blank means the standard
		// Apple licence, which is what almost every site wants.
		$links = array(
			'mvs_terms_url' => array( __( 'Terms of Service URL', 'wpmediaverse' ), __( 'Shown in the mobile app under About. Leave blank if you have none.', 'wpmediaverse' ) ),
			'mvs_eula_url'  => null,
		);
		foreach ( $links as $option => $labels ) {
			register_setting(
				$group,
				$option,
				array(
					'type'              => 'string',
					'sanitize_callback' => 'esc_url_raw',
					'default'           => '',
				)
			);
			if ( $labels ) {
				FieldRenderer::add_field(
					$option,
					$labels[0],
					array( FieldRenderer::class, 'render_text_field' ),
					$page,
					'mvs_app',
					array(
						'option'      => $option,
						'description' => $labels[1],
						'placeholder' => 'https://',
					)
				);
			}
		}

		// Where app users write about abuse. Public, so never filled from the admin email.
		register_setting(
			$group,
			'mvs_abuse_contact_email',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( Sanitizers::class, 'sanitize_abuse_contact_email' ),
				'default'           => '',
			)
		);
		FieldRenderer::add_field(
			'mvs_abuse_contact_email',
			__( 'Abuse contact email', 'wpmediaverse' ),
			array( self::class, 'render_abuse_contact_field' ),
			$page,
			'mvs_app',
			array(
				'option'      => 'mvs_abuse_contact_email',
				'description' => __( 'Shown in the mobile app, so people can email you about abuse. App stores ask for one. Anyone can read it, so use an address made for this. Leave blank to hide the row.', 'wpmediaverse' ),
			)
		);
	}

	/**
	 * The abuse contact field, with a note while the app is on and no address is set.
	 *
	 * Reads the saved option: a site that sets the contact only through the mvs_app_config_legal filter
	 * still sees the note.
	 *
	 * @param array<string, mixed> $args Field args.
	 */
	public static function render_abuse_contact_field( array $args ): void {
		FieldRenderer::render_text_field( $args );
		if ( '' === (string) get_option( 'mvs_abuse_contact_email', '' ) && \WPMediaVerse\Auth\AppCredentials::app_enabled() ) {
			printf(
				'<div class="notice notice-info inline"><p>%s</p></div>',
				esc_html__( "Your app has no abuse contact, so members can't report abuse from it, and app stores ask for one. Add an address made for this.", 'wpmediaverse' )
			);
		}
	}
}
