<?php
/**
 * Template: Media Explore/Archive.
 *
 * Queries mvs_media_index directly instead of WP_Query.
 * Unified feed displaying both media items and albums (Instagram-style).
 * Override by copying to your-theme/wpmediaverse/explore.php
 *
 * @package WPMediaVerse
 * @version 2.8.0
 */

defined( 'ABSPATH' ) || exit;

\WPMediaVerse\Core\TemplateHelpers::site_header();

do_action( 'mvs_before_content' );

require MVS_PLUGIN_DIR . 'templates/partials/router-region-open.php';

// Archive URL (base media page).
$mvs_archive_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_url();
?>
<?php // Logged-out CTA banner. ?>
<?php if ( ! is_user_logged_in() ) : ?>
	<div class="mvs-logged-out-banner" id="mvs-logged-out-banner">
		<div class="mvs-logged-out-banner__content">
			<strong><?php esc_html_e( 'Join the community', 'wpmediaverse' ); ?></strong>
			<span><?php esc_html_e( 'Upload, share, and discover media', 'wpmediaverse' ); ?></span>
		</div>
		<div class="mvs-logged-out-banner__actions">
			<a href="<?php echo esc_url( \WPMediaVerse\Core\TemplateHelpers::login_url( $mvs_archive_url ) ); ?>" class="mvs-btn mvs-btn--primary mvs-btn--small">
				<?php esc_html_e( 'Log In', 'wpmediaverse' ); ?>
			</a>
			<?php if ( get_option( 'users_can_register' ) ) : ?>
				<a href="<?php echo esc_url( wp_registration_url() ); ?>" class="mvs-btn mvs-btn--secondary mvs-btn--small">
					<?php esc_html_e( 'Register', 'wpmediaverse' ); ?>
				</a>
			<?php endif; ?>
		</div>
		<button type="button" class="mvs-logged-out-banner__close" id="mvs-logged-out-banner-close"
			aria-label="<?php esc_attr_e( 'Dismiss', 'wpmediaverse' ); ?>">&times;</button>
	</div>
	<?php
	// @deprecated 2.3.0 Not the enqueue site any more — Core\Plugin::enqueue_frontend_assets()
	// enqueues this handle for every MVS-owned page. Enqueuing from a template body only
	// ever worked on a hard page load: the <script> tag prints in wp_footer, OUTSIDE
	// [data-wp-router-region="mvs/main"], so a client-side navigation swapped in the markup
	// without ever delivering the script (Basecamp #10148246386, #10134243697). Left as an
	// idempotent no-op because themes may override this template — Production Rule #5.
	?>
	<?php wp_enqueue_script( 'mvs-dismissible' ); ?>
<?php endif; ?>

