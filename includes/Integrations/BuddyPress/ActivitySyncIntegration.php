<?php
/**
 * ActivitySyncIntegration — activity recording and sync for BuddyPress.
 *
 * Handles recording upload activities, syncing media comments to activity
 * comments, reassigning activities to groups, and updating activities when
 * media is added to albums.
 *
 * @package WPMediaVerse\Integrations\BuddyPress
 */

namespace WPMediaVerse\Integrations\BuddyPress;

defined( 'ABSPATH' ) || exit;


/**
 * Records and manages BuddyPress activity entries for WPMediaVerse media events.
 */
class ActivitySyncIntegration {

	/**
	 * Media IDs that already had activity recorded via mvs_media_uploaded.
	 *
	 * @var array<int, bool>
	 */
	private $recorded_uploads = array();

	/**
	 * Whether UploadService is currently processing an upload.
	 *
	 * Set by mvs_before_media_insert, cleared by mvs_media_uploaded.
	 *
	 * @var bool
	 */
	private $upload_in_progress = false;

	/**
	 * Static flag — prevents re-entry when bp_activity_new_comment fires hooks.
	 *
	 * @var bool
	 */
	private static $posting_to_activity = false;

	/**
	 * Comment meta holding the ID of the activity comment that mirrors a media comment.
	 */
	public const ACTIVITY_COMMENT_META = '_mvs_bp_activity_comment_id';

	/**
	 * Register all activity sync hooks.
	 */
	public function init(): void {
		if ( ! function_exists( 'buddypress' ) || ! bp_is_active( 'activity' ) ) {
			return;
		}

		add_action( 'mvs_before_media_insert', array( $this, 'mark_upload_in_progress' ) );
		add_action( 'mvs_media_uploaded', array( $this, 'flag_activity_upload' ), 5 );
		add_action( 'mvs_media_uploaded', array( $this, 'record_upload_activity' ) );
		add_action( 'mvs_held_upload_published', array( $this, 'record_upload_activity' ) );
		add_action( 'mvs_media_before_delete', array( $this, 'remember_activity_of_deleted_media' ) );
		add_action( 'mvs_media_deleted', array( $this, 'clean_activities_for_media' ), 10, 2 );
		add_action( 'mvs_comment_created', array( $this, 'sync_media_comment_to_activity' ), 10, 5 );
		add_action( 'delete_comment', array( $this, 'delete_mirrored_activity_comment' ), 10, 2 );
		add_filter( 'wp_update_comment_data', array( $this, 'remove_mirror_on_edit' ), 10, 2 );
		add_action( 'mvs_album_items_added', array( $this, 'update_activity_with_album' ), 10, 4 );
		add_action( 'mvs_media_group_assigned', array( $this, 'reassign_activity_to_group' ), 10, 2 );
		add_action( 'mvs_media_privacy_changed', array( $this, 'sync_activity_privacy' ), 10, 3 );
		add_action( 'bp_register_activity_actions', array( $this, 'register_activity_actions' ) );
	}

	/**
	 * Map a single privacy value to BP activity `hide_sitewide`.
	 *
	 * Only `private` (level 80) flips hide_sitewide. Members / Friends /
	 * Group / Custom rely on `ActivityPrivacyFilter`'s viewer-side WHERE
	 * filter to gate per-viewer access; setting hide_sitewide=1 for them
	 * would over-restrict (members-level activities would be invisible to
	 * everyone, including the logged-in members the level is named for).
	 *
	 * Defense in depth: even with the JOIN filter active, private gets
	 * hide_sitewide=1 so admin tools / future BP query paths that bypass
	 * the filter still hide private activities by default.
	 *
	 * @since 1.2.1
	 *
	 * @param string $privacy Privacy value (public|members|private|friends|group|custom).
	 * @return bool True when hide_sitewide should be set.
	 */
	public static function privacy_to_hide_sitewide( string $privacy ): bool {
		return 'private' === $privacy;
	}

	/**
	 * Map a WPMV privacy slug to a numeric level — same scheme as rtMedia's
	 * `rtmedia_privacy` so future rtMedia → WPMV imports preserve intent and
	 * any third-party integration that already speaks this dialect works.
	 *
	 * Stored as `_mvs_activity_privacy` BP activity meta on every activity
	 * we insert, alongside `_mvs_media_ids`. 1.2.1 only WRITES this — the
	 * matching viewer-side SQL filter (compare level to viewer's relationship
	 * to author, hide friends-only from non-friends, etc.) lands in 1.3.0.
	 * Until then `hide_sitewide` carries the visibility weight: any
	 * non-public level → hidden everywhere except the author. The meta is
	 * additive insurance so 1.3.0's filter has the data on day one for
	 * every activity created since 1.2.1.
	 *
	 * @since 1.2.1
	 *
	 * @param string $privacy WPMV privacy slug.
	 * @return int            Numeric level (0 public, 20 members, 40 friends, 60 group, 80 private, 90 custom).
	 */
	public static function privacy_to_level( string $privacy ): int {
		// Canonical implementation lives in Services\PrivacyService — this is
		// general privacy logic, not a BuddyPress concern. Kept as an alias
		// rather than renamed: it is a public static and Production Rule 2
		// forbids removing one without an alias for two majors.
		return \WPMediaVerse\Services\PrivacyService::privacy_to_level( $privacy );
	}

	/**
	 * Effective WPMV privacy slug for a single media — most-restrictive of
	 * (media privacy, parent album privacy). Mirrors `should_hide_for_media`
	 * but returns the slug, not just the binary.
	 *
	 * @since 1.2.1
	 */
	public static function effective_privacy_for_media( int $media_id ): string {
		// Canonical implementation lives in Services\PrivacyService. Alias
		// retained per Production Rule 2 (public static, no removal without
		// two majors of deprecation).
		return \WPMediaVerse\Services\PrivacyService::effective_privacy_for_media( $media_id );
	}

	/**
	 * Effective WPMV privacy slug across a batch — most-restrictive wins.
	 *
	 * @since 1.2.1
	 *
	 * @param int[] $media_ids Media IDs.
	 */
	public static function effective_privacy_for_batch( array $media_ids ): string {
		$worst = 'public';
		foreach ( $media_ids as $mid ) {
			$slug = self::effective_privacy_for_media( (int) $mid );
			if ( self::privacy_to_level( $slug ) > self::privacy_to_level( $worst ) ) {
				$worst = $slug;
			}
		}
		return $worst;
	}

