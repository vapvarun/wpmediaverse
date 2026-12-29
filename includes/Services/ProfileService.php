<?php
/**
 * Profile service.
 *
 * Standalone profile management — works without BuddyPress.
 * Handles avatar upload/storage and profile field updates using
 * native WordPress user fields.
 *
 * @package    WPMediaVerse
 * @subpackage Services
 * @since      1.1.0
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Manages user profile data and custom avatars.
 */
class ProfileService {

	/** User meta caching whether Gravatar has a picture for the member: array{found:bool, at:int}. */
	const GRAVATAR_META = '_mvs_gravatar_found';

	/**
	 * Usermeta key for custom avatar attachment ID.
	 *
	 * @var string
	 */
	const AVATAR_META_KEY = '_mvs_custom_avatar';

	/**
	 * Allowed profile fields (WordPress native).
	 *
	 * @var string[]
	 */
	const ALLOWED_FIELDS = array(
		'first_name',
		'last_name',
		'display_name',
		'description',
	);

	/**
	 * User-level privacy settings: request field => user-meta key. Stored as
	 * user meta so each member controls them in their own profile rather than
	 * the site-wide admin option.
	 *
	 * @var array<string,string>
	 */
	const META_FIELDS = array(
		'dm_access'      => '_mvs_dm_access',
		'online_status'  => '_mvs_show_online',
		'email_activity' => \WPMediaVerse\Services\EmailService::MEMBER_META,
	);

	/**
	 * "Who can message you", least to most restrictive. The site-wide
	 * mvs_dm_access is a ceiling: a member may only choose it or stricter.
	 *
	 * @var string[]
	 */
	const DM_RANK = array( 'everyone', 'followers', 'mutual', 'nobody' );

	/**
	 * Allowed values per meta field (first entry is the default).
	 *
	 * @var array<string,string[]>
	 */
	const META_VALUES = array(
		'dm_access'      => self::DM_RANK,
		'online_status'  => array( 'everyone', 'nobody' ),
		'email_activity' => array( 'on', 'off' ),
	);

	/**
	 * Initialize hooks.
	 *
	 * @since 1.1.0
	 */
	public function init(): void {
		add_filter( 'pre_get_avatar_data', array( $this, 'filter_avatar_data' ), 10, 2 );
		add_filter( 'get_avatar_url', array( $this, 'filter_avatar_url' ), 10, 3 );
		// BuddyPress's bp_core_fetch_avatar() reads its OWN uploads/avatars/ dir and
		// routes through neither of the WP filters above, so a member's MVS avatar
		// showed on no BP surface — the members directory, activity, cards all fell
		// back to the theme default. Serve the MVS avatar
		// through BP's own filters too. (These only fire when BuddyPress is active.)
		add_filter( 'bp_core_fetch_avatar_url', array( $this, 'filter_bp_avatar_url' ), 10, 2 );
		add_filter( 'bp_core_fetch_avatar', array( $this, 'filter_bp_avatar_html' ), 10, 2 );
	}

