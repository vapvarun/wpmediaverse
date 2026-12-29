<?php
/**
 * Settings sanitize callbacks.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Admin\Settings;

use WPMediaVerse\Services\UploadService;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless utility class for settings sanitization callbacks.
 */
class Sanitizers {

	/**
	 * The full universe of MIME types the Allowed File Types picker renders.
	 *
	 * Single source of truth shared by FieldRenderer (draws the checkbox grid)
	 * and sanitize_file_types() (reconciles a submission). Reconcile only touches
	 * types in THIS universe — MIME types added in code via the
	 * `mvs_allowed_file_types` filter are outside the picker and are preserved
	 * across a save, never dropped when a box is unchecked. Keep in lockstep with
	 * the grid in FieldRenderer::render_file_types_field().
	 *
	 * @var array<int, string>
	 */
	public const KNOWN_FILE_TYPES = array(
		'image/jpeg',
		'image/png',
		'image/gif',
		'image/webp',
		'video/mp4',
		'video/webm',
		'audio/mpeg',
		'audio/ogg',
		'audio/mp4',
		'image/heic',
	);

	/**
	 * Hidden sentinel field name proving the Allowed File Types control was on
	 * the submitted page, so sanitize_file_types() can tell "present but empty =
	 * remove all" apart from "field absent = preserve current value". FieldRenderer
	 * always prints this hidden input next to the grid.
	 *
	 * @var string
	 */
	public const FILE_TYPES_PRESENT_FIELD = 'mvs_allowed_file_types_present';

	/**
	 * Per-option whitelist registry for fixed-choice (select dropdown) settings.
	 *
	 * Keys are option names, values are the array of allowed values that the
	 * sanitizer enforces. The order matches the registered_setting() default
	 * (first entry is the default fallback when an unknown value is submitted).
	 *
	 * SettingsContractTest reads from this map to verify R2-R4:
	 *   R2 — every select field's choices array == this whitelist
	 *   R3 — every select field uses a named whitelist sanitizer (not sanitize_text_field)
	 *   R4 — choice key types match the option's declared `type`
	 *
	 * Adding a new select setting? Add a method below AND register the
	 * whitelist here. Do NOT use sanitize_text_field for fixed-choice dropdowns
	 * — it accepts any string and silently lets garbage through.
	 *
	 * @var array<string, array<int, mixed>>
	 */
	private const WHITELISTS = array(
		'mvs_chat_position'          => array( 'right', 'left' ),
		'mvs_duplicate_action'       => array( 'warn', 'skip', 'allow' ),
		'mvs_thumbnail_style'        => array( 'square', 'original', 'list' ),
		'mvs_thumbnail_size'         => array( 'medium', 'large', 'full' ),
		'mvs_lightbox_image_source'  => array( 'original', 'large', 'medium', 'auto' ),
		'mvs_grid_columns'           => array( 2, 3, 4, 5 ),
		'mvs_items_per_page'         => array( 12, 24, 48 ),
		'mvs_ai_provider'            => array( 'openai', 'google_vision', 'rekognition', 'anthropic' ),
		'mvs_openai_model'           => array( 'gpt-4o-mini', 'gpt-4o' ),
		'mvs_moderation_auto_action' => array( 'flag', 'reject', 'delete' ),
		'mvs_dm_access'              => array( 'everyone', 'followers', 'mutual', 'nobody' ),
		'mvs_show_online_status'     => array( 'everyone', 'followers', 'nobody' ),
		'mvs_filename_strategy'      => array( 'original_sanitized', 'hashed' ),
	);

	/**
	 * Get the whitelist for a select-driven option.
	 *
	 * SettingsContractTest calls this to introspect each select field's
	 * sanitize callback without parsing PHP source. Returns null if the option
	 * is not a fixed-choice dropdown.
	 *
	 * @param string $option Option name.
	 * @return array<int, mixed>|null Allowed values, or null if not whitelisted.
	 */
	public static function get_whitelist( string $option ): ?array {
		// The Layout choices are extensible (Pro adds its skins), so they are
		// read from the same list the select draws, not frozen here.
		if ( 'mvs_layout_choice' === $option ) {
			return array_keys( \WPMediaVerse\Core\SettingsHelper::layout_choices() );
		}
		// Storage drivers are extensible (mvs_storage_driver_choices): a custom
		// driver must survive a save of the Storage tab.
		if ( 'mvs_storage_driver' === $option ) {
			return array_keys( SettingsRegistrar::storage_driver_choices() );
		}
		// The upload pickers' levels: Followers always, Friends with the BP friends component.
		if ( 'mvs_default_privacy' === $option ) {
			return array_keys( \WPMediaVerse\Core\TemplateHelpers::privacy_choices() );
		}
		// The BuddyPress-only choice exists only with BuddyPress (or when saved).
		if ( 'mvs_chat_panel_visibility' === $option ) {
			return array_keys( \WPMediaVerse\Core\SettingsHelper::chat_panel_choices() );
		}
		return self::WHITELISTS[ $option ] ?? null;
	}

