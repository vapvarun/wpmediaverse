<?php
/**
 * ProfileTabIntegration — user profile media tab for BuddyPress.
 *
 * Adds a "Media" tab with sub-tabs (All Media, Albums) to BuddyPress
 * member profiles. The actual rendering — upload form, grid, albums,
 * single-album view — is shared with the group tab via
 * `BaseBPTabIntegration`. This subclass supplies only the
 * profile-specific bits: BP nav setup, the media-count badge, scope
 * queries (`WHERE post_author = $user_id`), owner check, and copy.
 *
 * @package WPMediaVerse\Integrations\BuddyPress
 */

namespace WPMediaVerse\Integrations\BuddyPress;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the Media tab on BuddyPress member profiles.
 */
class ProfileTabIntegration extends BaseBPTabIntegration {

	/**
	 * Register profile tab hooks.
	 */
	public function init(): void {
		if ( ! function_exists( 'buddypress' ) ) {
			return;
		}

		add_action( 'bp_setup_nav', array( $this, 'add_profile_tab' ), 100 );
		add_action( 'bp_template_redirect', array( $this, 'update_media_tab_count' ) );

		// Keep MediaVerse's own stylesheets alive on its profile Media tabs.
		// The Media / Albums / Documents tabs are MediaVerse content rendered
		// inside a BuddyPress profile — BuddyNext does not replace them — so they
		// must keep their CSS. Without this, on a BuddyNext site the handoff's
		// enforce_frontend_presence() sweep deregisters every mvs-* handle here
		// too, and the tabs paint with empty --mvs tokens: bare <ul> lists,
		// icons at viewBox size, no grid spacing. This exempts
		// only the two stylesheets the tab content needs; the rest of the UI
		// suppression is left untouched.
		$this->register_shared_hooks();

		// Resolve member profile URLs to the BP member page. Lives here so core
		// (TemplateHelpers::get_user_profile_url) stays standalone — it defaults
		// to the plugin's own /media/@login/ route and BP/BuddyNext override via
		// this filter. No bp_* calls in core templates or helpers.
		add_filter( 'mvs_user_profile_url', array( $this, 'filter_user_profile_url' ), 10, 2 );

		// Themes that draw an icon per BuddyPress tab (Reign 8.1+) learn ours here; without it they show their
		// generic icon on Media and Documents.
		add_filter( 'reign_bp_nav_icons', array( $this, 'nav_icons' ) );
	}

	/**
	 * Icons for the Media sub-tabs, keyed by nav slug. "all" is a common slug, so it is claimed only on a
	 * member's Media screen.
	 *
	 * @param mixed $icons Slug => icon name.
	 * @return array<string,string>
	 */
	public function nav_icons( $icons ): array {
		$icons              = (array) $icons;
		$icons['documents'] = 'file-text';
		if ( function_exists( 'bp_is_user' ) && bp_is_user() && bp_is_current_component( 'media' ) ) {
			$icons['all'] = 'image';
		}
		return $icons;
	}


	/**
	 * Resolve a member's profile URL to their BuddyPress member page.
	 *
	 * Covers BuddyNext as well, since it exposes the same bp_* functions.
	 *
	 * @param string $url     Standalone default URL (passed through if BP can't resolve).
	 * @param int    $user_id User ID.
	 * @return string
	 */
	public function filter_user_profile_url( string $url, int $user_id ): string {
		if ( function_exists( 'bp_members_get_user_url' ) ) {
			$bp_url = (string) bp_members_get_user_url( $user_id );
		} elseif ( function_exists( 'bp_core_get_user_domain' ) ) {
			$bp_url = (string) bp_core_get_user_domain( $user_id );
		} else {
			return $url;
		}

		return '' !== $bp_url ? $bp_url : $url;
	}