	/**
	 * Effective hide_sitewide for a single media — considers BOTH media privacy
	 * AND its parent album's privacy. Most-restrictive wins.
	 *
	 * If the media belongs to an album and the album is non-public, the activity
	 * is hidden even when the media itself is public. Same for the inverse.
	 *
	 * @since 1.2.1
	 *
	 * @param int $media_id Media ID (or album ID — albums + media share the table).
	 * @return bool
	 */
	public static function should_hide_for_media( int $media_id ): bool {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		$media_privacy = (string) $repo->get( $media_id, 'privacy' );
		if ( self::privacy_to_hide_sitewide( $media_privacy ) ) {
			return true;
		}

		// Album privacy is post meta on the album (AlbumService::get_privacy()).
		// Reading mvs_media_index at media_id = <album post ID> would be wrong: on
		// most sites that ID belongs to an unrelated photo, so a public album
		// could hide the activity (or a private one show it) on that photo's
		// privacy.
		$album_id = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->album_of( $media_id );
		if ( $album_id > 0 ) {
			$album_privacy = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( $album_id );
			if ( self::privacy_to_hide_sitewide( $album_privacy ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Effective hide_sitewide across a batch of media — short-circuits on
	 * the first non-public sibling (or non-public album).
	 *
	 * @since 1.2.1
	 *
	 * @param int[] $media_ids Media IDs in the batch.
	 * @return bool
	 */
	public static function should_hide_for_batch( array $media_ids ): bool {
		if ( empty( $media_ids ) ) {
			return false;
		}

		$repo  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$batch = $repo->get_batch( $media_ids );

		$album_ids = array();
		foreach ( $batch as $row ) {
			$row_privacy = isset( $row['privacy'] ) ? (string) $row['privacy'] : '';
			if ( self::privacy_to_hide_sitewide( $row_privacy ) ) {
				return true;
			}
			if ( ! empty( $row['album_id'] ) ) {
				$album_ids[ (int) $row['album_id'] ] = true;
			}
		}

		if ( ! empty( $album_ids ) ) {
			// Album privacy from the album's post meta, as in should_hide_for_media();
			// one primed meta query for the distinct albums, not one per album.
			$album_ids = array_keys( $album_ids );
			update_postmeta_cache( $album_ids );
			$albums = \WPMediaVerse\Core\Plugin::container()->get( 'albums' );
			foreach ( $album_ids as $album_id ) {
				if ( self::privacy_to_hide_sitewide( $albums->get_privacy( (int) $album_id ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Register custom activity actions so they appear in BP filter dropdown.
	 */
	public function register_activity_actions(): void {
		bp_activity_set_action(
			'wpmediaverse',
			'mvs_media_upload',
			__( 'Media Uploads', 'wpmediaverse' ),
			array( $this, 'format_activity_action_upload' ),
			__( 'Media Uploads', 'wpmediaverse' ),
			array( 'activity', 'member', 'group' )
		);

		// Register the same type under groups component so group-scoped uploads format correctly.
		if ( bp_is_active( 'groups' ) ) {
			bp_activity_set_action(
				'groups',
				'mvs_media_upload',
				__( 'Group Media Uploads', 'wpmediaverse' ),
				array( $this, 'format_activity_action_upload' ),
				__( 'Group Media Uploads', 'wpmediaverse' ),
				array( 'activity', 'member', 'group' )
			);
		}

		bp_activity_set_action(
			'wpmediaverse',
			'mvs_comment',
			__( 'Media Comments', 'wpmediaverse' ),
			array( $this, 'format_activity_action_comment' ),
			__( 'Media Comments', 'wpmediaverse' ),
			array( 'activity', 'member' )
		);
	}

	/**
	 * Format the upload activity action string.
	 *
	 * @param string $action   Existing action string.
	 * @param object $activity Activity object.
	 * @return string
	 */
	public function format_activity_action_upload( $action, $activity ) {
		// Multi-image activity posts (via activity form) use bp_activity type 'activity_update',
		// not 'mvs_media_upload', so this only handles single-upload activities.

		// For group-scoped activities, item_id is the group ID and secondary_item_id is the media ID.
		// For personal activities, item_id is the media ID.
		$is_group = ( 'groups' === $activity->component && $activity->secondary_item_id > 0 );
		$media_id = $is_group ? (int) $activity->secondary_item_id : (int) $activity->item_id;

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			// Always return a valid action string — empty strings crash BP Nouveau's strpos().
			$user_link = bp_core_get_userlink( $activity->user_id );
			return $user_link
				// translators: %s: linked user name.
				? sprintf( __( '%s uploaded new media', 'wpmediaverse' ), $user_link )
				: __( 'A member uploaded new media', 'wpmediaverse' );
		}
		$file_type  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_type' );
		$type_label = MediaDisplayHelper::get_media_type_label( $file_type );
		$user_link  = bp_core_get_userlink( $activity->user_id );

		// Build group context suffix if applicable.
		$group_suffix = '';
		if ( $is_group && function_exists( 'groups_get_group' ) ) {
			$group = groups_get_group( (int) $activity->item_id );
			if ( $group && ! empty( $group->name ) ) {
				$group_link   = '<a href="' . esc_url( MediaDisplayHelper::group_url( $group ) ) . '">' . esc_html( $group->name ) . '</a>';
				$group_suffix = sprintf(
					/* translators: %s: group link */
					__( ' in the group %s', 'wpmediaverse' ),
					$group_link
				);
			}
		}

		// Check if this media belongs to an album.
		$album_id = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->album_of( $media_id );
		if ( $album_id ) {
			$album = get_post( $album_id );
			if ( $album && 'mvs_album' === $album->post_type ) {
				$album_link = '<a href="' . esc_url( get_permalink( $album_id ) ) . '">' . esc_html( $album->post_title ) . '</a>';
				return sprintf(
					/* translators: 1: user link, 2: media type, 3: album link */
					__( '%1$s uploaded a new %2$s to album %3$s', 'wpmediaverse' ),
					$user_link,
					esc_html( $type_label ),
					$album_link
				) . $group_suffix;
			}
		}

		// Clean action: "varundubey uploaded a new photo" — no filename/hash.
		return sprintf(
			/* translators: 1: the member who uploaded, 2: media type (photo, video, audio file). */
			__( '%1$s uploaded a new %2$s', 'wpmediaverse' ),
			$user_link,
			esc_html( $type_label )
		) . $group_suffix;
	}

	/**
	 * Format the comment activity action string.
	 *
	 * @param string $action   Existing action string.
	 * @param object $activity Activity object.
	 * @return string
	 */
	public function format_activity_action_comment( $action, $activity ) {
		$media_id = (int) $activity->item_id;
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			$user_link = bp_core_get_userlink( $activity->user_id );
			return $user_link
				// translators: %s: linked user name.
				? sprintf( __( '%s commented on a media item', 'wpmediaverse' ), $user_link )
				: __( 'A member commented on a media item', 'wpmediaverse' );
		}
		$media_title = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'title' ) ?: __( 'Untitled', 'wpmediaverse' );
		return sprintf(
			/* translators: 1: the member who commented, 2: the media item. */
			__( '%1$s commented on %2$s', 'wpmediaverse' ),
			bp_core_get_userlink( $activity->user_id ),
			'<a href="' . esc_url( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $media_id ) ) . '">' . esc_html( $media_title ) . '</a>'
		);
	}

	/**
	 * Mark that UploadService is currently running.
	 *
	 * Called by mvs_before_media_insert (fires before media insert),
	 * so duplicate activity creation is prevented.
	 */
	public function mark_upload_in_progress(): void {
		$this->upload_in_progress = true;
	}

	/**
	 * Flag media uploaded via BP activity form so record_upload_activity skips it.
	 * Also clears the upload_in_progress flag since mvs_media_uploaded has fired.
	 *
	 * @param int $media_id Media post ID.
	 */
	public function flag_activity_upload( int $media_id ): void {
		// Mark as coming through UploadService — prevents duplicate activity.
		$this->recorded_uploads[ $media_id ] = true;
		$this->upload_in_progress            = false;

		// A story never joins an activity post.
		if ( 'story' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'status' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['context'] ) && 'activity' === sanitize_key( wp_unslash( $_GET['context'] ) ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'activity_upload', '1' );
		}

		// Album bulk-upload batch: when the JS dropzone uploads N files in one
		// user action it sets `?album_upload=1` so each individual upload skips
		// per-media activity creation. update_activity_with_album() emits ONE
		// gallery activity for the batch when the album link call lands.
		// Later additions to the album (same album, different user action) do
		// NOT carry the album_upload flag and behave normally.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['album_upload'] ) && '1' === sanitize_key( wp_unslash( $_GET['album_upload'] ) ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'activity_upload', '1' );
		}
	}

	/**
	 * Record activity when media is uploaded.
	 *
	 * Skips if the upload was via the BP activity form (context=activity),
	 * since those are bundled into a single activity post by attach_media_to_activity().
	 *
	 * @param int $media_id Media post ID.
	 */
	public function record_upload_activity( int $media_id ): void {
		if ( defined( 'MVS_RUNNING_TESTS' ) || ! function_exists( 'bp_activity_add' ) || ! bp_is_active( 'activity' ) ) {
			return;
		}

		// Skip conversation-scoped ('dm') attachments. DM uploads are private
		// message content and must never produce an activity / wall entry — this
		// matters in the MediaVerse + BuddyPress standalone deployment where this
		// integration is active (on BuddyNext, BuddyPress is always disabled so
		// this integration never runs at all).
		if ( 'dm' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'privacy' ) ) {
			return;
		}

		// Waiting for a moderator: the entry is written when it is approved (mvs_held_upload_published).
		if ( 'pending' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'moderation_status' ) ) {
			return;
		}

		// A story lives in the stories bar only, never on the wall.
		if ( 'story' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'status' ) ) {
			return;
		}

		// Skip if this media was uploaded via the BP activity form.
		if ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'activity_upload' ) ) {
			return;
		}

