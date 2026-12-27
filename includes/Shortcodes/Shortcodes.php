<?php
/**
 * Shortcode registrations.
 *
 * Provides shortcode alternatives to Gutenberg blocks for classic editor users.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Shortcodes;

defined( 'ABSPATH' ) || exit;


/**
 * Registers and renders all WPMediaVerse shortcodes.
 */
class Shortcodes {

	/**
	 * Shortcodes MediaVerse Pro registers. With Pro off (or a Pro feature switched off) nothing registers them, and
	 * WordPress would print the raw tag on the page; Free registers a quiet stand-in for each instead.
	 *
	 * @since 2.7.0
	 */
	public const PRO_SHORTCODES = array(
		'mvs_document',
		'mvs_pro_tournament',
		'mvs_pro_tournaments_list',
		'mvs_pro_challenge',
		'mvs_pro_challenges_list',
		'mvs_pro_battle',
		'mvs_pro_battles_active',
		'mvs_pro_instagram_feed',
		'mvs_pro_flickr_feed',
		'mvs_pro_pinterest_feed',
		'mvs_pro_dribbble_feed',
		'mvs_pro_leaderboard',
		'mvs_pro_compete_hub',
	);

	/**
	 * Initialize shortcode registration.
	 */
	public function init(): void {
		add_shortcode( 'mvs_gallery', array( $this, 'render_gallery' ) );
		add_shortcode( 'mvs_upload', array( $this, 'render_upload' ) );
		add_shortcode( 'mvs_album', array( $this, 'render_album' ) );
		add_shortcode( 'mvs_player', array( $this, 'render_player' ) );
		add_shortcode( 'mvs_stats', array( $this, 'render_stats' ) );
		add_shortcode( 'mvs_dashboard', array( $this, 'render_dashboard' ) );
		add_shortcode( 'mvs_collection', array( $this, 'render_collection' ) );
		add_shortcode( 'mvs_profile_edit', array( $this, 'render_profile_edit' ) );
		add_shortcode( 'mvs_documents', array( $this, 'render_documents' ) );
		add_shortcode( 'mvs_explore_feed', array( $this, 'render_explore_feed' ) );
		add_shortcode( 'mvs_lock_overlay', array( $this, 'render_lock_overlay' ) );
		add_shortcode( 'mvs_member_photos', array( $this, 'render_member_photos' ) );
		add_shortcode( 'mvs_pdf_viewer', array( $this, 'render_pdf_viewer' ) );
		add_shortcode( 'mvs_usage_history', array( $this, 'render_usage_history' ) );
		// Stories moved to the Pro plugin in 1.9.0 — no story shortcode in Free.

		// Late, so Pro (which registers on mvs_loaded) has had its turn.
		add_action( 'init', array( $this, 'register_pro_stand_ins' ), 999 );
	}

