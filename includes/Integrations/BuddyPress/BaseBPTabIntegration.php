<?php
/**
 * BaseBPTabIntegration — shared base for ProfileTab + GroupTab.
 *
 * Both `ProfileTabIntegration` and `GroupTabIntegration` mount a "Media"
 * tab on a BuddyPress surface (member profile vs group page). The tabs
 * render the same three views — media grid, albums grid, single album —
 * differing only in:
 *   - which BP nav surface they hook into,
 *   - the scope query that selects which media/albums to show,
 *   - the "is the viewer authorized to upload" check,
 *   - the back-link URL,
 *   - whether they need an inline sub-tab navigation (group does; profile
 *     uses BP's native subnav so it doesn't),
 *   - empty-state copy.
 *
 * Everything else — asset enqueue, upload form HTML+JS, album creation
 * form, album upload form HTML+JS, grid rendering, load-more button,
 * back link, album items grid — is identical and now lives here.
 *
 * Subclasses provide the context-specific bits via the abstract methods
 * below. The public template methods (`media_content`, `albums_content`,
 * `single_album_content`) are `final` so subclasses can't accidentally
 * override the orchestration.
 *
 * @package WPMediaVerse\Integrations\BuddyPress
 * @since   1.2.0
 */

namespace WPMediaVerse\Integrations\BuddyPress;

defined( 'ABSPATH' ) || exit;

/**
 * Shared rendering + flow for BP Media tabs (profile + group).
 */
abstract class BaseBPTabIntegration {

	/**
	 * Every `mvs-*` handle a BP tab screen needs alive, including deps.
	 *
	 * ONE list, read by BOTH sides. `enqueue_assets()` puts these on the page and
	 * `keep_tab_handles()` exempts them from the BuddyNext suppression sweep, so
	 * the two cannot drift. They did drift, and that was the bug: the sweep in
	 * `Plugin::enforce_frontend_presence()` deregisters every enqueued `mvs-*`
	 * handle except what `mvs_frontend_presence_keep_handles` protects, and the
	 * old callback protected TWO handles while this class enqueued FIVE. Load
	 * More rendered with its script stripped.
	 *
	 * THE DEPENDENCIES ARE IN THE LIST ON PURPOSE. Deregistering a dependency
	 * does not just remove it: the dependent still reports `enqueued`, and then
	 * prints NOTHING. Measured - registering `main` with dep `dep`, enqueuing
	 * `main`, deregistering `dep`: `wp_script_is( 'main', 'enqueued' )` stays
	 * true and `do_items()` emits 0 bytes. So protecting `mvs-load-more` without
	 * `mvs-card-builders`, or `mvs-bp-actions` without `mvs-confirm`, protects
	 * nothing. `bp-actions.js` fails CLOSED when `window.mvsConfirm` is absent
	 * (admin-ux-rulebook Rule 10 bans native confirm), so a stripped
	 * `mvs-confirm` silently disables every delete rather than erroring.
	 *
	 * Adding an enqueue to this class means adding its handle here. That is the
	 * whole contract - one edit, both sides.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	protected const TAB_ASSET_HANDLES = array(
		// Enqueued directly by enqueue_assets() / enqueue_upload_assets().
		'mvs-frontend',
		'mvs-bp-integration',
		'mvs-load-more',
		'mvs-bp-actions',
		'mvs-lucide',
		'mvs-bp-tab-upload',
		// Declared deps of the above. Without these the dependents print nothing.
		'mvs-card-builders', // dep of mvs-load-more   (Plugin.php:1299)
		'mvs-confirm',       // dep of mvs-bp-actions  (Plugin.php:1728)
		'mvs-dropzone',      // dep of mvs-bp-tab-upload (BaseBPTabIntegration:381)
	);

	/**
	 * Register the hooks both tab subclasses need.
	 *
	 * Lives here rather than in each `init()` because GroupTabIntegration never
	 * registered the keep-handles filter at all - so on a BuddyNext site the
	 * group Media tab lost ALL its assets, stylesheets included, which is worse
	 * than the reported profile symptom and had not been filed.
	 *
	 * @since 2.5.0
	 */
	protected function register_shared_hooks(): void {
		add_filter( 'mvs_frontend_presence_keep_handles', array( $this, 'keep_tab_handles' ) );
	}

	/**
	 * Is the current request one of MediaVerse's own BuddyPress screens?
	 *
	 * Member Media tab (any sub-tab: all / albums / documents) or a group's
	 * Media tab. Mirrors the predicate `Plugin.php:1744` and `Plugin.php:3077`
	 * already compute - a fourth copy is exactly the enumeration Coding Rule 22
	 * warns about, so subclasses and callers should use THIS one.
	 *
	 * @since 2.5.0
	 *
	 * @return bool
	 */
	protected function is_mvs_bp_screen(): bool {
		$is_member_media = function_exists( 'bp_is_user' ) && bp_is_user()
			&& function_exists( 'bp_current_component' ) && 'media' === bp_current_component();

		$is_group_media = function_exists( 'bp_is_group' ) && bp_is_group()
			&& function_exists( 'bp_current_action' ) && 'media' === bp_current_action();

		return $is_member_media || $is_group_media;
	}

