<?php
/**
 * ActivityFormIntegration — activity post form media attachment for BuddyPress.
 *
 * Handles the media attachment button in BP activity post forms, script
 * enqueuing, and attaching uploaded media to activity updates (personal
 * and group).
 *
 * @package WPMediaVerse\Integrations\BuddyPress
 */

namespace WPMediaVerse\Integrations\BuddyPress;

defined( 'ABSPATH' ) || exit;


/**
 * Manages the media attachment UI in BuddyPress activity post forms.
 */
class ActivityFormIntegration {

	/**
	 * Register all activity form hooks.
	 */
	public function init(): void {
		if ( ! function_exists( 'buddypress' ) || ! bp_is_active( 'activity' ) ) {
			return;
		}

		add_action( 'bp_activity_post_form_options', array( $this, 'activity_post_media_button' ) );
		add_action( 'bp_enqueue_scripts', array( $this, 'enqueue_activity_media_scripts' ) );
		add_action( 'bp_activity_posted_update', array( $this, 'attach_media_to_activity' ), 10, 3 );
		add_action( 'bp_groups_posted_update', array( $this, 'attach_media_to_group_activity' ), 10, 4 );
	}

	/**
	 * Output a media attachment button in the BP activity post form.
	 */
	public function activity_post_media_button(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$allow_user_privacy = \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy();
		$default_privacy    = \WPMediaVerse\Core\SettingsHelper::get_default_privacy();
		?>
		<div id="mvs-activity-media-btn-wrap" class="mvs-activity-media-btn-wrap"<?php echo function_exists( 'bp_is_group' ) && bp_is_group() ? ' data-mvs-group="1"' : ''; ?>>
			<input type="file" id="mvs-activity-media-file" accept="<?php echo esc_attr( \WPMediaVerse\Services\UploadService::picker_accept() ); ?>" multiple style="display:none" />
			<button
				type="button"
				id="mvs-activity-media-btn"
				class="mvs-activity-media-btn"
				aria-label="<?php esc_attr_e( 'Attach media', 'wpmediaverse' ); ?>"
				title="<?php esc_attr_e( 'Attach photos, videos or audio', 'wpmediaverse' ); ?>"
			>
				<?php
				// Server-rendered SVG (no JS/Lucide dependency) so the icon is
				// visible even when BP Nouveau's Backbone re-render races the
				// Lucide MutationObserver. Card #8.
				echo \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->icon_image_plus_svg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- hardcoded SVG helper returns markup with no user input.
				?>
				<span class="mvs-activity-media-btn__label"><?php esc_html_e( 'Attach media', 'wpmediaverse' ); ?></span>
			</button>
			<div id="mvs-activity-media-preview" class="mvs-activity-media-preview" style="display:none"></div>
			<input type="hidden" id="mvs-activity-media-ids" name="mvs_activity_media_ids" value="" />
			<?php
			if ( $allow_user_privacy ) :
				// The levels every other picker offers (TemplateHelpers::privacy_choices(), Friends only with
				// the BP friends component), each enforced through `_mvs_activity_privacy_level` and
				// ActivityPrivacyFilter. Labels here say who sees the post.
				$mvs_descriptions = array(
					'public'    => __( 'Public: anyone can see', 'wpmediaverse' ),
					'members'   => __( 'Members: logged-in users only', 'wpmediaverse' ),
					'followers' => __( 'Followers: people who follow you', 'wpmediaverse' ),
					'friends'   => __( 'Friends: BuddyPress friends only', 'wpmediaverse' ),
					'private'   => __( 'Only me: hidden from everyone else', 'wpmediaverse' ),
				);
				?>
				<?php
				// Shown on every post, text included (2.8.2): the audience is the member's to pick, as on
				// every network. On a group page the group line stands in for it from the first paint.
				$mvs_on_group = function_exists( 'bp_is_group' ) && bp_is_group();
				?>
				<select id="mvs-activity-privacy" class="mvs-activity-privacy" name="mvs_activity_privacy"<?php echo $mvs_on_group ? ' style="display:none"' : ''; ?> aria-label="<?php esc_attr_e( 'Who can see this post', 'wpmediaverse' ); ?>">
					<?php foreach ( self::privacy_levels() as $mvs_level => $mvs_label ) : ?>
						<option value="<?php echo esc_attr( $mvs_level ); ?>" <?php selected( $default_privacy, $mvs_level ); ?>><?php echo esc_html( $mvs_descriptions[ $mvs_level ] ?? $mvs_label ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php // A post in a group is a group post: the dropdown is swapped for this line while a group is the target. ?>
				<p id="mvs-activity-group-note" class="mvs-activity-privacy-note"<?php echo $mvs_on_group ? '' : ' style="display:none"'; ?>><?php esc_html_e( 'Visible to members of this group', 'wpmediaverse' ); ?></p>
			<?php endif; ?>
			<?php
			// Tags for the attached media. Hidden until files are chosen (the JS
			// reveals it alongside the privacy selector). Applied to each media
			// at post time in attach_media_to_activity() — the upload fires the
			// moment files are picked, before the user can type, so tagging can't
			// happen at upload time (same constraint as the privacy dropdown).
			?>
			<input
				type="text"
				id="mvs-activity-tags"
				class="mvs-activity-tags"
				name="mvs_activity_media_tags"
				value=""
				style="display:none"
				autocomplete="off"
				placeholder="<?php esc_attr_e( 'Add tags (comma separated)', 'wpmediaverse' ); ?>"
				aria-label="<?php esc_attr_e( 'Tags for the attached media', 'wpmediaverse' ); ?>"
			/>
		</div>
		<?php
	}

	/**
	 * Enqueue JS/CSS for the activity media attachment button.
	 */
	public function enqueue_activity_media_scripts(): void {
		// Activity surfaces need both stylesheets:
		// mvs-frontend       — design tokens, media grid, lightbox (shared).
		// mvs-bp-integration — all BP-scoped rules (`#buddypress X`),
		// including activity form controls, activity
		// stream image sizing, and theme-compat
		// overrides for Reign/BuddyBoss. Matches the
		// enqueue pattern already used by
		// ProfileTabIntegration and GroupTabIntegration
		// — every BP surface we touch loads both.
		wp_enqueue_style( 'mvs-frontend' );
		wp_enqueue_style( 'mvs-bp-integration' );

		// Activity players for items with downloads off carry nodownload. The
		// stream arrives over admin-ajax, so the guard is loaded with the page.
		wp_enqueue_script( 'mvs-player-guard' );

		// Lightbox handled by shared-ui Interactivity API module — no legacy JS needed.

		// Upload button and activity-media JS only for logged-in users.
		if ( ! is_user_logged_in() ) {
			return;
		}

		$js_path = MVS_PLUGIN_DIR . 'assets/js/bp-activity-media.js';
		if ( ! file_exists( $js_path ) ) {
			return;
		}

		// Lucide is registered globally via Plugin::register_lucide_script()
		// on `wp_enqueue_scripts@1`. No defensive re-registration here —
		// just enqueue so the attach-media button's `<i data-lucide>` icon
		// hydrates. (The hydration inline installs a MutationObserver so
		// BP Backbone's composer re-render also gets picked up.)
		wp_enqueue_script( 'mvs-lucide' );

		wp_enqueue_script(
			'mvs-bp-activity-media',
			MVS_PLUGIN_URL . 'assets/js/bp-activity-media.js',
			array( 'mvs-rest', 'jquery', 'mvs-lucide', 'wp-i18n' ),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/bp-activity-media.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_set_script_translations( 'mvs-bp-activity-media', 'wpmediaverse', MVS_PLUGIN_DIR . 'languages' );
		wp_localize_script(
			'mvs-bp-activity-media',
			'mvsActivityMedia',
			array(
				'restUrl'   => esc_url_raw( rest_url( 'mvs/v1/' ) ),
				'bpRestUrl' => esc_url_raw( rest_url( 'buddypress/v1/' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				/** This filter is documented in includes/Integrations/BuddyPress/ActivitySyncIntegration.php */
				'maxMedia'  => (int) apply_filters( 'mvs_activity_max_media', 6, '' ),
				// The lightbox copy gates owner-only controls (Edit) and Report on it.
				'userId'    => get_current_user_id(),
			)
		);
	}

	/**
	 * After a BP activity update is posted, attach media thumbnail if media was selected.
	 *
	 * @param string $content     Activity content.
	 * @param int    $user_id     User ID.
	 * @param int    $activity_id Activity ID.
	 * @param string $forced_privacy Privacy to apply instead of the dropdown's ('group' for a group post).
	 */
	public function attach_media_to_activity( $content, $user_id, $activity_id, string $forced_privacy = '' ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- hooked into bp_activity_posted_update; BuddyPress verifies its own nonce before this callback fires.
		$raw_ids = isset( $_POST['mvs_activity_media_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['mvs_activity_media_ids'] ) ) : '';
		if ( ! $raw_ids ) {
			$this->apply_text_post_privacy( (int) $activity_id, $forced_privacy );
			return;
		}

		$media_ids = array_filter( array_map( 'absint', explode( ',', $raw_ids ) ) );
		if ( empty( $media_ids ) ) {
			return;
		}

		/** This filter is documented in includes/Integrations/BuddyPress/ActivitySyncIntegration.php */
		$max_media = (int) apply_filters( 'mvs_activity_max_media', 6, '' );
		$media_ids = array_slice( $media_ids, 0, $max_media );

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Privacy chosen in the activity-form dropdown ("Who can see this post").
		// Media is uploaded BEFORE the user picks the dropdown, so it lands at
		// the default privacy (usually public). Without this step the dropdown
		// is dead UI: the activity stays public regardless of selection and
		// leaks to logged-out users on the sitewide stream.
		$chosen_privacy = '' !== $forced_privacy ? $forced_privacy : $this->resolve_chosen_privacy();

		// Tags typed in the activity-form tags field, applied per media below.
		$chosen_tags = $this->resolve_chosen_tags();

		$thumbnails = '';
		$valid_ids  = array();
		foreach ( $media_ids as $media_id ) {
			if ( ! $repo->exists( $media_id ) ) {
				continue;
			}
			$media_author = $repo->get_author( $media_id );
			if ( $media_author !== $user_id ) {
				continue;
			}

			// Skip media held for pre-moderation (the opt-in
			// mvs_hold_uploads_for_moderation filter). It stays draft +
			// moderation_status=pending in the moderation queue and is NOT
			// published or attached to the activity, so held content can never
			// reach the stream through an activity post.
			// Once a moderator approves it, it shows in the member's media
			// normally. Default flow (filter off) is unaffected: media is
			// 'approved' and publishes here as before.
			if ( 'pending' === (string) $repo->get( $media_id, 'moderation_status' ) ) {
				continue;
			}

			// Publish draft media now that the activity is being posted.
			$media_status = $repo->get( $media_id, 'status' );
			if ( 'draft' === $media_status ) {
				$repo->set( $media_id, 'status', 'publish' );
			}

			// Apply the user's dropdown selection to the underlying media row.
			// MediaRepository::set() auto-fires `mvs_media_privacy_changed` so
			// downstream sync (cache, BunnyCDN purge, etc.) stays consistent.
			if ( '' !== $chosen_privacy ) {
				$current_privacy = (string) $repo->get( $media_id, 'privacy' );
				if ( $current_privacy !== $chosen_privacy ) {
					\WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->apply_requested_privacy( $media_id, $chosen_privacy );
				}
			}

			// Apply the tags typed in the activity form. Mirrors the tag handling
			// in MediaController::create_item — set the mvs_tag terms and cache the
			// JSON list on the media row.
			if ( ! empty( $chosen_tags ) ) {
				wp_set_object_terms( $media_id, $chosen_tags, 'mvs_tag' );
				$repo->set( $media_id, 'tags', wp_json_encode( array_values( $chosen_tags ) ) );
			}

			$valid_ids[] = $media_id;
			$thumbnails .= MediaDisplayHelper::get_media_thumbnail_html( $media_id, 'large' );
		}

		if ( empty( $valid_ids ) ) {
			return;
		}

		$count       = count( $valid_ids );
		$grid_class  = 'mvs-activity-media-grid mvs-activity-grid-' . min( $count, 6 );
		$new_content = $content . '<div class="' . esc_attr( $grid_class ) . '">' . $thumbnails . '</div>';

		bp_activity_update_meta( $activity_id, '_mvs_media_ids', implode( ',', $valid_ids ) );

		// Store the activity ID on each media post so comments on these media
		// can be threaded back as activity comments via find_media_upload_activity().
		foreach ( $valid_ids as $mid ) {
			$repo->set( $mid, 'bp_activity_id', $activity_id );
		}

		// Most-restrictive privacy across attached media (and their parent
		// albums) — any non-public attachment hides the parent activity
		// When the user picked an explicit
		// privacy via the form dropdown, effective_privacy_for_batch() now
		// reflects it because the loop above synced each media row.
		$effective_privacy = ActivitySyncIntegration::effective_privacy_for_batch( $valid_ids );

		// "Only me" keeps the post: BuddyPress already inserted it, so it is hidden sitewide
		// (hide_sitewide) and ActivityPrivacyFilter shows it to its author only, on every
		// stream, profile and group feed. Deleting it would silently lose the member's
		// caption. Other non-public levels (members/friends/group/custom) work the same way,
		// each limited to its audience by the filter.

		$hide_sitewide = ActivitySyncIntegration::privacy_to_hide_sitewide( $effective_privacy );

		$activity = new \BP_Activity_Activity( $activity_id );
		if ( $activity->id ) {
			$activity->content       = $new_content;
			$activity->hide_sitewide = $hide_sitewide ? 1 : 0;
			$activity->save();
		}

		// Persist the WPMV privacy intent on the activity itself
		// (rtMedia-parity activity meta). 1.3.0's viewer-side filter
		// will read these.
		bp_activity_update_meta( (int) $activity_id, '_mvs_activity_privacy', $effective_privacy );
		bp_activity_update_meta(
			(int) $activity_id,
			'_mvs_activity_privacy_level',
			(string) ActivitySyncIntegration::privacy_to_level( $effective_privacy )
		);
	}

	/**
	 * Attach media to a group activity post.
	 *
	 * Mirrors attach_media_to_activity() but for group updates.
	 * Fires on bp_groups_posted_update ($content, $user_id, $group_id, $activity_id).
	 *
	 * @param string $content     Activity content.
	 * @param int    $user_id     User ID.
	 * @param int    $group_id    Group ID.
	 * @param int    $activity_id Activity ID.
	 */
	public function attach_media_to_group_activity( $content, $user_id, $group_id, $activity_id ): void {
		// Same logic as a personal post, with the audience fixed to the group: a group post is
		// a group post whatever the dropdown said, so a crafted request cannot make it private.
		$this->attach_media_to_activity( $content, $user_id, $activity_id, 'group' );

		// Also set group meta on each media item so it appears in group media grid.
		$raw_ids = bp_activity_get_meta( $activity_id, '_mvs_media_ids', true );
		if ( $raw_ids ) {
			// Cast for consistency with every other `_mvs_media_ids` read (we
			// write it as CSV, but a meta value is never type-guaranteed).
			$media_ids = array_filter( array_map( 'absint', explode( ',', (string) $raw_ids ) ) );
			foreach ( $media_ids as $media_id ) {
				\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'group_id', $group_id );
			}
		}
	}

	/**
	 * "Who can see this post" for an update with no media: the audience the member picked,
	 * which ActivityPrivacyFilter then enforces on every stream and on the post's own page.
	 *
	 * @since 2.8.2
	 *
	 * @param int    $activity_id    Activity ID.
	 * @param string $forced_privacy 'group' for a group post, '' for a profile post.
	 */
	private function apply_text_post_privacy( int $activity_id, string $forced_privacy ): void {
		// A group post is the group's audience already; public needs no row (no level reads as public).
		$chosen = '' === $forced_privacy ? $this->resolve_chosen_privacy() : '';
		if ( $activity_id <= 0 || '' === $chosen || 'public' === $chosen ) {
			return;
		}
		bp_activity_update_meta( $activity_id, '_mvs_activity_privacy', $chosen );
		bp_activity_update_meta( $activity_id, '_mvs_activity_privacy_level', (string) ActivitySyncIntegration::privacy_to_level( $chosen ) );
		// As the media path: "Only me" also leaves the sitewide stream.
		if ( ActivitySyncIntegration::privacy_to_hide_sitewide( $chosen ) ) {
			$activity = new \BP_Activity_Activity( $activity_id );
			if ( $activity->id && ! $activity->hide_sitewide ) {
				$activity->hide_sitewide = 1;
				$activity->save();
			}
		}
	}

	/**
	 * Resolve the privacy slug picked in the activity-form dropdown.
	 *
	 * Returns '' when the admin disabled per-post privacy, when no value was
	 * sent, when the value is unknown, or when the friends level is requested
	 * without the BP friends component active.
	 *
	 * @return string Sanitized privacy slug (public|members|friends|private) or ''.
	 */
	private function resolve_chosen_privacy(): string {
		if ( ! \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- this helper is only called from attach_media_to_activity(), hooked into bp_activity_posted_update where BuddyPress has already verified the activity post nonce.
		if ( ! isset( $_POST['mvs_activity_privacy'] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- same context as the isset check above; sanitize_key() applied to the value before use.
		$chosen = sanitize_key( wp_unslash( $_POST['mvs_activity_privacy'] ) );

		return isset( self::privacy_levels()[ $chosen ] ) ? $chosen : '';
	}

	/**
	 * Resolve and sanitize the tags typed in the activity-form tags field.
	 *
	 * Returns a de-duplicated list of sanitized tag names (capped to a sane
	 * count so a pasted blob can't spawn hundreds of terms), or an empty array
	 * when none were sent. Applied at post time in attach_media_to_activity()
	 * because the media is uploaded before the user can type — the same reason
	 * privacy is resolved here rather than at upload.
	 *
	 * @return string[]
	 */
	private function resolve_chosen_tags(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- only called from attach_media_to_activity(), hooked into bp_activity_posted_update where BuddyPress has already verified the activity post nonce.
		if ( empty( $_POST['mvs_activity_media_tags'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- same context as the empty() check above; each tag sanitized below.
		$raw  = sanitize_text_field( wp_unslash( $_POST['mvs_activity_media_tags'] ) );
		$tags = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
		$tags = array_map( 'sanitize_text_field', $tags );
		$tags = array_values( array_unique( $tags ) );

		/**
		 * Filters the maximum number of tags applied to media from one activity post.
		 *
		 * @since 1.6.0
		 *
		 * @param int $max_tags Maximum tags. Default 15.
		 */
		$max_tags = (int) apply_filters( 'mvs_activity_max_tags', 15 );

		return array_slice( $tags, 0, max( 1, $max_tags ) );
	}

	/**
	 * The privacy levels an activity post can carry: the site's picker levels that ActivityPrivacyFilter enforces.
	 *
	 * @return array<string,string> Slug => label, in picker order.
	 */
	private static function privacy_levels(): array {
		return array_intersect_key(
			\WPMediaVerse\Core\TemplateHelpers::privacy_choices(),
			array_flip( array( 'public', 'members', 'followers', 'friends', 'private' ) )
		);
	}
}
