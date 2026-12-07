<?php
/**
 * Messages settings registrar.
 *
 * Extracted from SettingsRegistrar (Known Debt: "next edit must extract a
 * group, not add one") when the Messages master switch was added, the way
 * GeneralSettingsRegistrar and AiSettingsRegistrar were. Same namespace, so
 * FieldRenderer / SettingsPage / Sanitizers resolve without imports.
 *
 * @package WPMediaVerse
 * @since   2.6.0
 */

namespace WPMediaVerse\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Messages section of the Social tab.
 */
class MessagingSettingsRegistrar {

	/**
	 * Option holding the Messages master switch.
	 *
	 * @var string
	 */
	public const ENABLED_OPTION = 'mvs_messaging_enabled';

	/**
	 * Register the Messages section and its fields.
	 *
	 * @return void
	 */
	public function register(): void {
		add_settings_section(
			'mvs_messaging',
			__( 'Messages', 'wpmediaverse' ),
			'__return_null',
			SettingsPage::PAGE_SLUG . '-social'
		);
		// The master switch (owner decision 2026-09-26). Off, the messaging engine
		// never boots - no routes, chat panel, /messages/ page or Message buttons,
		// and no `messaging` service, so BuddyNext's Messages hides itself too.
		// Stored conversations are kept. Read through Plugin::messaging_enabled().
		// Every other field in this section declares show_when on it, so with messages
		// off the settings that would change nothing are hidden (ai-provider-fields.js).
		register_setting(
			SettingsPage::OPTION_GROUP . '_social',
			self::ENABLED_OPTION,
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);
		FieldRenderer::add_field(
			self::ENABLED_OPTION,
			__( 'Messages', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_checkbox_field' ),
			SettingsPage::PAGE_SLUG . '-social',
			'mvs_messaging',
			array(
				'option'      => self::ENABLED_OPTION,
				'label'       => __( 'Turn on private messages', 'wpmediaverse' ),
				'description' => __( 'Off: messaging disappears everywhere, including the Messages pages of integrations built on MediaVerse. Existing conversations are kept and come back when you turn it on again.', 'wpmediaverse' ),
			)
		);

		// DM access level.
		register_setting(
			SettingsPage::OPTION_GROUP . '_social',
			'mvs_dm_access',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( Sanitizers::class, 'sanitize_dm_access' ),
				'default'           => 'everyone',
			)
		);
		FieldRenderer::add_field(
			'mvs_dm_access',
			__( 'Who can send messages', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_select_field' ),
			SettingsPage::PAGE_SLUG . '-social',
			'mvs_messaging',
			array(
				'option'      => 'mvs_dm_access',
				'show_when'   => self::ENABLED_OPTION,
				'choices'     => array(
					'everyone'  => __( 'Everyone', 'wpmediaverse' ),
					'followers' => __( 'Followers only (others go to Requests)', 'wpmediaverse' ),
					'mutual'    => __( 'People the member follows back (other followers go to Requests)', 'wpmediaverse' ),
					'nobody'    => __( 'Nobody (no new messages or replies; existing conversations stay readable)', 'wpmediaverse' ),
				),
				'description' => __( 'Who may start a conversation with another member.', 'wpmediaverse' ),
			)
		);

		// Min account age.
		register_setting(
			SettingsPage::OPTION_GROUP . '_social',
			'mvs_dm_min_age',
			array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
				'default'           => 0,
			)
		);
		FieldRenderer::add_field(
			'mvs_dm_min_age',
			__( 'Minimum Account Age (days)', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_number_field' ),
			SettingsPage::PAGE_SLUG . '-social',
			'mvs_messaging',
			array(
				'option'      => 'mvs_dm_min_age',
				'show_when'   => self::ENABLED_OPTION,
				'description' => __( 'Accounts younger than this cannot send messages. 0 turns this off.', 'wpmediaverse' ),
			)
		);

		$this->register_chat_panel_settings();

		register_setting(
			SettingsPage::OPTION_GROUP . '_social',
			'mvs_show_online_status',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( Sanitizers::class, 'sanitize_show_online_status' ),
				'default'           => 'everyone',
			)
		);
		FieldRenderer::add_field(
			'mvs_show_online_status',
			__( 'Online Status Visibility', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_select_field' ),
			SettingsPage::PAGE_SLUG . '-social',
			'mvs_messaging',
			array(
				'option'      => 'mvs_show_online_status',
				'show_when'   => self::ENABLED_OPTION,
				'choices'     => array(
					'everyone'  => __( 'Everyone', 'wpmediaverse' ),
					'followers' => __( 'Followers only', 'wpmediaverse' ),
					'nobody'    => __( 'Nobody', 'wpmediaverse' ),
				),
				'description' => __( 'Who can see that a member is online right now.', 'wpmediaverse' ),
			)
		);
	}

	/**
	 * Register the floating chat settings: where it shows and which corner it sits in.
	 *
	 * Not offered while BuddyNext is active: BuddyNext owns messaging then, MediaVerse's floating
	 * chat never renders on any page, and a control with no effect is worse than none.
	 *
	 * @return void
	 */
	private function register_chat_panel_settings(): void {
		/**
		 * Whether BuddyNext is the active community layer.
		 *
		 * BuddyNext's MediaVerse bridge returns true. MediaVerse then hands it the screens it owns
		 * (messaging settings, community notifications, front-end UI outside MediaVerse pages).
		 *
		 * @since 1.0.0
		 *
		 * @param bool $active Default false.
		 */
		if ( apply_filters( 'mvs_buddynext_active', false ) ) {
			return;
		}

		// Chat-panel visibility — controls where the slide-out chat icon
		// appears for logged-in users. Defaults to 'everywhere' to preserve
		// 1.1.x behavior; sites that want a quieter chrome can scope it.
		register_setting(
			SettingsPage::OPTION_GROUP . '_social',
			'mvs_chat_panel_visibility',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( Sanitizers::class, 'sanitize_chat_panel_visibility' ),
				'default'           => 'everywhere',
			)
		);
		FieldRenderer::add_field(
			'mvs_chat_panel_visibility',
			__( 'Chat Panel Visibility', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_select_field' ),
			SettingsPage::PAGE_SLUG . '-social',
			'mvs_messaging',
			array(
				'option'      => 'mvs_chat_panel_visibility',
				'show_when'   => self::ENABLED_OPTION,
				'choices'     => \WPMediaVerse\Core\SettingsHelper::chat_panel_choices(),
				'description' => __( 'Where the floating chat icon appears for logged-in members.', 'wpmediaverse' ),
			)
		);

		// Chat button corner (owner decision 2026-11-21, the one new option approved for 2.7.0): a site
		// whose theme or another plugin keeps a floating button in the bottom-right corner (a course
		// notification bell, a cookie badge) moves the chat to the other corner instead of one hiding the
		// other. 'right' is where it has always been, so nothing changes on update.
		register_setting(
			SettingsPage::OPTION_GROUP . '_social',
			'mvs_chat_position',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( Sanitizers::class, 'sanitize_chat_position' ),
				'default'           => 'right',
			)
		);
		FieldRenderer::add_field(
			'mvs_chat_position',
			__( 'Chat Button Position', 'wpmediaverse' ),
			array( FieldRenderer::class, 'render_select_field' ),
			SettingsPage::PAGE_SLUG . '-social',
			'mvs_messaging',
			array(
				'option'      => 'mvs_chat_position',
				'show_when'   => self::ENABLED_OPTION,
				'choices'     => array(
					'right' => __( 'Bottom right (default)', 'wpmediaverse' ),
					'left'  => __( 'Bottom left', 'wpmediaverse' ),
				),
				'description' => __( 'Which corner the floating chat button sits in, and the side its panel slides in from. Choose the left if another floating button, such as a course notification bell, already uses the bottom right.', 'wpmediaverse' ),
			)
		);

		// Online status visibility.
	}
}