		// Skip imported media — their original source activity is preserved and rendered via transform_legacy_media_content().
		if ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'imported_media' ) ) {
			return;
		}

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return;
		}

		// Private uploads leave ZERO public footprint — no BP activity entry
		// at all. hide_sitewide alone isn't enough: BP still surfaces
		// hide_sitewide=1 entries on the author's profile activity tab to
		// any visitor, so the broken thumbnail card leaks. Skip the activity insert entirely; other non-public
		// levels (members/friends/group/custom) keep the activity and rely
		// on `ActivityPrivacyFilter` for viewer-aware gating.
		if ( 'private' === self::effective_privacy_for_media( $media_id ) ) {
			$this->recorded_uploads[ $media_id ] = true;
			return;
		}

		$user_id   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( $media_id );
		$thumbnail = MediaDisplayHelper::get_media_thumbnail_html( $media_id, 'large' );

		// Carousel / gallery post: every image in the group belongs to ONE feed
		// entry, not one each. If a sibling already created the activity, join it
		// and re-render rather than adding another.
		$media_group = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'media_group' );
		if ( '' !== $media_group ) {
			$existing = $this->find_group_activity( $media_group );
			if ( $existing > 0 ) {
				$this->refresh_group_activity( $existing, $media_group );
				\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'bp_activity_id', $existing );
				$this->recorded_uploads[ $media_id ] = true;
				return;
			}
			// No activity yet — fall through and create it, then render the whole
			// group into it below.
		}

		// Build action string at insert time (format callback regenerates on display,
		// but storing it prevents empty-action crashes in BP Nouveau's strpos()).
		$file_type  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_type' );
		$type_label = MediaDisplayHelper::get_media_type_label( $file_type );
		$action_str = sprintf(
			/* translators: 1: the member who uploaded, 2: media type (photo, video, audio file). */
			__( '%1$s uploaded a new %2$s', 'wpmediaverse' ),
			bp_core_get_userlink( $user_id ),
			esc_html( $type_label )
		);

		// Honour media + album privacy at activity creation — non-public media
		// (or media in a non-public album) must not leak the activity card.
		$activity_args = array(
			'user_id'       => $user_id,
			'component'     => 'wpmediaverse',
			'type'          => 'mvs_media_upload',
			'action'        => $action_str,
			'content'       => $thumbnail,
			'item_id'       => $media_id,
			'hide_sitewide' => self::should_hide_for_media( $media_id ),
		);

		// If media belongs to a group, record activity in the group stream.
		$mvs_group_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'group_id' );
		if ( $mvs_group_id > 0 && bp_is_active( 'groups' ) ) {
			$activity_args['component']         = 'groups';
			$activity_args['item_id']           = $mvs_group_id;
			$activity_args['secondary_item_id'] = $media_id;
		}

		$activity_id                         = bp_activity_add( $activity_args );
		$this->recorded_uploads[ $media_id ] = true;

		// Store the activity ID on the media post for easy lookup/updates.
		if ( $activity_id ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'bp_activity_id', $activity_id );
			// Persist the WPMV privacy intent on the activity itself
			// (rtMedia parity). 1.3.0 will read this in a viewer-side
			// query filter; today it's strictly informational.
			$effective = self::effective_privacy_for_media( $media_id );
			bp_activity_update_meta( (int) $activity_id, '_mvs_activity_privacy', $effective );
			bp_activity_update_meta( (int) $activity_id, '_mvs_activity_privacy_level', (string) self::privacy_to_level( $effective ) );

			// First member of a carousel — tag the activity with the group so
			// siblings can find it, and render the group (which is just this
			// item so far, plus the caption).
			if ( '' !== $media_group ) {
				bp_activity_update_meta( (int) $activity_id, '_mvs_media_group', $media_group );
				$this->refresh_group_activity( (int) $activity_id, $media_group );
			}
		}
	}

	/**
	 * Find the activity already representing a carousel group, if any.
	 *
	 * Reads `bp_activity_id` back off the group's members rather than querying
	 * activity meta, because the media rows are the thing we already have
	 * indexed and the first member stores the id the moment it is created.
	 *
	 * @param string $media_group Group key.
	 * @return int Activity ID, or 0 when the group has no activity yet.
	 */
	private function find_group_activity( string $media_group ): int {
		$repo       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$member_ids = $repo->get_group_media_ids( $media_group );

		foreach ( $member_ids as $member_id ) {
			$activity_id = (int) $repo->get( (int) $member_id, 'bp_activity_id' );
			if ( $activity_id > 0 ) {
				return $activity_id;
			}
		}

		return 0;
	}

	/**
	 * Re-render a carousel activity from the full current membership.
	 *
	 * Called on every upload in the group, so the activity always reflects
	 * everything uploaded so far. Rebuilding from scratch rather than appending
	 * makes it order-independent and idempotent: uploads can arrive in any
	 * sequence, a retry cannot double-render an image, and a member removed
	 * later simply disappears on the next pass.
	 *
	 * @param int    $activity_id Activity to update.
	 * @param string $media_group Group key.
	 */
	private function refresh_group_activity( int $activity_id, string $media_group ): void {
		$repo       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$member_ids = array_map( 'intval', $repo->get_group_media_ids( $media_group ) );
		if ( empty( $member_ids ) ) {
			return;
		}

		/**
		 * Filters how many media items one activity post carries.
		 *
		 * One number for both routes into the feed: the BuddyPress composer (its
		 * picker cap and the attach step) and carousel or gallery uploads.
		 *
		 * @since 1.0.0
		 * @since 2.3.0 Also caps carousel uploads, which pass their group key.
		 * @since 2.8.0 The composer passes '' as `$media_group`, so every call has two arguments.
		 *
		 * @param int    $max         Maximum media items. Default 6.
		 * @param string $media_group Carousel group key, or '' on the composer path.
		 */
		$max        = (int) apply_filters( 'mvs_activity_max_media', 6, $media_group );
		$rendered   = array_slice( $member_ids, 0, max( 1, $max ) );
		$thumbnails = '';
		foreach ( $rendered as $member_id ) {
			$thumbnails .= MediaDisplayHelper::get_media_thumbnail_html( $member_id, 'large' );
		}

		// The caption lives on the group's first item — that is the description
		// the member typed once for the whole gallery post. Without this the
		// feed showed thumbnails and no text at all, which was the customer's
		// actual complaint.
		$caption = (string) $repo->get( $member_ids[0], 'description' );
		$content = '' !== trim( $caption )
			? '<div class="mvs-activity-caption">' . wp_kses_post( wpautop( $caption ) ) . '</div>' . $thumbnails
			: $thumbnails;

		$GLOBALS['wpdb']->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			buddypress()->activity->table_name,
			array( 'content' => $content ),
			array( 'id' => $activity_id ),
			array( '%s' ),
			array( '%d' )
		);

		wp_cache_delete( $activity_id, 'bp_activity' );
	}

	/**
	 * Sync the linked BP activity's hide_sitewide when a media's privacy changes.
	 *
	 * Listens on `mvs_media_privacy_changed`. The single-upload path stores
	 * `bp_activity_id` on the media (record_upload_activity); the BP composer
	 * path stores it via attach_media_to_activity. When privacy flips later
	 * (e.g. user edits via the dashboard cog modal), this propagates the
	 * change to the activity row so the site-wide stream stays in sync.
	 *
	 * Composer activities can have multiple attached media — we recompute the
	 * most-restrictive privacy across siblings, not the single new value.
	 *
	 * @since 1.2.1
	 *
	 * @param int    $entity_id   Media OR album ID (they share mvs_media_index).
	 * @param string $new_privacy New privacy.
	 * @param string $old_privacy Previous privacy.
	 */
	public function sync_activity_privacy( int $entity_id, string $new_privacy, string $old_privacy = '' ): void {
		unset( $new_privacy, $old_privacy );

		if ( ! class_exists( '\BP_Activity_Activity' ) ) {
			return;
		}

		// Albums share mvs_media_index with media — detect by post type so we can
		// fan out: every media in this album, plus the album-gallery activity if any.
		if ( 'mvs_album' === get_post_type( $entity_id ) ) {
			$this->sync_album_activities( $entity_id );
			return;
		}

		$this->update_single_activity_hide_sitewide( $entity_id );
	}

	/**
	 * Recompute hide_sitewide for the BP activity linked to a single media.
	 * Considers media + album privacy; for composer activities recomputes
	 * across all attached siblings (a single sibling becoming public must
	 * NOT unhide an activity that still has another non-public attachment).
	 *
	 * @param int $media_id Media ID.
	 */
	private function update_single_activity_hide_sitewide( int $media_id ): void {
		$activity_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'bp_activity_id' );
		if ( $activity_id <= 0 ) {
			return;
		}

		$activity = new \BP_Activity_Activity( $activity_id );
		if ( empty( $activity->id ) ) {
			return;
		}

		// The post takes its most restrictive item, not the one that changed last
		$attached_ids      = $this->activity_media_ids( $activity_id );
		$effective_privacy = count( $attached_ids ) > 1
			? self::effective_privacy_for_batch( $attached_ids )
			: self::effective_privacy_for_media( $media_id );

		$desired_hide = self::privacy_to_hide_sitewide( $effective_privacy );

		// Always refresh the rtMedia-parity meta so 1.3.0's viewer-side
		// filter sees the current intent regardless of hide_sitewide flip.
		bp_activity_update_meta( $activity_id, '_mvs_activity_privacy', $effective_privacy );
		bp_activity_update_meta( $activity_id, '_mvs_activity_privacy_level', (string) self::privacy_to_level( $effective_privacy ) );

		if ( (bool) $activity->hide_sitewide === $desired_hide ) {
			return;
		}

		$activity->hide_sitewide = $desired_hide ? 1 : 0;
		$activity->save();
	}

	/**
	 * Album-privacy change fan-out: update every activity that links into
	 * this album, both per-media upload activities and the bundled gallery
	 * activity (located by `_mvs_album_id` activity meta).
	 *
	 * @param int $album_id Album ID.
	 */
	private function sync_album_activities( int $album_id ): void {
		global $wpdb;

		// 1. Per-media upload activities for media in this album.
		$media_ids = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->media_ids_in_album( (int) $album_id );
		foreach ( $media_ids as $mid ) {
			$this->update_single_activity_hide_sitewide( (int) $mid );
		}

		// 2. The bundled album-gallery activity (emit_album_gallery_activity
		// stores `_mvs_album_id` activity meta when it inserts).
		$gallery_activity_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT activity_id FROM {$wpdb->prefix}bp_activity_meta WHERE meta_key = %s AND meta_value = %s",
				'_mvs_album_id',
				(string) $album_id
			)
		);
		$album_hidden         = self::privacy_to_hide_sitewide( \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( (int) $album_id ) );

		foreach ( $gallery_activity_ids as $aid ) {
			$activity = new \BP_Activity_Activity( (int) $aid );
			if ( empty( $activity->id ) ) {
				continue;
			}

			// Album-gallery activity: any non-public attached media OR a
			// non-public album hides the whole gallery. Compute the
			// effective slug too so the rtMedia-parity meta stays accurate.
			$attached_csv = bp_activity_get_meta( (int) $aid, '_mvs_media_ids', true );
			$attached_ids = $attached_csv ? array_filter( array_map( 'absint', explode( ',', (string) $attached_csv ) ) ) : array();

			$album_privacy_slug = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( (int) $album_id );
			if ( '' === $album_privacy_slug ) {
				$album_privacy_slug = 'public';
			}
			$batch_privacy_slug = ! empty( $attached_ids ) ? self::effective_privacy_for_batch( $attached_ids ) : 'public';
			$effective_privacy  = self::privacy_to_level( $album_privacy_slug ) >= self::privacy_to_level( $batch_privacy_slug )
				? $album_privacy_slug
				: $batch_privacy_slug;

			bp_activity_update_meta( (int) $aid, '_mvs_activity_privacy', $effective_privacy );
			bp_activity_update_meta( (int) $aid, '_mvs_activity_privacy_level', (string) self::privacy_to_level( $effective_privacy ) );

			$desired_hide = self::privacy_to_hide_sitewide( $effective_privacy );

			if ( (bool) $activity->hide_sitewide === $desired_hide ) {
				continue;
			}

			$activity->hide_sitewide = $desired_hide ? 1 : 0;
			$activity->save();
		}
	}

	/**
	 * No-op. Stub for the retired publish_mvs_media hook.
	 *
	 * Media no longer uses a CPT, so the publish_mvs_media hook never fires.
	 * Kept as a stub for backwards compatibility.
	 *
	 * @deprecated 1.2.0
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public function maybe_record_publish_activity( int $post_id, \WP_Post $post ): void {
		// No-op: media no longer uses wp_posts. Activity is created via mvs_media_uploaded.
	}

	/**
	 * Note the post a media item is on before its meta is deleted.
	 *
	 * @param int $media_id Media ID about to be deleted.
	 */
	public function remember_activity_of_deleted_media( int $media_id ): void {
		$post_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'bp_activity_id' );
		if ( $post_id > 0 ) {
			self::$deleted_media_activity[ $media_id ] = $post_id;
		}
	}

	/**
	 * Post id of each media being deleted, read while its meta still exists.
	 *
	 * @var array<int,int>
	 */
	private static array $deleted_media_activity = array();

	/**
	 * The media shown on a post, optionally without one item.
	 *
	 * Composer posts list them in `_mvs_media_ids`; an upload-page batch does
	 * not, but each of its items stores the post id as `bp_activity_id`. Reading
	 * only the CSV made deleting one photo of a batch delete the whole post.
	 *
	 * @param int $activity_id BP activity ID.
	 * @param int $without     Media ID to leave out (0 = none).
	 * @return int[]
	 */
	private function activity_media_ids( int $activity_id, int $without = 0 ): array {
		$raw = function_exists( 'bp_activity_get_meta' ) ? (string) bp_activity_get_meta( $activity_id, '_mvs_media_ids', true ) : '';
		$ids = '' !== $raw
			? array_map( 'intval', explode( ',', $raw ) )
			: array_map( 'intval', wp_list_pluck( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->query_by_meta( 'bp_activity_id', (string) $activity_id, 100 ), 'media_id' ) );

		return array_values( array_diff( array_filter( $ids ), array( $without ) ) );
	}

	/**
	 * Remove BP activities that reference a deleted media item.
	 *
	 * Two kinds of activity entries can end up pointing at a media row:
	 *
	 *  1. The standalone "upload" activity recorded by record_upload_activity().
	 *     Its id is back-referenced on the media row via the `bp_activity_id`
	 *     key, and it carries `item_id = media_id` (or `secondary_item_id = media_id`
	 *     for group uploads) so we can find it even if the back-reference is
	 *     missing (e.g. legacy imports).
	 *
	 *  2. "post_update" activities posted via the BP activity form that
	 *     bundled this media. `ActivityFormIntegration::attach_media_to_activity()`
	 *     stores the attached media IDs in activity meta `_mvs_media_ids`.
	 *     If the deleted media was the only attachment, the activity becomes
	 *     a broken-thumbnail shell and should go; if it was one of several,
	 *     we just strip the id from the meta list so the activity re-renders
	 *     with the remaining tiles.
	 *
	 * Without this cleanup, group activity streams leak broken cards after
	 * an owner uses the delete action in the profile/group media grid.
	 *
	 * @param int $media_id  Media row id that was deleted.
	 * @param int $author_id Author id (passed for symmetry; unused here).
	 */
	public function clean_activities_for_media( int $media_id, int $author_id ): void {
		unset( $author_id ); // Reserved for future per-author hardening.

		if ( ! function_exists( 'bp_activity_delete' ) || ! bp_is_active( 'activity' ) ) {
			return;
		}

		// 1. STANDALONE upload activity via back-reference.
		//
		// "Standalone" is the load-bearing word. ActivityFormIntegration stamps
		// the SAME bp_activity_id on every media in a composer post, so this
		// back-reference does not distinguish "the activity that exists for this
		// media" from "the multi-photo post this media happens to be in".
		// Deleting on it unconditionally meant removing one photo from a 5-photo
		// update destroyed the whole update - and it returned before step 3
		// could strip that photo's tile, so the fix down there never ran
		//
		// So: only delete when this media is the ONLY thing the activity is
		// about. When other media still point at it, fall through to step 3,
		// which drops this one from the list and rewrites the grid.
		// The post this item was on (read before the delete, see
		// remember_activity_of_deleted_media()) plus the upload post whose
		// item_id is this media: an upload-page batch post carries its COVER's
		// id there, so deleting the cover keeps the post while other items remain.
		// component=wpmediaverse: a group upload's item_id is the GROUP id.
		$posts = array(
			(int) ( self::$deleted_media_activity[ $media_id ] ?? 0 ),
			(int) bp_activity_get_activity_id(
				array(
					'component' => 'wpmediaverse',
					'type'      => 'mvs_media_upload',
					'item_id'   => $media_id,
				)
			),
		);
		unset( self::$deleted_media_activity[ $media_id ] );
		foreach ( array_unique( array_filter( $posts ) ) as $post_id ) {
			$others = $this->activity_media_ids( $post_id, $media_id );
			if ( $others ) {
				// The post stays for its other items; its privacy follows them.
				$this->update_single_activity_hide_sitewide( $others[0] );
			} else {
				bp_activity_delete( array( 'id' => $post_id ) );
			}
		}

		// 2. Group upload activities pointing at this media via secondary_item_id
		// (covers legacy rows where the back-ref was lost).
		bp_activity_delete(
			array(
				'component'         => 'groups',
				'type'              => 'mvs_media_upload',
				'secondary_item_id' => $media_id,
			)
		);

		// 3. post_update activities with this id in `_mvs_media_ids` meta.
		//
		// Found via the structured `mvs_bp_activity_media` linkage table
		// (indexed on media_id) rather than a `LIKE '%,123,%'` scan across
		// the entire bp_activity_meta table — that scan grew unbounded with
		// activity count and touched every activity meta row on every media
		// delete regardless of whether it referenced media at all.
		$activity_ids = \WPMediaVerse\Core\Plugin::container()
			->get( 'integration.bp_activity_linkage' )
			->activity_ids_for_media( $media_id );

		foreach ( $activity_ids as $activity_id ) {
			if ( $activity_id <= 0 ) {
				continue;
			}
			$raw       = bp_activity_get_meta( $activity_id, '_mvs_media_ids', true );
			$ids       = array_filter( array_map( 'intval', explode( ',', (string) $raw ) ) );
			$remaining = array_values( array_diff( $ids, array( $media_id ) ) );

			if ( empty( $remaining ) ) {
				// This media was the only attachment — drop the whole activity
				// rather than leaving a post with a broken thumbnail.
				bp_activity_delete( array( 'id' => $activity_id ) );
				continue;
			}

			// Keep the activity but update the attached-media list so the
			// template helper renders only the surviving tiles.
			bp_activity_update_meta( $activity_id, '_mvs_media_ids', implode( ',', $remaining ) );

			// ...and drop the grid the COMPOSER BAKED INTO `content` at post
			// time, because that markup wins over the meta.
			//
			// Updating the meta alone was not enough: ActivityContentIntegration
			// only rebuilds the grid from `_mvs_media_ids` when the saved content
			// has NO media markup. A normal composer post does have it, so the
			// stored HTML rendered unchanged and the deleted photo stayed in the
			// feed as a broken-image tile with its filename underneath
			//
			// Removing the baked grid hands rendering back to that rebuild path,
			// which already checks exists() per media - so this one deletion is
			// fixed, and so is every future one, without duplicating the tile
			// markup here.
			$activity = new \BP_Activity_Activity( $activity_id );

			if ( ! empty( $activity->content ) ) {
				// Anchored to the END of the string on purpose. The grid is the
				// last thing the composer appends, and its tiles are themselves
				// <div>s - a lazy `.*?</div>` would stop at the first tile's
				// closing tag and leave a mangled fragment behind.
				$stripped = preg_replace(
					'#<div class="mvs-activity-media-grid[^"]*">.*$#s',
					'',
					$activity->content
				);

				if ( null !== $stripped && $stripped !== $activity->content ) {
					$activity->content = $stripped;
					$activity->save();
				}
			}
		}
	}

	/**
	 * Reassign an upload activity to a group after group_id meta is set.
	 *
	 * The mvs_media_uploaded hook fires inside UploadService before the REST
	 * controller sets _mvs_group_id, so the activity is initially recorded
	 * under the wpmediaverse component. This method retroactively moves it
	 * to the groups component so it appears in the group activity stream.
	 *
	 * @param int $media_id Media post ID.
	 * @param int $group_id Group ID.
	 */
	public function reassign_activity_to_group( int $media_id, int $group_id ): void {
		if ( ! function_exists( 'bp_activity_get' ) || ! bp_is_active( 'groups' ) ) {
			return;
		}

		$activity = $this->find_media_upload_activity( $media_id );
		if ( ! $activity ) {
			return;
		}

		// Update the activity to belong to the group.
		$GLOBALS['wpdb']->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			buddypress()->activity->table_name,
			array(
				'component'         => 'groups',
				'item_id'           => $group_id,
				'secondary_item_id' => $media_id,
				'action'            => '', // Force regeneration.
			),
			array( 'id' => $activity->id ),
			array( '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);

		// Clear cached action.
		bp_activity_update_meta( $activity->id, 'bp_activity_cached_action', '' );
	}

	/**
	 * Update existing upload activities when media items are added to an album.
	 *
	 * The action string is regenerated by format_activity_action_upload() which
	 * reads _mvs_album_id from post meta, so we just need to clear the cached
	 * action to force regeneration.
	 *
	 * @param int   $album_id  Album post ID.
	 * @param int   $actor_id  User who added the items (1.2.3+). Unused here —
	 *                         BP activity is keyed on the owning album, not the
	 *                         actor — but kept for signature alignment with the hook.
	 * @param array $media_ids Media post IDs.
	 * @param int   $added     Number of items added.
	 */
	public function update_activity_with_album( int $album_id, int $actor_id, array $media_ids, int $added ): void {
		if ( ! function_exists( 'bp_activity_get' ) ) {
			return;
		}

		// Track media that came through the album bulk-upload batch path
		// (flag_activity_upload set activity_upload=1 because of `?album_upload=1`).
		// Those have no per-media activity by design; we owe them ONE gallery activity.
		$bundled_ids = array();

		foreach ( $media_ids as $media_id ) {
			$media_id = (int) $media_id;
			$activity = $this->find_media_upload_activity( $media_id );
			if ( $activity ) {
				// Clear the cached action so it regenerates with album link.
				bp_activity_update_meta( $activity->id, 'bp_activity_cached_action', '' );
				// Force action regeneration by setting it empty.
				$GLOBALS['wpdb']->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					buddypress()->activity->table_name,
					array( 'action' => '' ),
					array( 'id' => $activity->id ),
					array( '%s' ),
					array( '%d' )
				);
				continue;
			}

			// No per-media activity AND media has activity_upload=1 → batched.
			if ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'activity_upload' ) ) {
				$bundled_ids[] = $media_id;
			}
		}

		if ( ! empty( $bundled_ids ) && function_exists( 'bp_activity_add' ) && bp_is_active( 'activity' ) ) {
			$this->emit_album_gallery_activity( $album_id, $bundled_ids );
		}
	}

	/**
	 * Emit a single grouped "uploaded N photos to album X" activity for a
	 * bulk-upload batch. Reuses the existing thumbnail-grid render path so
	 * the activity feed shows the same media-grid markup as the recovery
	 * path in `ActivityContentIntegration::enhance_activity_media_content`.
	 *
	 * @param int   $album_id  Album post ID.
	 * @param int[] $media_ids Media post IDs in upload order (first = cover).
	 */
	private function emit_album_gallery_activity( int $album_id, array $media_ids ): void {
		$album = get_post( $album_id );
		if ( ! $album || 'mvs_album' !== $album->post_type ) {
			return;
		}

		// Pull the user from the first media item (album.post_author can lag in
		// fresh-install fixtures; the per-media author is the actual uploader).
		$user_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( (int) $media_ids[0] );
		if ( $user_id <= 0 ) {
			$user_id = (int) $album->post_author;
		}
		if ( $user_id <= 0 ) {
			return;
		}

		// Build thumbnail grid (cap at 6 — beyond that is visual noise).
		$shown     = array_slice( $media_ids, 0, 6 );
		$grid_html = '';
		foreach ( $shown as $mid ) {
			$grid_html .= MediaDisplayHelper::get_media_thumbnail_html( (int) $mid, 'large' );
		}
		if ( '' === $grid_html ) {
			return; // Couldn't render any thumbnails — abort rather than ship empty activity.
		}
		$grid_class = 'mvs-activity-media-grid mvs-activity-grid-' . min( count( $shown ), 6 );
		$content    = '<div class="' . esc_attr( $grid_class ) . '">' . $grid_html . '</div>';

		// Prominent "view all" link inside the activity CONTENT — the album URL
		// otherwise lives only in the $action string, which many BP themes never
		// render, leaving batch-upload galleries with no path to the album or the
		// remaining photos.
		$album_url    = get_permalink( $album_id );
		$view_all_txt = sprintf(
			/* translators: 1: album title, 2: total photo count */
			_n(
				'View %2$d photo in album %1$s',
				'View all %2$d photos in album %1$s',
				count( $media_ids ),
				'wpmediaverse'
			),
			$album->post_title,
			count( $media_ids )
		);
		$content .= '<a class="mvs-activity-album-link" href="' . esc_url( $album_url ) . '">' . esc_html( $view_all_txt ) . '</a>';

		$album_link = '<a href="' . esc_url( $album_url ) . '">' . esc_html( $album->post_title ) . '</a>';
		$user_link  = bp_core_get_userlink( $user_id );
		$count      = count( $media_ids );
		$action     = sprintf(
			/* translators: 1: user link, 2: photo count, 3: album link */
			_n(
				'%1$s uploaded %2$d photo to album %3$s',
				'%1$s uploaded %2$d photos to album %3$s',
				$count,
				'wpmediaverse'
			),
			$user_link,
			$count,
			$album_link
		);

		// Most-restrictive privacy across the bundle — any non-public attachment
		// (or non-public parent album) hides the entire gallery activity.
		$album_hidden  = self::privacy_to_hide_sitewide( \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( (int) $album_id ) );
		$hide_sitewide = $album_hidden || self::should_hide_for_batch( $media_ids );

		// Private albums / batches leave zero public footprint — skip the
		// gallery activity insert entirely. See record_upload_activity()
		// for the rationale.
		$album_privacy = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( (int) $album_id );
		if ( 'private' === $album_privacy || 'private' === self::effective_privacy_for_batch( $media_ids ) ) {
			return;
		}

		$activity_id = bp_activity_add(
			array(
				'user_id'           => $user_id,
				'component'         => 'wpmediaverse',
				'type'              => 'mvs_media_upload',
				'action'            => $action,
				'content'           => $content,
				'item_id'           => $album_id,
				'secondary_item_id' => 0,
				'hide_sitewide'     => $hide_sitewide,
			)
		);

		if ( $activity_id && ! is_wp_error( $activity_id ) ) {
			// Persist the media list so ActivityContent's recovery path can
			// reconstruct the grid if `content` is ever lost (matches the
			// existing _mvs_media_ids meta used by the BP composer flow).
			bp_activity_update_meta( $activity_id, '_mvs_media_ids', implode( ',', array_map( 'absint', $media_ids ) ) );
			bp_activity_update_meta( $activity_id, '_mvs_album_id', (int) $album_id );

			// Most-restrictive WPMV privacy across the bundle (rtMedia-parity meta).
			$effective = self::effective_privacy_for_batch( $media_ids );
			bp_activity_update_meta( (int) $activity_id, '_mvs_activity_privacy', $effective );
			bp_activity_update_meta( (int) $activity_id, '_mvs_activity_privacy_level', (string) self::privacy_to_level( $effective ) );

			// Tag every media in the bundle so future album-add calls can
			// find this activity instead of emitting a second one.
			foreach ( $media_ids as $mid ) {
				\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( (int) $mid, 'bp_activity_id', (int) $activity_id );
			}
		}
	}

	/**
	 * One-way sync: media comment → BP activity comment.
	 *
	 * Works for both single-media and multi-media activities:
	 * - 1 media activity: comments on that media → activity comments
	 * - N media activity: comments on ANY of those media → same activity comments
	 *
	 * No reverse sync (BP→media) — prevents infinite loops entirely.
	 *
	 * @param int    $media_id   Media ID.
	 * @param int    $user_id    Commenter user ID.
	 * @param int    $comment_id Comment ID.
	 * @param string $content    Comment content.
	 * @param string $source     Source of the comment.
	 */
	public function sync_media_comment_to_activity( int $media_id, int $user_id, int $comment_id, string $content, string $source = '' ): void {
		// Skip if this comment was created by a BP→media sync (prevents loops).
		if ( 'bp_activity' === $source ) {
			return;
		}

		// Skip if we're already posting to activity (re-entry guard).
		if ( self::$posting_to_activity ) {
			return;
		}

		if ( ! function_exists( 'bp_activity_new_comment' ) ) {
			return;
		}

		// Get the linked BP activity ID for this media.
		$activity_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'bp_activity_id' );
		if ( ! $activity_id ) {
			return;
		}

		// Verify the activity exists.
		$activity = new \BP_Activity_Activity( $activity_id );
		if ( ! $activity->id ) {
			return;
		}

		// A reply sits under its parent's mirror, so the thread reads the same.
		$comment   = get_comment( $comment_id );
		$parent_ac = $comment && $comment->comment_parent ? (int) get_comment_meta( (int) $comment->comment_parent, self::ACTIVITY_COMMENT_META, true ) : 0;

		self::$posting_to_activity = true;

		$ac_id = bp_activity_new_comment(
			array(
				'activity_id' => $activity_id,
				'parent_id'   => $parent_ac ? $parent_ac : false,
				'content'     => $content,
				'user_id'     => $user_id,
			)
		);

		self::$posting_to_activity = false;

		if ( $ac_id ) {
			update_comment_meta( $comment_id, self::ACTIVITY_COMMENT_META, (int) $ac_id );
		}
	}

	/**
	 * The activity comment mirroring a media comment, if there is one.
	 *
	 * @param int|string $comment_id Media comment ID.
	 * @param mixed      $comment    The comment, when the hook passes it.
	 * @return \BP_Activity_Activity|null
	 */
	private function mirrored_activity_comment( $comment_id, $comment = null ): ?\BP_Activity_Activity {
		$comment = $comment instanceof \WP_Comment ? $comment : get_comment( (int) $comment_id );
		if ( ! $comment || \WPMediaVerse\Social\CommentService::COMMENT_TYPE !== $comment->comment_type || ! class_exists( 'BP_Activity_Activity' ) ) {
			return null;
		}
		$ac_id = (int) get_comment_meta( (int) $comment->comment_ID, self::ACTIVITY_COMMENT_META, true );
		if ( ! $ac_id ) {
			$ac_id = $this->find_unlinked_mirror( $comment );
		}
		if ( ! $ac_id ) {
			return null;
		}
		$ac = new \BP_Activity_Activity( $ac_id );
		return empty( $ac->id ) ? null : $ac;
	}

	/**
	 * The mirror of a comment made before mirrors were linked (2.6.1 and earlier).
	 *
	 * Old comments carry no link, so look once for the activity comment that
	 * copied it: same member, same activity post, same text, written within a
	 * few seconds. Only an exact single match is used, and then recorded; none
	 * or several means no guess.
	 *
	 * @param \WP_Comment $comment Media comment.
	 * @return int Activity comment ID, or 0.
	 */
	private function find_unlinked_mirror( \WP_Comment $comment ): int {
		if ( ! function_exists( 'bp_activity_get' ) ) {
			return 0;
		}
		$media_id    = \WPMediaVerse\Social\CommentService::comment_media_id( (int) $comment->comment_ID );
		$activity_id = $media_id ? (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'bp_activity_id' ) : 0;
		if ( ! $activity_id || ! (int) $comment->user_id ) {
			return 0;
		}

		$found   = bp_activity_get(
			array(
				'filter'           => array(
					'user_id'    => (int) $comment->user_id,
					'action'     => 'activity_comment',
					'primary_id' => $activity_id,
				),
				'display_comments' => 'stream',
				'show_hidden'      => true,
				'per_page'         => 100,
			)
		);
		// BuddyPress filters a comment before storing it (entities, curly quotes).
		$plain   = static fn( string $t ): string => trim( html_entity_decode( wp_strip_all_tags( $t ), ENT_QUOTES, 'UTF-8' ) ); // decode-ok: compared as plain text to find the matching activity, never output.
		$texts   = array( $plain( (string) $comment->comment_content ), $plain( wptexturize( (string) $comment->comment_content ) ) );
		$at      = strtotime( (string) $comment->comment_date_gmt . ' UTC' );
		$matches = array();
		foreach ( (array) ( $found['activities'] ?? array() ) as $row ) {
			$same_text = in_array( $plain( (string) $row->content ), $texts, true );
			$same_time = abs( strtotime( (string) $row->date_recorded . ' UTC' ) - $at ) <= 10;
			if ( $same_text && $same_time ) {
				$matches[] = (int) $row->id;
			}
		}
		if ( 1 !== count( $matches ) ) {
			return 0;
		}
		update_comment_meta( (int) $comment->comment_ID, self::ACTIVITY_COMMENT_META, $matches[0] );
		return $matches[0];
	}

	/**
	 * A deleted media comment leaves the activity post, with its notifications.
	 *
	 * Hooked on core's delete_comment so every delete path is covered: the
	 * REST route, moderation, wp-admin and the reply cascade.
	 *
	 * @since 2.6.2
	 *
	 * @param int|string $comment_id Comment being deleted.
	 * @param mixed      $comment    The comment.
	 * @return void
	 */
	public function delete_mirrored_activity_comment( $comment_id, $comment = null ): void {
		$ac = $this->mirrored_activity_comment( $comment_id, $comment );
		if ( ! $ac || ! function_exists( 'bp_activity_delete_comment' ) ) {
			return;
		}
		if ( function_exists( 'bp_notifications_delete_all_notifications_by_type' ) ) {
			foreach ( array( 'update_reply', 'comment_reply' ) as $action ) {
				bp_notifications_delete_all_notifications_by_type( (int) $ac->id, 'activity', $action );
			}
		}
		bp_activity_delete_comment( (int) $ac->item_id, (int) $ac->id );
	}

	/**
	 * An edited media comment takes its copy off the activity post.
	 *
	 * BuddyPress core cannot edit an activity comment, and a copy left with the
	 * old wording keeps text the author removed (owner decision 13 Oct). Runs
	 * before the text changes, so an old unlinked comment still matches its copy.
	 * BuddyPress removes the copy's replies with it; the MediaVerse thread is untouched.
	 *
	 * @since 2.6.2
	 *
	 * @param array<string,mixed> $data    Comment data about to be saved (returned unchanged).
	 * @param array<string,mixed> $comment The comment as stored now.
	 * @return array<string,mixed>
	 */
	public function remove_mirror_on_edit( $data, $comment = array() ) {
		$id = (int) ( $comment['comment_ID'] ?? 0 );
		if ( $id && isset( $data['comment_content'] ) && $data['comment_content'] !== ( $comment['comment_content'] ?? '' ) ) {
			$this->delete_mirrored_activity_comment( $id );
			delete_comment_meta( $id, self::ACTIVITY_COMMENT_META );
		}
		return $data;
	}

	/**
	 * Find the upload activity for a media item.
	 *
	 * @param int $media_id Media post ID.
	 * @return object|null Activity row or null.
	 */
	private function find_media_upload_activity( int $media_id ) {
		if ( ! function_exists( 'bp_activity_get' ) ) {
			return null;
		}

		// Fast path: use stored activity ID from post meta.
		$stored_id = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'bp_activity_id' );
		if ( $stored_id ) {
			$activity = new \BP_Activity_Activity( $stored_id );
			if ( ! empty( $activity->id ) ) {
				return $activity;
			}
		}

		$activities = bp_activity_get(
			array(
				'filter'   => array(
					'action'     => 'mvs_media_upload',
					'primary_id' => $media_id,
				),
				'per_page' => 1,
				'page'     => 1,
			)
		);

		if ( ! empty( $activities['activities'] ) ) {
			// Cache for next time.
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'bp_activity_id', $activities['activities'][0]->id );
			return $activities['activities'][0];
		}

		// Fallback: search by component + item_id for any media-related activity.
		$activities = bp_activity_get(
			array(
				'filter'   => array(
					'object'     => 'wpmediaverse',
					'primary_id' => $media_id,
				),
				'per_page' => 1,
				'page'     => 1,
				'sort'     => 'ASC', // Get the oldest (upload) activity.
			)
		);

		if ( ! empty( $activities['activities'] ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'bp_activity_id', $activities['activities'][0]->id );
			return $activities['activities'][0];
		}

		return null;
	}
}