	/**
	 * Register a stand-in for every Pro shortcode nothing registered.
	 *
	 * @since 2.7.0
	 */
	public function register_pro_stand_ins(): void {
		foreach ( self::PRO_SHORTCODES as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( $this, 'render_pro_stand_in' ) );
			}
		}
	}

	/**
	 * Visitors see nothing; a site admin sees why the block is empty when Pro is not running.
	 *
	 * With Pro running, the tag is unregistered because its feature is switched off, which is the owner's own
	 * choice, so the admin sees nothing too.
	 *
	 * @since 2.7.0
	 *
	 * @return string
	 */
	public function render_pro_stand_in(): string {
		if ( \WPMediaVerse\Core\Plugin::is_pro_active() || ! current_user_can( 'manage_options' ) ) {
			return '';
		}

		return '<p class="mvs-documents__notice">' . esc_html__( 'This block needs MediaVerse Pro.', 'wpmediaverse' ) . '</p>';
	}

	/**
	 * Render the [mvs_gallery] shortcode.
	 *
	 * Usage: [mvs_gallery type="image" category="" tag="" orderby="date"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_gallery( $atts ): string {
		$atts = shortcode_atts(
			array(
				'type'     => '',
				'category' => '',
				'tag'      => '',
				'orderby'  => 'date',
				'order'    => 'desc',
				'user_id'  => 0,
				// '' inherits the site's Default Layout. NOT 'grid': "not set"
				// and "deliberately grid" have to stay distinguishable, the
				// same reason the explore-feed block's default is empty.
				'layout'   => '',
			),
			$atts,
			'mvs_gallery'
		);

		// Resolve user filter:
		// - explicit user_id="123" attribute wins,
		// - else fall back to BuddyPress displayed member if running inside
		// a BP template (matches the mvs/member-photos block's auto-detect),
		// - else 0 = no user filter.
		$mvs_resolved_user_id = absint( $atts['user_id'] );
		if ( ! $mvs_resolved_user_id && function_exists( 'bp_displayed_user_id' ) ) {
			$bp_user_id = (int) bp_displayed_user_id();
			if ( $bp_user_id > 0 ) {
				$mvs_resolved_user_id = $bp_user_id;
			}
		}

		// Columns and per_page always come from backend settings — shortcode
		// attributes must not override admin-configured display values.
		$block_attrs = array(
			'columns'       => absint( get_option( 'mvs_grid_columns', 3 ) ),
			'perPage'       => absint( get_option( 'mvs_items_per_page', 12 ) ),
			'mediaType'     => sanitize_text_field( $atts['type'] ),
			'category'      => sanitize_text_field( $atts['category'] ),
			'tag'           => sanitize_text_field( $atts['tag'] ),
			'orderBy'       => sanitize_text_field( $atts['orderby'] ),
			'order'         => 'asc' === strtolower( $atts['order'] ) ? 'asc' : 'desc',
			'showLightbox'  => true,
			'showReactions' => true,
			'gap'           => 8,
			'userId'        => $mvs_resolved_user_id,
		);

		$mvs_layout = sanitize_text_field( $atts['layout'] );

		// The block resolves every layout: Free's own through the one emitter
		// every grid uses, any other through gallery_layout_html().
		$block_attrs['layout'] = $mvs_layout;

		return $this->render_block_template( 'media-grid', $block_attrs );
	}

	/**
	 * The markup of a gallery in a layout Free does not draw itself, or ''.
	 *
	 * Free knows five layout spellings - resolve_grid_layout() maps
	 * grid/masonry/list/square/original - and draws those itself. Pro's
	 * platform layouts (pinterest, flickr, dribbble, instagram) live behind a
	 * private MODES map that Free cannot read, so this does not look up which
	 * slugs exist; it offers the slug and treats markup coming back as
	 * "handled". An unknown slug falls through to the grid rather than erroring.
	 *
	 * An EMPTY layout is offered too, meaning "the site's layout", so a gallery
	 * on any page follows the owner's feed layout, a type-filtered one included
	 * (the platform layouts honour an image/video/audio mediaType; any other type
	 * keeps the grid). Not for an author-scoped gallery:
	 * the platform layouts cannot honour an author filter, so a profile gallery
	 * would otherwise list everyone's media.
	 *
	 * Called by the media-grid render, which [mvs_gallery] renders through, so
	 * the block and the shortcode answer alike.
	 *
	 * @since 2.8.1
	 *
	 * @param string               $layout Requested layout slug ('' = site default).
	 * @param array<string, mixed> $args   Resolved query args: tag, category, mediaType,
	 *                                        userId, perPage, orderBy, order.
	 * @return string Markup, or '' for Free's own grid.
	 */
	public static function gallery_layout_html( string $layout, array $args ): string {
		if ( '' !== $layout && self::is_core_grid_layout( $layout ) ) {
			return '';
		}
		$mvs_type = (string) ( $args['mediaType'] ?? '' );
		if ( '' === $layout && ( ! empty( $args['userId'] ) || ( '' !== $mvs_type && ! in_array( $mvs_type, \WPMediaVerse\Core\MediaTypes::MEDIA_LIBRARY, true ) ) ) ) {
			return '';
		}

		/**
		 * Render a gallery in a layout Free does not provide.
		 *
		 * Answered by Pro. Default '' means "not mine" and Free falls back
		 * to its own grid.
		 *
		 * @since 2.5.0
		 * @since 2.8.1 An empty $layout asks for the site's feed layout.
		 *
		 * @param string $html   Rendered markup. Default ''.
		 * @param string $layout Requested layout slug; '' for the site's layout.
		 * @param array  $args   Resolved query args: tag, category, mediaType,
		 *                       userId, perPage, orderBy, order.
		 */
		$html = (string) apply_filters( 'mvs_gallery_layout_html', '', $layout, $args );

		// Pro escapes each field as it builds the markup.
		return '' !== trim( $html ) ? $html : '';
	}

	/**
	 * Is this a layout Free draws itself?
	 *
	 * The five spellings resolve_grid_layout() understands. Anything else is
	 * offered to an extension before falling back.
	 *
	 * @since 2.4.2
	 *
	 * @param string $layout Requested slug.
	 * @return bool
	 */
	private static function is_core_grid_layout( string $layout ): bool {
		return in_array(
			strtolower( trim( $layout ) ),
			array( 'grid', 'masonry', 'list', 'square', 'original' ),
			true
		);
	}

	/**
	 * Render the [mvs_upload] shortcode.
	 *
	 * Usage: [mvs_upload max_files="10" show_privacy="true"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_upload( $atts ): string {
		$atts = shortcode_atts(
			array(
				'max_files'    => 10,
				'show_privacy' => 'true',
			),
			$atts,
			'mvs_upload'
		);

		$block_attrs = array(
			'maxFiles'    => absint( $atts['max_files'] ),
			'showPrivacy' => filter_var( $atts['show_privacy'], FILTER_VALIDATE_BOOLEAN ),
		);

		ob_start();

		/**
		 * Fires before the upload form is rendered.
		 *
		 * Pro uses this to display the quota usage widget.
		 *
		 * @since 1.0.0
		 */
		do_action( 'mvs_before_upload_form' );

		echo $this->render_block_template( 'media-upload', $block_attrs ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_block_template() returns block-renderer output; each attribute is escaped inside the block render callback.

		return ob_get_clean();
	}

	/**
	 * Render the [mvs_album] shortcode.
	 *
	 * Usage: [mvs_album id="123" columns="3" show_title="true" show_description="true"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_album( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'               => 0,
				'columns'          => 3,
				'show_title'       => 'true',
				'show_description' => 'true',
			),
			$atts,
			'mvs_album'
		);

		$block_attrs = array(
			'albumId'         => absint( $atts['id'] ),
			'columns'         => absint( $atts['columns'] ),
			'showTitle'       => filter_var( $atts['show_title'], FILTER_VALIDATE_BOOLEAN ),
			'showDescription' => filter_var( $atts['show_description'], FILTER_VALIDATE_BOOLEAN ),
		);

		return $this->render_block_template( 'album-viewer', $block_attrs );
	}

	/**
	 * Render the [mvs_player] shortcode.
	 *
	 * Usage: [mvs_player id="123" autoplay="false" loop="false" download="false"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_player( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'       => 0,
				'autoplay' => 'false',
				'loop'     => 'false',
				'download' => 'false',
			),
			$atts,
			'mvs_player'
		);

		$block_attrs = array(
			'mediaId'      => absint( $atts['id'] ),
			'autoplay'     => filter_var( $atts['autoplay'], FILTER_VALIDATE_BOOLEAN ),
			'loop'         => filter_var( $atts['loop'], FILTER_VALIDATE_BOOLEAN ),
			'showDownload' => filter_var( $atts['download'], FILTER_VALIDATE_BOOLEAN ),
		);

		return $this->render_block_template( 'media-player', $block_attrs );
	}

	/**
	 * Render the [mvs_stats] shortcode.
	 *
	 * Usage: [mvs_stats views="true" downloads="true" reactions="true" top="true" top_count="5"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_stats( $atts ): string {
		$atts = shortcode_atts(
			array(
				'views'     => 'true',
				'downloads' => 'true',
				'reactions' => 'true',
				'top'       => 'true',
				'top_count' => 5,
			),
			$atts,
			'mvs_stats'
		);

		$block_attrs = array(
			'showViews'     => filter_var( $atts['views'], FILTER_VALIDATE_BOOLEAN ),
			'showDownloads' => filter_var( $atts['downloads'], FILTER_VALIDATE_BOOLEAN ),
			'showReactions' => filter_var( $atts['reactions'], FILTER_VALIDATE_BOOLEAN ),
			'showTopMedia'  => filter_var( $atts['top'], FILTER_VALIDATE_BOOLEAN ),
			'topCount'      => absint( $atts['top_count'] ),
		);

		return $this->render_block_template( 'media-stats', $block_attrs );
	}

	/**
	 * Render the [mvs_explore_feed] shortcode.
	 *
	 * Usage: [mvs_explore_feed layout="grid" columns="3" per_page="12" filters="true" search="true"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_explore_feed( $atts ): string {
		$atts = shortcode_atts(
			array(
				// '' inherits the site's Default Layout, matching the block's
				// own default. 'grid' here would have forced one layout on
				// every shortcode and left no way to follow the setting.
				'layout'   => '',
				'columns'  => 3,
				'per_page' => 12,
				'filters'  => 'true',
				'search'   => 'true',
			),
			$atts,
			'mvs_explore_feed'
		);

		$block_attrs = array(
			'layout'      => sanitize_text_field( $atts['layout'] ),
			'columns'     => absint( $atts['columns'] ),
			'perPage'     => absint( $atts['per_page'] ),
			'showFilters' => filter_var( $atts['filters'], FILTER_VALIDATE_BOOLEAN ),
			'showSearch'  => filter_var( $atts['search'], FILTER_VALIDATE_BOOLEAN ),
		);

		return $this->render_block_template( 'explore-feed', $block_attrs );
	}

	/**
	 * The retired [mvs_lock_overlay] shortcode renders nothing.
	 *
	 * MediaVerse no longer locks media behind rules (2.6.0). The shortcode stays
	 * registered so pages that still contain it show nothing, rather than the
	 * raw shortcode text or the media it used to cover.
	 *
	 * @deprecated 2.6.0
	 *
	 * @return string Always empty.
	 */
	public function render_lock_overlay(): string {
		return '';
	}

	/**
	 * Render the [mvs_member_photos] shortcode.
	 *
	 * Usage: [mvs_member_photos user_id="123" columns="3" per_page="12" type="image" show_header="true"]
	 *
	 * Auto-detect order when user_id is empty (matches the block):
	 *   1. Explicit user_id attribute.
	 *   2. BuddyPress displayed member.
	 *   3. Post author on a single-author page.
	 *   4. Current logged-in user.
	 *   5. Empty state.
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_member_photos( $atts ): string {
		$atts = shortcode_atts(
			array(
				'user_id'     => 0,
				'columns'     => 3,
				'per_page'    => 12,
				'type'        => '',
				'show_header' => 'true',
				'actions'     => 'true',
			),
			$atts,
			'mvs_member_photos'
		);

		$block_attrs = array(
			'userId'      => absint( $atts['user_id'] ),
			'columns'     => absint( $atts['columns'] ),
			'perPage'     => absint( $atts['per_page'] ),
			'mediaType'   => sanitize_text_field( $atts['type'] ),
			'showHeader'  => filter_var( $atts['show_header'], FILTER_VALIDATE_BOOLEAN ),
			'showActions' => filter_var( $atts['actions'], FILTER_VALIDATE_BOOLEAN ),
		);

		return $this->render_block_template( 'member-photos', $block_attrs );
	}

	/**
	 * Render the [mvs_pdf_viewer] shortcode.
	 *
	 * Usage: [mvs_pdf_viewer id="123" height="600" toolbar="true"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_pdf_viewer( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'      => 0,
				'height'  => 600,
				'toolbar' => 'true',
			),
			$atts,
			'mvs_pdf_viewer'
		);

		$block_attrs = array(
			'mediaId'     => absint( $atts['id'] ),
			'height'      => max( 200, min( 1400, absint( $atts['height'] ) ) ),
			'showToolbar' => filter_var( $atts['toolbar'], FILTER_VALIDATE_BOOLEAN ),
		);

		return $this->render_block_template( 'pdf-viewer', $block_attrs );
	}

	/**
	 * Render the [mvs_dashboard] shortcode.
	 *
	 * Usage: [mvs_dashboard]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_dashboard( $atts ): string {
		if ( ! is_user_logged_in() ) {
			return \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_login_gate(
				'layout-dashboard',
				__( 'Log in to see your media', 'wpmediaverse' ),
				__( 'Your uploads, albums and saved items live here.', 'wpmediaverse' )
			);
		}

		wp_enqueue_style( 'mvs-frontend' );

		// Enqueue Interactivity API stores.
		// Plugin::register_shared_ui_module() owns the canonical dep list
		// (includes @wordpress/interactivity-router as dynamic dep).
		\WPMediaVerse\Core\Plugin::register_shared_ui_module(
			true,
			MVS_PLUGIN_URL . 'src/blocks/shared-ui/view.js',
			MVS_VERSION
		);

		wp_enqueue_script_module(
			'mvs-dashboard-view',
			MVS_PLUGIN_URL . 'src/blocks/dashboard-view/view.js',
			array(
				array(
					'id'     => '@wordpress/interactivity',
					'import' => 'static',
				),
			),
			MVS_VERSION
		);

		$mvs_dash_ctx = array(
			'restUrl'  => esc_url_raw( rest_url( 'mvs/v1/' ) ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'userId'   => get_current_user_id(),
		);

		ob_start();
		include MVS_PLUGIN_DIR . 'templates/partials/router-region-open.php';
		include \WPMediaVerse\Core\TemplateLoader::locate( 'dashboard-content.php', 'partials' ) ?: MVS_PLUGIN_DIR . 'templates/partials/dashboard-content.php';
		include MVS_PLUGIN_DIR . 'templates/partials/router-region-close.php';
		return ob_get_clean();
	}

	/**
	 * Render a block's server-side template with given attributes.
	 *
	 * @param string $block_name Block name (without namespace).
	 * @param array  $attributes Block attributes.
	 * @return string Rendered HTML.
	 */
	private function render_block_template( string $block_name, array $attributes ): string {
		$allowed = array( 'media-grid', 'media-upload', 'album-viewer', 'media-player', 'media-stats', 'explore-feed', 'member-photos', 'pdf-viewer' );
		if ( ! in_array( $block_name, $allowed, true ) ) {
			return '';
		}

		$template = MVS_PLUGIN_DIR . 'build/blocks/' . $block_name . '/render.php';

		if ( ! file_exists( $template ) ) {
			$template = MVS_PLUGIN_DIR . 'build/blocks/' . $block_name . '/render.php';
		}

		// Ensure frontend + block styles are loaded, and the REST client the view
		// modules call (window.mvsRest): block renders get it from a render_block
		// filter that never runs for a shortcode, so a guest's Load more did nothing.
		wp_enqueue_style( 'mvs-frontend' );
		wp_enqueue_script( 'mvs-rest' );
		$block_style = MVS_PLUGIN_DIR . 'build/blocks/' . $block_name . '/style-index.css';
		if ( file_exists( $block_style ) ) {
			wp_enqueue_style(
				'mvs-block-' . $block_name,
				MVS_PLUGIN_URL . 'build/blocks/' . $block_name . '/style-index.css',
				array(),
				\WPMediaVerse\Core\Plugin::asset_version( 'build/blocks/' . $block_name . '/style-index.css' )
			);
		}
		// Enqueue the block's view script (Interactivity API store).
		$block_view = MVS_PLUGIN_DIR . 'build/blocks/' . $block_name . '/view.js';
		if ( file_exists( $block_view ) ) {
			$asset_file = MVS_PLUGIN_DIR . 'build/blocks/' . $block_name . '/view.asset.php';
			$asset      = file_exists( $asset_file ) ? require $asset_file : array(
				'dependencies' => array(),
				'version'      => \WPMediaVerse\Core\Plugin::asset_version( 'build/blocks/' . $block_name . '/view.js' ),
			);
			wp_enqueue_script_module(
				'mvs-block-' . $block_name . '-view',
				MVS_PLUGIN_URL . 'src/blocks/' . $block_name . '/view.js',
				array(
					array(
						'id'     => '@wordpress/interactivity',
						'import' => 'static',
					),
				),
				$asset['version']
			);
		}

		if ( ! file_exists( $template ) ) {
			return '';
		}

		ob_start();
		// Make $attributes available to the template.
		$content = '';
		$block   = null;
		// Flag so render.php can skip get_block_wrapper_attributes() (causes warning outside block context).
		$mvs_shortcode_context = true;
		include $template;
		return ob_get_clean();
	}

	/**
	 * Render the [mvs_collection] shortcode.
	 *
	 * Usage: [mvs_collection id="123" columns="3" per_page="20"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_collection( $atts ): string {
		$atts = shortcode_atts(
			array(
				'id'       => 0,
				'columns'  => 3,
				'per_page' => 20,
			),
			$atts,
			'mvs_collection'
		);

		$collection_id = (int) $atts['id'];
		if ( ! $collection_id ) {
			return '<p>' . esc_html__( 'Please provide a collection ID: [mvs_collection id="123"]', 'wpmediaverse' ) . '</p>';
		}

		$post = get_post( $collection_id );
		if ( ! $post || 'mvs_collection' !== $post->post_type || 'publish' !== $post->post_status ) {
			return '<p>' . esc_html__( 'Collection not found.', 'wpmediaverse' ) . '</p>';
		}

		// The container gate the REST route has always had and this renderer
		// never did: a members-only collection rendered its contents to a
		// signed-out visitor. 2.5.1.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $collection_id, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			return '<p>' . esc_html__( 'Collection not found.', 'wpmediaverse' ) . '</p>';
		}

		$container = \WPMediaVerse\Core\Plugin::container();
		$service   = $container->get( 'collections' );
		$type      = $service->get_type( $collection_id );
		$media_ids = array();

		if ( 'smart' === $type ) {
			$resolved  = $service->resolve( $collection_id, (int) $atts['per_page'], 1, get_current_user_id() );
			$media_ids = array_column( $resolved['items'], 'media_id' );
		} else {
			// FavoriteService owns this read: same query, same Pro filter, and the
			// viewer gate that has to run after the filter. This copy had the
			// query and the filter and not the gate, so a public collection
			// listed its private members to anyone. One caller, one rule. 2.5.1.
			$media_ids = $container->get( 'favorites' )->get_collection_media_ids( $collection_id, (int) $atts['per_page'] );
		}

		if ( empty( $media_ids ) ) {
			return '<p class="mvs-no-media">' . esc_html__( 'No media in this collection.', 'wpmediaverse' ) . '</p>';
		}

		wp_enqueue_style( 'mvs-frontend' );

		$columns = (int) $atts['columns'];
		$output  = '<div class="mvs-media-grid mvs-collection-embed" style="--mvs-grid-cols: ' . $columns . '">';

		foreach ( $media_ids as $media_id ) {
			if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
				continue;
			}
			$status = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'status' );
			if ( 'publish' !== $status ) {
				continue;
			}
			$title      = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'title' );
			$media_type = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'media_type' ) ?: 'image';
			$permalink  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $media_id );
			$thumb_url  = \WPMediaVerse\Core\MediaUrl::thumb( $media_id, 'large' );

			$output .= '<div class="mvs-grid-item">';
			$output .= '<a href="' . esc_url( $permalink ) . '" class="mvs-grid-item-link">';
			if ( $thumb_url ) {
				$output .= '<img src="' . esc_url( $thumb_url ) . '" alt="' . esc_attr( $title ) . '" loading="lazy" />';
			} else {
				$output .= '<div class="mvs-grid-placeholder mvs-grid-placeholder--' . esc_attr( $media_type ) . '">'
					. esc_html( strtoupper( $media_type ) ) . '</div>';
			}
			$output .= '</a>';
			$output .= '<div class="mvs-grid-item-title">' . esc_html( $title ?: __( '(Untitled)', 'wpmediaverse' ) ) . '</div>';
			$output .= '</div>';
		}

		$output .= '</div>';

		return $output;
	}

	/**
	 * Render the [mvs_profile_edit] shortcode.
	 *
	 * Usage: [mvs_profile_edit]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_profile_edit( $atts ): string {
		if ( ! is_user_logged_in() ) {
			return \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->render_login_gate(
				'user-pen',
				__( 'Log in to edit your profile', 'wpmediaverse' ),
				__( 'Your photo, name and bio live here.', 'wpmediaverse' )
			);
		}

		wp_enqueue_style( 'mvs-frontend' );

		\WPMediaVerse\Core\TemplateHelpers::enqueue_profile_edit();

		$mvs_user       = wp_get_current_user();
		$mvs_user_id    = $mvs_user->ID;
		$mvs_avatar_url = get_avatar_url( $mvs_user_id, array( 'size' => 150 ) );

		$mvs_container  = \WPMediaVerse\Core\Plugin::container();
		$mvs_has_custom = false;
		if ( $mvs_container->has( 'profile' ) ) {
			$mvs_profile_svc = $mvs_container->get( 'profile' );
			$mvs_has_custom  = $mvs_profile_svc->has_custom_avatar( $mvs_user_id );
		}

		// Fields a community plugin owns are edited there, not here.
		$mvs_community = \WPMediaVerse\Services\ProfileService::community_profile( (int) $mvs_user_id );
		$mvs_deferred  = $mvs_community['fields'];

		$mvs_profile_ctx = array(
			'restUrl'         => esc_url_raw( rest_url( 'mvs/v1/' ) ),
			'nonce'           => wp_create_nonce( 'wp_rest' ),
			'userId'          => $mvs_user_id,
			'firstName'       => $mvs_user->first_name,
			'lastName'        => $mvs_user->last_name,
			'displayName'     => $mvs_user->display_name,
			'bio'             => \WPMediaVerse\Core\TemplateHelpers::as_typed( (string) $mvs_user->description ),
			'dmAccess'        => get_user_meta( $mvs_user_id, '_mvs_dm_access', true ) ?: get_option( 'mvs_dm_access', 'everyone' ),
			'onlineStatus'    => get_user_meta( $mvs_user_id, '_mvs_show_online', true ) ?: get_option( 'mvs_show_online_status', 'everyone' ),
			'emailActivity'   => 'off' === get_user_meta( $mvs_user_id, \WPMediaVerse\Services\EmailService::MEMBER_META, true ) ? 'off' : 'on',
			'avatarUrl'       => $mvs_avatar_url,
			'hasCustomAvatar' => $mvs_has_custom,
			'saving'          => false,
			'uploadingAvatar' => false,
			'savedMessage'    => '',
			'errorMessage'    => '',
		);

		ob_start();
		?>
		<div class="mvs-profile-edit"
			data-wp-interactive="mvs/profile-edit"
			<?php echo wp_interactivity_data_wp_context( $mvs_profile_ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_interactivity_data_wp_context() encodes + escapes the JSON payload itself. ?>>

			<h2><?php esc_html_e( 'Edit Profile', 'wpmediaverse' ); ?></h2>

			<div class="mvs-profile-message mvs-profile-message--success"
				data-wp-bind--hidden="!context.savedMessage"
				data-wp-text="context.savedMessage"></div>
			<div class="mvs-profile-message mvs-profile-message--error"
				data-wp-bind--hidden="!context.errorMessage"
				data-wp-text="context.errorMessage"></div>

			<?php require MVS_PLUGIN_DIR . 'templates/partials/community-profile-notice.php'; ?>

			<div class="mvs-profile-avatar-section">
				<div class="mvs-profile-avatar-preview">
					<img data-wp-bind--src="context.avatarUrl"
						alt="<?php esc_attr_e( 'Your avatar', 'wpmediaverse' ); ?>"
						width="150" height="150" class="mvs-profile-avatar-img" />
				</div>
				<div class="mvs-profile-avatar-actions">
					<label class="mvs-btn mvs-btn--secondary mvs-profile-avatar-upload-label">
						<span data-wp-bind--hidden="context.uploadingAvatar"><?php esc_html_e( 'Change Avatar', 'wpmediaverse' ); ?></span>
						<span data-wp-bind--hidden="!context.uploadingAvatar"><?php esc_html_e( 'Uploading...', 'wpmediaverse' ); ?></span>
						<input type="file"
							accept="<?php echo esc_attr( \WPMediaVerse\Services\UploadService::accept_attribute( \WPMediaVerse\Services\ProfileService::avatar_types( get_current_user_id() ) ) ); ?>"
							class="mvs-profile-avatar-input"
							data-wp-on--change="actions.uploadAvatar" />
					</label>
					<button type="button"
						class="mvs-btn mvs-btn--text mvs-profile-avatar-remove"
						data-wp-bind--hidden="!context.hasCustomAvatar"
						data-wp-on--click="actions.deleteAvatar">
						<?php esc_html_e( 'Remove (use Gravatar)', 'wpmediaverse' ); ?>
					</button>
					<p class="mvs-profile-avatar-hint">
						<?php echo esc_html( \WPMediaVerse\Services\ProfileService::avatar_hint( get_current_user_id() ) ); ?>
					</p>
				</div>
			</div>

			<form class="mvs-profile-form" data-wp-on--submit="actions.saveProfile">
				<?php if ( ! in_array( 'first_name', $mvs_deferred, true ) ) : ?>
				<div class="mvs-profile-field">
					<label for="mvs-first-name"><?php esc_html_e( 'First Name', 'wpmediaverse' ); ?></label>
					<input type="text" id="mvs-first-name"
						data-wp-bind--value="context.firstName"
						data-wp-on--input="actions.updateFirstName"
						autocomplete="given-name" />
				</div>
				<?php endif; ?>

				<?php if ( ! in_array( 'last_name', $mvs_deferred, true ) ) : ?>
				<div class="mvs-profile-field">
					<label for="mvs-last-name"><?php esc_html_e( 'Last Name', 'wpmediaverse' ); ?></label>
					<input type="text" id="mvs-last-name"
						data-wp-bind--value="context.lastName"
						data-wp-on--input="actions.updateLastName"
						autocomplete="family-name" />
				</div>
				<?php endif; ?>

				<?php if ( ! in_array( 'display_name', $mvs_deferred, true ) ) : ?>
				<div class="mvs-profile-field">
					<label for="mvs-display-name"><?php esc_html_e( 'Display Name', 'wpmediaverse' ); ?></label>
					<input type="text" id="mvs-display-name"
						data-wp-bind--value="context.displayName"
						data-wp-on--input="actions.updateDisplayName"
						autocomplete="nickname" />
				</div>
				<?php endif; ?>

				<div class="mvs-profile-field">
					<label for="mvs-bio"><?php esc_html_e( 'Bio', 'wpmediaverse' ); ?></label>
					<textarea id="mvs-bio" rows="4" maxlength="500"
						data-wp-on--input="actions.updateBio"
						data-wp-text="context.bio"></textarea>
				</div>

				<div class="mvs-profile-field">
					<label for="mvs-dm-access"><?php esc_html_e( 'Who can message you', 'wpmediaverse' ); ?></label>
					<select id="mvs-dm-access"
						data-wp-bind--value="context.dmAccess"
						data-wp-on--change="actions.updateDmAccess">
						<option value="everyone"><?php esc_html_e( 'Everyone', 'wpmediaverse' ); ?></option>
						<option value="followers"><?php esc_html_e( 'People who follow you', 'wpmediaverse' ); ?></option>
						<option value="mutual"><?php esc_html_e( 'People you follow back', 'wpmediaverse' ); ?></option>
						<option value="nobody"><?php esc_html_e( 'No one', 'wpmediaverse' ); ?></option>
					</select>
				</div>

				<div class="mvs-profile-field">
					<label for="mvs-online-status"><?php esc_html_e( 'Show your online status', 'wpmediaverse' ); ?></label>
					<select id="mvs-online-status"
						data-wp-bind--value="context.onlineStatus"
						data-wp-on--change="actions.updateOnlineStatus">
						<option value="everyone"><?php esc_html_e( 'Yes', 'wpmediaverse' ); ?></option>
						<option value="nobody"><?php esc_html_e( 'No', 'wpmediaverse' ); ?></option>
					</select>
				</div>
				<div class="mvs-profile-field">
					<label for="mvs-email-activity"><?php esc_html_e( 'Email me about activity', 'wpmediaverse' ); ?></label>
					<select id="mvs-email-activity"
						data-wp-bind--value="context.emailActivity"
						data-wp-on--change="actions.updateEmailActivity">
						<option value="on"><?php esc_html_e( 'Yes', 'wpmediaverse' ); ?></option>
						<option value="off"><?php esc_html_e( 'No', 'wpmediaverse' ); ?></option>
					</select>
				</div>

				<div class="mvs-profile-actions">
					<button type="submit" class="mvs-btn mvs-btn--primary"
						data-wp-bind--disabled="context.saving">
						<span data-wp-bind--hidden="context.saving"><?php esc_html_e( 'Save Changes', 'wpmediaverse' ); ?></span>
						<span data-wp-bind--hidden="!context.saving"><?php esc_html_e( 'Saving...', 'wpmediaverse' ); ?></span>
					</button>
				</div>
			</form>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the [mvs_usage_history] shortcode — the member's upload usage ledger.
	 *
	 * Usage: [mvs_usage_history limit="20"]
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_usage_history( $atts ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$atts           = shortcode_atts( array( 'limit' => 20 ), $atts, 'mvs_usage_history' );
		$mvs_uh_limit   = (int) $atts['limit'];
		$mvs_uh_user_id = get_current_user_id();

		wp_enqueue_style( 'mvs-frontend' );

		ob_start();
		require \WPMediaVerse\Core\TemplateLoader::locate( 'usage-history.php', 'partials' ) ?: MVS_PLUGIN_DIR . 'templates/partials/usage-history.php';
		return (string) ob_get_clean();
	}

	/**
	 * Render the [mvs_documents] shortcode — the public document listing.
	 *
	 * Documents get their own page rather than a corner of Explore (owner,
	 * 2026-08-09). Two reasons, and the first is visible in a screenshot: a media
	 * grid draws pictures, a PDF has none, so a document in one renders as a
	 * broken tile. The second is that a single document's back link needs
	 * somewhere honest to point — sending a member to a grid their item is not in
	 * is worse than no link.
	 *
	 * ROWS, NOT TILES, per the display contract: a grid of identical PDF icons
	 * carries no information, so each document is a row with a type chip, an
	 * owner and a date.
	 *
	 * Lists PUBLIC documents only. Private ones live in the member's drive, which
	 * is a different surface with a different permission model — this page never
	 * tries to answer "what may this viewer see", it lists what is already public.
	 *
	 * Usage: [mvs_documents per_page="20"]
	 *
	 * @since 2.4.0
	 *
	 * @param array|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_documents( $atts ): string {
		// First, so every branch below has it, the notices included: a shortcode does not trigger the
		// block render hook that loads the stylesheet, and the notices are returned before the end.
		wp_enqueue_style( 'mvs-frontend' );

		// Documents switched off means OFF, on this page too.
		//
		// Found in the browser rather than in review: with the master toggle
		// unticked the dashboard tab and the admin screen both went away, and
		// this page carried on listing documents — every row linking to a single
		// page that no longer renders anything, because the viewer is one of the
		// surfaces the switch takes down. A member would have met a list of dead
		// links on the one document page still standing.
		//
		// The page itself can stay in the owner's menu, so nobody lands on a blank
		// page: everyone gets a short line and a way back to Explore. Editors are
		// also told why; visitors are not given a setting that is none of their business.
		if ( ! \WPMediaVerse\Core\Plugin::documents_enabled() ) {
			$why  = current_user_can( 'manage_options' )
				? __( 'Documents are switched off in MediaVerse settings, so this page has nothing to list.', 'wpmediaverse' )
				: __( 'There are no documents to show here.', 'wpmediaverse' );
			$back = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->explore_url();
			return '<p class="mvs-documents__notice">' . esc_html( $why ) . ' <a href="' . esc_url( $back ) . '">' . esc_html__( 'Browse media', 'wpmediaverse' ) . '</a></p>';
		}

		$atts = shortcode_atts(
			array(
				'per_page' => 20,
				'type'     => '',
				'folder'   => 0,
			),
			$atts,
			'mvs_documents'
		);

		// `folder` scopes the list to one folder, which needs the folder tree
		// AND the permission ladder — both Pro's. Rather than a second seam,
		// this reuses the one the drive already goes through, so a folder list
		// in a post and a folder in the drive cannot render differently.
		$mvs_doc_folder_att = (int) $atts['folder'];

		if ( $mvs_doc_folder_att > 0 ) {
			/**
			 * Filters the HTML of a document drive listing.
			 *
			 * Free's dashboard and the [mvs_documents] shortcode ask; Pro answers. Empty means there is
			 * no Documents engine on the site.
			 *
			 * @since 2.4.0
			 *
			 * @param string $html  Default ''.
			 * @param string $drive Drive key, e.g. 'my-drive'.
			 * @param array  $args  Listing args: folder, page.
			 */
			$mvs_doc_folder_html = (string) apply_filters(
				'mvs_documents_drive_html',
				'',
				'my-drive',
				array(
					'folder' => $mvs_doc_folder_att,
					'page'   => max( 1, (int) ( $_GET['doc_page'] ?? 1 ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				)
			);

			// Empty means nothing can render a folder here — Pro absent. Saying
			// so to an editor beats printing nothing and looking broken.
			if ( '' === $mvs_doc_folder_html ) {
				return current_user_can( 'manage_options' )
					? '<p class="mvs-documents__notice">' . esc_html__( 'Folder listings need MediaVerse Pro.', 'wpmediaverse' ) . '</p>'
					: '';
			}

			return $mvs_doc_folder_html;
		}

		$mvs_doc_per_page = max( 1, min( 100, (int) $atts['per_page'] ) );
		$mvs_doc_page     = max( 1, (int) ( $_GET['doc_page'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$mvs_doc_filter   = sanitize_key( (string) ( $_GET['doc_type'] ?? $atts['type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		// Which view: the public listing, or one of the drive's virtual roots.
		// An unknown value falls back to the public listing rather than to an
		// empty screen — a mistyped URL should show something real.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$mvs_doc_root   = sanitize_key( (string) ( $_GET['drive'] ?? '' ) );
		$mvs_doc_folder = isset( $_GET['folder'] ) ? absint( $_GET['folder'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $mvs_doc_root, array( 'my-drive', 'shared', 'recent' ), true ) ) {
			$mvs_doc_root   = '';
			$mvs_doc_folder = 0;
		}

		// `?drive=my-drive|shared|recent` is a VIRTUAL ROOT of the member's own
		// drive - a different concept from the public listing below, and it
		// needs the same seam the `folder` attribute already uses two branches
		// up. `$mvs_doc_root` also has to choose the data source, not only the
		// template's chrome/heading: otherwise every root, including 'shared',
		// silently falls through to `public_documents()` below - so
		// `?drive=shared` would render the PUBLIC listing under a "Shared with me"
		// heading, even though `GET /mvs-pro/v1/me/shared` returns the real grant
		// correctly (the REST controller's query is right; only this page
		// template's query could be wrong). Route
		// through the SAME `mvs_documents_drive_html` filter the folder branch
		// uses, so there is one seam for "this needs Pro's drive", not two
		// that can drift apart again.
		//
		// Since 2.6.0 TemplateLoader::redirect_legacy_drive_query() sends these
		// URLs to the dashboard's documents section before this runs. The branch
		// stays: it still answers when that redirect is filtered off, when there
		// is no dashboard page, and for themes/embeds that call the shortcode.
		if ( '' !== $mvs_doc_root ) {
			/** This filter is documented in includes/Shortcodes/Shortcodes.php */
			$mvs_doc_root_html = (string) apply_filters(
				'mvs_documents_drive_html',
				'',
				$mvs_doc_root,
				array(
					'page' => max( 1, (int) ( $_GET['doc_page'] ?? 1 ) ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				)
			);

			if ( '' === $mvs_doc_root_html ) {
				return current_user_can( 'manage_options' )
					? '<p class="mvs-documents__notice">' . esc_html__( 'This drive view needs MediaVerse Pro.', 'wpmediaverse' ) . '</p>'
					: '';
			}

			return $mvs_doc_root_html;
		}

		if ( wp_script_is( 'mvs-lucide', 'registered' ) ) {
			wp_enqueue_script( 'mvs-lucide' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing control.
		$mvs_doc_search = isset( $_GET['doc_s'] ) ? sanitize_text_field( wp_unslash( $_GET['doc_s'] ) ) : '';

		// Only the types this site actually HAS, so no chip is a dead end.
		$mvs_doc_type_counts = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->document_type_counts(
			array(
				'public_only' => true,
				'viewer_id'   => get_current_user_id(),
			)
		);

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only listing controls.
		$mvs_doc_sort_req = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : '';
		$mvs_doc_sort     = in_array( $mvs_doc_sort_req, array( 'created_at', 'title', 'file_size' ), true ) ? $mvs_doc_sort_req : 'created_at';
		$mvs_doc_order    = ( isset( $_GET['order'] ) && 'asc' === strtolower( (string) wp_unslash( $_GET['order'] ) ) ) ? 'ASC' : 'DESC';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$mvs_doc_query = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->public_documents(
			array(
				'per_page' => $mvs_doc_per_page,
				'page'     => $mvs_doc_page,
				'doc_type' => $mvs_doc_filter,
				'search'   => $mvs_doc_search,
				'orderby'  => $mvs_doc_sort,
				'order'    => $mvs_doc_order,
				'viewer_id' => get_current_user_id(),
			)
		);

		ob_start();
		require \WPMediaVerse\Core\TemplateLoader::locate( 'documents.php' ) ?: MVS_PLUGIN_DIR . 'templates/documents.php';
		return (string) ob_get_clean();
	}
}
