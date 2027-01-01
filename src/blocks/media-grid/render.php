<?php
/**
 * Server-side render for the media-grid block.
 *
 * Queries mvs_media_index directly instead of WP_Query.
 *
 * @package WPMediaVerse
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Block content.
 * @var WP_Block $block      Block instance.
 */

defined( 'ABSPATH' ) || exit;

// LUCIDE, from the block itself. These icons are <i data-lucide> and need the
// library to hydrate them into SVG. Plugin::enqueue_frontend_assets() only
// enqueues it behind `$is_mvs || $is_archive || $is_mvs_tax || $is_mvs_tpl ||
// $is_mvs_page` (Plugin.php:1343) - and a block dropped on an ORDINARY post
// matches none of those, so the icons stayed unhydrated there.
//
// register_lucide_script() is idempotent (wp_script_is guard) and attaches the
// MutationObserver that re-hydrates icons after an Interactivity region swap.
\WPMediaVerse\Core\Plugin::register_lucide_script();
wp_enqueue_script( 'mvs-lucide' );

// Block attribute is the source of truth when the merchant has explicitly
// set it in the sidebar; falls back to the admin default (Settings →
// Display) when unset/absent/0. Matches edit.js's own "Using admin default"
// help text, which the frontend must honor.
$mvs_grid_columns_attr = isset( $attributes['columns'] ) ? absint( $attributes['columns'] ) : 0;
$columns               = $mvs_grid_columns_attr > 0 ? $mvs_grid_columns_attr : absint( get_option( 'mvs_grid_columns', 3 ) );
// Per-instance layout override; '' inherits the site's Default Layout, which
// is why the attribute's default is '' and not 'grid' - "not set" and
// "deliberately grid" have to stay distinguishable. Assigned BEFORE the line
// below that consumes it: defined after, it was always null, so the override
// silently did nothing and every render emitted a warning.
$mvs_layout_override = isset( $attributes['layout'] ) ? sanitize_text_field( $attributes['layout'] ) : '';

// Resolved through the one emitter every grid uses.
$mvs_layout_class = \WPMediaVerse\Core\SettingsHelper::grid_layout_class( $mvs_layout_override );
$mvs_per_page   = isset( $attributes['perPage'] ) ? absint( $attributes['perPage'] ) : absint( get_option( 'mvs_items_per_page', 12 ) );
$media_type     = isset( $attributes['mediaType'] ) ? sanitize_text_field( $attributes['mediaType'] ) : '';
$category       = isset( $attributes['category'] ) ? sanitize_text_field( $attributes['category'] ) : '';
$mvs_tag        = isset( $attributes['tag'] ) ? sanitize_text_field( $attributes['tag'] ) : '';
$order_by       = isset( $attributes['orderBy'] ) ? sanitize_text_field( $attributes['orderBy'] ) : 'date';
$order_dir      = isset( $attributes['order'] ) && 'asc' === strtolower( $attributes['order'] ) ? 'ASC' : 'DESC';
$show_lightbox  = ! empty( $attributes['showLightbox'] );
$show_reactions = ! empty( $attributes['showReactions'] );
$mvs_show_pagination = ! isset( $attributes['showPagination'] ) || ! empty( $attributes['showPagination'] ); // On by default: grids saved before the switch keep their paging.
$gap            = isset( $attributes['gap'] ) ? absint( $attributes['gap'] ) : 8;
$mvs_user_id    = isset( $attributes['userId'] ) ? absint( $attributes['userId'] ) : 0; // 0 = no filter; > 0 scopes to post_author.

// The block's own style settings (spacing, border, typography, shadow,
// visibility) apply whichever layout draws it, so the wrapper comes first.
$mvs_block_uid = ! empty( $attributes['uniqueId'] ) ? $attributes['uniqueId'] : '';
$mvs_classes = trim(
	implode(
		' ',
		array_filter(
			array(
				'mvs-media-grid-block',
				$mvs_block_uid ? 'mvs-block-' . sanitize_html_class( $mvs_block_uid ) : '',
				\WPMediaVerse\Blocks\StandardAttributes::visibility_classes( $attributes ),
			)
		)
	)
);
$wrapper       = empty( $mvs_shortcode_context ) ? get_block_wrapper_attributes( array( 'class' => $mvs_classes ) ) : 'class="' . esc_attr( $mvs_classes ) . '"';