	/**
	 * Get the full whitelist map (for tests + introspection).
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function get_all_whitelists(): array {
		return self::WHITELISTS;
	}

	/**
	 * Sanitize size field — converts MB input to bytes.
	 *
	 * @param mixed $value Input value in MB.
	 * @return int Value in bytes.
	 */
	public static function sanitize_size_mb( $value ): int {
		$mb = absint( $value );
		// Already in bytes: WordPress runs this twice when the option row does not exist yet
		// (update_option() sanitizes, then hands the result to add_option(), which sanitizes again).
		// No one enters a million MB, so a whole number of MB at that size is a stored value.
		if ( $mb >= MB_IN_BYTES && 0 === $mb % MB_IN_BYTES ) {
			return $mb;
		}
		if ( $mb < 1 ) {
			$mb = 100;
		}
		return $mb * MB_IN_BYTES;
	}

	/**
	 * Sanitize the Allowed File Types submission.
	 *
	 * Unchecked checkboxes send nothing in POST, so a "zero boxes checked"
	 * submission arrives here as an empty/absent value that looks identical to
	 * "this field was never on the page". WP's options.php walks EVERY option in
	 * the group, so this callback runs even for absent fields. We disambiguate
	 * with a hidden sentinel (FieldRenderer always prints it next to the grid):
	 *
	 *   - Sentinel ABSENT  -> the picker was not on the submitted page. Preserve
	 *     the current stored value (no change). This also guards against future
	 *     callers that save the group without the file-types UI present.
	 *
	 *   - Sentinel PRESENT -> the picker WAS submitted. The submitted checkboxes
	 *     are the authoritative set of KNOWN types the user wants. We reconcile
	 *     against self::KNOWN_FILE_TYPES: every known type that was
	 *     NOT checked is removed, even on the first uncheck. MIME types added in
	 *     code via the `mvs_allowed_file_types` filter live outside the picker
	 *     universe, so any currently-stored custom types are preserved.
	 *
	 *   - Sentinel PRESENT but ZERO boxes checked -> "remove all" — the value is
	 *     persisted as an empty string (minus any preserved custom types).
	 *     Uploads then reject every type until the admin re-enables one.
	 *
	 * @param mixed $value Input (array from checkboxes, or empty when none checked).
	 * @return string Comma-separated MIME types.
	 */
	public static function sanitize_file_types( $value ): string {
		$stored = (string) get_option( 'mvs_allowed_file_types', SettingsRegistrar::DEFAULT_ALLOWED_FILE_TYPES );

		/**
		 * Filters whether the Allowed File Types picker was part of this save.
		 *
		 * The settings screen marks it with a hidden field. A save from outside the
		 * screen (the update-settings ability) has no form, so it answers true here.
		 *
		 * @since 2.8.2
		 *
		 * @param bool $present Whether the picker was submitted.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by options.php / the Settings API before this sanitize_callback runs.
		$field_present = (bool) apply_filters( 'mvs_file_types_field_present', isset( $_POST[ self::FILE_TYPES_PRESENT_FIELD ] ) );

		// Field not on the submitted page: leave the stored value untouched.
		if ( ! $field_present ) {
			return $stored;
		}

		// Submitted (checked) known types. Normally an array of checkbox values.
		// But the persistence path (pre_update_option deletes the option so the
		// new value is INSERTed past WP's update_option->add_option no-op) makes
		// add_option() re-run this callback on the already-sanitized CSV *string*.
		// Treat that string as the submitted set so the second pass is idempotent
		// instead of seeing "not an array" and collapsing a real selection to ''
		// (which would silently disable every upload type).
		$submitted = array();
		if ( is_array( $value ) ) {
			$submitted = array_map( 'sanitize_mime_type', $value );
		} elseif ( is_string( $value ) && '' !== $value ) {
			$submitted = array_map( 'sanitize_mime_type', array_map( 'trim', explode( ',', $value ) ) );
		}
		$submitted = array_filter( $submitted );

		$known = self::KNOWN_FILE_TYPES;

		// Keep only submitted types that belong to the picker universe — a
		// checked known type stays, everything else from the form is ignored.
		$kept_known = array_values( array_intersect( $known, $submitted ) );

		// Preserve currently-stored types that are OUTSIDE the picker universe
		// (added in code via the mvs_allowed_file_types filter). The picker can
		// never represent them, so unchecking boxes must not wipe them.
		//
		// EXCEPT the ones the upload path refuses outright. A legacy stored
		// `application/pdf` is indistinguishable from a filter-added type, so
		// this rule preserved it forever: absent from the grid (nothing to
		// untick), preserved by every save, and still offered to members in the
		// picker the server would then refuse. Unreachable by any admin action
		// Preserving a type the server will never accept
		// serves nobody, so it is excluded from the rescue.
		$stored_types  = array_filter( array_map( 'trim', explode( ',', $stored ) ) );
		$preserve_from = array_diff( $stored_types, UploadService::hard_refused_mimes() );
		$custom_stored = array_values( array_diff( $preserve_from, $known ) );

		$result = array_values( array_unique( array_merge( $custom_stored, $kept_known ) ) );

		// Nothing ticked is refused, not stored. '' would mean "default" to
		// the field (all eight boxes shown ticked) and "nothing" to the upload
		// path (every upload rejected), so the screen would say one thing and the
		// site do the other. Keep the previous choice and say why.
		if ( empty( $result ) ) {
			add_settings_error(
				'mvs_allowed_file_types',
				'mvs_allowed_file_types_empty',
				__( 'Pick at least one file type. With none ticked, members could not upload anything, so the previous selection was kept.', 'wpmediaverse' )
			);
			return $stored;
		}

		return implode( ',', $result );
	}

	/**
	 * The abuse contact: a complete address, or blank to hide the app's row.
	 *
	 * On its own, sanitize_email() turned a typo such as "desk@lakeside" into '', which wiped the saved address under
	 * "Settings saved." A typo now keeps the saved address and says so; the update-settings ability refuses it (400).
	 *
	 * @param mixed $value Raw input.
	 * @return string
	 */
	public static function sanitize_abuse_contact_email( $value ): string {
		$typed = trim( (string) $value );
		if ( '' === $typed || is_email( $typed ) ) {
			return sanitize_email( $typed );
		}
		add_settings_error(
			'mvs_abuse_contact_email',
			'mvs_abuse_contact_email_invalid',
			__( 'Abuse contact email was not changed: that is not a complete email address.', 'wpmediaverse' )
		);
		return (string) get_option( 'mvs_abuse_contact_email', '' );
	}

	/**
	 * Sanitize a password/API key option — preserve existing value when empty.
	 *
	 * @param string $value New value.
	 * @return string
	 */
	public static function sanitize_password_option( $value ): string {
		$option = str_replace( 'sanitize_option_', '', current_filter() );
		if ( \WPMediaVerse\Core\SettingsHelper::secret_removal_requested( $option ) ) {
			return '';
		}
		$value = sanitize_text_field( $value );
		if ( '' === $value ) {
			return get_option( $option, '' );
		}
		return $value;
	}

	/**
	 * Sanitize the lightbox image source choice — must be one of the allowed keys.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_lightbox_image_source( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::WHITELISTS['mvs_lightbox_image_source'], true ) ? $value : 'large';
	}

	/**
	 * Sanitize webhook settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array Sanitized webhooks.
	 */
	public static function sanitize_webhooks( $input ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}

		// The secret field renders empty with a "leave empty to keep the current
		// secret" hint (password-field UX). Without preserving it here, every
		// save would blank the stored HMAC secret and break signature
		// verification. Map existing secrets by URL so an empty submission keeps
		// the current value (matching sanitize_password_option's contract).
		$existing_secrets = array();
		foreach ( (array) get_option( 'mvs_webhooks', array() ) as $existing ) {
			if ( ! empty( $existing['url'] ) ) {
				$existing_secrets[ $existing['url'] ] = $existing['secret'] ?? '';
			}
		}

		$sanitized = array();
		foreach ( $input as $index => $webhook ) {
			$url = isset( $webhook['url'] ) ? esc_url_raw( $webhook['url'] ) : '';
			if ( empty( $url ) ) {
				continue;
			}
			// "Remove" beside this row's saved secret (FieldRenderer::render_webhook_row).
			$remove_secret = \WPMediaVerse\Core\SettingsHelper::secret_removal_requested( 'mvs_webhook_secret_' . (int) $index );

			$events = isset( $webhook['events'] ) && is_array( $webhook['events'] )
				? array_map( 'sanitize_text_field', $webhook['events'] )
				: array( '*' );

			$secret = isset( $webhook['secret'] ) ? sanitize_text_field( $webhook['secret'] ) : '';
			if ( $remove_secret ) {
				$secret = '';
			} elseif ( '' === $secret && isset( $existing_secrets[ $url ] ) ) {
				$secret = $existing_secrets[ $url ];
			}

			$sanitized[] = array(
				'url'    => $url,
				'secret' => $secret,
				'events' => $events,
			);
		}

		return $sanitized;
	}