	/**
	 * Exempt this tab's assets from the BuddyNext frontend-suppression sweep.
	 *
	 * Runs inside `enforce_frontend_presence()` at `wp_enqueue_scripts@PHP_INT_MAX`,
	 * by which point BuddyPress has resolved the component, so the check is
	 * reliable. Only the handles this class owns are exempted; the rest of the
	 * suppression is left alone.
	 *
	 * @since 2.5.0
	 *
	 * @param string[] $handles Handles the sweep must not strip.
	 * @return string[]
	 */
	public function keep_tab_handles( array $handles ): array {
		if ( ! $this->is_mvs_bp_screen() ) {
			return $handles;
		}

		return array_values( array_unique( array_merge( $handles, self::TAB_ASSET_HANDLES ) ) );
	}

	// ============================================================
	// Subclass contract — context-specific bits only.
	// ============================================================

	/**
	 * Hook BP nav setup. Each subclass picks the appropriate
	 * `bp_setup_nav` priority + nav helper (`bp_core_new_nav_item`
	 * for profile parent nav, `bp_core_new_subnav_item` only for group).
	 */
	abstract public function init(): void;

	/**
	 * Authorization check — can the current viewer upload here?
	 *
	 * For profile: viewing your own profile.
	 * For group:   member of the group.
	 */
	abstract protected function is_authorized(): bool;

	/**
	 * Scope-specific media list query.
	 *
	 * Profile: `mvs_media_index WHERE post_author = $user_id`.
	 * Group:   `mvs_media_index JOIN mvs_media_meta WHERE meta_key='group_id' AND meta_value=$group_id`.
	 *
	 * @param int $per_page Items per page.
	 * @param int $offset   SQL OFFSET.
	 * @return array{ids: int[], total: int}
	 */
	abstract protected function fetch_media_ids( int $per_page, int $offset ): array;

	/**
	 * Scope-specific WP_Query args for the albums list.
	 *
	 * Profile: `'author' => $user_id`.
	 * Group:   `'meta_query' => [ ['key'=>'_mvs_group_id','value'=>$group_id] ]`.
	 *
	 * @param int $per_page Albums per page.
	 * @param int $paged    Current page.
	 * @return array<string, mixed>
	 */
	abstract protected function get_albums_query_args( int $per_page, int $paged ): array;

	/**
	 * Single-album access check.
	 *
	 * Profile: `$album->post_author === $user_id`.
	 * Group:   `mvs_media_meta.group_id === $group_id`.
	 *
	 * @param \WP_Post $album Album CPT post.
	 */
	abstract protected function album_belongs_to_context( \WP_Post $album ): bool;

	/**
	 * Albums index URL — used by the single-album view's back link.
	 */
	abstract protected function get_albums_index_url(): string;

	/**
	 * One album's view inside this tab, so a member opening it stays in the profile or group.
	 *
	 * @param int $album_id Album post id.
	 * @return string The tab's album URL, or the album's own page when the tab has no index.
	 */
	protected function album_url( int $album_id ): string {
		$index = $this->get_albums_index_url();
		return '' !== $index ? trailingslashit( $index . get_post_field( 'post_name', $album_id ) ) : (string) get_permalink( $album_id );
	}

	/**
	 * Empty-state messages. Owner / non-owner variants because the
	 * copy says different things to the user themselves vs visitors.
	 */
	abstract protected function empty_media_message_owner(): string;
	abstract protected function empty_media_message_other(): string;
	abstract protected function empty_albums_message_owner(): string;
	abstract protected function empty_albums_message_other(): string;
	abstract protected function empty_single_album_message_owner(): string;
	abstract protected function empty_single_album_message_other(): string;

	/**
	 * Data attributes for the Load More button. Profile passes
	 * `data-author=$user_id`; group passes empty (server-side scope
	 * already filters by group meta).
	 *
	 * @return array<string, scalar>
	 */
	abstract protected function load_more_data_attrs(): array;

	/**
	 * Extra hidden form fields for upload (e.g. `<input type="hidden" name="group_id" />`).
	 * Profile returns empty; group adds the group-id hidden input.
	 */
	abstract protected function extra_upload_form_fields(): string;

	/**
	 * Extra fields appended to each media-upload FormData. Profile returns an
	 * empty array; group returns `[ 'group_id' => N ]`. Localized to JS and
	 * appended client-side, so no JS is injected from PHP.
	 *
	 * @return array<string, scalar>
	 */
	abstract protected function extra_upload_fields(): array;

	/**
	 * Render any tab navigation BEFORE the main content. Group renders
	 * an inline `<nav>` because BP doesn't show nested subnavs in groups.
	 * Profile uses BP's native subnav so this returns nothing.
	 *
	 * @param string $active 'media' or 'albums'.
	 */
	abstract protected function render_sub_tabs( string $active ): void;

	/**
	 * Hidden `<input>` to inject into the album-creation form (e.g.
	 * group_id for the group context). Profile returns empty.
	 */
	abstract protected function album_form_extra_fields(): string;