<div class="mvs-explore-page">
	<?php
	// Profile user detection (set by TemplateLoader).
	$mvs_profile = isset( $GLOBALS['mvs_profile_user'] ) ? $GLOBALS['mvs_profile_user'] : null;

	// Resolved BEFORE the header branch, not inside it. These were assigned only
	// when `! $mvs_profile`, yet read unconditionally further down (the toolbar's
	// hidden inputs), so every profile route — /media/@user/ — emitted two
	// "Undefined variable" warnings per request. The scattered `?? ''` and
	// `! empty()` guards at the other read sites were the symptom of exactly
	// that. One initialisation here makes every consumer safe on both branches.
	$mvs_filter_tag = get_query_var( 'mvs_tag', '' );
	if ( ! $mvs_filter_tag && isset( $_GET['mvs_tag'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
		$mvs_filter_tag = sanitize_text_field( wp_unslash( $_GET['mvs_tag'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}
	$mvs_filter_cat = get_query_var( 'mvs_category', '' );
	?>

	<?php if ( ! $mvs_profile ) : ?>
	<header class="mvs-explore-header">
		<h1>
		<?php

		if ( $mvs_filter_tag ) {
			$tag_term = get_term_by( 'slug', $mvs_filter_tag, 'mvs_tag' );
			printf(
				/* translators: %s: tag name */
				esc_html__( 'Tag: %s', 'wpmediaverse' ),
				esc_html( $tag_term ? $tag_term->name : $mvs_filter_tag )
			);
		} elseif ( $mvs_filter_cat ) {
			$cat_term = get_term_by( 'slug', $mvs_filter_cat, 'mvs_category' );
			printf(
				/* translators: %s: category name */
				esc_html__( 'Category: %s', 'wpmediaverse' ),
				esc_html( $cat_term ? $cat_term->name : $mvs_filter_cat )
			);
		} else {
			esc_html_e( 'Explore', 'wpmediaverse' );
		}
		?>
		</h1>
	</header>
	<?php endif; ?>

	<?php
	if ( $mvs_profile ) :
		// Viewer-scoped: count_by_author() applies no audience filter, so this
		// header stat used to count private and members-only media that the
		// visitor could not open. count_visible_by_author() applies the same
		// per-viewer profile rule the grid below uses.
		$mvs_profile_post_count = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->count_visible_by_author( (int) $mvs_profile->ID );
		$mvs_follow_counts      = array(
			'followers' => 0,
			'following' => 0,
		);
		if ( class_exists( '\WPMediaVerse\Core\Plugin' ) ) {
			$mvs_container = \WPMediaVerse\Core\Plugin::container();
			if ( $mvs_container->has( 'follows' ) ) {
				$mvs_follow_counts = $mvs_container->get( 'follows' )->get_counts( $mvs_profile->ID );
			}
		}
		$mvs_is_own_profile = is_user_logged_in() && get_current_user_id() === $mvs_profile->ID;
		$mvs_dashboard_id   = (int) get_option( 'mvs_page_dashboard', 0 );
		$mvs_dashboard_link = $mvs_dashboard_id ? get_permalink( $mvs_dashboard_id ) : '';
		if ( ! $mvs_dashboard_link ) {
			$mvs_dash_page      = get_page_by_path( 'my-media' );
			$mvs_dashboard_link = $mvs_dash_page ? get_permalink( $mvs_dash_page ) : home_url( '/' );
		}
		?>
		<?php
		// Platform-agnostic profile URL (BP / BuddyNext override via filter) so the
		// header avatar + name can route to the integration's profile.
		$mvs_profile_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $mvs_profile->ID );
		?>
	<div class="mvs-profile-header-card">
		<?php if ( $mvs_profile_url ) : ?>
		<a class="mvs-profile-header-avatar-link" href="<?php echo esc_url( $mvs_profile_url ); ?>"><img class="mvs-profile-header-avatar" src="<?php echo esc_url( get_avatar_url( $mvs_profile->ID, array( 'size' => 96 ) ) ); ?>" alt="<?php echo esc_attr( $mvs_profile->display_name ); ?>" width="96" height="96" /></a>
		<?php else : ?>
		<img class="mvs-profile-header-avatar" src="<?php echo esc_url( get_avatar_url( $mvs_profile->ID, array( 'size' => 96 ) ) ); ?>"
			alt="<?php echo esc_attr( $mvs_profile->display_name ); ?>" width="96" height="96" />
		<?php endif; ?>
		<div class="mvs-profile-header-info">
			<div class="mvs-profile-header-top">
				<h1 class="mvs-profile-header-name">
				<?php
				if ( $mvs_profile_url ) {
					printf( '<a href="%s">%s</a>', esc_url( $mvs_profile_url ), esc_html( $mvs_profile->display_name ) );
				} else {
					echo esc_html( $mvs_profile->display_name );
				}
				?>
				</h1>
				<?php if ( $mvs_is_own_profile ) : ?>
					<?php
					// Link to the profile EDIT section, not the dashboard root —
					// "Edit Profile" that lands on /my-media/ takes the member to a
					// media grid, not a form (Basecamp 10226445842).
					// url() always returns a URL (it builds one from the dashboard
					// page when the section declares none), so no fallback is needed.
					$mvs_edit_profile_url = \WPMediaVerse\Core\DashboardSections::url( 'profile' );
					?>
					<a class="mvs-btn mvs-btn--secondary mvs-btn--small" href="<?php echo esc_url( $mvs_edit_profile_url ); ?>">
						<?php esc_html_e( 'Edit Profile', 'wpmediaverse' ); ?>
					</a>
				<?php elseif ( is_user_logged_in() ) : ?>
					<?php
					$mvs_profile_id     = $mvs_profile->ID;
					$mvs_is_own_profile = false;
					include \WPMediaVerse\Core\TemplateLoader::locate( 'profile-actions.php', 'partials' ) ?: MVS_PLUGIN_DIR . 'templates/partials/profile-actions.php';
					?>
				<?php endif; ?>
			</div>
			<div class="mvs-profile-header-stats">
				<span><strong><?php echo esc_html( number_format_i18n( $mvs_profile_post_count ) ); ?></strong> <span class="mvs-count-word" data-one="<?php echo esc_attr( _n( 'media', 'media', 1, 'wpmediaverse' ) ); ?>" data-many="<?php echo esc_attr( _n( 'media', 'media', 2, 'wpmediaverse' ) ); ?>"><?php echo esc_html( _n( 'media', 'media', $mvs_profile_post_count, 'wpmediaverse' ) ); ?></span></span>
				<button type="button" class="mvs-profile-header-stats__link mvs-follows-open"
					data-user-id="<?php echo esc_attr( $mvs_profile->ID ); ?>" data-list="followers">
					<strong><?php echo esc_html( number_format_i18n( $mvs_follow_counts['followers'] ) ); ?></strong> <span class="mvs-count-word" data-one="<?php echo esc_attr( _n( 'follower', 'followers', 1, 'wpmediaverse' ) ); ?>" data-many="<?php echo esc_attr( _n( 'follower', 'followers', 2, 'wpmediaverse' ) ); ?>"><?php echo esc_html( _n( 'follower', 'followers', $mvs_follow_counts['followers'], 'wpmediaverse' ) ); ?></span>
				</button>
				<button type="button" class="mvs-profile-header-stats__link mvs-follows-open"
					data-user-id="<?php echo esc_attr( $mvs_profile->ID ); ?>" data-list="following">
					<strong><?php echo esc_html( number_format_i18n( $mvs_follow_counts['following'] ) ); ?></strong> <span class="mvs-count-word" data-one="<?php echo esc_attr( _n( 'following', 'following', 1, 'wpmediaverse' ) ); ?>" data-many="<?php echo esc_attr( _n( 'following', 'following', 2, 'wpmediaverse' ) ); ?>"><?php echo esc_html( _n( 'following', 'following', $mvs_follow_counts['following'], 'wpmediaverse' ) ); ?></span>
				</button>
			</div>
			<?php include \WPMediaVerse\Core\TemplateLoader::locate( 'follows-modal.php', 'partials' ) ?: MVS_PLUGIN_DIR . 'templates/partials/follows-modal.php'; ?>
			<?php if ( $mvs_profile->description ) : ?>
				<p class="mvs-profile-header-bio"><?php echo esc_html( $mvs_profile->description ); ?></p>
			<?php endif; ?>
		</div>
	</div>
	<?php endif; ?>

	<!-- Search Bar with Media/Users toggle -->
	<div class="mvs-explore-search">
		<form method="get" action="<?php echo esc_url( $mvs_archive_url ); ?>" id="mvs-explore-search-form">
			<div class="mvs-search-bar">
				<div class="mvs-search-mode" role="tablist" aria-label="<?php esc_attr_e( 'Search mode', 'wpmediaverse' ); ?>">
					<button type="button" class="mvs-search-mode-btn active" data-search-mode="media" data-search-label="<?php esc_attr_e( 'Search media', 'wpmediaverse' ); ?>" role="tab" aria-selected="true"><?php esc_html_e( 'Media', 'wpmediaverse' ); ?></button>
					<button type="button" class="mvs-search-mode-btn" data-search-mode="users" data-search-label="<?php esc_attr_e( 'Search people', 'wpmediaverse' ); ?>" role="tab" aria-selected="false"><?php esc_html_e( 'People', 'wpmediaverse' ); ?></button>
				</div>
				<div class="mvs-search-field">
					<svg class="mvs-search-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
					<label for="mvs-search-input" class="screen-reader-text"><?php esc_html_e( 'Search media', 'wpmediaverse' ); ?></label>
					<?php // `q`, never `s`: on a real page `s` becomes the site's own search (Basecamp 10344452624). ?>
					<input type="text" name="<?php echo esc_attr( \WPMediaVerse\Core\TemplateHelpers::EXPLORE_SEARCH_PARAM ); ?>" placeholder="<?php esc_attr_e( 'Search media...', 'wpmediaverse' ); ?>"
						value="<?php echo esc_attr( \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_search() ); ?>" id="mvs-search-input" />
				</div>
			</div>
		</form>
		<!-- User search results (populated via safe DOM methods) -->
		<?php // Runtime-filled; explore-search.js empties it before any navigation so the router never morphs its cards. ?>
		<div class="mvs-user-search-results" id="mvs-user-search-results" style="display:none;"></div>
	</div>

	<?php
	// @deprecated 2.3.0 Not the enqueue site any more — Core\Plugin::enqueue_frontend_assets()
	// enqueues this handle for every MVS-owned page. Enqueuing from a template body only
	// ever worked on a hard page load: the <script> tag prints in wp_footer, OUTSIDE
	// [data-wp-router-region="mvs/main"], so a client-side navigation swapped in the markup
	// without ever delivering the script (Basecamp #10148246386, #10134243697). Left as an
	// idempotent no-op because themes may override this template — Production Rule #5.
	?>
<?php wp_enqueue_script( 'mvs-explore-search' ); ?>

	<?php
	// One tag cloud for every Explore layout: Free's grid and all Pro feed layouts
	// render this same partial, so the chips cannot drift apart again.
	require \WPMediaVerse\Core\TemplateLoader::locate( 'explore-tag-cloud.php', 'partials' );
	?>

	<?php
	// --- Query media via MediaRepository (TIER-D query engine) ---
	$per_page = absint( get_option( 'mvs_items_per_page', 12 ) );
	$paged    = max( 1, absint( get_query_var( 'paged' ) ?: get_query_var( 'page' ) ) );
	$offset   = ( $paged - 1 ) * $per_page;

	$mvs_search = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_search();

	// The site-wide Explore rule, the same one the REST feed and Load More use.
	$mvs_privacy   = 'explore';
	$mvs_viewer_id = get_current_user_id();

	// A profile route is a single-author listing, so it takes the purpose-built
	// 'profile' mode - the same rule count_visible_by_author() and every Pro
	// profile layout already use. Without this the Free profile ran 'visible'
	// while Pro ran 'profile': two privacy rules for one surface, and a header
	// count that could not agree with its own grid. Sites can restore the old
	// scope through the mvs_explore_query_args filter below.
	if ( $mvs_profile ) {
		$mvs_viewer_id = get_current_user_id();
		$mvs_privacy   = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->profile_privacy_mode( (int) $mvs_profile->ID, $mvs_viewer_id );
	}

	// Sort and direction come from the URL through the one shared reader, so
	// the Grid, every Pro layout and Load More agree on the order.
	$mvs_sort_args = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_sort();
	$mvs_sort      = $mvs_sort_args['orderby'];
	$mvs_order     = $mvs_sort_args['order'];

	$mvs_query_args = array(
		'status'                   => 'publish',
		'moderation_status'        => 'approved',
		'search'                   => $mvs_search,
		'privacy'                  => $mvs_privacy,
		'viewer_id'                => $mvs_viewer_id,
		'exclude_non_cover_group'  => true,
		'exclude_empty_media_type' => true,
		'orderby'                  => $mvs_sort,
		'order'                    => $mvs_order,
		'limit'                    => $per_page,
		'offset'                   => $offset,
	);

	// Profile user filter.
	if ( $mvs_profile ) {
		$mvs_query_args['author_id'] = (int) $mvs_profile->ID;

		// Same scope as the header count (count_visible_by_author): the owner and moderators also see published
		// items that are pending or rejected and uploads held for review, everyone else only the approved ones.
		$mvs_scope                           = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->author_listing_scope( (int) $mvs_profile->ID, $mvs_viewer_id, 'publish', '' );
		$mvs_query_args['moderation_status'] = $mvs_scope['moderation_status'];
		$mvs_query_args['with_held']         = $mvs_scope['with_held'];
	}

	// Tag filter: resolve slug to term_taxonomy_id. An unknown slug forces the
	// empty-state branch (with a "Tag not found" message + Browse-all CTA)
	// rather than silently returning the unfiltered feed.
	$mvs_invalid_filter_tag = '';
	if ( ! empty( $mvs_filter_tag ) ) {
		$tag_term_obj = get_term_by( 'slug', $mvs_filter_tag, 'mvs_tag' );
		if ( $tag_term_obj ) {
			$mvs_query_args['tag_tt_id'] = (int) $tag_term_obj->term_taxonomy_id;
		} else {
			$mvs_invalid_filter_tag = $mvs_filter_tag;
		}
	}

	// Category filter: same pattern as the tag filter above.
	$mvs_invalid_filter_cat = '';
	if ( ! empty( $mvs_filter_cat ) ) {
		$cat_term_obj = get_term_by( 'slug', $mvs_filter_cat, 'mvs_category' );
		if ( $cat_term_obj ) {
			$mvs_query_args['category_tt_id'] = (int) $cat_term_obj->term_taxonomy_id;
		} else {
			$mvs_invalid_filter_cat = $mvs_filter_cat;
		}
	}

	/**
	 * Filter the Explore feed query args before they reach MediaRepository.
	 *
	 * Escape hatch for sites that need to change what the Explore / profile
	 * feed shows (e.g. include additional statuses, relax the privacy scope).
	 *
	 * @since 1.4.0
	 *
	 * @param array        $mvs_query_args MediaRepository::query() args.
	 * @param \WP_User|null $mvs_profile    Profile user when on a profile feed, else null.
	 */
	$mvs_query_args = apply_filters( 'mvs_explore_query_args', $mvs_query_args, $mvs_profile );

	$mvs_repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

	// The listing's filter in GET /media terms: the badges count under it, and
	// the lightbox sends it to /media/{id}/group so it opens the same set.
	$mvs_gallery_params = array_filter(
		array(
			'media_type' => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_type(),
			'tag'        => (string) $mvs_filter_tag,
			'category'   => (string) $mvs_filter_cat,
			's'          => (string) $mvs_search,
		)
	);
	$mvs_gallery_filter = $mvs_repo->gallery_filter_args( $mvs_gallery_params );
	$mvs_gallery_query  = http_build_query( $mvs_gallery_params );

	// An unknown tag/category slug means "no such filter" -> show the empty
	// state, skip the query entirely.
	if ( '' !== $mvs_invalid_filter_tag || '' !== $mvs_invalid_filter_cat ) {
		$total_items = 0;
		$media_items = array();
		$mvs_listing = array(
			'has_more' => false,
			'capped'   => false,
		);
	} else {
		// A profile is counted exactly; the site-wide grid looks one row ahead
		// instead of counting the whole library, and its number stops at 1,000+.
		$mvs_listing = $mvs_repo->listing_page( $mvs_query_args );
		$total_items = $mvs_listing['total'];
		$media_items = $mvs_listing['items'];
	}

	$max_pages = $mvs_listing['has_more'] ? $paged + 1 : $paged;

	// Explore feed is media-only, recent-upload-first. Albums are static
	// containers (people keep uploading new media INTO an existing album
	// without the album itself getting a fresher date), so mixing them
	// in misrepresents what's actually fresh. Albums live on their own
	// /albums page and via per-album permalinks. The Explore page focuses
	// purely on the media stream. Search / profile / tag / category filters
	// already worked this way; this just removes the album-on-top exception
	// from page 1.

	$has_items = ! empty( $media_items );
	?>

	<?php
	// THE SAME HELPER the drive and the dashboard panels use. `$total_items` has
	// been computed by this template since the feed was written — it is what
	// `$max_pages` divides — and was never displayed, so the busiest list on the
	// site was the one that never said how much it held.
	//
	// Search is not passed: Explore has its own search bar above, with the
	// people/media mode switch attached to it. Sort, direction and the count are
	// what was missing.
	echo \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_explore_sort_toolbar( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the helper escapes every value.
		(int) $total_items,
		array(
			\WPMediaVerse\Core\TemplateHelpers::EXPLORE_SEARCH_PARAM => $mvs_search,
			'mvs_tag'      => $mvs_filter_tag,
			'mvs_category' => $mvs_filter_cat,
		),
		$mvs_listing['capped']
	);
	?>

	<?php do_action( 'mvs_before_explore_grid' ); ?>

	<?php if ( $has_items ) : ?>
		<?php $mvs_grid_cols = max( 2, min( 5, (int) get_option( 'mvs_grid_columns', 3 ) ) ); ?>
		<?php
		// Bulk actions on Explore.
		//
		// The tick boxes are rendered by render_grid_item() and ONLY on media
		// the viewer owns, so this bar can never act on somebody else's photo —
		// the gate is in the markup, not here. A moderator sees exactly what a
		// member sees: one page at one URL, with no invisible capability
		// changing what is drawn. Logged-out visitors get no tiles with boxes,
		// so the bar never appears for them either.
		if ( is_user_logged_in() ) :
			wp_interactivity_state(
				'mvs/explore',
				array(
					'i18n' => array(
						/* translators: %d: number of selected items. */
						'selected'      => __( '%d selected', 'wpmediaverse' ),
						'deleteConfirm' => __( 'Delete the selected items? This cannot be undone.', 'wpmediaverse' ),
						'deleted'       => __( 'Selected items deleted.', 'wpmediaverse' ),
						'privacyDone'   => __( 'Privacy updated.', 'wpmediaverse' ),
						'tagsAdded'     => __( 'Tags added.', 'wpmediaverse' ),
						'movedToAlbum'  => __( 'Added to album.', 'wpmediaverse' ),
						'failed'        => __( 'Bulk action failed.', 'wpmediaverse' ),
						/* translators: 1: number changed. 2: number selected. 3: number skipped. */
						'partial'       => __( '%1$d of %2$d updated. %3$d were not yours to change.', 'wpmediaverse' ),
					),
				)
			);
			?>
			<div class="mvs-bulk-bar" data-wp-interactive="mvs/explore"
				<?php
				// userId scopes the album picker's request to the member's own
				// albums, exactly as the dashboard picker does. Without it the
				// picker listed every album on the site and every foreign choice
				// died with 403 mvs_forbidden. Basecamp 10320911477.
				echo wp_interactivity_data_wp_context( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					array(
						'restUrl' => esc_url_raw( rest_url( 'mvs/v1/' ) ),
						'userId'  => get_current_user_id(),
					)
				);
				?>
				data-wp-on-document--keydown="actions.exploreBulkKeydown"
				data-wp-bind--hidden="!state.hasBulk" hidden
				role="region" aria-label="<?php esc_attr_e( 'Bulk actions', 'wpmediaverse' ); ?>">
				<span class="mvs-bulk-count" data-wp-text="state.bulkLabel"></span>

				<?php if ( \WPMediaVerse\Services\PrivacyService::user_may_choose_privacy() ) : // Owner lock; the dashboard bar is gated the same way. Basecamp 10320619418. ?>
				<label class="mvs-bulk-privacy-label">
					<span class="screen-reader-text"><?php esc_html_e( 'Set privacy for selected', 'wpmediaverse' ); ?></span>
					<select class="mvs-bulk-privacy" data-wp-on--change="actions.setExploreBulkPrivacy">
						<?php \WPMediaVerse\Core\TemplateHelpers::privacy_options(); // The one list every picker prints. ?>
					</select>
				</label>
				<button type="button" class="mvs-btn mvs-btn--small mvs-btn--secondary" data-wp-on--click="actions.exploreBulkPrivacy" data-wp-bind--disabled="state.bulkBusy"><?php esc_html_e( 'Set privacy', 'wpmediaverse' ); ?></button>
				<?php endif; ?>

				<label class="mvs-bulk-album-label">
					<span class="screen-reader-text"><?php esc_html_e( 'Add selected to album', 'wpmediaverse' ); ?></span>
					<select class="mvs-bulk-album" data-wp-on--change="actions.setExploreBulkAlbum" data-wp-on--focus="actions.ensureExploreAlbums">
						<option value="0"><?php esc_html_e( 'Add to album…', 'wpmediaverse' ); ?></option>
						<template data-wp-each="state.bulkAlbums">
							<option data-wp-bind--value="context.item.id" data-wp-text="context.item.title"></option>
						</template>
					</select>
				</label>
				<button type="button" class="mvs-btn mvs-btn--small mvs-btn--secondary" data-wp-on--click="actions.exploreBulkAlbum" data-wp-bind--disabled="state.bulkBusy"><?php esc_html_e( 'Add', 'wpmediaverse' ); ?></button>

				<label class="mvs-bulk-tags-label">
					<span class="screen-reader-text"><?php esc_html_e( 'Tags to add to selected', 'wpmediaverse' ); ?></span>
					<input type="text" class="mvs-bulk-tags" placeholder="<?php esc_attr_e( 'Add tags (comma separated)', 'wpmediaverse' ); ?>"
						data-wp-bind--value="state.bulkTags" data-wp-on--input="actions.setExploreBulkTags" />
				</label>
				<button type="button" class="mvs-btn mvs-btn--small mvs-btn--secondary" data-wp-on--click="actions.exploreBulkTags" data-wp-bind--disabled="state.bulkBusy"><?php esc_html_e( 'Add tags', 'wpmediaverse' ); ?></button>

				<button type="button" class="mvs-btn mvs-btn--small mvs-btn--danger" data-wp-on--click="actions.exploreBulkDelete"><?php esc_html_e( 'Delete', 'wpmediaverse' ); ?></button>
				<button type="button" class="mvs-btn mvs-btn--small mvs-btn--secondary" data-wp-on--click="actions.selectAllExploreBulk"><?php esc_html_e( 'Select all', 'wpmediaverse' ); ?></button>
				<button type="button" class="mvs-btn mvs-btn--small mvs-btn--secondary" data-wp-on--click="actions.clearExploreBulk"><?php esc_html_e( 'Clear', 'wpmediaverse' ); ?></button>
			</div>
			<?php
		endif;
		?>
		<?php
		// One emitter for every grid's layout class, so a new layout cannot
		// reach some surfaces and miss others. Basecamp 10297763824.
		$mvs_layout_class = \WPMediaVerse\Core\SettingsHelper::grid_layout_class();
		?>
		<div class="mvs-media-grid mvs-cols-<?php echo (int) $mvs_grid_cols; ?> mvs-feed<?php echo $mvs_layout_class ? ' ' . esc_attr( $mvs_layout_class ) : ''; ?>" data-mvs-grid-container data-mvs-gallery-filter="<?php echo esc_attr( $mvs_gallery_query ); ?>">
			<?php
			// Render media items from index table.
			$media_ids_for_stats = array_map( 'intval', array_column( $media_items, 'media_id' ) );
			// Batch-load index + all meta for the whole page in 2 queries so each
			// tile renders from the request cache instead of ~14 queries/tile. (1.7.0)
			$mvs_repo->prefetch( $media_ids_for_stats );
			$mvs_repo->gallery_tile_counts( $media_ids_for_stats, null, $mvs_gallery_filter ); // One batch for every badge.
			$stats_data = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->bulk_get_stats( $media_ids_for_stats );

			foreach ( $media_items as $item ) :
				$item_id  = (int) $item['media_id'];
				$my_stats = $stats_data[ $item_id ] ?? array();
				\WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_grid_item(
					$item_id,
					$my_stats,
					// `bulk` is opt-in per surface: the same helper renders
					// albums, collections and both BuddyPress tabs, and only
					// Explore asked for selection.
					array(
						'show_author'    => true,
						'bulk'           => is_user_logged_in(),
						'gallery_filter' => $mvs_gallery_filter,
					)
				);
			endforeach;
			?>
		</div>

		<?php if ( $max_pages > 1 ) : ?>
			<div class="mvs-load-more">
				<button type="button" class="mvs-load-more-btn"
					data-rest-url="<?php echo esc_attr( rest_url( 'mvs/v1/' ) ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
					data-page="<?php echo esc_attr( $paged ); ?>"
					data-per-page="<?php echo esc_attr( $per_page ); ?>"
					data-endpoint="media"
					data-layout="grid"
					data-tag="<?php echo esc_attr( get_query_var( 'mvs_tag', '' ) ); ?>"
					data-category="<?php echo esc_attr( get_query_var( 'mvs_category', '' ) ); ?>"
					data-search="<?php echo esc_attr( $mvs_search ); ?>"
					<?php // No scope: REST then applies the same viewer privacy as page 1 (public + members + own). ?>
					<?php if ( $mvs_profile ) : ?>
					data-author="<?php echo absint( $mvs_profile->ID ); ?>"
					<?php endif; ?>
					data-group-covers="true">
					<span class="mvs-load-more-label"><?php esc_html_e( 'Load More', 'wpmediaverse' ); ?></span>
					<span class="mvs-load-more-spinner"></span>
				</button>
			</div>
			<p class="mvs-load-more-end" hidden>
				<?php esc_html_e( "You're all caught up!", 'wpmediaverse' ); ?>
			</p>
		<?php endif; ?>
	<?php else : ?>
		<?php if ( ! empty( $mvs_invalid_filter_tag ) || ! empty( $mvs_invalid_filter_cat ) ) : ?>
			<?php
			$mvs_invalid_term = ! empty( $mvs_invalid_filter_tag ) ? $mvs_invalid_filter_tag : $mvs_invalid_filter_cat;
			$mvs_invalid_kind = ! empty( $mvs_invalid_filter_tag ) ? 'tag' : 'category';
			?>
			<div class="mvs-empty-state-frontend">
				<span class="mvs-empty-state-icon"><i data-lucide="search-x" aria-hidden="true"></i></span>
				<h3>
					<?php
					if ( 'tag' === $mvs_invalid_kind ) {
						printf(
							/* translators: %s: tag slug that could not be found. */
							esc_html__( 'Tag "%s" not found', 'wpmediaverse' ),
							esc_html( $mvs_invalid_term )
						);
					} else {
						printf(
							/* translators: %s: category slug that could not be found. */
							esc_html__( 'Category "%s" not found', 'wpmediaverse' ),
							esc_html( $mvs_invalid_term )
						);
					}
					?>
				</h3>
				<p><?php esc_html_e( 'Browse all media, or pick a popular tag below.', 'wpmediaverse' ); ?></p>
				<div class="mvs-empty-state-actions">
					<a href="<?php echo esc_url( $mvs_archive_url ); ?>" class="mvs-btn mvs-btn--primary">
						<?php esc_html_e( 'Browse all media', 'wpmediaverse' ); ?>
					</a>
				</div>
				<?php
				// Same source as the cloud at the top of the page: counted against
				// the media index so a suggested tag always has media behind it.
				$mvs_popular_tags = \WPMediaVerse\Core\Plugin::container()->get( 'cache' )->tag_cloud( 5 );
				if ( ! empty( $mvs_popular_tags ) ) :
					?>
					<div class="mvs-tag-cloud mvs-empty-state-tags">
						<?php foreach ( $mvs_popular_tags as $mvs_popular_tag ) : ?>
							<a href="<?php echo esc_url( add_query_arg( 'mvs_tag', $mvs_popular_tag->slug, $mvs_archive_url ) ); ?>" class="mvs-tag-cloud-item">
								<?php echo esc_html( $mvs_popular_tag->name ); ?>
							</a>
						<?php endforeach; ?>
					</div>
					<?php
				endif;
				?>
			</div>
		<?php elseif ( $mvs_search ) : ?>
			<div class="mvs-empty-state-frontend">
				<span class="mvs-empty-state-icon"><i data-lucide="search-x" aria-hidden="true"></i></span>
				<h3>
					<?php
					printf(
						/* translators: %s: search term entered by the user. */
						esc_html__( 'No results for "%s"', 'wpmediaverse' ),
						esc_html( $mvs_search )
					);
					?>
				</h3>
				<p><?php esc_html_e( 'Try a different keyword or browse by popular tag:', 'wpmediaverse' ); ?></p>
				<div class="mvs-empty-state-actions">
					<a href="<?php echo esc_url( $mvs_archive_url ); ?>" class="mvs-btn mvs-btn--primary">
						<?php esc_html_e( 'Browse all media', 'wpmediaverse' ); ?>
					</a>
				</div>
				<?php
				// Same source as the cloud at the top of the page: counted against
				// the media index so a suggested tag always has media behind it.
				$mvs_popular_tags = \WPMediaVerse\Core\Plugin::container()->get( 'cache' )->tag_cloud( 5 );
				if ( ! empty( $mvs_popular_tags ) ) :
					?>
					<div class="mvs-tag-cloud mvs-empty-state-tags">
						<?php foreach ( $mvs_popular_tags as $mvs_popular_tag ) : ?>
							<a href="<?php echo esc_url( add_query_arg( 'mvs_tag', $mvs_popular_tag->slug, $mvs_archive_url ) ); ?>" class="mvs-tag-cloud-item">
								<?php echo esc_html( $mvs_popular_tag->name ); ?>
							</a>
						<?php endforeach; ?>
					</div>
					<?php
				endif;
				?>
			</div>
		<?php elseif ( '' !== $mvs_filter_tag || '' !== $mvs_filter_cat ) : ?>
			<?php
			/*
			 * A filter that RESOLVED but matched nothing. Without this branch it
			 * fell through to "No media has been shared yet / Be the first to
			 * share something with the community!" — telling a member the site is
			 * empty when they are two clicks into a filtered view of a site with
			 * thousands of items (Basecamp 10259632183). Say what actually
			 * happened and offer the way back out.
			 */
			$mvs_empty_term = '' !== $mvs_filter_tag ? $mvs_filter_tag : $mvs_filter_cat;
			$mvs_empty_obj  = '' !== $mvs_filter_tag
				? get_term_by( 'slug', $mvs_filter_tag, 'mvs_tag' )
				: get_term_by( 'slug', $mvs_filter_cat, 'mvs_category' );
			?>
			<div class="mvs-empty-state-frontend">
				<span class="mvs-empty-state-icon"><i data-lucide="search-x" aria-hidden="true"></i></span>
				<h3>
					<?php
					printf(
						esc_html(
							'' !== $mvs_filter_tag
								/* translators: %s: tag name being filtered on. */
								? __( 'No media tagged "%s" yet', 'wpmediaverse' )
								/* translators: %s: category name being filtered on. */
								: __( 'No media in "%s" yet', 'wpmediaverse' )
						),
						esc_html( $mvs_empty_obj ? $mvs_empty_obj->name : $mvs_empty_term )
					);
					?>
				</h3>
				<p><?php esc_html_e( 'Nothing matches this filter right now. Browse everything, or pick another filter.', 'wpmediaverse' ); ?></p>
				<div class="mvs-empty-state-actions">
					<a href="<?php echo esc_url( $mvs_archive_url ); ?>" class="mvs-btn mvs-btn--primary">
						<?php esc_html_e( 'Browse all media', 'wpmediaverse' ); ?>
					</a>
				</div>
			</div>
		<?php elseif ( '' !== \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_type() ) : ?>
			<div class="mvs-empty-state-frontend">
				<span class="mvs-empty-state-icon"><i data-lucide="search-x" aria-hidden="true"></i></span>
				<h3><?php esc_html_e( 'Nothing of this type yet', 'wpmediaverse' ); ?></h3>
				<p><?php esc_html_e( 'Choose another type above, or browse everything.', 'wpmediaverse' ); ?></p>
				<div class="mvs-empty-state-actions">
					<a href="<?php echo esc_url( remove_query_arg( 'mvs_type' ) ); ?>" class="mvs-btn mvs-btn--primary">
						<?php esc_html_e( 'Browse all media', 'wpmediaverse' ); ?>
					</a>
				</div>
			</div>
		<?php else : ?>
			<div class="mvs-empty-state-frontend">
				<span class="mvs-empty-state-icon"><i data-lucide="image-off" aria-hidden="true"></i></span>
				<h3><?php esc_html_e( 'No media has been shared yet', 'wpmediaverse' ); ?></h3>
				<p><?php esc_html_e( 'Be the first to share something with the community!', 'wpmediaverse' ); ?></p>
				<?php
				$mvs_upload_page_id = (int) get_option( 'mvs_page_upload', 0 );
				if ( is_user_logged_in() && $mvs_upload_page_id ) :
					?>
					<a href="<?php echo esc_url( get_permalink( $mvs_upload_page_id ) ); ?>" class="mvs-btn mvs-btn--primary">
						<?php esc_html_e( 'Upload Media', 'wpmediaverse' ); ?>
					</a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>

	<?php
	/**
	 * Fires after the explore grid, symmetric with mvs_before_explore_grid.
	 *
	 * @since 1.1.0
	 */
	do_action( 'mvs_after_explore_grid' );
	?>
</div>
<?php
// Close the router region here — the visible content ends with the
// .mvs-explore-page div above. Everything below (script enqueues, the
// mvs_after_content hook, profile-actions enqueue) emits no markup, so it
// belongs outside the swappable region, consistent with the other templates.
require MVS_PLUGIN_DIR . 'templates/partials/router-region-close.php';

// Enqueue Interactivity API stores.
wp_enqueue_script_module(
	'@mvs/explore-view',
	MVS_PLUGIN_URL . 'src/blocks/explore-view/view.js',
	array( '@wordpress/interactivity' ),
	MVS_VERSION
);

do_action( 'mvs_after_content' );

if ( $mvs_profile ) {
	$mvs_profile_id     = $mvs_profile->ID;
	$mvs_is_own_profile = is_user_logged_in() && get_current_user_id() === $mvs_profile->ID;
	include \WPMediaVerse\Core\TemplateLoader::locate( 'profile-actions-js.php', 'partials' ) ?: MVS_PLUGIN_DIR . 'templates/partials/profile-actions-js.php';
}

\WPMediaVerse\Core\TemplateHelpers::site_footer();