	/**
	 * Add a Media tab on the user profile with sub-tabs.
	 */
	public function add_profile_tab(): void {
		if ( ! function_exists( 'bp_core_new_nav_item' ) ) {
			return;
		}

		$user_domain = bp_displayed_user_domain();
		$media_link  = trailingslashit( $user_domain . 'media' );

		bp_core_new_nav_item(
			array(
				'name'                => __( 'Media', 'wpmediaverse' ),
				'slug'                => 'media',
				'parent_url'          => $media_link,
				'parent_slug'         => buddypress()->profile->slug,
				'screen_function'     => array( $this, 'render_profile_media_tab' ),
				'position'            => 80,
				'default_subnav_slug' => 'all',
			)
		);

		bp_core_new_subnav_item(
			array(
				'name'            => __( 'Media', 'wpmediaverse' ),
				'slug'            => 'all',
				'parent_url'      => $media_link,
				'parent_slug'     => 'media',
				'screen_function' => array( $this, 'render_profile_media_tab' ),
				'position'        => 10,
			)
		);

		bp_core_new_subnav_item(
			array(
				'name'            => __( 'Albums', 'wpmediaverse' ),
				'slug'            => 'albums',
				'parent_url'      => $media_link,
				'parent_slug'     => 'media',
				'screen_function' => array( $this, 'render_profile_albums_tab' ),
				'position'        => 20,
			)
		);

		// Documents sub-tab — only when the feature is switched on site-wide
		// (Pro flips `mvs_documents_enabled`). Free owns the tab; Pro renders the
		// viewer-scoped, privacy-filtered list (documents are a Pro feature and
		// their permission ladder lives there). Missing the guard would put an
		// always-empty Documents tab on every profile of a Free-only site.
		if ( \WPMediaVerse\Core\Plugin::documents_enabled() ) {
			bp_core_new_subnav_item(
				array(
					'name'            => __( 'Documents', 'wpmediaverse' ),
					'slug'            => 'documents',
					'parent_url'      => $media_link,
					'parent_slug'     => 'media',
					'screen_function' => array( $this, 'render_profile_documents_tab' ),
					'position'        => 30,
				)
			);
		}
	}

	/**
	 * Update the Media tab name with the media count (runs on bp_template_redirect).
	 *
	 * Profile-only — the group tab doesn't need a count badge because
	 * the group nav doesn't show one in the BP default theme.
	 */
	public function update_media_tab_count(): void {
		if ( ! bp_is_user() ) {
			return;
		}

		$displayed_user_id = bp_displayed_user_id();
		if ( ! $displayed_user_id ) {
			return;
		}

		// Viewer-aware count via the repository privacy gate — members/friends
		// items are not counted for viewers outside those audiences
		$media_count = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )
			->count_visible_by_author( $displayed_user_id, null, array( 'exclude_non_cover_group' => true ) ); // A multi-photo post counts once, as the tab's grid shows it.

		if ( $media_count > 0 ) {
			$nav_name = sprintf(
				/* translators: %s: media count */
				__( 'Media', 'wpmediaverse' ) . ' <span class="count">%s</span>',
				$media_count
			);
			buddypress()->members->nav->edit_nav( array( 'name' => $nav_name ), 'media' );
		}

		// Documents gets the same badge, for the same reason Media has one: two
		// sibling tabs where only one advertises how much is behind it left a
		// visitor unable to tell a full Documents tab from an empty one. Worse
		// at zero media, where the Media badge is suppressed entirely and a
		// profile with 40 documents showed no numbers at all.
		//
		// Free cannot count them. Documents are Pro's - rows, folders, grants
		// and the privacy resolution all live there, and a raw index count here
		// would advertise documents the viewer may not open. So this asks, exactly the way the
		// LIST already asks via `mvs_profile_documents_html`, and renders
		// nothing when Pro is absent.
		if ( ! \WPMediaVerse\Core\Plugin::documents_enabled() ) {
			return;
		}