	/**
	 * Get profile data for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return array|false Profile data or false if user not found.
	 */
	public function get_profile( int $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		$profile = array(
			'id'                => $user_id,
			'first_name'        => $user->first_name,
			'last_name'         => $user->last_name,
			'display_name'      => $user->display_name,
			'username'          => $user->user_login,
			'email'             => $user->user_email,
			'bio'               => \WPMediaVerse\Core\TemplateHelpers::as_typed( (string) $user->description ),
			'avatar'            => get_avatar_url( $user_id, array( 'size' => 150 ) ),
			'has_custom_avatar' => $this->has_custom_avatar( $user_id ),
			'profile_url'       => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( $user_id ),
			// Which fields the community plugin owns, and where to edit them,
			// so an app client can hide the same inputs the web form hides.
			'community_profile' => self::community_profile( $user_id ),
		);

		// User-level privacy settings (fall back to the site-wide option, then
		// the documented default) so the profile UI can render the current value.
		foreach ( self::META_FIELDS as $field => $meta_key ) {
			$stored = get_user_meta( $user_id, $meta_key, true );
			if ( '' === $stored || false === $stored ) {
				$site_defaults = array(
					'dm_access'     => 'mvs_dm_access',
					'online_status' => 'mvs_show_online_status',
				);
				$stored        = isset( $site_defaults[ $field ] )
					? get_option( $site_defaults[ $field ], self::META_VALUES[ $field ][0] )
					: self::META_VALUES[ $field ][0];
			}
			$profile[ $field ] = $stored;
		}

		// What the site actually enforces, and what the member may pick, so the
		// web form and an app render the same honest choices.
		$profile['dm_access']               = self::effective_dm_access( $user_id );
		$profile['dm_access_choices']       = self::dm_access_choices();
		// 2.8.2: the words for those choices (label, and the one-line hint under the picker), so an app shows
		// the website's own copy instead of inventing its own.
		$profile['dm_access_options']       = self::dm_access_texts();
		$profile['email_activity_available'] = \WPMediaVerse\Services\EmailService::any_type_enabled();

		/**
		 * Filters the profile data returned by the profile service.
		 *
		 * @since 1.0.0
		 *
		 * @param array $profile Profile data.
		 * @param int   $user_id User ID.
		 */
		return apply_filters( 'mvs_profile_data', $profile, $user_id );
	}