	/**
	 * Sanitize grid columns: integer in {2,3,4,5}, default 3.
	 *
	 * @param mixed $value Raw input.
	 * @return int Sanitized columns.
	 */
	public static function sanitize_grid_columns( $value ): int {
		$value = (int) $value;
		return in_array( $value, self::WHITELISTS['mvs_grid_columns'], true ) ? $value : 3;
	}

	/**
	 * Sanitize items per page: integer in {12,24,48}, default 12.
	 *
	 * @param mixed $value Raw input.
	 * @return int Sanitized count.
	 */
	public static function sanitize_items_per_page( $value ): int {
		$value = (int) $value;
		return in_array( $value, self::WHITELISTS['mvs_items_per_page'], true ) ? $value : 12;
	}

	/**
	 * Sanitize thumbnail style: `square` or `original`.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized style.
	 */
	public static function sanitize_thumbnail_style( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::WHITELISTS['mvs_thumbnail_style'], true ) ? $value : 'original';
	}

	/**
	 * Sanitize the one "Layout" choice (a transport option, never read).
	 *
	 * A Free grid layout is written to mvs_thumbnail_style, the option every
	 * grid reads; mvs_layout_saved lets Pro store its platform skin. An unknown
	 * value changes nothing.
	 *
	 * @since 2.6.0
	 *
	 * @param mixed $value Raw input.
	 * @return string The saved choice.
	 */
	public static function sanitize_layout_choice( $value ): string {
		$value = is_string( $value ) ? $value : '';
		if ( ! in_array( $value, (array) self::get_whitelist( 'mvs_layout_choice' ), true ) ) {
			return \WPMediaVerse\Core\SettingsHelper::selected_layout();
		}
		if ( in_array( $value, \WPMediaVerse\Core\SettingsHelper::GRID_LAYOUTS, true ) ) {
			update_option( 'mvs_thumbnail_style', $value );
		}

		/**
		 * Fires when the Settings > Display "Layout" choice is saved.
		 *
		 * @since 2.6.0
		 *
		 * @param string $value A key of SettingsHelper::layout_choices().
		 */
		do_action( 'mvs_layout_saved', $value );

		return $value;
	}

	/**
	 * Sanitize "Who can upload media" (a transport option).
	 *
	 * The state is the upload_mvs_media capability, written through
	 * MediaCapabilities so the choice survives version-bump re-grants. Roles
	 * whose state does not change are left alone, and a value that is not a
	 * list (the field was not on the form) changes nothing.
	 *
	 * @since 2.6.0
	 *
	 * @param mixed $value Submitted role slugs.
	 * @return string[] Roles holding the capability afterwards.
	 */
	public static function sanitize_upload_roles( $value ): array {
		$caps = \WPMediaVerse\Capabilities\MediaCapabilities::class;
		if ( ! is_array( $value ) ) {
			return $caps::roles_with_cap( 'upload_mvs_media' );
		}
		return $caps::apply_role_selection( 'upload_mvs_media', array_values( array_filter( array_map( 'sanitize_key', $value ) ) ) );
	}

	/**
	 * Sanitize thumbnail size choice. Whitelist must stay in lockstep with the
	 * dropdown choices in SettingsRegistrar::register_display_settings()
	 * AND consumers in TemplateHelpers/SettingsHelper.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized size.
	 */
	public static function sanitize_thumbnail_size( $value ): string {
		$value = is_string( $value ) ? $value : '';
		// Fall back to the registered default ('large'), not the first choice.
		return in_array( $value, self::WHITELISTS['mvs_thumbnail_size'], true ) ? $value : 'large';
	}

	/**
	 * Sanitize the "Large image size" pixel value (mvs_large_image_size).
	 *
	 * Drives the `large` rung in UploadService::get_thumbnail_sizes(). An empty
	 * or non-positive submission resets to the 1024 default; otherwise the value
	 * is clamped to 100-4096px. Keep this range in lockstep with the guard in
	 * get_thumbnail_sizes().
	 *
	 * @param mixed $value Raw input.
	 * @return int Sanitized pixel dimension.
	 */
	public static function sanitize_large_image_size( $value ): int {
		$value = absint( $value );
		if ( 0 === $value ) {
			return 1024;
		}
		return max( 100, min( 4096, $value ) );
	}

	/**
	 * Sanitize default privacy choice.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized privacy level.
	 */
	public static function sanitize_default_privacy( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, (array) self::get_whitelist( 'mvs_default_privacy' ), true ) ? $value : 'public';
	}

	/**
	 * Sanitize duplicate-detection action.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized action.
	 */
	public static function sanitize_duplicate_action( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::WHITELISTS['mvs_duplicate_action'], true ) ? $value : 'warn';
	}

	/**
	 * Sanitize storage driver choice. Whitelist accepts cloud drivers even
	 * when Pro is inactive — Pro determines which drivers are actually
	 * registered; the option enforces only valid values, not licensing.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized driver.
	 */
	public static function sanitize_storage_driver( $value ): string {
		// Not posted: the field is locked on this screen, so keep what is stored
		// rather than dropping a working driver back to local.
		if ( ! is_string( $value ) ) {
			$value = (string) get_option( 'mvs_storage_driver', 'local' );
		}
		return in_array( $value, array_keys( SettingsRegistrar::storage_driver_choices() ), true ) ? $value : 'local';
	}

	/**
	 * Sanitize AI provider choice. Same Pro-licensing reasoning as
	 * sanitize_storage_driver — option enforces enum, not licensing.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized provider id.
	 */
	public static function sanitize_ai_provider( $value ): string {
		$value = is_string( $value ) ? $value : '';
		// Back-compat: the Google Vision provider's id is `google_vision`; an
		// earlier build stored `google`, which never matched the registered
		// provider and silently fell back to OpenAI. Normalize the legacy value.
		if ( 'google' === $value ) {
			$value = 'google_vision';
		}
		return in_array( $value, self::WHITELISTS['mvs_ai_provider'], true ) ? $value : 'openai';
	}

	/**
	 * Sanitize OpenAI model choice.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized model.
	 */
	public static function sanitize_openai_model( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::WHITELISTS['mvs_openai_model'], true ) ? $value : 'gpt-4o-mini';
	}

	/**
	 * Sanitize moderation auto-action choice.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized action.
	 */
	public static function sanitize_moderation_auto_action( $value ): string {
		$value = is_string( $value ) ? $value : '';
		// 'hide' is retired (it now does what 'flag' does); a site still set to
		// it is saved back as 'flag'. ModerationService still reads a stored 'hide'.
		if ( 'hide' === $value ) {
			return 'flag';
		}
		return in_array( $value, self::WHITELISTS['mvs_moderation_auto_action'], true ) ? $value : 'flag';
	}

	/**
	 * Sanitize the AI moderation flag-criteria rule.
	 *
	 * Keeps only known categories and never returns an empty set — an empty rule
	 * would silently disable all AI flagging, so unchecking everything falls
	 * back to every category (matching the register_setting default).
	 *
	 * @param mixed $value Submitted value (array of category keys).
	 * @return string[] Sanitized category keys.
	 */
	public static function sanitize_ai_moderation_categories( $value ): array {
		$allowed = \WPMediaVerse\Services\AIService::MODERATION_CATEGORIES;
		$value   = is_array( $value ) ? $value : array();
		$clean   = array_values( array_intersect( array_map( 'sanitize_text_field', $value ), $allowed ) );
		return empty( $clean ) ? $allowed : $clean;
	}

	/**
	 * Sanitize owner-defined custom AI flag terms.
	 *
	 * Free text the site owner adds beyond the built-in categories (e.g.
	 * "weapons, political content, competitor logos"). Accepts comma- or
	 * newline-separated input; returns a clean comma-separated string. Capped at
	 * 30 terms / 60 chars each so the prompt stays bounded.
	 *
	 * @param mixed $value Submitted value.
	 * @return string Comma-separated sanitized terms.
	 */
	public static function sanitize_ai_moderation_custom_terms( $value ): string {
		$value = is_string( $value ) ? $value : '';
		$parts = preg_split( '/[\r\n,]+/', $value );
		$clean = array();
		foreach ( (array) $parts as $part ) {
			$term = sanitize_text_field( trim( $part ) );
			if ( '' === $term ) {
				continue;
			}
			if ( mb_strlen( $term ) > 60 ) {
				$term = mb_substr( $term, 0, 60 );
			}
			$clean[ strtolower( $term ) ] = $term; // Dedupe case-insensitively.
			if ( count( $clean ) >= 30 ) {
				break;
			}
		}
		return implode( ', ', array_values( $clean ) );
	}

	/**
	 * Sanitize DM access level. Whitelist must stay in lockstep with the
	 * dropdown choices in SettingsRegistrar::register_messaging_settings()
	 * AND the consumer switch in MessagingService::check_can_message().
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized access level.
	 */
	public static function sanitize_dm_access( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::WHITELISTS['mvs_dm_access'], true ) ? $value : 'everyone';
	}

	/**
	 * Sanitize online-status visibility. Whitelist must stay in lockstep with
	 * the dropdown choices in SettingsRegistrar::register_messaging_settings()
	 * AND the consumer in Plugin::init_messaging() filter callback.
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized visibility level.
	 */
	public static function sanitize_show_online_status( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, self::WHITELISTS['mvs_show_online_status'], true ) ? $value : 'everyone';
	}

	/**
	 * Sanitize chat-panel visibility. Whitelist must stay in lockstep with
	 * the dropdown choices in SettingsRegistrar::register_messaging_settings()
	 * AND the consumer in Plugin::render_chat_panel().
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized visibility setting.
	 */
	public static function sanitize_chat_panel_visibility( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, (array) self::get_whitelist( 'mvs_chat_panel_visibility' ), true ) ? $value : 'everywhere';
	}

	/**
	 * Sanitize the chat button corner. Anything but a known corner falls back to the default, the right.
	 *
	 * @param mixed $value Raw input.
	 * @return string 'right' or 'left'.
	 */
	public static function sanitize_chat_position( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return in_array( $value, (array) self::get_whitelist( 'mvs_chat_position' ), true ) ? $value : 'right';
	}

	/**
	 * Sanitize filename strategy. Whitelist must stay in lockstep with the
	 * dropdown choices in SettingsRegistrar::register_uploads_settings()
	 * AND the consumer in Services\FilenameStrategy::is_valid_strategy().
	 *
	 * Default fallback matches FilenameStrategy::effective_default() (hashed
	 * since 1.6.0, filterable) so garbage input lands on the same default the
	 * runtime resolver uses.
	 *
	 * @since 1.2.1
	 *
	 * @param mixed $value Raw input.
	 * @return string Sanitized strategy slug.
	 */
	public static function sanitize_filename_strategy( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		return in_array( $value, self::WHITELISTS['mvs_filename_strategy'], true )
			? $value
			: \WPMediaVerse\Services\FilenameStrategy::effective_default();
	}

	/**
	 * Sanitize comment edit window in seconds. Clamp to [60, 24h].
	 *
	 * @param mixed $value Raw input (seconds).
	 * @return int Sanitized window in seconds.
	 */
	public static function sanitize_comment_edit_window( $value ): int {
		$value = absint( $value );
		if ( $value < MINUTE_IN_SECONDS ) {
			return 15 * MINUTE_IN_SECONDS;
		}
		if ( $value > DAY_IN_SECONDS ) {
			return DAY_IN_SECONDS;
		}
		return $value;
	}
}