		/**
		 * Viewer-scoped count of the profile owner's documents.
		 *
		 * Answered by Pro. Free has no way to count documents the viewer is
		 * allowed to see and must not guess.
		 *
		 * @since 2.5.0
		 *
		 * @param int $count     Document count. Default 0 (no badge).
		 * @param int $owner_id  The profile owner.
		 * @param int $viewer_id The current viewer (0 when logged out).
		 */
		$doc_count = (int) apply_filters(
			'mvs_profile_documents_count',
			0,
			(int) $displayed_user_id,
			get_current_user_id()
		);

		if ( $doc_count > 0 ) {
			$doc_nav_name = sprintf(
				/* translators: %s: document count */
				__( 'Documents', 'wpmediaverse' ) . ' <span class="count">%s</span>',
				$doc_count
			);
			buddypress()->members->nav->edit_nav( array( 'name' => $doc_nav_name ), 'documents', 'media' );
		}
	}

	/**
	 * BP screen function for the All Media subnav.
	 */
	public function render_profile_media_tab(): void {
		add_action( 'bp_template_content', array( $this, 'media_content' ) );
		bp_core_load_template( 'members/single/plugins' );
	}

	/**
	 * BP screen function for the Albums subnav. Routes to single-album
	 * view if a slug is present in the URL.
	 */
	public function render_profile_albums_tab(): void {
		$album_slug = bp_action_variable( 0 );
		if ( $album_slug ) {
			add_action(
				'bp_template_content',
				function () use ( $album_slug ) {
					$this->single_album_content( (string) $album_slug );
				}
			);
		} else {
			add_action( 'bp_template_content', array( $this, 'albums_content' ) );
		}
		bp_core_load_template( 'members/single/plugins' );
	}

	/**
	 * BP screen function for the Documents subnav.
	 */
	public function render_profile_documents_tab(): void {
		add_action( 'bp_template_content', array( $this, 'documents_content' ) );
		bp_core_load_template( 'members/single/plugins' );
	}

	/**
	 * Render the displayed member's documents inside their profile.
	 *
	 * Free owns the tab but cannot render the document ladder — rows, folders,
	 * grants and the privacy resolution all live in Pro. So this emits a seam
	 * Pro answers with the finished, VIEWER-SCOPED, privacy-filtered HTML. The
	 * viewer id travels with it precisely because the list is viewer-relative:
	 * the owner sees everything, a member sees members-level + public + anything
	 * shared with them, a stranger sees only public. Pro is responsible for
	 * filtering every row through PermissionService before it renders — Free has
	 * no way to, and must not, list documents itself.
	 */
	public function documents_content(): void {
		// Same CSS bundle the Media and Albums tabs load (mvs-frontend design
		// tokens + mvs-bp-integration, which carries the .mvs-profile-documents
		// rules). Enqueued here so the list is styled whether Pro renders it or
		// Free paints the empty state.
		$this->enqueue_assets();

		$owner_id  = (int) bp_displayed_user_id();
		$viewer_id = (int) get_current_user_id();

		/**
		 * Viewer-scoped documents HTML for a member's profile.
		 *
		 * Answered by Pro. Default '' means "nothing to show" — either the
		 * feature is inert or the viewer may see none of this member's
		 * documents — and Free renders the empty state below.
		 *
		 * @since 2.4.0
		 *
		 * @param string $html      Rendered list HTML. Default ''.
		 * @param int    $owner_id  The profile owner whose documents to list.
		 * @param int    $viewer_id The current viewer (0 when logged out).
		 */
		$html = (string) apply_filters( 'mvs_profile_documents_html', '', $owner_id, $viewer_id );

		// The profile tab SHOWS the owner's documents; managing them happens in
		// the one drive, the dashboard's documents section.
		$is_owner   = $viewer_id > 0 && $viewer_id === $owner_id;
		$manage_url = ( $is_owner && \WPMediaVerse\Core\DashboardSections::exists( 'documents' ) && (int) get_option( 'mvs_page_dashboard', 0 ) )
			? \WPMediaVerse\Core\DashboardSections::url( 'documents' )
			: '';

		if ( '' !== trim( $html ) ) {
			if ( '' !== $manage_url ) {
				printf(
					'<p><a class="mvs-btn mvs-btn--secondary mvs-btn--small" href="%s">%s</a></p>',
					esc_url( $manage_url ),
					esc_html__( 'Manage in your documents', 'wpmediaverse' )
				);
			}

			// Pro escapes each field as it builds the list.
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Pro renderer escapes every value.
			return;
		}

		$message  = $is_owner
			? __( "You haven't added any documents yet.", 'wpmediaverse' )
			: __( 'No documents to show.', 'wpmediaverse' );

		$mvs_out = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_block_empty_state(
			array(
				'icon'    => 'file-text',
				'message' => $message,
				'actions' => '' !== $manage_url
					? array(
						array(
							'url'   => $manage_url,
							'label' => __( 'Manage in your documents', 'wpmediaverse' ),
						),
					)
					: array(),
			)
		);
		echo $mvs_out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper returns escaped markup.
	}

	// ============================================================
	// BaseBPTabIntegration contract — profile-specific implementations.
	// ============================================================

	protected function is_authorized(): bool {
		$user_id = bp_displayed_user_id();
		return is_user_logged_in() && get_current_user_id() === (int) $user_id;
	}

	protected function fetch_media_ids( int $per_page, int $offset ): array {
		$user_id = (int) bp_displayed_user_id();
		$repo    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// Viewer-aware, one tile per gallery: the same rule as Explore and as
		// this tab's Load More (group_covers), so page 1 and page 2 agree.
		$total = $repo->count_visible_by_author( $user_id, null, array( 'exclude_non_cover_group' => true ) );

		if ( ! $total ) {
			return array(
				'ids'   => array(),
				'total' => 0,
			);
		}

		$rows = $repo->query_by_author(
			$user_id,
			array(
				'limit'                   => $per_page,
				'offset'                  => $offset,
				'exclude_non_cover_group' => true,
			)
		);

		return array(
			'ids'   => array_map( 'intval', array_column( $rows, 'media_id' ) ),
			'total' => $total,
		);
	}

	protected function get_albums_query_args( int $per_page, int $paged ): array {
		return array(
			'post_type'      => 'mvs_album',
			'post_status'    => 'publish',
			'author'         => (int) bp_displayed_user_id(),
			'posts_per_page' => $per_page,
			'paged'          => $paged,
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
	}

	protected function album_belongs_to_context( \WP_Post $album ): bool {
		return (int) $album->post_author === (int) bp_displayed_user_id();
	}

	protected function get_albums_index_url(): string {
		return trailingslashit( bp_displayed_user_domain() . 'media/albums' );
	}

	protected function empty_media_message_owner(): string {
		return __( "You haven't uploaded any media yet. Get started!", 'wpmediaverse' );
	}

	protected function empty_media_message_other(): string {
		return __( "This user hasn't uploaded any media yet.", 'wpmediaverse' );
	}

	protected function empty_albums_message_owner(): string {
		return __( "You haven't created any albums yet.", 'wpmediaverse' );
	}

	protected function empty_albums_message_other(): string {
		return __( "This user hasn't created any albums yet.", 'wpmediaverse' );
	}

	protected function empty_single_album_message_owner(): string {
		return __( 'This album is empty. Upload new media, or choose from media you have already shared.', 'wpmediaverse' );
	}

	protected function empty_single_album_message_other(): string {
		return __( 'This album is empty.', 'wpmediaverse' );
	}

	protected function load_more_data_attrs(): array {
		return array(
			'data-author' => (int) bp_displayed_user_id(),
		);
	}

	protected function extra_upload_form_fields(): string {
		return '';
	}

	protected function extra_upload_fields(): array {
		return array();
	}

	protected function render_sub_tabs( string $active ): void {
		// Profile uses BP's native subnav (Media / Albums), so no inline tabs needed.
	}

	protected function album_form_extra_fields(): string {
		return '';
	}
}