	/**
	 * Update profile fields for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int   $user_id User ID.
	 * @param array $fields  Associative array of field => value.
	 * @return true|\WP_Error True on success or WP_Error.
	 */
	public function update_profile( int $user_id, array $fields ) {
		/**
		 * Filters the profile fields before saving.
		 *
		 * @since 1.0.0
		 *
		 * @param array $fields  Fields being updated.
		 * @param int   $user_id User ID.
		 */
		$fields = apply_filters( 'mvs_profile_update_fields', $fields, $user_id );

		// A field the community plugin owns is edited there, never here - two
		// writers to one name is how the two profiles drifted apart. Dropped
		// server-side so a direct REST call cannot fight the community plugin.
		$fields = array_diff_key( $fields, array_flip( self::community_profile( $user_id )['fields'] ) );

		$userdata = array( 'ID' => $user_id );

		foreach ( $fields as $key => $value ) {
			if ( ! in_array( $key, self::ALLOWED_FIELDS, true ) ) {
				continue;
			}
			$userdata[ $key ] = sanitize_text_field( $value );
		}

		// Bio/description can have more content.
		if ( isset( $fields['description'] ) ) {
			// wp_update_user() saves meta through update_user_meta(), which unslashes: slash it so a typed backslash stays.
			$userdata['description'] = wp_slash( \WPMediaVerse\Core\TemplateHelpers::plain_text_to_save( (string) $fields['description'] ) );
		}

		// User-level privacy settings (DM access, online-status visibility) are
		// stored as user meta, validated against the allowed value set.
		$meta_updated = false;
		foreach ( self::META_FIELDS as $field => $meta_key ) {
			if ( ! isset( $fields[ $field ] ) ) {
				continue;
			}
			$value = sanitize_key( (string) $fields[ $field ] );
			if ( ! in_array( $value, self::META_VALUES[ $field ], true ) ) {
				continue;
			}
			// A member may narrow the site setting, never widen it: a looser
			// choice is stored as the site's own level, so "Saved" is true.
			if ( 'dm_access' === $field ) {
				$value = \WPMediaVerse\Core\Plugin::resolve_privacy_ceiling( (string) get_option( 'mvs_dm_access', 'everyone' ), $value, self::DM_RANK );
			}
			update_user_meta( $user_id, $meta_key, $value );
			$meta_updated = true;
		}

		if ( count( $userdata ) <= 1 ) {
			// Nothing for wp_update_user — but a meta-only update still succeeded.
			if ( $meta_updated ) {
				return true;
			}
			return new \WP_Error( 'mvs_no_fields', __( 'No valid fields to update.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$result = wp_update_user( $userdata );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		/**
		 * Fires after a user profile is updated via MVS.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $user_id User ID.
		 * @param array $fields  Fields that were updated.
		 */
		do_action( 'mvs_profile_updated', $user_id, $fields );

		return true;
	}

	/**
	 * "Who can message you" values a member may pick on this site: the site
	 * setting and everything stricter.
	 *
	 * @since 2.6.0
	 * @return string[]
	 */
	public static function dm_access_choices(): array {
		$site  = (string) get_option( 'mvs_dm_access', 'everyone' );
		$index = array_search( $site, self::DM_RANK, true );

		// Unknown site value fails closed, like resolve_privacy_ceiling().
		return array_slice( self::DM_RANK, false === $index ? count( self::DM_RANK ) - 1 : (int) $index );
	}

	/**
	 * The member's "who can message you" as the site enforces it.
	 *
	 * @since 2.6.0
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public static function effective_dm_access( int $user_id ): string {
		return \WPMediaVerse\Core\Plugin::resolve_privacy_ceiling(
			(string) get_option( 'mvs_dm_access', 'everyone' ),
			get_user_meta( $user_id, self::META_FIELDS['dm_access'], true ),
			self::DM_RANK
		);
	}

	/**
	 * Labels for the "who can message you" choices this site allows.
	 *
	 * @since 2.6.0
	 * @return array<string,string> value => label.
	 */
	public static function dm_access_options(): array {
		return array_column( self::dm_access_texts(), 'label', 'value' );
	}

	/**
	 * One plain sentence per "who can message you" choice, shown under the
	 * picker for the selected choice. Who still reaches Message requests
	 * differs per choice (see can_message()), and a long option label is cut
	 * off in a closed picker on a phone, so the rule lives here.
	 *
	 * @since 2.6.3
	 * @return array<string,string> value => hint.
	 */
	public static function dm_access_hints(): array {
		return array_column( self::dm_access_texts(), 'hint', 'value' );
	}

	/**
	 * Label and hint for each "who can message you" choice this site allows,
	 * in one table so the two never list different choices.
	 *
	 * @return array<int,array{value:string,label:string,hint:string}>
	 */
	private static function dm_access_texts(): array {
		$texts = array(
			'everyone'  => array( __( 'Everyone', 'wpmediaverse' ), __( 'Any member can message you.', 'wpmediaverse' ) ),
			'followers' => array( __( 'People who follow you', 'wpmediaverse' ), __( 'People who follow you can message you. Anyone else can send a message request.', 'wpmediaverse' ) ),
			'mutual'    => array( __( 'People you follow back', 'wpmediaverse' ), __( 'People you follow back can message you. Your other followers can send a message request.', 'wpmediaverse' ) ),
			'nobody'    => array( __( 'No one', 'wpmediaverse' ), __( 'No one can message you, and replies in your existing chats stop too.', 'wpmediaverse' ) ),
		);

		$rows = array();
		foreach ( self::dm_access_choices() as $value ) {
			if ( isset( $texts[ $value ] ) ) {
				$rows[] = array(
					'value' => $value,
					'label' => $texts[ $value ][0],
					'hint'  => $texts[ $value ][1],
				);
			}
		}
		return $rows;
	}

	/**
	 * The community plugin's profile editor, when one owns the member's name.
	 *
	 * One profile editor per field: when a community plugin (BuddyPress with
	 * Extended Profiles) already edits the member's name, MediaVerse links to
	 * it instead of offering a second form that writes the same field. Bio,
	 * avatar and the MediaVerse-only settings stay here.
	 *
	 * @since 2.6.0
	 *
	 * @param int $user_id User ID.
	 * @return array{url:string,label:string,fields:string[]} Empty url = no deferral.
	 */
	public static function community_profile( int $user_id ): array {
		$profile = array(
			'url'    => '',
			'label'  => '',
			'fields' => array(),
		);

		if ( $user_id && function_exists( 'bp_is_active' ) && bp_is_active( 'xprofile' ) ) {
			$url = function_exists( 'bp_members_get_user_url' ) && function_exists( 'bp_members_get_path_chunks' )
				? bp_members_get_user_url( $user_id, bp_members_get_path_chunks( array( bp_get_profile_slug(), 'edit' ) ) )
				: trailingslashit( (string) bp_core_get_user_domain( $user_id ) ) . 'profile/edit/';

			$profile = array(
				'url'    => (string) $url,
				'label'  => __( 'Edit your community profile', 'wpmediaverse' ),
				'fields' => array( 'first_name', 'last_name', 'display_name' ),
			);
		}

		/**
		 * Filters which profile fields a community plugin owns.
		 *
		 * Return `url` + `label` + `fields` to have MediaVerse's profile forms
		 * hide those fields, link to the community editor, and refuse to save
		 * them. Return an empty `url` to edit everything in MediaVerse.
		 *
		 * @since 2.6.0
		 *
		 * @param array $profile { url, label, fields } - fields are ProfileService::ALLOWED_FIELDS keys.
		 * @param int   $user_id User ID.
		 */
		$profile = (array) apply_filters( 'mvs_community_profile', $profile, $user_id );

		$url = isset( $profile['url'] ) ? (string) $profile['url'] : '';

		return array(
			'url'    => $url,
			'label'  => '' === $url ? '' : ( (string) ( $profile['label'] ?? '' ) ?: __( 'Edit your community profile', 'wpmediaverse' ) ),
			// No link, no deferral: hiding a field with nowhere to edit it would
			// leave the member unable to change their name at all.
			'fields' => '' !== $url ? array_values( array_intersect( (array) ( $profile['fields'] ?? array() ), self::ALLOWED_FIELDS ) ) : array(),
		);
	}

	/**
	 * The photo types an avatar may be: the owner's image types that every browser shows as is.
	 *
	 * @since 2.8.0
	 *
	 * @param int $user_id Member.
	 * @return string[]
	 */
	public static function avatar_types( int $user_id = 0 ): array {
		$types = array_values( array_intersect( array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), \WPMediaVerse\Core\SettingsHelper::get_allowed_file_types() ) );

		/**
		 * Filters the allowed MIME types for avatar uploads.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $types   Allowed MIME types.
		 * @param int      $user_id User ID.
		 */
		return (array) apply_filters( 'mvs_avatar_allowed_types', $types, $user_id );
	}

	/**
	 * The largest avatar, in bytes: 2 MB unless filtered, never above the member's upload limit.
	 *
	 * @since 2.8.0
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	public static function avatar_max_size( int $user_id = 0 ): int {
		/**
		 * Filters the maximum avatar file size, in bytes.
		 *
		 * Capped by the member's upload size limit.
		 *
		 * @since 1.0.0
		 *
		 * @param int $bytes   Default 2 MB.
		 * @param int $user_id Member uploading.
		 */
		return min( (int) apply_filters( 'mvs_avatar_max_size', 2 * MB_IN_BYTES, $user_id ), \WPMediaVerse\Core\SettingsHelper::get_max_upload_size( $user_id ) );
	}

	/**
	 * The one hint under every avatar picker, from the same values the upload checks.
	 *
	 * @since 2.8.0
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public static function avatar_hint( int $user_id = 0 ): string {
		$names = array(
			'image/jpeg' => 'JPEG',
			'image/png'  => 'PNG',
			'image/gif'  => 'GIF',
			'image/webp' => 'WebP',
		);
		$types = array_map( static fn( $mime ) => $names[ $mime ] ?? strtoupper( (string) preg_replace( '#^image/#', '', $mime ) ), self::avatar_types( $user_id ) );
		return sprintf(
			/* translators: 1: file types, e.g. "JPEG, PNG", 2: size limit, e.g. "2 MB". */
			__( '%1$s. Max %2$s.', 'wpmediaverse' ),
			implode( ', ', $types ),
			size_format( self::avatar_max_size( $user_id ) )
		);
	}

	/**
	 * Upload and set a custom avatar for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int   $user_id User ID.
	 * @param array $file    $_FILES array item.
	 * @return int|\WP_Error Attachment ID or WP_Error.
	 */
	public function upload_avatar( int $user_id, array $file ) {
		$allowed_types = self::avatar_types( $user_id );

		// Judged by the file's CONTENT like every other upload, never by its name.
		$mime = \WPMediaVerse\Core\MediaTypes::canonical_mime( \WPMediaVerse\Core\MediaTypes::sniff( (string) ( $file['tmp_name'] ?? '' ), (string) ( $file['name'] ?? '' ) ) );
		if ( '' === $mime || ! in_array( $mime, $allowed_types, true ) ) {
			return new \WP_Error(
				'mvs_invalid_avatar_type',
				/* translators: %s: the accepted types and size, e.g. "JPEG, PNG. Max 2 MB." */
				sprintf( __( 'This file cannot be an avatar. Use: %s', 'wpmediaverse' ), self::avatar_hint( $user_id ) ),
				array( 'status' => 400 )
			);
		}

		// The same doors as every other file a member sends: the host's say, an image that is safe to open, and the
		// member's storage limit.
		$mvs_uploads = \WPMediaVerse\Core\Plugin::container()->get( 'upload' );
		$mvs_size    = (int) filesize( (string) ( $file['tmp_name'] ?? '' ) );
		$mvs_limit   = \WPMediaVerse\Core\Plugin::container()->has( 'storage_limit' ) ? \WPMediaVerse\Core\Plugin::container()->get( 'storage_limit' ) : null;
		$mvs_refusal = $mvs_uploads->host_refusal( $file, $user_id, array( '_avatar' => true ) )
			?? $mvs_uploads->reject_hostile_image( (string) ( $file['tmp_name'] ?? '' ), $mime )
			?? ( $mvs_limit ? $mvs_limit->check( $user_id, $mvs_size ) : null );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		$max_size = self::avatar_max_size( $user_id );
		if ( $mvs_size > $max_size ) {
			return new \WP_Error(
				'mvs_avatar_too_large',
				sprintf(
					/* translators: %s: maximum file size */
					__( 'Avatar file is too large. Maximum size is %s.', 'wpmediaverse' ),
					size_format( $max_size )
				),
				array( 'status' => 413 )
			);
		}

		// Same privacy rule as every photo: the upright view kept, the location dropped.
		$mvs_uploads->apply_exif_orientation( (string) $file['tmp_name'], $mime );
		if ( get_option( 'mvs_strip_exif', true ) ) {
			$mvs_uploads->strip_exif( (string) $file['tmp_name'] );
		}
		$refused = ImageMetadataStripper::refusal( (string) $file['tmp_name'], (string) $mime );
		if ( $refused ) {
			return $refused;
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';

		// Name the file for what it IS: a real JPEG called avatar.php would otherwise be stopped by WordPress's own
		// name check and answered as a server error. The type was already judged by content above.
		$ext = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
		);
		if ( isset( $ext[ $mime ] ) ) {
			$file['name'] = sanitize_file_name( pathinfo( (string) ( $file['name'] ?? 'avatar' ), PATHINFO_FILENAME ) . '.' . $ext[ $mime ] );
		}

		// Handle upload.
		$upload = wp_handle_upload( $file, array( 'test_form' => false ) );

		if ( isset( $upload['error'] ) ) {
			return new \WP_Error( 'mvs_avatar_upload_failed', $upload['error'], array( 'status' => 400 ) );
		}

		// Create attachment.
		$attachment_id = wp_insert_attachment(
			array(
				'post_title'     => sprintf( 'MVS Avatar - User %d', $user_id ),
				'post_author'    => $user_id,
				'post_mime_type' => $upload['type'],
				'post_status'    => 'inherit',
			),
			$upload['file']
		);

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		// Generate metadata (thumbnails).
		$metadata = \WPMediaVerse\Services\UploadService::quiet(
			static function () use ( $attachment_id, $upload ) {
				return wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
			}
		);
		wp_update_attachment_metadata( $attachment_id, $metadata );

		self::delete_avatar_file( $this->get_custom_avatar_id( $user_id ), $user_id );

		// Store new avatar.
		update_user_meta( $user_id, self::AVATAR_META_KEY, $attachment_id );

		/**
		 * Fires after a custom avatar is uploaded.
		 *
		 * @since 1.0.0
		 *
		 * @param int $user_id       User ID.
		 * @param int $attachment_id Attachment ID.
		 */
		do_action( 'mvs_avatar_uploaded', $user_id, $attachment_id );

		return $attachment_id;
	}

	/**
	 * Delete a member's avatar file, only when it is their own attachment on this site.
	 *
	 * The avatar meta is network-wide on multisite and can name any id, so the file goes only on the site that
	 * holds it, as theirs; anything else stays.
	 *
	 * @param int $attachment_id Attachment the avatar meta names.
	 * @param int $user_id       Member.
	 * @return bool Whether a file was deleted.
	 */
	public static function delete_avatar_file( int $attachment_id, int $user_id ): bool {
		$file = $attachment_id ? get_post( $attachment_id ) : null;
		if ( ! $file || 'attachment' !== $file->post_type || (int) $file->post_author !== $user_id ) {
			return false;
		}
		return (bool) wp_delete_attachment( $attachment_id, true );
	}

	/**
	 * Delete the custom avatar for a user (reverts to Gravatar).
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return bool True if deleted, false if no custom avatar.
	 */
	public function delete_avatar( int $user_id ): bool {
		$attachment_id = $this->get_custom_avatar_id( $user_id );

		if ( ! $attachment_id ) {
			return false;
		}

		self::delete_avatar_file( $attachment_id, $user_id );
		delete_user_meta( $user_id, self::AVATAR_META_KEY );

		/**
		 * Fires after a custom avatar is deleted.
		 *
		 * @since 1.0.0
		 *
		 * @param int $user_id User ID.
		 */
		do_action( 'mvs_avatar_deleted', $user_id );

		return true;
	}

	/**
	 * Whether a member has a real avatar they chose — from anywhere, not just us.
	 *
	 * This answers the question every caller actually has: may I nag this member
	 * to add a profile photo? It does not answer a narrower one — is there a row
	 * in OUR avatar store — because the two stop agreeing the moment another plugin
	 * on the site also provides avatars.
	 *
	 * Measured on the QA site with BuddyNext active, 8 of 8 members who had
	 * uploaded a picture there got `false` from this method while the `avatar`
	 * field beside it in the same REST response served their real photograph.
	 * Anything gating on this — an "upload a profile photo" nudge, a
	 * profile-completion check — asked them for a picture they already had
	 *
	 * It cannot be resolved by inspecting the avatar chain. Core's
	 * `found_avatar` looks like the signal and is not: a plugin that generates
	 * per-member initials sets it too, so on this same site it was `true` for a
	 * member with no avatar of any kind. Nor can the URL be compared against a
	 * known placeholder, because a generated placeholder differs per member.
	 * Only the plugin that owns an avatar knows whether it is a photograph or a
	 * stand-in, so that is who gets asked.
	 *
	 * @since 1.1.0
	 * @since 2.4.0 Added the `mvs_has_custom_avatar` filter.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_custom_avatar( int $user_id ): bool {
		$has = (bool) $this->get_custom_avatar_id( $user_id );

		/**
		 * Whether this member has an avatar they chose.
		 *
		 * For avatar providers other than MediaVerse. Answer true only for a
		 * picture the MEMBER supplied — never for a site default or a generated
		 * placeholder, or every consumer of this flag stops being able to tell
		 * the difference and no one is ever asked for a photo again.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $has     True if MediaVerse's own avatar store has one.
		 * @param int  $user_id User ID.
		 */
		return (bool) apply_filters( 'mvs_has_custom_avatar', $has, $user_id );
	}

	/**
	 * Whether this member shows a picture of their own: one uploaded here, or a real Gravatar.
	 *
	 * WordPress reports an avatar as found for every member with an email, so it cannot tell a Gravatar from the
	 * grey placeholder. For a member with no uploaded avatar, on a site that shows Gravatars, Gravatar is asked once
	 * with d=404 and the answer kept for a week. A site that shows no avatars, an avatar provider other than
	 * Gravatar, or a failed request all count as "has one": never ask a member for something we cannot see. A failed
	 * request is kept for an hour, so a host that cannot reach Gravatar does not wait on it every page load.
	 *
	 * @since 2.8.0
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function has_avatar( int $user_id ): bool {
		if ( $this->has_custom_avatar( $user_id ) || ! get_option( 'show_avatars' ) ) {
			return true;
		}
		$url = (string) get_avatar_url( $user_id, array( 'default' => '404' ) );
		if ( ! preg_match( '#^https?://([a-z0-9-]+\.)?gravatar\.com/#i', $url ) ) {
			return true;
		}
		$cached = get_user_meta( $user_id, self::GRAVATAR_META, true );
		if ( is_array( $cached ) && isset( $cached['found'], $cached['at'] ) && (int) $cached['at'] > time() - (int) ( $cached['ttl'] ?? WEEK_IN_SECONDS ) ) {
			return (bool) $cached['found'];
		}
		$response = wp_remote_head( $url, array( 'timeout' => 3 ) );
		$code     = (int) wp_remote_retrieve_response_code( $response );
		$known    = 200 === $code || 404 === $code;
		// Unknown counts as found (do not nag) and is asked again after an hour.
		$found = 404 !== $code;
		update_user_meta(
			$user_id,
			self::GRAVATAR_META,
			array(
				'found' => $found,
				'at'    => time(),
				'ttl'   => $known ? WEEK_IN_SECONDS : HOUR_IN_SECONDS,
			)
		);
		return $found;
	}

	/**
	 * Get the custom avatar attachment ID.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return int Attachment ID or 0.
	 */
	public function get_custom_avatar_id( int $user_id ): int {
		$id = (int) get_user_meta( $user_id, self::AVATAR_META_KEY, true );

		// The meta is network-wide on multisite: a picture held by another site is missing here, not gone.
		if ( $id && ! wp_attachment_is_image( $id ) ) {
			return 0;
		}

		return $id;
	}

	/**
	 * Get the custom avatar URL.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @param int $size    Avatar size in pixels.
	 * @return string|false URL or false if no custom avatar.
	 */
	public function get_custom_avatar_url( int $user_id, int $size = 96 ) {
		$attachment_id = $this->get_custom_avatar_id( $user_id );

		if ( ! $attachment_id ) {
			return false;
		}

		// Find best matching thumbnail size.
		$url = wp_get_attachment_image_url( $attachment_id, array( $size, $size ) );

		if ( ! $url ) {
			$url = wp_get_attachment_url( $attachment_id );
		}

		return $url ? set_url_scheme( $url ) : false;
	}

	/**
	 * Filter avatar data to use custom avatar when available.
	 *
	 * Hooks into `pre_get_avatar_data` so all `get_avatar()` and
	 * `get_avatar_url()` calls automatically serve the custom avatar.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args        Avatar data arguments.
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post, or WP_Comment.
	 * @return array Modified arguments.
	 */
	public function filter_avatar_data( array $args, $id_or_email ): array {
		$user_id = $this->resolve_user_id( $id_or_email );

		if ( ! $user_id ) {
			return $args;
		}

		$size = ! empty( $args['size'] ) ? (int) $args['size'] : 96;

		$attachment_id = $this->get_custom_avatar_id( $user_id );
		if ( $attachment_id ) {
			$url = $this->get_custom_avatar_url( $user_id, $size );
			if ( $url ) {
				$args['url']          = $url;
				$args['found_avatar'] = true;
			}
		}

		/**
		 * MV-scoped avatar seam. Because every get_avatar()/get_avatar_url()
		 * call passes through pre_get_avatar_data, hooking this one filter
		 * lets BuddyNext (or any integration) override the avatar image for a
		 * user everywhere MediaVerse renders it — templates, blocks, and REST
		 * payloads alike — without touching each call site.
		 *
		 * @since 2.0.0
		 *
		 * @param string $url     Current avatar URL (custom or core).
		 * @param int    $user_id Resolved user ID.
		 * @param int    $size    Requested avatar size in px.
		 */
		$filtered = (string) apply_filters(
			'mvs_user_avatar_url',
			isset( $args['url'] ) ? (string) $args['url'] : '',
			$user_id,
			$size
		);
		if ( '' !== $filtered ) {
			$args['url']          = $filtered;
			$args['found_avatar'] = true;
		}

		return $args;
	}

	/**
	 * Filter avatar URL as a fallback for plugins that bypass pre_get_avatar_data.
	 *
	 * @since 1.1.0
	 *
	 * @param string $url         Current avatar URL.
	 * @param mixed  $id_or_email User ID, email, or object.
	 * @param array  $args        Avatar arguments.
	 * @return string Modified URL.
	 */
	public function filter_avatar_url( string $url, $id_or_email, $args ): string {
		$user_id = $this->resolve_user_id( $id_or_email );

		if ( ! $user_id ) {
			return $url;
		}

		$size       = ! empty( $args['size'] ) ? (int) $args['size'] : 96;
		$custom_url = $this->get_custom_avatar_url( $user_id, $size );
		if ( $custom_url ) {
			$url = $custom_url;
		}

		// Same MV-scoped avatar seam as filter_avatar_data(), applied on the
		// direct get_avatar_url filter so BuddyNext wins on both code paths.
		/** This filter is documented in includes/Services/ProfileService.php */
		return (string) apply_filters( 'mvs_user_avatar_url', $url, $user_id, $size );
	}

	/**
	 * The MVS custom-avatar URL for a BuddyPress avatar request, or false.
	 *
	 * Only user avatars — a group or blog avatar is left untouched.
	 *
	 * @since 2.4.0
	 *
	 * @param mixed $params BP avatar params array.
	 * @return string|false
	 */
	private function bp_custom_avatar_url( $params ) {
		if ( ! is_array( $params ) || 'user' !== (string) ( $params['object'] ?? 'user' ) ) {
			return false;
		}

		$user_id = (int) ( $params['item_id'] ?? 0 );
		if ( ! $user_id ) {
			return false;
		}

		$size = (int) ( $params['width'] ?? ( $params['height'] ?? 96 ) );
		$url  = $this->get_custom_avatar_url( $user_id, $size ?: 96 );
		if ( ! $url ) {
			return false;
		}

		/** This filter is documented in includes/Services/ProfileService.php */
		return (string) apply_filters( 'mvs_user_avatar_url', $url, $user_id, $size ?: 96 );
	}

	/**
	 * Serve the MVS custom avatar through BuddyPress's URL filter.
	 *
	 * @since 2.4.0
	 *
	 * @param string $url    BP-resolved avatar URL.
	 * @param mixed  $params BP avatar params.
	 * @return string
	 */
	public function filter_bp_avatar_url( $url, $params ): string {
		$mvs = $this->bp_custom_avatar_url( $params );
		return $mvs ? $mvs : (string) $url;
	}

	/**
	 * Serve the MVS custom avatar through BuddyPress's HTML filter by swapping the
	 * <img src> to it, preserving BP's own classes and dimensions.
	 *
	 * @since 2.4.0
	 *
	 * @param string $html   BP-built <img> markup.
	 * @param mixed  $params BP avatar params.
	 * @return string
	 */
	public function filter_bp_avatar_html( $html, $params ): string {
		$mvs = $this->bp_custom_avatar_url( $params );
		if ( ! $mvs || ! is_string( $html ) || false === strpos( $html, '<img' ) ) {
			return (string) $html;
		}

		// Swap the src (and drop a now-stale srcset) on the first <img>.
		$html = preg_replace( '/(\bsrc=)([\'"]).*?\2/i', '${1}${2}' . esc_url( $mvs ) . '${2}', $html, 1 );
		$html = preg_replace( '/\ssrcset=([\'"]).*?\1/i', '', (string) $html, 1 );

		return (string) $html;
	}

	/**
	 * Resolve a user ID from various input types.
	 *
	 * @since 1.1.0
	 *
	 * @param mixed $id_or_email User ID, email, WP_User, WP_Post, or WP_Comment.
	 * @return int User ID or 0.
	 */
	private function resolve_user_id( $id_or_email ): int {
		if ( is_numeric( $id_or_email ) ) {
			return (int) $id_or_email;
		}

		if ( $id_or_email instanceof \WP_User ) {
			return $id_or_email->ID;
		}

		if ( $id_or_email instanceof \WP_Post ) {
			return (int) $id_or_email->post_author;
		}

		if ( $id_or_email instanceof \WP_Comment ) {
			if ( ! empty( $id_or_email->user_id ) ) {
				return (int) $id_or_email->user_id;
			}
			// Fall through to email lookup.
			$id_or_email = $id_or_email->comment_author_email;
		}

		if ( is_string( $id_or_email ) && is_email( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
			return $user ? $user->ID : 0;
		}

		return 0;
	}
}