	// ============================================================
	// Public template methods — final so the orchestration is fixed.
	// Subclasses customize via the abstract hooks above.
	// ============================================================

	/**
	 * Render the "Media" tab body — upload form (if authorized) + grid + load more.
	 */
	final public function media_content(): void {
		$this->enqueue_assets();
		echo '<div class="mvs-bp-screen">';
		$this->render_sub_tabs( 'media' );

		if ( $this->is_authorized() && \WPMediaVerse\Core\Abilities::can_upload() ) {
			$this->render_upload_form();
		}

		$paged    = isset( $_GET['mpage'] ) ? absint( $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = absint( get_option( 'mvs_items_per_page', 12 ) );
		$offset   = ( $paged - 1 ) * $per_page;

		$result = $this->fetch_media_ids( $per_page, $offset );

		if ( empty( $result['total'] ) ) {
			$this->render_empty_media();
			echo '</div>';
			return;
		}

		$this->render_media_grid( $result['ids'] );
		$this->render_load_more( $paged, $per_page, (int) $result['total'] );

		echo '</div>';
	}

	/**
	 * Render the "Albums" tab body — create-album form (if authorized) + grid.
	 */
	final public function albums_content(): void {
		$this->enqueue_assets();
		echo '<div class="mvs-bp-screen">';
		$this->render_sub_tabs( 'albums' );

		if ( $this->is_authorized() ) {
			$this->render_album_creation_form();
		}

		$paged    = isset( $_GET['mpage'] ) ? absint( $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = absint( get_option( 'mvs_items_per_page', 12 ) );

		// Only albums this viewer may see; the single-album view gates the same way.
		$query = \WPMediaVerse\Services\PrivacyService::query_listable_spaces( $this->get_albums_query_args( $per_page, $paged ), get_current_user_id() );

		if ( ! $query->have_posts() ) {
			$this->render_empty_albums();
			echo '</div>';
			return;
		}

		$this->render_albums_grid( $query );
		$this->render_albums_pagination( $query, $paged );

		wp_reset_postdata();
		echo '</div>';
	}

	/**
	 * Render the single-album view — back link + header + items grid + (optional) upload.
	 *
	 * @param string $album_slug Album slug from `bp_action_variable`.
	 */
	final public function single_album_content( string $album_slug ): void {
		$this->enqueue_assets();
		echo '<div class="mvs-bp-screen">';

		$album = $album_slug ? get_page_by_path( $album_slug, OBJECT, 'mvs_album' ) : null;

		if ( ! $album || ! $this->album_belongs_to_context( $album ) ) {
			echo '<div class="mvs-empty-state"><p>' . esc_html__( 'Album not found.', 'wpmediaverse' ) . '</p></div>';
			echo '</div>';
			return;
		}

		// Privacy gate: a direct album-slug URL must respect album privacy.
		// album_belongs_to_context() only confirms ownership/context, not whether
		// the current viewer is allowed to see a private / members-only album.
		// No null-guard on the service: a missing privacy service must fail
		// CLOSED (fatal), not skip the gate and leak.
		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		if ( ! $privacy->can_view( (int) $album->ID, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			echo '<div class="mvs-empty-state"><p>' . esc_html__( 'Album not found.', 'wpmediaverse' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$this->render_back_link();
		$this->render_album_header( $album );

		// All viewer-visible items, then paginate — an album is unbounded, and
		// rendering every item on every page load with no
		// prefetch would mean one render_grid_item() query chain
		// per item, every visit (big-site target: 50k+ media).
		$all_items = $this->fetch_album_items( (int) $album->ID );

		if ( $this->is_authorized() ) {
			$this->render_album_upload_form( (int) $album->ID );
		}

		if ( empty( $all_items ) ) {
			$this->render_empty_single_album();
		} else {
			$mpage      = isset( $_GET['mpage'] ) ? absint( $_GET['mpage'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$per_page   = absint( get_option( 'mvs_items_per_page', 12 ) );
			$max_pages  = $per_page > 0 ? (int) ceil( count( $all_items ) / $per_page ) : 1;
			$mpage      = max( 1, min( $mpage, max( 1, $max_pages ) ) );
			$page_items = $per_page > 0 ? array_slice( $all_items, ( $mpage - 1 ) * $per_page, $per_page ) : $all_items;

			// Batch index + meta for the page in one pair of queries so each
			// tile renders from the request cache (same win album.php already
			// has via MediaRepository::prefetch()).
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( $page_items );

			$this->render_album_items_grid( $page_items );
			$this->render_numeric_pagination( $mpage, $max_pages );
		}

		echo '</div>';
	}

	// ============================================================
	// Shared rendering primitives — same for both subclasses.
	// ============================================================

	/**
	 * Enqueue the frontend + BP-integration CSS/JS bundle.
	 * Idempotent: WordPress dedupes by handle.
	 */
	protected function enqueue_assets(): void {
		wp_enqueue_style( 'mvs-frontend' );
		wp_enqueue_style( 'mvs-bp-integration' );
		// render_load_more_button() emits .mvs-load-more-btn, whose only
		// handler is load-more.js — registered globally by Plugin but only
		// enqueued on MVS-native pages, which BP profile/group screens are
		// not.
		wp_enqueue_style( 'mvs-load-more' );
		wp_enqueue_script( 'mvs-load-more' );
		wp_enqueue_script( 'mvs-bp-actions' );
		// Every handle enqueued here is listed in self::TAB_ASSET_HANDLES, which
		// keep_tab_handles() returns to the suppression sweep. Add an enqueue,
		// add it there - the constant is the single source both sides read.
		// Lucide, for the SAME reason as mvs-load-more above: it is registered
		// globally by Plugin but only ENQUEUED on MVS-native pages, and a BP
		// profile or group screen is not one. Without it every `data-lucide`
		// element on these tabs stays an empty <i> — measured on
		// /members/<user>/media/: 4 icons emitted (upload-cloud x2, settings,
		// trash-2), 0 hydrated, `window.lucide` undefined. The Upload Media
		// button rendered as a bare label, which is why this reads as "the
		// button lost its icon" rather than as a missing script.
		//
		// Belongs in the BASE class, not in the tab that noticed it: every tab
		// these two subclasses render emits Lucide markup, so a per-tab enqueue
		// would fix one screen and leave the identical bug on its siblings.
		if ( ! wp_script_is( 'mvs-lucide', 'registered' ) ) {
			\WPMediaVerse\Core\Plugin::register_lucide_script();
		}
		wp_enqueue_script( 'mvs-lucide' );
		// The tiles open the same lightbox as Explore, for visitors too.
		\WPMediaVerse\Core\Plugin::enqueue_shared_ui_for_feed();
		wp_localize_script(
			'mvs-bp-actions',
			'mvsBpActions',
			array(
				'restUrl' => esc_url_raw( rest_url( 'mvs/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'confirmMedia' => __( 'Delete this post and every photo or file in it? This cannot be undone.', 'wpmediaverse' ),
					'confirmAlbum' => __( 'Delete this album? Media items inside it will remain in your library.', 'wpmediaverse' ),
					'mediaDeleted' => __( 'Post deleted.', 'wpmediaverse' ),
					'albumDeleted' => __( 'Album deleted.', 'wpmediaverse' ),
					'deleteFailed' => __( 'Delete failed.', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * Render the "Upload Media" button + dropzone form.
	 *
	 * The behavior lives in assets/js/frontend/bp-tab-upload.js. Context-specific
	 * FormData fields (e.g. the group's `group_id`) come from the subclass via
	 * extra_upload_fields() and are localized to JS, not injected as inline JS.
	 */
	protected function render_upload_form(): void {
		$this->enqueue_upload_assets();
		?>
		<div class="mvs-bp-profile-actions">
			<button type="button" id="mvs-bp-upload-btn" class="mvs-btn">
				<i data-lucide="upload-cloud" aria-hidden="true"></i> <?php esc_html_e( 'Upload Media', 'wpmediaverse' ); ?>
			</button>
		</div>

		<div class="mvs-bp-upload-wrap" id="mvs-bp-upload-wrap" style="display:none;">
			<input type="file" multiple accept="<?php echo esc_attr( \WPMediaVerse\Services\UploadService::picker_accept() ); ?>" class="mvs-bp-file-input" id="mvs-bp-file-input" style="display:none" />
			<div class="mvs-bp-dropzone" id="mvs-bp-dropzone">
				<i data-lucide="upload-cloud" aria-hidden="true"></i>
				<span class="mvs-bp-dropzone-text"><?php esc_html_e( 'Drop files here or click to upload', 'wpmediaverse' ); ?></span>
			</div>
			<div id="mvs-bp-upload-preview" class="mvs-bp-upload-preview"></div>

			<?php
			/*
			 * Title / caption / tags / privacy.
			 *
			 * Every other upload surface (the shared-ui modal, the Upload Media
			 * block, the member dashboard) has carried these since 1.2.0; this
			 * one shipped with a dropzone and nothing else, so a member
			 * uploading from their profile Media tab could not name or caption
			 * the item at upload time at all.
			 *
			 * Read back by assets/js/frontend/bp-tab-upload.js. Title is sent
			 * only for a single-file upload — N files must not share one name —
			 * while the description travels with every file so a multi-file
			 * upload keeps its caption (the same rule the dashboard uses).
			 */
			?>
			<div class="mvs-bp-upload-fields">
				<input type="text" id="mvs-bp-upload-title" maxlength="<?php echo esc_attr( (string) \WPMediaVerse\Services\MemberText::TITLE_LENGTH ); ?>" class="mvs-bp-upload-field"
					placeholder="<?php esc_attr_e( 'Title (optional)', 'wpmediaverse' ); ?>"
					aria-label="<?php esc_attr_e( 'Title (optional)', 'wpmediaverse' ); ?>" />
				<textarea id="mvs-bp-upload-description" class="mvs-bp-upload-field" rows="2"
					placeholder="<?php esc_attr_e( 'Caption (optional)', 'wpmediaverse' ); ?>"
					aria-label="<?php esc_attr_e( 'Caption (optional)', 'wpmediaverse' ); ?>"></textarea>
				<input type="text" id="mvs-bp-upload-tags" class="mvs-bp-upload-field"
					placeholder="<?php esc_attr_e( 'Tags (comma separated)', 'wpmediaverse' ); ?>"
					aria-label="<?php esc_attr_e( 'Tags (comma separated)', 'wpmediaverse' ); ?>" />
				<?php
				// Owner lock: hidden when members may not
				// choose; the upload then takes the site default server-side. The
				// options come from the one shared list, preselected at the site
				// default like every other upload picker.
				if ( \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy() ) :
					?>
				<select id="mvs-bp-upload-privacy" class="mvs-bp-upload-field"
					aria-label="<?php esc_attr_e( 'Who can see this media', 'wpmediaverse' ); ?>">
					<?php \WPMediaVerse\Core\TemplateHelpers::privacy_options( \WPMediaVerse\Core\SettingsHelper::get_default_privacy() ); ?>
				</select>
				<?php endif; ?>
				<?php \WPMediaVerse\Core\TemplateHelpers::story_toggle(); ?>
			</div>

			<div class="mvs-bp-upload-status" id="mvs-bp-upload-status" style="display:none;"></div>
			<div class="mvs-bp-upload-form-actions">
				<button type="button" id="mvs-bp-upload-cancel" class="mvs-btn mvs-btn-secondary"><?php esc_html_e( 'Cancel', 'wpmediaverse' ); ?></button>
			</div>
			<?php echo $this->extra_upload_form_fields(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- subclass returns escaped HTML ?>
		</div>
		<?php
	}

	/**
	 * Enqueue + localize the shared BP tab uploader script. Idempotent (the
	 * handle dedupes), so calling it from both upload renderers is safe.
	 */
	protected function enqueue_upload_assets(): void {
		wp_enqueue_script(
			'mvs-bp-tab-upload',
			MVS_PLUGIN_URL . 'assets/js/frontend/bp-tab-upload.js',
			array( 'mvs-rest', 'mvs-dropzone' ),
			\WPMediaVerse\Core\Plugin::asset_version( 'assets/js/frontend/bp-tab-upload.js' ),
			array( 'in_footer' => true )
		);
		wp_localize_script(
			'mvs-bp-tab-upload',
			'mvsBpUpload',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'mvs/v1/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'extraFields' => $this->extra_upload_fields(),
				'i18n'        => array(
					/* translators: %1$d: current file number, %2$d: total number of files. */
					'uploading'     => __( 'Uploading %1$d of %2$d...', 'wpmediaverse' ),
					/* translators: %d: number of files uploaded. */
					'uploadedOne'   => _n( '%d file uploaded!', '%d files uploaded!', 1, 'wpmediaverse' ),
					/* translators: %d: number of files uploaded. */
					'uploaded'      => _n( '%d file uploaded!', '%d files uploaded!', 2, 'wpmediaverse' ),
					'addingToAlbum' => __( 'Adding to album...', 'wpmediaverse' ),
					/* translators: %d: number of files added */
					'addedToAlbumOne' => _n( '%d file added to album!', '%d files added to album!', 1, 'wpmediaverse' ),
					/* translators: %d: number of files added */
					'addedToAlbum'  => _n( '%d file added to album!', '%d files added to album!', 2, 'wpmediaverse' ),
					'uploadFailed'  => __( 'Upload failed. Please try again.', 'wpmediaverse' ),
					/* translators: 1: files uploaded, 2: files that failed */
					'someFailed'    => __( '%1$d uploaded, %2$d failed.', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * Render the "Create Album" button + hidden inline form. Used by
	 * the JS in `assets/js/bp-actions.js` that posts to `mvs/v1/albums`.
	 */
	protected function render_album_creation_form(): void {
		echo '<div class="mvs-bp-profile-actions">';
		echo '<button type="button" id="mvs-bp-create-album-btn" class="mvs-btn">';
		echo '<i data-lucide="plus" aria-hidden="true"></i> ' . esc_html__( 'Create Album', 'wpmediaverse' );
		echo '</button>';
		echo '</div>';

		echo '<div id="mvs-bp-album-form" class="mvs-bp-album-form" style="display:none;">';
		echo '<div class="mvs-bp-album-form-inner">';
		echo '<label for="mvs-bp-album-title">' . esc_html__( 'Album Name', 'wpmediaverse' ) . '</label>';
		echo '<input type="text" id="mvs-bp-album-title" placeholder="' . esc_attr__( 'Enter album name...', 'wpmediaverse' ) . '" />';
		echo '<label for="mvs-bp-album-desc">' . esc_html__( 'Description (optional)', 'wpmediaverse' ) . '</label>';
		echo '<textarea id="mvs-bp-album-desc" rows="2" placeholder="' . esc_attr__( 'Album description...', 'wpmediaverse' ) . '"></textarea>';
		echo $this->album_form_extra_fields(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- subclass returns escaped HTML
		echo '<div class="mvs-bp-album-form-actions">';
		echo '<button type="button" id="mvs-bp-album-save" class="mvs-btn mvs-btn-primary">' . esc_html__( 'Create', 'wpmediaverse' ) . '</button>';
		echo '<button type="button" id="mvs-bp-album-cancel" class="mvs-btn mvs-btn-secondary">' . esc_html__( 'Cancel', 'wpmediaverse' ) . '</button>';
		echo '</div>';
		echo '<div id="mvs-bp-album-msg" class="mvs-bp-album-msg"></div>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render the media grid for the supplied media IDs.
	 *
	 * @param int[] $media_ids Media IDs to render.
	 */
	protected function render_media_grid( array $media_ids ): void {
		$stats_map = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->bulk_get_stats( $media_ids );
		$params    = $this->gallery_params();
		$repo      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$filter    = $repo->gallery_filter_args( $params );
		$repo->gallery_tile_counts( $media_ids, null, $filter ); // One batch for every badge.

		$layout = \WPMediaVerse\Core\SettingsHelper::grid_layout_class(); // Same layout as Explore.
		echo '<div class="mvs-media-grid mvs-cols-3 mvs-feed' . ( $layout ? ' ' . esc_attr( $layout ) : '' ) . '" data-mvs-grid-container data-show-actions="1" data-mvs-gallery-filter="' . esc_attr( http_build_query( $params ) ) . '">';
		foreach ( $media_ids as $mid ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_grid_item(
				$mid,
				$stats_map[ $mid ] ?? array(),
				array(
					'show_author'    => true,
					'show_actions'   => true,
					'gallery_filter' => $filter,
				)
			);
		}
		echo '</div>';
	}

	/**
	 * This tab's listing filter in GET /media terms, for gallery badges and the lightbox.
	 *
	 * @return array<string,mixed> Empty for an unfiltered tab.
	 */
	protected function gallery_params(): array {
		return array();
	}

	/**
	 * Render the "Load More" button if more pages exist.
	 *
	 * @param int $paged    Current page.
	 * @param int $per_page Items per page.
	 * @param int $total    Total items in the scope.
	 */
	protected function render_load_more( int $paged, int $per_page, int $total ): void {
		$max_pages = $per_page > 0 ? (int) ceil( $total / $per_page ) : 1;
		if ( $max_pages <= 1 ) {
			return;
		}

		$attrs = array_merge(
			array(
				'data-rest-url'     => rest_url( 'mvs/v1/' ),
				'data-nonce'        => wp_create_nonce( 'wp_rest' ),
				'data-page'         => $paged,
				'data-per-page'     => $per_page,
				'data-endpoint'     => 'media',
				'data-layout'       => 'grid',
				'data-author'       => '',
				'data-scope'        => '',
				'data-group-covers' => 'true',
			),
			$this->load_more_data_attrs()
		);

		echo '<div class="mvs-load-more">';
		echo '<button type="button" class="mvs-load-more-btn"';
		foreach ( $attrs as $k => $v ) {
			echo ' ' . esc_attr( $k ) . '="' . esc_attr( (string) $v ) . '"';
		}
		echo '>';
		echo '<span class="mvs-load-more-label">' . esc_html__( 'Load More', 'wpmediaverse' ) . '</span>';
		echo '<span class="mvs-load-more-spinner"></span>';
		echo '</button>';
		echo '</div>';
		echo '<p class="mvs-load-more-end" hidden>' . esc_html__( "You're all caught up!", 'wpmediaverse' ) . '</p>';
	}

	/**
	 * Render the album grid (called by `albums_content`).
	 *
	 * @param \WP_Query $query Albums query (already executed).
	 */
	protected function render_albums_grid( \WP_Query $query ): void {
		$album_svc = \WPMediaVerse\Core\Plugin::container()->get( 'albums' );
		$privacy   = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		$viewer_id = get_current_user_id();

		// Counts, covers and their thumbnails for the whole page in a fixed handful of queries.
		$album_svc->prime_list( wp_list_pluck( $query->posts, 'ID' ), $viewer_id );

		echo '<div class="mvs-media-grid mvs-cols-3 mvs-feed">';
		while ( $query->have_posts() ) {
			$query->the_post();
			$album_id = (int) get_the_ID();

			// Privacy gate: never render an album the current viewer cannot see.
			// The album list query is not privacy-filtered, so a private /
			// members-only album would otherwise leak to logged-out users and
			// non-members. Album privacy lives on the album POST (_mvs_privacy)
			// since 2.4.0, NOT in mvs_media_index - an index row at this ID is an
			// unrelated media item that happens to share the integer, which is
			// why the call declares SPACE_CPT.
			// No null-guard on the service — fail closed, never skip the gate.
			if ( ! $privacy->can_view( $album_id, $viewer_id, \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
				continue;
			}

			$cover_url  = $album_svc->get_cover_url( $album_id );
			$item_count = $album_svc->viewable_item_count( $album_id, $viewer_id );
			$album_link = $this->album_url( $album_id );

			echo '<div class="mvs-grid-item mvs-grid-item--album" data-album-id="' . esc_attr( (string) $album_id ) . '">';

			if ( $this->is_authorized() ) {
				echo '<div class="mvs-grid-item-actions">';
				echo '<button type="button" class="mvs-grid-item-action mvs-bp-album-edit" data-album-id="' . esc_attr( (string) $album_id ) . '" data-album-title="' . esc_attr( get_the_title() ) . '" aria-label="' . esc_attr__( 'Edit album', 'wpmediaverse' ) . '" title="' . esc_attr__( 'Edit album', 'wpmediaverse' ) . '">';
				echo '<i data-lucide="pencil" aria-hidden="true"></i>';
				echo '</button>';
				echo '<button type="button" class="mvs-grid-item-action mvs-grid-item-action--danger mvs-bp-album-delete" data-album-id="' . esc_attr( (string) $album_id ) . '" aria-label="' . esc_attr__( 'Delete album', 'wpmediaverse' ) . '" title="' . esc_attr__( 'Delete album', 'wpmediaverse' ) . '">';
				echo '<i data-lucide="trash-2" aria-hidden="true"></i>';
				echo '</button>';
				echo '</div>';
			}

			echo '<a href="' . esc_url( $album_link ) . '" class="mvs-grid-item-link">';
			if ( $cover_url ) {
				echo '<img src="' . esc_url( $cover_url ) . '" alt="' . esc_attr( get_the_title() ) . '" loading="lazy" />';
			} else {
				echo '<div class="mvs-grid-item-placeholder mvs-grid-item-placeholder--album"><span class="mvs-grid-album-icon" aria-hidden="true"><i data-lucide="folder"></i></span></div>';
			}
			echo '<div class="mvs-grid-item-overlay"><div class="mvs-grid-item-stats">';
			echo '<span class="mvs-grid-stat">';
			echo '<i data-lucide="images" aria-hidden="true"></i>';
			/* translators: %s: number of items, formatted for the current locale. */
			echo '<span class="mvs-sr-only">' . esc_html( sprintf( _n( '%s item', '%s items', (int) $item_count, 'wpmediaverse' ), number_format_i18n( $item_count ) ) ) . '</span>';
			echo '<span aria-hidden="true">' . esc_html( (string) $item_count ) . '</span>';
			echo '</span>';
			echo '</div></div>';
			echo '</a>';
			echo '<div class="mvs-grid-item-info"><span class="mvs-grid-item-title">' . esc_html( get_the_title() ) . '</span></div>';
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Render numeric pagination under the albums grid.
	 *
	 * @param \WP_Query $query Albums query.
	 * @param int       $paged Current page.
	 */
	protected function render_albums_pagination( \WP_Query $query, int $paged ): void {
		$this->render_numeric_pagination( $paged, (int) $query->max_num_pages );
	}

	/**
	 * Render numeric `?mpage=` pagination. Shared by the albums grid
	 * (`render_albums_pagination()`) and a single album's items grid
	 * (`single_album_content()`) so both use one pager, one URL param.
	 *
	 * @since 2.6.0
	 *
	 * @param int $current     Current page.
	 * @param int $total_pages Total pages.
	 */
	protected function render_numeric_pagination( int $current, int $total_pages ): void {
		if ( $total_pages <= 1 ) {
			return;
		}
		$pagination = paginate_links(
			array(
				'base'    => add_query_arg( 'mpage', '%#%' ),
				'format'  => '',
				'current' => $current,
				'total'   => $total_pages,
			)
		);
		if ( $pagination ) {
			echo '<div class="mvs-pagination">' . wp_kses_post( $pagination ) . '</div>';
		}
	}

	/**
	 * Render the back link at the top of a single album.
	 */
	protected function render_back_link(): void {
		echo '<div class="mvs-bp-back-link">';
		echo '<a href="' . esc_url( $this->get_albums_index_url() ) . '">&larr; ' . esc_html__( 'Back to Albums', 'wpmediaverse' ) . '</a>';
		echo '</div>';
	}

	/**
	 * Render the album header (title + description + item count).
	 *
	 * @param \WP_Post $album Album CPT post.
	 */
	protected function render_album_header( \WP_Post $album ): void {
		$items      = $this->fetch_album_items( (int) $album->ID );
		$item_count = count( $items );

		echo '<div class="mvs-album-header">';
		echo '<h2 class="mvs-album-title">' . esc_html( $album->post_title ) . '</h2>';
		if ( $album->post_content ) {
			echo '<div class="mvs-album-description">' . wp_kses_post( $album->post_content ) . '</div>';
		}
		echo '<span class="mvs-album-count">';
		printf(
			/* translators: %d: number of items. */
			esc_html( _n( '%d item', '%d items', $item_count, 'wpmediaverse' ) ),
			(int) $item_count
		);
		echo '</span>';
		echo '</div>';
	}

	/**
	 * Render the album-upload "Add Media" button + hidden dropzone.
	 *
	 * The behavior lives in assets/js/frontend/bp-tab-upload.js, which reads the
	 * album id from the wrap's data-album-id attribute. Context-specific upload
	 * fields come from extra_upload_fields() (localized, not inline JS).
	 *
	 * @param int $album_id Album CPT ID.
	 */
	protected function render_album_upload_form( int $album_id ): void {
		$this->enqueue_upload_assets();

		// Save brings the member back to this tab's album view, not the standalone album page.
		$pick_url = \WPMediaVerse\Core\DashboardSections::album_pick_url( $album_id, $this->album_url( $album_id ) );
		echo '<div class="mvs-bp-profile-actions mvs-album-add-actions">';
		echo '<button type="button" id="mvs-album-upload-btn" class="mvs-btn mvs-btn--primary">';
		echo '<i data-lucide="upload" aria-hidden="true"></i> ' . esc_html__( 'Upload new', 'wpmediaverse' );
		echo '</button>';
		if ( '' !== $pick_url ) {
			echo '<a class="mvs-btn mvs-btn--secondary" href="' . esc_url( $pick_url ) . '"><i data-lucide="images" aria-hidden="true"></i> ' . esc_html__( 'Choose from your media', 'wpmediaverse' ) . '</a>';
		}
		echo '</div>';

		// The album uploader (album-upload.js) is the one owner of uploading into
		// an album; this tab only adds its context fields (a group id) for it.
		wp_enqueue_script( 'mvs-album-upload' );
		echo '<div id="mvs-album-upload-wrap" class="mvs-bp-upload-wrap" style="display:none;" data-album-id="' . (int) $album_id . '" data-upload-extra="' . esc_attr( (string) wp_json_encode( (object) $this->extra_upload_fields() ) ) . '">';
		echo '<input type="file" multiple accept="' . esc_attr( \WPMediaVerse\Services\UploadService::picker_accept() ) . '" id="mvs-album-file-input" style="display:none" />';
		echo '<div class="mvs-bp-dropzone" id="mvs-album-dropzone">';
		echo '<i data-lucide="upload-cloud" aria-hidden="true"></i>';
		echo '<span class="mvs-bp-dropzone-text">' . esc_html__( 'Drop files here or click to upload into this album', 'wpmediaverse' ) . '</span>';
		echo '</div>';
		echo '<div id="mvs-album-upload-preview" class="mvs-bp-upload-preview"></div>';
		echo '<div id="mvs-album-upload-status" class="mvs-bp-upload-status" style="display:none;"></div>';
		echo '<div class="mvs-bp-upload-form-actions">';
		echo '<button type="button" id="mvs-album-upload-cancel" class="mvs-btn mvs-btn-secondary">' . esc_html__( 'Cancel', 'wpmediaverse' ) . '</button>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render the items grid inside a single album view.
	 *
	 * @param int[] $media_ids Media IDs (already sorted by `position`).
	 */
	protected function render_album_items_grid( array $media_ids ): void {
		$layout = \WPMediaVerse\Core\SettingsHelper::grid_layout_class();
		echo '<div class="mvs-media-grid mvs-cols-3' . ( $layout ? ' ' . esc_attr( $layout ) : '' ) . '" data-show-actions="1">';
		foreach ( $media_ids as $media_id ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_grid_item(
				(int) $media_id,
				array(),
				array(
					'show_author'  => false,
					'show_overlay' => false,
					'show_actions' => true,
				)
			);
		}
		echo '</div>';
	}

	/**
	 * Fetch ordered, viewer-gated media IDs for an album.
	 *
	 * Delegates to `AlbumService::viewable_item_ids()` — the one rule
	 * (`album.php` and `AlbumController` both already apply it) — instead of
	 * a raw, ungated `mvs_album_items` scan. Without the gate, a private or
	 * group-only item inside an otherwise-public album rendered its title and
	 * tile to any BP tab visitor: the exact defect `album.php` fixed in the
	 * 2.6.0 member walk, reproduced here because this view kept its own copy
	 * of the query.
	 *
	 * @param int $album_id Album CPT ID.
	 * @return int[]
	 */
	protected function fetch_album_items( int $album_id ): array {
		return \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->viewable_item_ids( $album_id, get_current_user_id() );
	}

	// ============================================================
	// Empty-state renderers — share markup, vary copy via subclass.
	// ============================================================

	protected function render_empty_media(): void {
		echo '<div class="mvs-empty-state">';
		echo '<i data-lucide="images" aria-hidden="true"></i>';
		echo '<p>' . esc_html( $this->is_authorized() ? $this->empty_media_message_owner() : $this->empty_media_message_other() ) . '</p>';
		echo '</div>';
	}

	protected function render_empty_albums(): void {
		echo '<div class="mvs-empty-state">';
		echo '<i data-lucide="images" aria-hidden="true"></i>';
		echo '<p>' . esc_html( $this->is_authorized() ? $this->empty_albums_message_owner() : $this->empty_albums_message_other() ) . '</p>';
		echo '</div>';
	}

	protected function render_empty_single_album(): void {
		echo '<div class="mvs-empty-state">';
		echo '<i data-lucide="images" aria-hidden="true"></i>';
		echo '<p>' . esc_html( $this->is_authorized() ? $this->empty_single_album_message_owner() : $this->empty_single_album_message_other() ) . '</p>';
		echo '</div>';
	}
}