// A layout this grid cannot draw (a Pro platform layout, or the site's feed
// layout when none is set) is drawn by whoever can.
$mvs_layout_html = \WPMediaVerse\Shortcodes\Shortcodes::gallery_layout_html(
	$mvs_layout_override,
	array(
		'perPage'   => $mvs_per_page,
		'mediaType' => $media_type,
		'category'  => $category,
		'tag'       => $mvs_tag,
		'orderBy'   => $order_by,
		'order'     => strtolower( $order_dir ),
		'userId'    => $mvs_user_id,
	)
);
if ( '' !== $mvs_layout_html ) {
	// Only what the owner set: a saved block leaves out attributes still at their
	// default, so a page nobody edited looks as before (no 24px default padding,
	// no 0 radius over the layout's own corners).
	if ( empty( $mvs_shortcode_context ) && isset( $block ) && $block instanceof \WP_Block ) {
		\WPMediaVerse\Blocks\MVS_CSS::add( $mvs_block_uid, (array) ( $block->parsed_block['attrs'] ?? array() ) );
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wrapper from get_block_wrapper_attributes()/esc_attr(); the layout is escaped field by field by its renderer.
	echo '<div ' . $wrapper . '>' . $mvs_layout_html . '</div>';
	return;
}

if ( empty( $mvs_shortcode_context ) ) {
	\WPMediaVerse\Blocks\MVS_CSS::add( $mvs_block_uid, $attributes );
}

// The grid pages by its own query argument, as core's Query Loop does. /page/2/ belongs to the page it sits on:
// WordPress strips it from a single post and answers 404 on an archive with one page of posts, and two grids on
// one page would move together. A shortcode still honours /page/2/ links made before 2.8.2.
$mvs_page_arg = 'mvs-page' . ( $mvs_block_uid ? '-' . sanitize_key( $mvs_block_uid ) : '' );
$mvs_paged    = empty( $mvs_shortcode_context ) ? 1 : absint( get_query_var( 'paged' ) ?: get_query_var( 'page' ) );
$mvs_paged    = max( 1, isset( $_GET[ $mvs_page_arg ] ) ? absint( $_GET[ $mvs_page_arg ] ) : $mvs_paged ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.

global $wpdb;
// The index is the joined side of a query this template owns; the repository
// supplies the name (Rule 7 — see MediaRepository::index_table()).
$index_table = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->index_table();

// Build WHERE/JOIN clauses.
// A POSITIVE list, not `media_type != ''`.
//
// The exclusion kept out the privacy-only stub rows albums/collections leave in
// mvs_media_index, but it let every OTHER type through - so an unfiltered
// gallery served documents beside photos. On the QA baseline that is 136
// documents and 1 legacy_document against 80 images, 3 videos and 1 audio: the
// files would dominate a grid built for thumbnails, each rendering as a tile
// with no picture in it.
//
// Owner, 2026-09-13: "Documents categorization is different as we already have
// different menu for it, do not mix files with media." Same call as
// Activator's "documents get their OWN listing page, not a corner of Explore".
//
// MediaTypes::in_clause() exists for exactly this and says so: an exclusion
// answers "what do I not want today", an inclusion answers "what is this
// surface for" - the question that stays right when a type is added. An
// explicit type= (including document) still overrides below, so a deliberate
// file grid is still possible. Escape hatch: mvs_media_library_types.
if ( $media_type ) {
	// An explicit type REPLACES the default - type="document" is still a
	// document grid - so it is decided here rather than narrowed afterwards.
	$mvs_type_sql    = 'm.media_type = %s';
	$mvs_type_params = array( $media_type );
} else {
	list( $mvs_type_sql, $mvs_type_params ) = \WPMediaVerse\Core\MediaTypes::in_clause(
		\WPMediaVerse\Core\MediaTypes::library_types(),
		'm.media_type'
	);
}

// Approved only, as Explore does: a flagged, rejected or pending item is not listed.
$where  = "WHERE m.status = 'publish' AND m.moderation_status = 'approved' AND {$mvs_type_sql}";
$joins  = '';
$params = $mvs_type_params;

// Viewer-scoped privacy gate (anon: public only; member: public + members +
// own; moderator: all). Without this the grid rendered every private/members
// item to everyone (audit 2026-06-04). Same rule as the REST /media feed.
$mvs_grid_repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
list( $mvs_priv_sql, $mvs_priv_params ) = $mvs_grid_repo->explore_privacy_clause( 'm', get_current_user_id(), (int) $mvs_user_id );
$where  .= ' AND ' . $mvs_priv_sql;
$params  = array_merge( $params, $mvs_priv_params );
list( $mvs_hidden_sql, $mvs_hidden_params ) = $mvs_grid_repo->hidden_authors_clause( 'm', get_current_user_id() );
if ( '' !== $mvs_hidden_sql ) {
	$where .= ' AND ' . $mvs_hidden_sql;
	$params = array_merge( $params, $mvs_hidden_params );
}

if ( $mvs_user_id > 0 ) {
	$where   .= ' AND m.post_author = %d';
	$params[] = $mvs_user_id;
}

// Category filter via term_relationships.
if ( $category ) {
	$cat_term = get_term_by( 'slug', $category, 'mvs_category' );
	if ( $cat_term ) {
		$joins   .= " INNER JOIN {$wpdb->term_relationships} trc ON trc.object_id = m.media_id";
		$where   .= ' AND trc.term_taxonomy_id = %d';
		$params[] = $cat_term->term_taxonomy_id;
	}
}

// Tag filter via term_relationships.
if ( $mvs_tag ) {
	$tag_term = get_term_by( 'slug', $mvs_tag, 'mvs_tag' );
	if ( $tag_term ) {
		$joins   .= " INNER JOIN {$wpdb->term_relationships} trt ON trt.object_id = m.media_id";
		$where   .= ' AND trt.term_taxonomy_id = %d';
		$params[] = $tag_term->term_taxonomy_id;
	}
}

// One tile per gallery: the repository's rule, matched against this grid's own filters.
list( $mvs_gallery_sql, $mvs_gallery_params ) = $mvs_grid_repo->gallery_hidden_clause( 'm', $joins, substr( $where, strlen( 'WHERE ' ) ), $params );
$where  .= ' AND ' . $mvs_gallery_sql;
$params  = array_merge( $params, $mvs_gallery_params );

// ── ORDER BY clause (and optional JOIN for popularity-based sort) ─────────
// Supported values: date | title | popular | views | reactions | random.
// $order_dir = ASC | DESC (ignored for `random`).
$stats_table = $wpdb->prefix . 'mvs_media_stats';
switch ( $order_by ) {
	case 'title':
		$order_clause = 'm.title ' . $order_dir;
		break;

	case 'popular':
	case 'views':
	case 'reactions':
		// Popular = reactions + views (engagement), 0 fallback for media without a stats row.
		$joins .= " LEFT JOIN {$stats_table} s ON s.media_id = m.media_id";
		if ( 'views' === $order_by ) {
			$order_clause = 'COALESCE(s.views, 0) ' . $order_dir;
		} elseif ( 'reactions' === $order_by ) {
			$order_clause = 'COALESCE(s.reactions, 0) ' . $order_dir;
		} else {
			$order_clause = '(COALESCE(s.reactions, 0) + COALESCE(s.views, 0)) ' . $order_dir;
		}
		break;

	case 'random':
		$order_clause = 'RAND()';
		break;

	case 'date':
	default:
		$order_clause = 'm.created_at ' . $order_dir;
		break;
}

$offset = ( $mvs_paged - 1 ) * $mvs_per_page;

// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
// Count total.
$count_sql = "SELECT COUNT(DISTINCT m.media_id) FROM {$index_table} m {$joins} {$where}";
if ( ! empty( $params ) ) {
	$count_sql = $wpdb->prepare( $count_sql, ...$params );
}
$found_posts = (int) $wpdb->get_var( $count_sql );

// Fetch items.
$items_sql = "SELECT m.* FROM {$index_table} m {$joins} {$where} ORDER BY {$order_clause} LIMIT %d OFFSET %d";
$all_params   = array_merge( $params, array( $mvs_per_page, $offset ) );
$media_items  = $wpdb->get_results( $wpdb->prepare( $items_sql, ...$all_params ), ARRAY_A );
// phpcs:enable

// Batch-load index + all meta for the page in 2 queries so each tile renders
// from the request cache instead of ~14 queries/tile. (1.7.0)
$mvs_page_ids = array_map( 'intval', array_column( $media_items, 'media_id' ) );
\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( $mvs_page_ids );

// Authors, in one pair of queries instead of a user + usermeta read per tile:
// every tile prints a display name, an avatar and a profile link. (2.5.1)
$mvs_grid_author_ids = array_values( array_unique( array_filter( array_map( 'intval', array_column( $media_items, 'post_author' ) ) ) ) );
if ( $mvs_grid_author_ids ) {
	cache_users( $mvs_grid_author_ids );
}

// Gallery badges for the page in one query: a cover counts the items it
// stands for, any other tile 0 (MediaRepository::gallery_tile_counts()).
$mvs_grid_gallery_params = array_filter(
	array(
		'media_type' => $media_type,
		'tag'        => $mvs_tag,
		'category'   => $category,
	)
);
$mvs_grid_gallery_filter = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_filter_args( $mvs_grid_gallery_params );
$mvs_grid_group_counts   = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_counts( $mvs_page_ids, null, $mvs_grid_gallery_filter );
$mvs_grid_group_kinds    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_kinds( $mvs_page_ids, null, $mvs_grid_gallery_filter );

$max_num_pages = $mvs_per_page > 0 ? (int) ceil( $found_posts / $mvs_per_page ) : 1;

// Show lightbox: a tile click opens the shared-ui lightbox (load-more.js handles clicks inside
// [data-mvs-grid-container]) instead of going to the media page. Off, the tile is a plain link.
if ( $show_lightbox && ! empty( $media_items ) ) {
	\WPMediaVerse\Core\Plugin::enqueue_shared_ui_for_feed();
	wp_enqueue_script( 'mvs-load-more' );
}
?>
<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>>
	<?php if ( ! empty( $media_items ) ) : ?>
		<div class="mvs-media-grid mvs-cols-<?php echo absint( $columns ); ?><?php echo $mvs_layout_class ? ' ' . esc_attr( $mvs_layout_class ) : ''; ?>" style="--mvs-grid-gap: <?php echo absint( $gap ); ?>px" data-mvs-gallery-filter="<?php echo esc_attr( http_build_query( $mvs_grid_gallery_params ) ); ?>"<?php echo $show_lightbox ? ' data-mvs-grid-container' : ''; ?>>
			<?php
			$mvs_grid_stats = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->bulk_get_stats( array_map( 'intval', array_column( $media_items, 'media_id' ) ) );
			foreach ( $media_items as $item ) :
				$item_id             = (int) $item['media_id'];
				$mvs_grid_media_type = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_media_type( $item_id );
				$mvs_grid_signed     = \WPMediaVerse\Core\Plugin::container()->get( 'signed_urls' );
				$mvs_grid_file_url   = $mvs_grid_signed ? $mvs_grid_signed->generate( $item_id, get_current_user_id() ) : '';
				$mvs_grid_group      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $item_id, 'media_group' );
				$mvs_grid_group_cnt  = (int) ( $mvs_grid_group_counts[ $item_id ] ?? 0 );
				$mvs_grid_item_class = 'mvs-grid-item' . ( $mvs_grid_group_cnt > 1 ? ' mvs-grid-item--gallery' : '' );
				$item_title          = $item['title'] ?? '';
				$item_permalink      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $item_id );
				$mvs_grid_author_id  = ! empty( $item['post_author'] ) ? (int) $item['post_author'] : 0;
				$mvs_grid_thumb_url  = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_thumb_url( $item_id, 'large' );

				// The lightbox reads this embedded JSON in preference to REST
				// (view.js openLightboxById), so it has to carry the same
				// lightbox_* keys MediaController emits. Without them the image
				// getter fell through to file_url and `mvs_lightbox_image_source`
				// did nothing on this block — including every tile appended by
				// Load More.
				$mvs_grid_helpers       = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' );
				$mvs_grid_lightbox_url  = $mvs_grid_helpers->get_lightbox_url( $item_id, (string) ( $item['file_url'] ?? '' ) );
				$mvs_grid_lightbox_webp = $mvs_grid_helpers->get_lightbox_webp_url( $item_id, $mvs_grid_lightbox_url );
				$mvs_grid_lightbox_avif = $mvs_grid_helpers->get_lightbox_avif_url( $item_id, $mvs_grid_lightbox_url );

				$mvs_grid_lightbox   = array(
					'id'                => $item_id,
					'title'             => $item_title,
					'alt'               => $mvs_grid_helpers->alt_text( $item_id ),
					'description'       => $item['description'] ?? '',
					'date_label'        => \WPMediaVerse\Core\TemplateHelpers::date_label( (string) ( $item['created_at'] ?? '' ) ),
					'media_type'        => $mvs_grid_media_type,
					// No stored-path fallback: when the viewer may not have the file, they get no link to it.
					'file_url'          => $mvs_grid_file_url ?: '',
					'file_type'         => $item['file_type'] ?? '',
					'thumbnail_url'     => $mvs_grid_thumb_url,
					'lightbox_url'      => $mvs_grid_lightbox_url,
					'lightbox_webp_url' => $mvs_grid_lightbox_webp,
					'lightbox_avif_url' => $mvs_grid_lightbox_avif,
					'link'              => $item_permalink,
					'media_group'       => $mvs_grid_group ?: '',
					'group_count'       => $mvs_grid_group_cnt,
					'author'            => $mvs_grid_author_id,
					'author_data'       => array(
						// Plain name — third-party filters (bp-verified-member
						// hooks `bp_core_get_user_displayname`) can inject
						// HTML into the raw meta, which would arrive in the
						// lightbox as a literal `<span>` via `data-wp-text`.
						// The lightbox renders decorations from a separate
						// `badge_html` field via `data-wp-init`/`data-wp-watch`,
						// so we mirror the REST payload contract here.
						'name'        => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_display_name_plain( $mvs_grid_author_id ),
						/** This filter is documented in includes/REST/Controller/MediaController.php */
						'badge_html'  => (string) apply_filters( 'mvs_user_badge_html', '', (int) $mvs_grid_author_id ),
						'avatar'      => get_avatar_url( $mvs_grid_author_id, array( 'size' => 64 ) ),
						'profile_url' => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( $mvs_grid_author_id ),
					),
				);
				?>
				<div class="<?php echo esc_attr( $mvs_grid_item_class ); ?>"
					data-media-id="<?php echo absint( $item_id ); ?>"
					data-media-type="<?php echo esc_attr( $mvs_grid_media_type ); ?>"
					data-media-json="<?php echo esc_attr( wp_json_encode( $mvs_grid_lightbox ) ); ?>"
					<?php echo \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->grid_item_ar_style( $item ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper esc_attr()s the ratio. ?>
				>
					<a href="<?php echo esc_url( $item_permalink ); ?>" class="mvs-grid-item-link">
					<?php \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_grid_thumbnail( $item_id ); // '' = admin-configured grid size + responsive srcset (1.7.0). ?>
					<?php if ( $mvs_grid_group_cnt > 1 ) : ?>
						<?php \WPMediaVerse\Core\TemplateHelpers::gallery_badge( $mvs_grid_group_cnt, $mvs_grid_group_kinds[ $item_id ] ?? array() ); ?>
					<?php endif; ?>
					<div class="mvs-grid-item-overlay">
						<span class="mvs-grid-item-title"><?php echo esc_html( $item_title ); ?></span>
					</div>
					</a>
					<?php
					// Same row as every other grid; the uploader only in List, so the block's grid is unchanged.
					$mvs_grid_helpers->render_grid_meta( $item_id, '' !== trim( (string) $item_title ) ? (string) $item_title : __( 'View media', 'wpmediaverse' ), $mvs_grid_stats[ $item_id ] ?? array(), str_contains( $mvs_layout_class, 'list' ) ? $mvs_grid_author_id : 0, $show_reactions );
					?>
				</div>
			<?php endforeach; ?>
		</div>

		<?php
		if ( $mvs_show_pagination && $max_num_pages > 1 ) :
			?>
			<div class="mvs-grid-pagination">
				<span class="mvs-grid-pagination-info">
				<?php
				/* translators: 1: current page, 2: total pages */
				echo esc_html( sprintf( __( 'Page %1$d of %2$d (%3$d items)', 'wpmediaverse' ), $mvs_paged, $max_num_pages, $found_posts ) );
				?>
				</span>
				<div class="mvs-grid-pagination-links">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( $mvs_page_arg, '%#%' ),
								'format'    => '',
								'total'     => $max_num_pages,
								'current'   => $mvs_paged,
								'prev_text' => '&laquo; ' . __( 'Previous', 'wpmediaverse' ),
								'next_text' => __( 'Next', 'wpmediaverse' ) . ' &raquo;',
								'type'      => 'list',
							)
						)
					);
					?>
				</div>
			</div>
		<?php endif; ?>
	<?php else : ?>
		<?php
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- render_block_empty_state() returns pre-escaped HTML; the __() values are data it escapes.
		echo \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_block_empty_state(
			array(
				'icon'    => 'image',
				'title'   => __( 'No media yet', 'wpmediaverse' ),
				'message' => __( 'No media items found.', 'wpmediaverse' ),
			)
		);
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
	<?php endif; ?>
</div>
