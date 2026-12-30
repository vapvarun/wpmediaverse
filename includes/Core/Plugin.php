<?php
/**
 * Main plugin bootstrap.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

use WPMediaVerse\PostTypes\Album;
use WPMediaVerse\PostTypes\Collection;
use WPMediaVerse\PostTypes\PublicListing;
use WPMediaVerse\Taxonomies\MediaTag;
use WPMediaVerse\Taxonomies\MediaCategory;
use WPMediaVerse\Admin\Settings\SettingsPage;
use WPMediaVerse\Services\UploadService;
use WPMediaVerse\Services\StorageService;
use WPMediaVerse\Services\PrivacyService;
use WPMediaVerse\Services\AlbumService;
use WPMediaVerse\Services\CollectionService;
use WPMediaVerse\Services\AIService;
use WPMediaVerse\Services\OpenAIProvider;
use WPMediaVerse\Services\ModerationService;
use WPMediaVerse\Blocks\BlockRegistrar;
use WPMediaVerse\Shortcodes\Shortcodes;
use WPMediaVerse\REST\Controller\MediaController;
use WPMediaVerse\REST\Controller\AlbumController;
use WPMediaVerse\REST\Controller\CollectionController;
use WPMediaVerse\REST\Controller\BulkController;
use WPMediaVerse\REST\Controller\ReactionController;
use WPMediaVerse\REST\Controller\CommentController;
use WPMediaVerse\REST\Controller\FavoriteController;
use WPMediaVerse\REST\Controller\StatsController;
use WPMediaVerse\REST\Controller\AdminController;
use WPMediaVerse\REST\Controller\TagController;
use WPMediaVerse\REST\Controller\ModerationController;
use WPMediaVerse\REST\Controller\SignedUrlController;
use WPMediaVerse\Services\SignedUrlService;
use WPMediaVerse\Services\WatermarkService;
use WPMediaVerse\Admin\ModerationQueue;
use WPMediaVerse\Admin\ReportsPage;
use WPMediaVerse\Admin\MemberModeration;
use WPMediaVerse\REST\Controller\AccountController;
use WPMediaVerse\Services\AccountDeletionService;
use WPMediaVerse\Admin\OverviewPage;
use WPMediaVerse\Admin\StatsPage;
use WPMediaVerse\Admin\LogViewerPage;
use WPMediaVerse\Admin\SetupWizard;
use WPMediaVerse\Admin\AlbumMetaBox;
use WPMediaVerse\Admin\CollectionMetaBox;
use WPMediaVerse\Admin\IntegrationsPage;
use WPMediaVerse\Social\ReactionService;
use WPMediaVerse\Social\CommentService;
use WPMediaVerse\Social\FavoriteService;
use WPMediaVerse\Social\MentionService;
use WPMediaVerse\Social\ShareService;
use WPMediaVerse\Services\StatsService;
use WPMediaVerse\Integrations\BuddyPress\BuddyPressManager;
use WPMediaVerse\Integrations\WebhookService;
use WPMediaVerse\Services\CacheService;
use WPMediaVerse\Social\FollowService;
use WPMediaVerse\Social\NotificationService;
use WPMediaVerse\Social\ReportService;
use WPMediaVerse\Social\ActivityService;
use WPMediaVerse\REST\Controller\FollowController;
use WPMediaVerse\REST\Controller\NotificationController;
use WPMediaVerse\REST\Controller\DeviceController;
use WPMediaVerse\REST\Controller\UserController;
use WPMediaVerse\REST\Controller\ReportController;
use WPMediaVerse\REST\Controller\ActivityController;
use WPMediaVerse\REST\Controller\ProfileController;
use WPMediaVerse\REST\Controller\TransactionController;
use WPMediaVerse\REST\Controller\AuthController;
use WPMediaVerse\REST\Controller\ConfigController;
use WPMediaVerse\REST\Controller\InterestsController;
use WPMediaVerse\Services\ProfileService;
use WPMediaVerse\Core\TemplateHelpers;
use WPMediaVerse\Repository\MediaRepository;

/**
 * Main plugin bootstrap class.
 */
class Plugin {

	/**
	 * Service container instance.
	 *
	 * @var ServiceContainer
	 */
	private static $container;

	/**
	 * Force the shared UI frame (lightbox dialog) to render on a non-MVS page.
	 *
	 * Set by Pro feed Layout::enqueue_assets() so the lightbox dialog markup
	 * (and its `@mvs/shared-ui` Interactivity store) reaches ordinary shortcode
	 * / block pages that host a feed grid whose media tiles use
	 * `actions.openLightbox`. Without this, the lightbox is dead off MVS pages. Honored in render_shared_ui_frame().
	 *
	 * @var bool
	 */
	private static $force_shared_ui_frame = false;

	/**
	 * `mvs-*` handles a MediaVerse block or shortcode enqueued while it rendered, keyed 'style' / 'script'.
	 *
	 * A block theme renders the page before `wp_enqueue_scripts`, so these are already queued when
	 * enforce_frontend_presence() runs. They are the content's own assets, not page chrome, and stay.
	 *
	 * @var array{style: string[], script: string[]}
	 */
	private static $content_handles = array(
		'style'  => array(),
		'script' => array(),
	);

	/**
	 * Queue snapshots of the MediaVerse renders in progress; nested renders stack.
	 *
	 * @var array<int, array{style: string[], script: string[]}>
	 */
	private static $content_marks = array();

	/**
	 * Mark the shared UI frame (lightbox dialog) to render on the current page.
	 *
	 * Public entry point for the Pro feed layouts: their `enqueue_assets()`
	 * runs on `wp_enqueue_scripts`, before `wp_footer`, so flipping this flag
	 * there makes `render_shared_ui_frame()` emit the dialog on a plain
	 * shortcode / block page. Idempotent — the footer renderer guards against
	 * double-output, so calling this from all four feed layouts on the same
	 * page prints the frame exactly once.
	 *
	 * @return void
	 */
	public static function force_shared_ui_frame(): void {
		self::$force_shared_ui_frame = true;
	}

	/**
	 * Strings for the JS card builder (cards appended by Load More).
	 *
	 * @return array<string,mixed>
	 */
	private static function card_builders_i18n(): array {
		return array(
			'timeZone'     => TemplateHelpers::display_timezone(),
			'deleteMedia'  => __( 'Delete post', 'wpmediaverse' ),
			'video'        => __( 'Video', 'wpmediaverse' ),
			'viewMedia'    => __( 'View media', 'wpmediaverse' ),
			'stats'        => __( 'Stats', 'wpmediaverse' ),
			'likes'        => __( 'Likes', 'wpmediaverse' ),
			'views'        => __( 'Views', 'wpmediaverse' ),
			'comments'     => __( 'Comments', 'wpmediaverse' ),
			// Count labels, the same strings page 1 prints (TemplateHelpers::render_grid_stats()).
			'statLabels'   => array(
				/* translators: %s: number of views, formatted for the current locale. */
				'views'     => array( _n( '%s view', '%s views', 1, 'wpmediaverse' ), _n( '%s view', '%s views', 2, 'wpmediaverse' ) ),
				/* translators: %s: number of reactions. */
				'reactions' => array( _n( '%s reaction', '%s reactions', 1, 'wpmediaverse' ), _n( '%s reaction', '%s reactions', 2, 'wpmediaverse' ) ),
				/* translators: %s: number of comments. */
				'comments'  => array( _n( '%s comment', '%s comments', 1, 'wpmediaverse' ), _n( '%s comment', '%s comments', 2, 'wpmediaverse' ) ),
			),
			/* translators: %d: number of items. */
			'galleryItem'  => _n( '%d item', '%d items', 1, 'wpmediaverse' ),
			/* translators: %d: number of items. */
			'galleryItems' => _n( '%d item', '%d items', 2, 'wpmediaverse' ),
			// A mixed gallery's badge title: "3 items: Photo, Video, Audio" (TemplateHelpers::gallery_badge()).
			/* translators: 1: a label, 2: its detail (a file name and why it was refused, or an item count and the kinds inside). */
			'galleryMix'   => __( '%1$s: %2$s', 'wpmediaverse' ),
			'kinds'        => TemplateHelpers::media_kind_labels(),
			// The review marker page 1 prints (TemplateHelpers::review_badge()).
			'underReview'  => __( 'Under review', 'wpmediaverse' ),
			'notApproved'  => __( 'Not approved', 'wpmediaverse' ),
		);
	}

	/**
	 * Enqueue the lightbox store + dialog frame for a Pro feed surface.
	 *
	 * Single entry point the Pro feed layouts call from their
	 * `enqueue_assets()` so the @mvs/shared-ui Interactivity store (which owns
	 * the lightbox) and its dialog-frame markup reach ordinary shortcode /
	 * block pages — not just MVS-native pages. Mirrors the Load More
	 * shared-handle fix: the module + frame CSS are registered globally in
	 * `enqueue_frontend_assets()`; here we enqueue them by handle and flip the
	 * frame-render flag. Idempotent — script-module / style handles dedupe and
	 * `render_shared_ui_frame()` guards against double-output, so calling this
	 * from all four feed layouts on one page is safe. No-op when the
	 * frontend-presence policy says MediaVerse must stand down (BuddyNext owns
	 * the UX) — the PHP_INT_MAX enforcer would dequeue the module anyway.
	 *
	 * @return void
	 */
	public static function enqueue_shared_ui_for_feed(): void {
		if ( self::frontend_ui_suppressed() ) {
			return;
		}

		// wp-i18n backs the runtime __() shim used by the shared-ui view
		// script (script modules cannot import @wordpress/i18n yet).
		wp_enqueue_script( 'wp-i18n' );

		// Lucide powers the <i data-lucide> icons in the lightbox action bar.
		// Registered globally on `wp_enqueue_scripts@1`.
		wp_enqueue_script( 'mvs-lucide' );
		// The lightbox players carry controlsList=nodownload when downloads are off.
		wp_enqueue_script( 'mvs-player-guard' );

		// Dialog frame stylesheet (registered globally in enqueue_frontend_assets).
		wp_enqueue_style( 'mvs-shared-ui-frame' );

		// Lightbox Interactivity store — registered globally (build/) in the
		// non-MVS branch of enqueue_frontend_assets(); enqueue by id here.
		wp_enqueue_script_module( '@mvs/shared-ui' );

		// Print the dialog frame in wp_footer.
		self::force_shared_ui_frame();
	}

	/**
	 * Frontend-presence policy, the single enforcement point: when BuddyNext
	 * owns the community UX, MediaVerse paints nothing on non-MVS surfaces.
	 */
	private static function init_frontend_presence(): void {
		// Runs last so it can dequeue every `mvs-` handle (and `@mvs/` module)
		// regardless of which class enqueued it — free, Pro, or future code.
		add_action( 'wp_enqueue_scripts', array( self::class, 'enforce_frontend_presence' ), PHP_INT_MAX );
		// Note what each MediaVerse block and shortcode enqueues, so the sweep above leaves it alone.
		add_filter( 'pre_render_block', array( self::class, 'content_block_start' ), PHP_INT_MAX, 2 );
		add_filter( 'render_block', array( self::class, 'content_block_end' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( self::class, 'content_shortcode_start' ), PHP_INT_MAX, 2 );
		add_filter( 'do_shortcode_tag', array( self::class, 'content_shortcode_end' ), 10, 2 );
	}

	/**
	 * Initialize the plugin.
	 */
	public static function init(): void {
		// The textdomain loads on `init` from wpmediaverse.php (bundled languages/ folder).

		// Ensure capabilities are registered. The activation hook can fail
		// on some hosts (fatal error, WP-CLI without --activate, etc.).
		// This version-gated check runs once per version and is a no-op
		// after the first successful load.
		if ( get_option( 'mvs_caps_version' ) !== MVS_VERSION ) {
			\WPMediaVerse\Capabilities\MediaCapabilities::add_caps();
			update_option( 'mvs_caps_version', MVS_VERSION, true );
		}

		// Run pending DB migrations on every load (cheap version check), and recreate missing tables daily.
		Migrator::boot();

		// v29's drive backfill continues in bounded batches rather than stamping
		// every row inside the upgrade request — see Migrator::migrate_to_29().
		add_action(
			Migrator::DRIVE_BACKFILL_HOOK,
			static function (): void {
				// Wrapped because the cron callback must return nothing, while
				// backfill_drive_columns() returns a count for CLI and tests.
				Migrator::backfill_drive_columns();
			}
		);

		// Build the service container — or adopt the one an earlier caller on
		// this request already built (activation does exactly that). Rebuilding
		// would strand every service the earlier caller had resolved.
		self::container();

		// Register post types, taxonomies, and blocks.
		add_action( 'init', array( self::class, 'register_types' ) );
		add_action( 'init', array( self::class, 'register_shared_modules' ), 1 );

		// Custom admin menu (replaces CPT-based menu).
		add_action( 'admin_menu', array( self::class, 'register_admin_menu' ), 5 );

		// "Administrator, OR a role the owner delegated documents to" — one
		// capability, two ways to hold it. See map_document_screen_cap().
		add_filter( 'map_meta_cap', array( self::class, 'map_document_screen_cap' ), 10, 3 );

		$blocks = new BlockRegistrar();
		$blocks->init();

		$shortcodes = new Shortcodes();
		$shortcodes->init();
		\WPMediaVerse\Blocks\BlockOutput::boot(); // Typed "[" in our blocks and shortcodes stays text.

		$templates = new TemplateLoader();
		$templates->init();

		// Media comments (comment_type 'mvs_comment') live in wp_comments but are
		// detached from the post-ID space (comment_post_ID = 0). This guard keeps
		// them out of every comment query not explicitly scoped to them, so a
		// media comment can never surface in a post/page thread, feed, or admin
		// list — defence-in-depth against the historical id-collision leak.
		CommentService::register_query_guard();

		// Redirect to overview page on first load after activation.
		add_action( 'admin_init', array( self::class, 'maybe_redirect_after_activation' ) );

		// Admin hooks.
		if ( is_admin() ) {
			self::$container->get( 'admin.overview' );
			self::$container->get( 'admin.settings' );
			self::$container->get( 'admin.moderation' );
			if ( ! self::is_pro_active() ) {
				self::$container->get( 'admin.reports' );
			}
			self::$container->get( 'admin.member_moderation' );
			self::$container->get( 'admin.private_default' );
			self::$container->get( 'admin.stats' );
			self::$container->get( 'admin.logs' );
			self::$container->get( 'admin.setup_wizard' );
			self::$container->get( 'admin.collection_metabox' );
			self::$container->get( 'admin.album_metabox' );
			self::$container->get( 'admin.integrations' );
			( new \WPMediaVerse\Admin\NoticeSuppressor() )->init();

			// Reorder submenu so Overview is first, then separator, then content, then tools.
			add_action( 'admin_menu', array( self::class, 'reorder_submenu' ), 999 );
		}

		self::register_rest_layer();

		// Schedules the grace-period sweep.
		self::$container->get( 'account_deletion' )->init();

		// Fair-use storage limit: keeps each member's cached usage current.
		self::$container->get( 'storage_limit' )->init();

		// Member emails: the minimal set the owner switches on (2.6.0).
		self::$container->get( 'emails' )->init();

		// Explore's Type filter (?mvs_type=) for the Grid and every Pro feed
		// layout, applied where both build their query (2.6.1).
		$mvs_apply_type = static function ( $args ) {
			$type = self::$container->get( 'template_helpers' )->explore_type();
			if ( '' !== $type && is_array( $args ) ) {
				$args['media_types'] = array( $type );
			}
			return $args;
		};
		add_filter( 'mvs_explore_query_args', $mvs_apply_type );
		add_filter( 'mvs_feed_query_args', $mvs_apply_type );

		// Defer moderation service — only load on admin or when processing uploads.
		if ( is_admin() ) {
			self::$container->get( 'moderation' );
		}
		add_action(
			'mvs_media_uploaded',
			function () {
				self::$container->get( 'moderation' );
			},
			5
		);

		// AI processing hooks.
		add_action( 'mvs_media_uploaded', array( self::class, 'maybe_queue_ai' ), 10, 1 );
		add_action( 'mvs_ai_process_media', array( self::class, 'handle_ai_process' ), 10, 1 );

		// Deferred cloud sync. Uploads always land on local disk and queue the
		// cloud copy, so the member never waits on a CDN round trip to see
		// their own photo (UploadService::handle). This is the worker.
				self::register_cloud_hooks();

		// can_view() memoises per request; a privacy change must not keep
		// answering with the old level (a bulk "make private" followed by a
		// listing in the same request listed the items to everyone).
		add_action( 'mvs_media_privacy_changed', array( self::$container->get( 'privacy' ), 'flush_cache' ), 1, 0 );

		// Storage re-localization on privacy escalation. When a media row
		// flips from `public` to any restricted level, cloud-driver URLs in
		// `file_url` / `thumb_*` must be rewritten to local equivalents or
		// `SignedUrlService::serve_thumbnail()` rejects them on the next
		// read. Priority 5 — runs BEFORE Pro listeners
		// (Bunny purge, S3 delete) so they see the post-localization state.
		add_action(
			'mvs_media_privacy_changed',
			array( self::$container->get( 'storage' ), 'sync_urls_on_privacy_change' ),
			5,
			3
		);
		add_action( \WPMediaVerse\Services\StorageService::PURGE_HOOK, array( self::$container->get( 'storage' ), 'purge_edge' ), 10, 2 );

		// …and then actually remove the cloud copy. Localizing the URLs stopped
		// US serving the CDN; it did not stop anyone holding the old URL. The
		// comment above promised "Pro listeners (Bunny purge, S3 delete)" that
		// were never written, so a photo made private stayed fetchable in the
		// bucket indefinitely. Priority 6: after localization, so the local
		// copies are the ones on the row before the remote bytes go.
		add_action(
			'mvs_media_privacy_changed',
			static function ( $media_id, $new_privacy, $old_privacy ) {
				if ( 'public' !== (string) $old_privacy || 'public' === (string) $new_privacy ) {
					return;
				}

				\WPMediaVerse\Services\UploadService::queue_cloud_repatriation( (int) $media_id, true ); // Rotate on arrival, as take_down() does, so the old site URL stops serving it.
			},
			6,
			3
		);

		// NOTE: the dashboard's Documents tab is not registered here. It is a real
		// panel rendering the drive in place — a member managing their media
		// should not be sent elsewhere to manage their documents, and the upload
		// control has to be on the screen they are already on. The registry
		// itself stays: it is the seam that avoids the action/filter collision,
		// and it remains the supported way for anything else to add a tab.

		// Signing now lives in \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get($id, 'file_url') — the
		// previous `mvs_media_response` listener at priority 10 was retired
		// in Phase 0a item 5. Other listeners (Pro chapters, privacy options,
		// watermark preview, captions) still fire on the filter.

		// Initialize cache service (hooks for invalidation).
		self::$container->get( 'cache' );

		// Initialize profile service (avatar filter hooks).
		self::$container->get( 'profile' );

		// Initialize user deletion cascade (deleted_user hook — cleans orphaned MVS rows).
		self::$container->get( 'user_deletion' );

		// Initialize the orphaned-file cleanup cycle (mvs_media_files_orphaned →
		// async delete of original + variants from local + cloud).
		self::$container->get( 'storage_cleanup' );

		// Initialize the one-time storage-path repair (heals pre-1.8.0 absolute
		// file_path imports + stranded cloud thumbnails in bounded AS batches;
		// the Migrator marks it pending on update, this listens for AS-ready).
		self::$container->get( 'storage_repair' );

		// Integrations (conditionally loaded).
		self::$container->get( 'integration.buddypress' );
		self::$container->get( 'integration.bp_activity_linkage' );

		// Provider-neutral linkage cleanup. Booted unconditionally because the
		// linkage table is shared with non-BuddyPress object types.
		self::$container->get( 'object_media' );
		self::$container->get( 'integration.bp_verified_member' );
		self::$container->get( 'integration.webhooks' );

		// Action Scheduler callback for async webhook delivery.
		add_action( 'mvs_deliver_webhook', array( self::class, 'deliver_webhook' ), 10, 4 );

		// Note: ensure_media_rows hooks removed — media is now in custom tables, not CPT.

		// Enqueue frontend styles.
		// Register the Lucide icon runtime once, on both frontend and admin,
		// at earliest priority. Every integration just calls
		// `wp_enqueue_script( 'mvs-lucide' )` from here on — no integration
		// needs to re-register the script or re-add the hydration inline.
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_lucide_script' ), 1 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'register_lucide_script' ), 1 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'register_rest_client' ), 1 );

		// The two stylesheets every BuddyPress surface asks for, registered at
		// the SAME earliest priority and for the same reason.
		//
		// Registering them inside `enqueue_frontend_assets()` below is too late:
		// that is `wp_enqueue_scripts@10`, and BuddyPress fires
		// `bp_enqueue_scripts` from its OWN `wp_enqueue_scripts@10`, added
		// first, so it runs first. Measured on this hook: `bp_enqueue_scripts`
		// at position 9, `enqueue_frontend_assets` at position 10. Every BP
		// integration enqueuing at `bp_enqueue_scripts` would therefore name a
		// handle that does not exist yet, and `wp_enqueue_style()` on an
		// unregistered handle fails SILENTLY — no notice, no style.
		//
		// The visible result was an activity stream with zero MediaVerse CSS:
		// image, video and audio activity cards all rendered unstyled, which
		// is why a document card there read as "blank" rather than as
		// "unstyled". The profile tabs escaped it only by accident — they
		// enqueue during template render, long after this race is over.
		//
		// Registration only. What gets ENQUEUED is unchanged and still decided
		// per surface; re-registering the same handle later is a no-op.
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_bp_shared_styles' ), 1 );

		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_frontend_assets' ) );
		// Before content_block_end(), which notes what the block needs for the BuddyNext sweep.
		add_filter( 'render_block', array( self::class, 'enqueue_rest_client_for_block' ), 9, 2 );

		// Auto-pair the mvs-confirm stylesheet whenever its script is enqueued.
		// Runs late so any enqueue made by integrations (BP profile/group tabs,
		// Pro dashboard panel) is reflected. Frontend + admin both covered so
		// the helper is usable from any context.
		add_action( 'wp_enqueue_scripts', array( self::class, 'auto_enqueue_confirm_style' ), 100 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'auto_enqueue_confirm_style' ), 100 );

		/**
		 * Whether to remove BuddyPress links from menus while BuddyPress is inactive.
		 *
		 * Off by default: MediaVerse never edits the site owner's navigation. Opt in per site with
		 * add_filter( 'mvs_strip_dead_bp_links', '__return_true' ).
		 *
		 * @since 1.8.0
		 *
		 * @param bool $strip Default false.
		 */
		if ( ! function_exists( 'buddypress' ) && apply_filters( 'mvs_strip_dead_bp_links', false ) ) {
			add_filter( 'wp_nav_menu_objects', array( self::class, 'filter_nav_menu_objects' ), 10 );
		}

		// Flush rewrite rules if needed (after activation).
		add_action( 'init', array( self::class, 'maybe_flush_rewrites' ), 99 );

		// The half of activation that an UPDATE also needs. `init` at 99 because
		// it has to run after Pro has declared itself — the documents page only
		// exists where something can show a document, and Pro answers that on
		// `mvs_loaded`, which is earlier. Ahead of the rewrite flush on the same
		// hook, so a page created here is covered by the flush rather than
		// waiting for the next version to be reachable.
		add_action( 'init', array( Activator::class, 'maybe_upgrade' ), 98 );
		// Direct media delivery: re-probe daily from admin page loads and cron only
		// (never a visitor's request); the probe also upgrades the folder .htaccess.
		add_action( 'wp_loaded', array( \WPMediaVerse\Services\DirectDelivery::class, 'maybe_probe' ) );
		// Opt-in web-server offload for /serve (X-Accel-Redirect / X-Sendfile).
		add_action( 'wp_loaded', array( \WPMediaVerse\Services\ServerFileOffload::class, 'maybe_probe' ) );
		add_action( 'rest_api_init', array( \WPMediaVerse\Services\ServerFileOffload::class, 'register_route' ) );
		\WPMediaVerse\Services\MediaFileRotator::register();
		add_action( 'wp_loaded', array( \WPMediaVerse\Services\MediaFileRotator::class, 'maybe_start_legacy' ) );

		// Register Abilities API (WP 6.9+).
		Abilities::init();

		// Mobile-app credential acquisition (Wbcom App Auth standard):
		// keep core's authorize screen usable (deep-link scheme through
		// esc_url, WooCommerce wp-admin block exempted for that one screen)
		// and wire the one-door-per-site seams (BuddyNext bridge join,
		// reconnect-replaces pruner). Harmless no-ops when nothing uses them.
		\WPMediaVerse\Auth\AppAuthorizeAccess::init();
		\WPMediaVerse\Auth\AppConnect::init();

		// Plugin-level theme.json — design tokens at lowest priority (theme always wins).
		add_filter( 'wp_theme_json_data_default', array( self::class, 'register_theme_json' ) );

		// Shared UI frame — FAB, upload modal, lightbox (all frontend pages).
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_shared_ui_assets' ) );
		add_action( 'wp_footer', array( self::class, 'render_shared_ui_frame' ) );

		self::init_frontend_presence();

		// Messaging — DM engine.
		self::init_messaging();

		self::fire_loaded();
	}

	/**
	 * The REST layer every request needs: the routes, argument checks, the write gate, rate-limit headers, ETags,
	 * CORS, the `_gmt` timestamp siblings and the community privacy gate.
	 */
	private static function register_rest_layer(): void {
		// Register REST API routes.
		add_action( 'rest_api_init', array( self::class, 'register_rest_routes' ) );
		// A request signed in with an application password never gets website login cookies.
		add_action(
			'application_password_did_authenticate',
			static function (): void {
				add_filter( 'send_auth_cookies', array( \WPMediaVerse\Auth\AppCredentials::class, 'block_auth_cookies' ), PHP_INT_MAX );
			}
		);
		\WPMediaVerse\REST\ArgValidation::register();

		// Block/suspension gate for every write route in both namespaces. Runs at
		// dispatch, not per controller, because Application Passwords bypass the
		// login gate and only three of ~112 write endpoints check.
		\WPMediaVerse\REST\RestGate::register();

		// Retry-After and X-RateLimit-* headers on every 429 from RateLimiter.
		\WPMediaVerse\REST\RateLimiter::register();

		// ETag and 304 on the app's read routes (2.8.2).
		\WPMediaVerse\REST\ETag::register();

		// Let browser clients on another origin send and read those headers (2.8.2).
		\WPMediaVerse\REST\Cors::register();

		// One seam for app-facing timestamps: at dispatch, add an ISO-8601
		// `<key>_gmt` sibling to every whitelisted timestamp field in mvs
		// responses, so no controller emits it by hand and future endpoints
		// inherit it. Uses rest_request_after_callbacks (runs inside dispatch())
		// so both real HTTP requests and internal rest_do_request() calls are
		// covered. See WPMediaVerse\Core\Dates.
		add_filter( 'rest_request_after_callbacks', array( \WPMediaVerse\Core\Dates::class, 'filter_rest_response' ), 20, 3 );

		// Community-wide REST privacy gate. Default-open; a host community
		// (BuddyNext) flips `mvs_rest_require_auth` on to make the whole mvs/v1
		// surface login-only when it is marked private. See CommunityPrivacyGate.
		\WPMediaVerse\REST\CommunityPrivacyGate::register();
	}

	/**
	 * Cloud sync, take-down and re-placement hooks: the workers and the listeners that keep the CDN copy matching the
	 * placement rule (StorageService::is_cloud_eligible).
	 *
	 * @since 2.7.1
	 */
	private static function register_cloud_hooks(): void {
		add_action(
			'mvs_cloud_sync_media',
			static function ( $args ) {
				$media_id = is_array( $args ) ? (int) ( $args['media_id'] ?? 0 ) : (int) $args;
				\WPMediaVerse\Services\UploadService::run_cloud_sync( $media_id );
			},
			10,
			1
		);

		// The reverse worker: bring a demoted media's bytes home and delete the
		// cloud copy. Queued by the privacy-change listener below.
		add_action(
			'mvs_cloud_repatriate_media',
			static function ( $args, $paths = null, $rotate = null, $attempt = null ) {
				$job = \WPMediaVerse\Services\UploadService::repatriation_job_args( $args, $paths, $rotate, $attempt );
				\WPMediaVerse\Services\UploadService::run_cloud_repatriation( $job['media_id'], $job['paths'], $job['rotate'], $job['attempt'], $job['exact'] );
			},
			10,
			4
		);

		// Put the item where the cloud rule says after it comes back (restore), is approved, or becomes public again.
		add_action( 'mvs_media_restored', array( \WPMediaVerse\Services\UploadService::class, 'reconcile_cloud' ), 30, 1 );
		add_action(
			'mvs_moderation_changed',
			static function ( $media_id, $status ) {
				if ( 'approved' === $status ) {
					\WPMediaVerse\Services\UploadService::reconcile_cloud( (int) $media_id );
				}
			},
			30,
			2
		);
		add_action(
			'mvs_media_privacy_changed',
			static function ( $media_id, $new_privacy ) {
				if ( 'public' === $new_privacy ) {
					\WPMediaVerse\Services\UploadService::reconcile_cloud( (int) $media_id );
				}
			},
			30,
			2
		);
	}

	/**
	 * Fire mvs_loaded, so an extension that throws (Pro, an add-on) cannot take the site down with it.
	 *
	 * A Throwable from a listener is logged and reported once to admins; Free has finished booting by then, so the
	 * site keeps working without that extension.
	 *
	 * @since 2.7.0
	 */
	private static function fire_loaded(): void {
		try {
			/**
			 * Fires after WPMediaVerse has loaded.
			 *
			 * @since 1.0.0
			 *
			 * @param ServiceContainer $container The service container.
			 */
			do_action( 'mvs_loaded', self::$container );
		} catch ( \Throwable $e ) {
			\WPMediaVerse\Services\LoggerService::error(
				'boot',
				'An mvs_loaded listener failed',
				array(
					'error' => $e->getMessage(),
					'at'    => $e->getFile() . ':' . $e->getLine(),
				)
			);
			add_action(
				'admin_notices',
				static function () use ( $e ): void {
					if ( current_user_can( 'activate_plugins' ) ) {
						printf(
							'<div class="notice notice-error"><p>%s</p></div>',
							esc_html(
								sprintf(
									/* translators: %s: file and line that failed. */
									__( 'A MediaVerse extension failed to start and was skipped, so the rest of the site keeps working. Update or reinstall the extension. Details: %s', 'wpmediaverse' ),
									basename( $e->getFile() ) . ':' . $e->getLine()
								)
							)
						);
					}
				}
			);
		}
	}

	/**
	 * Register services in the container.
	 */
	private static function register_services(): void {
		self::$container->register(
			'storage',
			function () {
				return new StorageService();
			}
		);

		self::$container->register(
			'upload',
			function ( ServiceContainer $c ) {
				return new UploadService( $c->get( 'storage' ) );
			}
		);

		self::$container->register(
			'variant_writer',
			function ( ServiceContainer $c ) {
				return new \WPMediaVerse\Services\MediaVariantWriter( $c->get( 'media_repository' ) );
			}
		);

		self::$container->register(
			'poster',
			function () {
				return new \WPMediaVerse\Services\PosterService();
			}
		);

		self::$container->register(
			'admin.overview',
			function () {
				return new OverviewPage();
			}
		);

		self::$container->register(
			'admin.settings',
			function () {
				return new SettingsPage();
			}
		);

		self::$container->register(
			'admin.tags',
			function () {
				return new \WPMediaVerse\Admin\TagManagementPage();
			}
		);

		self::$container->register(
			'privacy',
			function () {
				return new PrivacyService();
			}
		);

		self::$container->register(
			'reactions',
			function () {
				return new ReactionService();
			}
		);

		self::$container->register(
			'comments',
			function () {
				return new CommentService();
			}
		);

		self::$container->register(
			'favorites',
			function () {
				return new FavoriteService();
			}
		);

		// Usage ledger (mvs_transactions). init() attaches the upload hook.
		self::$container->register(
			'transactions',
			function () {
				$service = new \WPMediaVerse\Services\TransactionService();
				$service->init();
				return $service;
			}
		);

		self::$container->register(
			'mentions',
			function () {
				return new MentionService();
			}
		);

		self::$container->register(
			'shares',
			function () {
				return new ShareService();
			}
		);

		self::$container->register(
			'stats',
			function () {
				return new StatsService();
			}
		);

		self::$container->register(
			'albums',
			function () {
				return new AlbumService();
			}
		);

		self::$container->register(
			'collections',
			function () {
				return new CollectionService();
			}
		);

		self::$container->register(
			'ai',
			function () {
				$service = new AIService();
				$service->register_provider( new OpenAIProvider() );

				// Expose the moderation terms (enabled categories + owner custom
				// terms) to external providers (e.g. Pro's Anthropic provider) so
				// they can build the prompt without reading Free options directly.
				add_filter( 'mvs_ai_moderation_terms', array( AIService::class, 'get_moderation_terms' ) );

				/**
				 * Fires after the AI service is created so additional providers can be registered.
				 *
				 * @since 1.0.0
				 *
				 * @param AIService $service The AI service instance.
				 */
				do_action( 'mvs_ai_providers', $service );

				return $service;
			}
		);

		self::$container->register(
			'moderation',
			function ( ServiceContainer $c ) {
				$service = new ModerationService( $c->get( 'ai' ) );
				$service->init();
				return $service;
			}
		);

		self::$container->register(
			'admin.moderation',
			function ( ServiceContainer $c ) {
				return new ModerationQueue( $c->get( 'moderation' ) );
			}
		);

		// Free's reports queue. Registered only when Pro is absent — Pro ships a
		// richer User Reports screen (Pro Admin\ReportManager) and two reports
		// menus would be confusing. Reporting defaults ON, so a Free site must
		// still have somewhere for reports to land.
		if ( ! self::is_pro_active() ) {
			self::$container->register(
				'admin.reports',
				function ( ServiceContainer $c ) {
					/** @var \WPMediaVerse\Social\ReportService $reports */
					$reports = $c->get( 'reports' );
					return new ReportsPage( $reports );
				}
			);
		}

		// Member-initiated account deletion. A member is a WordPress user, so this
		// ends at wp_delete_user() and lets core's `deleted_user` run the existing
		// UserDeletionService cascade — no purge logic is duplicated.
		self::$container->register(
			'account_deletion',
			function () {
				return new AccountDeletionService();
			}
		);

		self::$container->register(
			'emails',
			function () {
				return new \WPMediaVerse\Services\EmailService();
			}
		);

		// One optional storage allowance per member (2.6.0).
		self::$container->register(
			'storage_limit',
			function () {
				return new \WPMediaVerse\Services\StorageLimitService();
			}
		);

		// The trigger for the suspension gate. Without it, a moderator can read a
		// report and resolve it, but has no way to act on the member who caused it.
		self::$container->register(
			'admin.member_moderation',
			function () {
				return new MemberModeration();
			}
		);

		self::$container->register(
			'admin.private_default',
			function () {
				return new \WPMediaVerse\Admin\PrivateCommunityDefault();
			}
		);

		self::$container->register(
			'admin.stats',
			function ( ServiceContainer $c ) {
				return new StatsPage( $c->get( 'ai' ) );
			}
		);

		self::$container->register(
			'admin.logs',
			function () {
				return new LogViewerPage();
			}
		);

		self::$container->register(
			'admin.setup_wizard',
			function () {
				return new SetupWizard();
			}
		);

		self::$container->register(
			'admin.album_metabox',
			function ( ServiceContainer $c ) {
				$metabox = new AlbumMetaBox( $c->get( 'albums' ) );
				$metabox->init();
				return $metabox;
			}
		);

		self::$container->register(
			'admin.collection_metabox',
			function ( ServiceContainer $c ) {
				$metabox = new CollectionMetaBox( $c->get( 'collections' ) );
				$metabox->init();
				return $metabox;
			}
		);

		self::$container->register(
			'admin.integrations',
			function () {
				return new IntegrationsPage();
			}
		);

		self::$container->register(
			'signed_urls',
			function ( ServiceContainer $c ) {
				return new SignedUrlService( $c->get( 'privacy' ) );
			}
		);

		self::$container->register(
			'watermark',
			function ( ServiceContainer $c ) {
				return new WatermarkService();
			}
		);

		self::$container->register(
			'integration.buddypress',
			function () {
				$bp = new BuddyPressManager();
				$bp->init();
				return $bp;
			}
		);

		self::$container->register(
			'integration.bp_verified_member',
			function () {
				$badge = new \WPMediaVerse\Integrations\BPVerifiedMember\BadgeIntegration();
				$badge->init();
				return $badge;
			}
		);

		self::$container->register(
			'integration.bp_activity_linkage',
			function ( $container ) {
				$linkage = new \WPMediaVerse\Integrations\BuddyPress\ActivityMediaLinkage(
					$container->get( 'media_repository' )
				);
				$linkage->init();
				return $linkage;
			}
		);

		self::$container->register(
			'integration.webhooks',
			function () {
				$webhooks = new WebhookService();
				$webhooks->init();
				return $webhooks;
			}
		);

		self::$container->register(
			'cache',
			function () {
				$service = new CacheService();
				$service->init();
				return $service;
			}
		);

		self::$container->register(
			'image_optimization',
			function () {
				return new \WPMediaVerse\Services\ImageOptimizationService();
			}
		);

		// Admin aggregates — single source of truth for site-wide counts
		// (total media, views, storage, etc.). Coding Rule #16: every
		// admin/CLI surface MUST read aggregates through this service so the
		// cache layer applies uniformly. Raw $wpdb SUM/COUNT against mvs_*
		// tables outside this service is forbidden by bin/coding-rules-check.sh.
		self::$container->register(
			'admin_aggregates',
			function () {
				return new \WPMediaVerse\Services\AdminAggregatesService(
					self::$container->get( 'cache' )
				);
			}
		);

		// Log pruning and view retention run from the one daily maintenance job.
		Maintenance::register();
		add_action( 'mvs_prune_logs', array( \WPMediaVerse\Services\LoggerService::class, 'prune' ) );

		// View-retention cron (daily). Bounded growth on mvs_media_views —
		// every page view inserts a row, so without retention the table
		// grows linearly with traffic. Default: 90 days. Site owners can
		// raise (up to 730) or set 0 = retain forever.
		add_action( 'mvs_purge_old_views', array( \WPMediaVerse\Services\ViewRetentionService::class, 'purge' ) );
		add_action( 'mvs_purge_old_views', array( \WPMediaVerse\Services\ViewRetentionService::class, 'purge_activity' ) );
		add_action( 'mvs_purge_old_views', array( \WPMediaVerse\Services\ViewRetentionService::class, 'purge_notifications' ) );

		// Wire LoggerService into key operations.
		\WPMediaVerse\Services\LoggerService::register_hooks();

		// GDPR compliance.
		$gdpr = new \WPMediaVerse\Services\GDPRService();
		$gdpr->init();

		// Site Health checks.
		$health = new \WPMediaVerse\Services\HealthCheckService();
		$health->init();

		// Usage ledger — boot so its mvs_media_uploaded hook attaches on every
		// request path (REST upload, CLI import, admin), not just rest_api_init.
		self::$container->get( 'transactions' );

		self::$container->register(
			'follows',
			function () {
				return new FollowService();
			}
		);

		self::$container->register(
			'notifications',
			function () {
				$service = new NotificationService();
				$service->init();
				// Eager: a host reads the declared-types filter as soon as it boots,
				// and the removal hook must be live before any media is deleted.
				\WPMediaVerse\Social\CommunityNotificationContract::register();
				return $service;
			}
		);

		self::$container->register(
			'push',
			function () {
				return new \WPMediaVerse\Social\PushService();
			}
		);
		// Eager: the dispatch must be hooked before any notification is created
		// (notifications fire outside REST too), so bind it now rather than lazily.
		self::$container->get( 'push' )->register();

		// @mentions in a new upload's description (edits: MediaController).
		add_action(
			'mvs_media_uploaded',
			static function ( $media_id ) {
				self::$container->get( 'mentions' )->sync_description( (int) $media_id );
			}
		);

		self::$container->register(
			'reports',
			function () {
				return new ReportService();
			}
		);

		self::$container->register(
			'activity',
			function () {
				$service = new ActivityService();
				$service->init();
				return $service;
			}
		);

		// Boot the listeners now: resolved only while registering REST routes,
		// their init() hooks never existed on admin, cron or CLI requests, so a
		// report resolved from Pro's Reports screen notified nobody.
		self::$container->get( 'notifications' );
		self::$container->get( 'activity' );

		self::$container->register(
			'profile',
			function () {
				$service = new ProfileService();
				$service->init();
				return $service;
			}
		);

		self::$container->register(
			'user_deletion',
			function () {
				$service = new \WPMediaVerse\Services\UserDeletionService();
				$service->init();
				return $service;
			}
		);

		self::$container->register(
			'storage_cleanup',
			function ( $c ) {
				$service = new \WPMediaVerse\Services\StorageCleanupService( $c->get( 'storage' ) );
				$service->init();
				return $service;
			}
		);

		self::$container->register(
			'storage_repair',
			function ( $c ) {
				$service = new \WPMediaVerse\Services\StorageRepairService( $c->get( 'storage' ), $c->get( 'upload' ) );
				$service->init();
				return $service;
			}
		);

		self::register_repositories();

		// Provider-neutral object↔media linkage (1.6.0). Public seam for headless
		// consumers (e.g. BuddyNext) to attach/read media on their own objects
		// (bn_post, bn_space, …) without the BuddyPress save path.
		self::$container->register(
			'object_media',
			function () {
				$object_media = new \WPMediaVerse\Media\ObjectMediaLinkage();
				$object_media->init();
				return $object_media;
			}
		);

		self::$container->register(
			'template_helpers',
			function () {
				return new TemplateHelpers();
			}
		);
	}

	/**
	 * Data-access classes, one per table group. Registered so services and Pro
	 * reach them through the container rather than importing concrete classes.
	 *
	 * @since 2.6.2
	 */
	private static function register_repositories(): void {
		self::$container->register(
			'media_repository',
			function () {
				return new MediaRepository();
			}
		);

		// document<->space link table. Registered so Pro reaches it through the
		// container rather than importing the concrete class (architecture
		// rule 3).
		self::$container->register(
			'media_space_repository',
			function () {
				return new \WPMediaVerse\Repository\MediaSpaceRepository();
			}
		);

		// Message SQL lives here; MessagingService owns the rules over it.
		self::$container->register(
			'message_repository',
			function () {
				return new \WPMediaVerse\Repository\MessageRepository();
			}
		);

		// A deleted item cannot be acted on, so its pending reports stop counting in the moderation queue.
		add_action( 'mvs_media_deleted', array( new \WPMediaVerse\Repository\ReportRepository(), 'on_media_deleted' ) );
		add_action( \WPMediaVerse\Repository\ReportRepository::SWEEP_HOOK, array( \WPMediaVerse\Repository\ReportRepository::class, 'sweep_orphans' ) );
		add_action( \WPMediaVerse\Social\CommentService::RECOUNT_HOOK, array( \WPMediaVerse\Social\CommentService::class, 'recount_job' ) );
		// Registered on every request: the queue runs from WP-Cron and the async runner, where the Tags
		// screen (built in admin_menu) never exists, so a hook added there left every large merge "no callbacks".
		add_action(
			\WPMediaVerse\Admin\TagManagementPage::MERGE_HOOK,
			static function ( $source_id, $target_id, $offset = 0 ) {
				self::$container->get( 'admin.tags' )->process_merge_batch( (int) $source_id, (int) $target_id, (int) $offset );
			},
			10,
			3
		);
	}

	/**
	 * Script modules Pro and add-ons import by id. Free's own files import them
	 * by relative path, so no enqueue has to list them as a dependency.
	 *
	 * @since 2.6.2
	 */
	public static function register_shared_modules(): void {
		// syncEvents(): wraps the store actions that need their event
		// synchronously (Interactivity API withSyncEvent, WordPress 6.8+).
		wp_register_script_module(
			'@wpmediaverse/sync-events',
			MVS_PLUGIN_URL . 'assets/js/frontend/sync-events.js',
			array( array( 'id' => '@wordpress/interactivity' ) ),
			self::asset_version( 'assets/js/frontend/sync-events.js' )
		);
	}

	/**
	 * Register REST API routes.
	 */
	public static function register_rest_routes(): void {
		$privacy = self::$container->get( 'privacy' );

		$reactions = self::$container->get( 'reactions' );
		$comments  = self::$container->get( 'comments' );
		$favorites = self::$container->get( 'favorites' );
		$stats     = self::$container->get( 'stats' );
		$albums    = self::$container->get( 'albums' );

		$collections = self::$container->get( 'collections' );
		$moderation  = self::$container->get( 'moderation' );
		$ai          = self::$container->get( 'ai' );
		$signed_urls = self::$container->get( 'signed_urls' );

		$follows       = self::$container->get( 'follows' );
		$notifications = self::$container->get( 'notifications' );
		$reports       = self::$container->get( 'reports' );
		$activity      = self::$container->get( 'activity' );
		$profile       = self::$container->get( 'profile' );

		$account_deletion = self::$container->get( 'account_deletion' );

		$controllers = array(
			new AccountController( $account_deletion ),
			new MediaController( $privacy ),
			new AlbumController( $albums, $privacy ),
			new CollectionController( $collections ),
			new BulkController(),
			new ReactionController( $reactions ),
			new CommentController( $comments ),
			new FavoriteController( $favorites ),
			new StatsController( $stats, $privacy ),
			new TagController(),
			new ModerationController( $moderation, $ai ),
			new SignedUrlController( $signed_urls, $privacy ),
			new FollowController( $follows ),
			new NotificationController( $notifications ),
			new DeviceController( self::$container->get( 'push' ) ),
			new TransactionController( self::$container->get( 'transactions' ) ),
			new UserController(),
			new ReportController( $reports ),
			new ActivityController( $activity ),
			new ProfileController( $profile ),
			new AdminController(),
			new AuthController(),
			new ConfigController(),
			new InterestsController(),
		);

		foreach ( $controllers as $controller ) {
			$controller->register_routes();
		}
	}

	/**
	 * Register post types and taxonomies.
	 *
	 * Note: mvs_media is NOT a CPT — media lives in mvs_media_index custom table.
	 * Albums and collections remain as CPTs (low volume, CPT is fine).
	 */
	public static function register_types(): void {
		// Albums and collections keep their settings in a meta box and their
		// description in the content box. The block editor collapses meta boxes
		// behind a closed pane by default, which hid every real control and left
		// the block canvas as the only thing on screen.
		add_filter(
			'use_block_editor_for_post_type',
			static fn( $use, $post_type ) => in_array( $post_type, array( 'mvs_album', 'mvs_collection' ), true ) ? false : $use,
			10,
			2
		);

		// Who sees an album is its MediaVerse privacy (Album Settings box). A
		// WordPress password or private status is invisible to every MediaVerse
		// list and only hid the album, even from its owner, while its privacy
		// said otherwise. admin.css hides those controls; this covers any other
		// save path. Collections keep their status: the
		// Favorites collection is private by design.
		add_filter(
			'wp_insert_post_data',
			static function ( $data ) {
				if ( 'mvs_album' === ( $data['post_type'] ?? '' ) ) {
					$data['post_password'] = '';
					if ( 'private' === ( $data['post_status'] ?? '' ) ) {
						$data['post_status'] = 'publish';
					}
				}
				return $data;
			}
		);

		Album::register();
		Collection::register();
		PublicListing::register();
		MediaTag::register();
		MediaCategory::register();
		\WPMediaVerse\Taxonomies\StoredTermNames::register();
	}

	/**
	 * Admin menu parent slug — all subpages register under this.
	 */
	const ADMIN_SLUG = 'wpmediaverse';

	/**
	 * Cache-busting version for a bundled asset.
	 *
	 * MVS_VERSION alone means a file that changes WITHOUT a version bump keeps
	 * its old URL, so browsers and CDNs serve the previous body indefinitely -
	 * on any hotfix applied over an existing install, any staging deploy, and
	 * for every tester during a release cycle. The plugin was already
	 * inconsistent about it: mvs-rest.js and the block assets used filemtime(),
	 * gamification.css used version-plus-timestamp, and 29 other registrations
	 * used the bare version. Three patterns for one job.
	 *
	 * Version first so the value stays human-readable in the page source, then
	 * the file's mtime. filemtime() emits a warning and returns false on a
	 * missing file, so the version alone is the fallback.
	 *
	 * @since 2.4.2
	 *
	 * @param string $relative Path under the plugin root, e.g. 'assets/css/frontend.css'.
	 * @return string Version string for wp_register_style/script().
	 */
	public static function asset_version( string $relative ): string {
		$path = MVS_PLUGIN_DIR . ltrim( $relative, '/' );

		if ( ! is_readable( $path ) ) {
			return MVS_VERSION;
		}

		$mtime = filemtime( $path );

		return $mtime ? MVS_VERSION . '.' . $mtime : MVS_VERSION;
	}

	/**
	 * Build admin URL for a WPMediaVerse page.
	 *
	 * @param string $page Page slug (e.g., 'mvs-settings'). Empty = overview.
	 * @param array  $args Additional query args.
	 * @return string Full admin URL.
	 */
	public static function admin_url( string $page = '', array $args = array() ): string {
		$slug = $page ? $page : self::ADMIN_SLUG;
		$url  = admin_url( 'admin.php?page=' . $slug );
		if ( ! empty( $args ) ) {
			$url = add_query_arg( $args, $url );
		}
		return $url;
	}

	/**
	 * Register the top-level WPMediaVerse admin menu and core subpages.
	 */
	public static function register_admin_menu(): void {
		// Top-level menu — renders overview page.
		add_menu_page(
			__( 'MediaVerse', 'wpmediaverse' ),
			__( 'MediaVerse', 'wpmediaverse' ),
			'mvs_settings_screen',
			self::ADMIN_SLUG,
			array( self::$container->get( 'admin.overview' ), 'render_page' ),
			'dashicons-format-gallery',
			25
		);

		// First submenu replaces the auto-created duplicate.
		add_submenu_page(
			self::ADMIN_SLUG,
			__( 'Overview', 'wpmediaverse' ),
			__( 'Overview', 'wpmediaverse' ),
			'mvs_settings_screen',
			self::ADMIN_SLUG,
			array( self::$container->get( 'admin.overview' ), 'render_page' )
		);

		// All Media — custom listing page. Run row/bulk actions on the page's
		// `load-` hook (before any output) so their wp_safe_redirect() calls do
		// not fire after headers are sent — the optimize row action otherwise
		// triggered "Cannot modify header information - headers already sent".
		$media_hook = add_submenu_page(
			self::ADMIN_SLUG,
			__( 'All Media', 'wpmediaverse' ),
			__( 'All Media', 'wpmediaverse' ),
			'mvs_moderation_screen',
			'mvs-media',
			array( \WPMediaVerse\Admin\MediaListPage::class, 'render' )
		);
		if ( $media_hook ) {
			add_action( 'load-' . $media_hook, array( \WPMediaVerse\Admin\MediaListPage::class, 'handle_bulk_actions' ) );
		}

		// Documents — the backend entry point for the document library (Coding
		// Rule 18). Documents never appear on a media surface, so without this
		// screen a site owner could not see what members had uploaded.
		// Only when something can show a document (Pro). A screen that can only
		// ever be empty is worse than no screen.
		$document_hook = self::documents_enabled() ? add_submenu_page(
			self::ADMIN_SLUG,
			__( 'Documents', 'wpmediaverse' ),
			__( 'Documents', 'wpmediaverse' ),
			\WPMediaVerse\Admin\DocumentListPage::CAP,
			\WPMediaVerse\Admin\DocumentListPage::SLUG,
			array( \WPMediaVerse\Admin\DocumentListPage::class, 'render' )
		) : '';
		if ( $document_hook ) {
			// Same reason as All Media above: row and bulk actions redirect, so
			// they have to run before any output.
			add_action( 'load-' . $document_hook, array( \WPMediaVerse\Admin\DocumentListPage::class, 'handle_actions' ) );
		}

		// Tags — tag management page.
		add_submenu_page(
			self::ADMIN_SLUG,
			__( 'Tags', 'wpmediaverse' ),
			__( 'Tags', 'wpmediaverse' ),
			'mvs_moderation_screen',
			'mvs-tags',
			array( self::$container->get( 'admin.tags' ), 'render' )
		);

		// Categories - core's term screen. They feed the app's interests, Explore's
		// category filter and smart collections. The taxonomy rides on mvs_album
		// only to keep this screen alive, so core files it under no menu at all;
		// parent_file puts it back under MediaVerse, and submenu_file marks it current
		// (core sets the &amp; form, which matches no slug).
		$category_slug = 'edit-tags.php?taxonomy=mvs_category&post_type=mvs_album';
		add_submenu_page(
			self::ADMIN_SLUG,
			__( 'Media Categories', 'wpmediaverse' ),
			__( 'Categories', 'wpmediaverse' ),
			'manage_categories',
			$category_slug
		);
		add_filter(
			'parent_file',
			static function ( $parent_file ) {
				$screen = get_current_screen();
				return ( $screen && 'mvs_category' === $screen->taxonomy ) ? self::ADMIN_SLUG : $parent_file;
			}
		);
		add_filter(
			'submenu_file',
			static function ( $submenu_file ) use ( $category_slug ) {
				$screen = get_current_screen();
				return ( $screen && 'mvs_category' === $screen->taxonomy ) ? $category_slug : $submenu_file;
			}
		);

		// Albums and Collections register themselves via show_in_menu => 'wpmediaverse'.
	}

	/**
	 * Flush rewrite rules once after activation.
	 */
	public static function maybe_flush_rewrites(): void {
		$needs_flush = false;

		if ( get_transient( 'mvs_flush_rewrite' ) ) {
			delete_transient( 'mvs_flush_rewrite' );
			$needs_flush = true;
		}

		// Also flush when the plugin version changes (e.g., after update).
		$stored_version = get_option( 'mvs_rewrite_version', '' );
		if ( defined( 'MVS_VERSION' ) && MVS_VERSION !== $stored_version ) {
			update_option( 'mvs_rewrite_version', MVS_VERSION );
			$needs_flush = true;
		}

		if ( $needs_flush ) {
			flush_rewrite_rules();
		}
	}

	/**
	 * Queue AI processing for a newly uploaded media item.
	 *
	 * @param int $media_id Media post ID.
	 */
	public static function maybe_queue_ai( int $media_id ): void {
		// Queue AI processing when EITHER auto-analyze (describe/tag) OR
		// auto-moderate is enabled. process( $id, true ) then applies each
		// switch: moderation-only stays queued, and describe/tag run only when
		// auto-analyze is on, so a moderation-only owner pays for one call
		// rather than three.
		if ( ! get_option( 'mvs_ai_auto_analyze', false ) && ! get_option( 'mvs_ai_auto_moderate', false ) ) {
			return;
		}

		$ai = self::$container->get( 'ai' );
		if ( ! $ai->get_active_provider() ) {
			return;
		}

		// Use Action Scheduler if available, otherwise process synchronously.
		if ( ! self::enqueue_ai( $media_id ) ) {
			$ai->process( $media_id, true );
		}
	}

	/**
	 * Queue one AI run for a media item, unless one is already waiting (a re-run click or a backfill over a fresh
	 * upload would otherwise queue a second paid call for the same file). A run in progress does not count: it may
	 * have read the file before the change that asks for this one.
	 *
	 * @param int $media_id Media ID.
	 * @return bool False when the scheduler is not ready or refused the job, so the caller runs it inline.
	 */
	public static function enqueue_ai( int $media_id ): bool {
		return Jobs::async_once( 'mvs_ai_process_media', array( $media_id ) );
	}

	/**
	 * Handle the Action Scheduler callback for AI processing.
	 *
	 * @param int $media_id Media post ID.
	 */
	public static function handle_ai_process( int $media_id ): void {
		$ai = self::$container->get( 'ai' );
		// true = automatic path: honour the Auto-Analyze switch for describe/tag.
		$ai->process( $media_id, true );
	}

	/**
	 * Deliver a webhook via Action Scheduler.
	 *
	 * @param string $url     Webhook URL.
	 * @param string $body    JSON body.
	 * @param array  $headers HTTP headers.
	 * @param int    $attempt Delivery attempt number.
	 */
	public static function deliver_webhook( string $url, string $body, array $headers, int $attempt = 1 ): void {
		$webhooks = self::$container->get( 'integration.webhooks' );
		$webhooks->send( $url, $body, $headers, $attempt );
	}

	// Note: maybe_sign_file_url() removed in Phase 0a item 5. Signing now
	// lives in \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get($id, 'file_url'/'thumb_*')
	// — every emission site automatically gets a signed URL.

	// Note: ensure_media_rows methods removed — media is created directly in custom tables.

	/**
	 * Load the shared REST client whenever an mvs/* block renders.
	 *
	 * Block view scripts are modules and call window.mvsRest, a classic script
	 * that enqueue_frontend_assets() loads only on MediaVerse's own pages. A block
	 * placed on any ordinary page therefore had no client: view and download
	 * tracking silently did nothing. One filter here fixes
	 * every block rather than each render.php remembering to ask.
	 *
	 * The main stylesheet has the same limit (it loads only on MediaVerse's own pages), so a Media Grid
	 * or Explore Feed on a home page rendered as unstyled full-width images with a bare list. Pro's
	 * stylesheet depends on it, which hid this on sites with Pro and left every Free-only site bare.
	 *
	 * @param string $content Rendered block HTML, passed through untouched.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function enqueue_rest_client_for_block( $content, $block ) {
		if ( 0 === strpos( (string) ( $block['blockName'] ?? '' ), 'mvs/' ) ) {
			wp_enqueue_script( 'mvs-rest' );
			wp_enqueue_style( 'mvs-frontend' );
		}

		return $content;
	}

	/**
	 * Register the shared REST client (`mvs-rest`, window.mvsRest).
	 *
	 * Runs on the front end (enqueue_frontend_assets) and on admin_enqueue_scripts, so an
	 * admin script such as Pro's Flickr import dialog can depend on the handle too.
	 * Idempotent: the handle is registered once per request.
	 */
	public static function register_rest_client(): void {
		if ( wp_script_is( 'mvs-rest', 'registered' ) ) {
			return;
		}

		// Shared REST client, registered on the front end and in wp-admin so any surface (Pro feed
		// shortcodes, BP tabs, explore, dashboard) can enqueue by handle.
		// Localized with restBase + a fresh nonce so window.mvsRest is ready
		// before any consumer script fires. Consumers add 'mvs-rest' to their
		// deps array to guarantee load order.
		wp_register_script(
			'mvs-rest',
			MVS_PLUGIN_URL . 'assets/js/frontend/mvs-rest.js',
			array(),
			self::asset_version( 'assets/js/frontend/mvs-rest.js' ),
			array(
				'in_footer' => false,
			)
		);
		wp_localize_script(
			'mvs-rest',
			'mvsRestConfig',
			array(
				'restBase' => esc_url_raw( rest_url( 'mvs/v1' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				// The media upload rules, checked in the browser before a file is sent, so a file the server would
				// refuse (too big, a type not offered) never crosses the network first.
				'upload'   => array(
					'maxBytes'     => \WPMediaVerse\Core\SettingsHelper::get_max_upload_size( get_current_user_id() ),
					'mimes'        => \WPMediaVerse\Services\UploadService::client_mimes( \WPMediaVerse\Services\UploadService::picker_mimes() ),
					'accept'       => \WPMediaVerse\Services\UploadService::picker_accept(),
					'tooLarge'     => sprintf(
						/* translators: %s: size limit, e.g. "100 MB". */
						__( 'This file is larger than %s, the most this site accepts.', 'wpmediaverse' ),
						\WPMediaVerse\Core\SettingsHelper::max_upload_size_label( get_current_user_id() )
					),
					'typeRefused'  => __( 'This file type is not allowed.', 'wpmediaverse' ),
					/* translators: 1: why the files were left out, 2: comma-separated file names. */
					'notAdded'     => __( '%1$s Not added: %2$s.', 'wpmediaverse' ),
					// The replace picker offers only the owner's types of the item's own kind.
					'acceptByKind' => array(
						'image' => \WPMediaVerse\Services\UploadService::accept_attribute( array_values( array_filter( \WPMediaVerse\Services\UploadService::picker_mimes(), static fn( $m ) => str_starts_with( $m, 'image/' ) ) ) ),
						'video' => \WPMediaVerse\Services\UploadService::accept_attribute( array_values( array_filter( \WPMediaVerse\Services\UploadService::picker_mimes(), static fn( $m ) => str_starts_with( $m, 'video/' ) ) ) ),
						'audio' => \WPMediaVerse\Services\UploadService::accept_attribute( array_values( array_filter( \WPMediaVerse\Services\UploadService::picker_mimes(), static fn( $m ) => str_starts_with( $m, 'audio/' ) ) ) ),
					),
				),
			)
		);
		// mvs-rest.js calls window.wp.i18n.__() directly (album-name errors,
		// network/create-failure toasts). As a classic script it CAN use
		// wp_set_script_translations — unlike our Interactivity modules, which
		// inject PHP-translated strings via wp_interactivity_state() instead.
		// The languages/ path is passed so the plugin's own bundled .json
		// (generated by `wp i18n make-json` at build) resolves, not just
		// wp-content/languages/plugins.
		wp_set_script_translations( 'mvs-rest', 'wpmediaverse', MVS_PLUGIN_DIR . 'languages' );
	}

	/**
	 * Register the Load More stylesheet.
	 *
	 * Called on `wp_enqueue_scripts` and by the Explore Feed block's render: a block theme renders
	 * the block before that hook, and enqueueing an unregistered handle does nothing.
	 *
	 * @since 2.8.2
	 *
	 * @return void
	 */
	public static function register_load_more_style(): void {
		wp_register_style(
			'mvs-load-more',
			MVS_PLUGIN_URL . 'assets/css/frontend/load-more.css',
			array(),
			self::asset_version( 'assets/css/frontend/load-more.css' )
		);
	}

	/**
	 * The album reorder control's script and its words. Registered only; an album page enqueues it.
	 *
	 * @since 2.8.3
	 */
	private static function register_album_order_script(): void {
		wp_register_script(
			'mvs-album-order',
			MVS_PLUGIN_URL . 'assets/js/frontend/album-order.js',
			array( 'mvs-rest' ),
			self::asset_version( 'assets/js/frontend/album-order.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'mvs-album-order',
			'mvsAlbumOrder',
			array(
				'i18n' => array(
					'reorder'  => __( 'Reorder', 'wpmediaverse' ),
					'done'     => __( 'Done', 'wpmediaverse' ),
					'help'     => __( 'Drag an item, or use its arrows. Changes save as you go.', 'wpmediaverse' ),
					/* translators: 1: the item's new place, 2: how many items are shown. */
					'position' => __( 'Moved to %1$s of %2$s.', 'wpmediaverse' ),
					'saved'    => __( 'New order saved.', 'wpmediaverse' ),
					'failed'   => __( 'Could not save the new order, so it was put back.', 'wpmediaverse' ),
				),
			)
		);
	}

	/**
	 * Enqueue frontend styles and scripts on MVS pages.
	 */
	public static function enqueue_frontend_assets(): void {
		// Players print controlsList=nodownload and enqueue this guard while rendering.
		self::register_player_guard_script();

		self::register_rest_client();

		// Card builders + Load More are registered globally (enqueued by
		// handle below on MVS pages) because the Pro feed shortcodes
		// ([mvs_pro_flickr_feed] etc.) render the same grid + Load More
		// button on ordinary pages and enqueue these handles from their
		// Layout::enqueue_assets() (otherwise Load More is
		// dead on shortcode pages, because these would be enqueue-only inside
		// the MVS-page branch). Same shared-handle contract as
		// mvs-explore-search.
		wp_register_script(
			'mvs-card-builders',
			MVS_PLUGIN_URL . 'assets/js/frontend/card-builders.js',
			array(),
			self::asset_version( 'assets/js/frontend/card-builders.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script( 'mvs-card-builders', 'mvsCardBuildersI18n', self::card_builders_i18n() );
		wp_register_script(
			'mvs-load-more',
			MVS_PLUGIN_URL . 'assets/js/frontend/load-more.js',
			array( 'mvs-rest', 'mvs-card-builders' ),
			self::asset_version( 'assets/js/frontend/load-more.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// load-more.js surfaces one translatable string (the retry error).
		// Classic script — wire wp_set_script_translations like mvs-rest.
		wp_set_script_translations( 'mvs-load-more', 'wpmediaverse', MVS_PLUGIN_DIR . 'languages' );
		self::register_load_more_style();

		$post_type  = get_post_type();
		$is_mvs     = in_array( $post_type, array( 'mvs_album', 'mvs_collection' ), true );
		$is_archive = is_post_type_archive( 'mvs_album' ) || is_post_type_archive( 'mvs_collection' );
		$is_mvs_tax = is_tax( 'mvs_tag' ) || is_tax( 'mvs_category' );
		$is_mvs_tpl = ! empty( $GLOBALS['mvs_current_media'] )
			|| ! empty( $GLOBALS['mvs_is_media_archive'] )
			|| (bool) get_query_var( 'mvs_edit_profile' )
			|| (bool) get_query_var( 'mvs_profile_user' )
			|| (bool) get_query_var( 'mvs_media_archive' )
			// Standalone /messages/ virtual page: messaging.js hard-depends on
			// window.mvsRest, so the shared REST client must load here too —
			// otherwise the full-page conversation list silently fails to fetch
			// while the slide-out panel (on mapped MVS pages) works. Skip when
			// BuddyNext is active: it owns the /messages/ page and renders its
			// own DM UI (MediaVerse already defers the page template + chat
			// panel via the mvs_buddynext_active handoffs), so loading MVS's
			// messaging assets there would collide with BuddyNext.
			|| ( (bool) get_query_var( 'mvs_messages_page' )
				/** This filter is documented in includes/Core/Plugin.php */
				&& ! apply_filters( 'mvs_buddynext_active', false ) );

		// Detect mapped MVS pages — globals aren't set yet at enqueue time.
		// From the slot map, so a page added later cannot be left without the
		// plugin's own stylesheet the way Explore Documents was.
		$mvs_page_ids = \WPMediaVerse\Core\SettingsHelper::all_page_ids();
		$is_mvs_page  = is_page( $mvs_page_ids );

		// Always enqueue on MVS pages or pages with dashboard shortcode.
		if ( $is_mvs || $is_archive || $is_mvs_tax || $is_mvs_tpl || $is_mvs_page ) {
			// Shared REST client — must load before any consumer script.
			wp_enqueue_script( 'mvs-rest' );

			// Scripts that drive markup living INSIDE the router region. They
			// must be on the page BEFORE any client-side navigation, because a
			// region swap replaces markup without ever running a newly-enqueued
			// <script> (the tag prints in wp_footer, outside the region). A
			// per-template enqueue therefore only works on a hard page load —
			// which is exactly why the album dropzone and the profile
			// Follow/Message buttons were dead until the user hit refresh.
			// All of these are delegated + config-from-data-*, so loading them
			// on a page that has no matching markup is a no-op.
			wp_enqueue_script( 'mvs-player-guard' );
			wp_enqueue_script( 'mvs-profile-actions' );
			wp_enqueue_script( 'mvs-album-upload' );
			wp_enqueue_script( 'mvs-explore-search' );
			wp_enqueue_script( 'mvs-dismissible' );
			wp_enqueue_script( 'mvs-sticky-top' );
			wp_enqueue_script( 'mvs-panel-toolbar' );
			wp_enqueue_script( 'mvs-collection-filter' );
			wp_enqueue_script( 'mvs-messages-scroll' );
			wp_enqueue_script( 'mvs-album-cover' );
			wp_enqueue_script( 'mvs-album-order' );
			wp_enqueue_script( 'mvs-album-playlist' );

			wp_enqueue_style(
				'mvs-frontend',
				MVS_PLUGIN_URL . 'assets/css/frontend.css',
				array(),
				self::asset_version( 'assets/css/frontend.css' )
			);

			wp_enqueue_style( 'mvs-load-more' );

			// Lucide icon set — required by templates that use <i data-lucide>.
			// register_lucide_script() handles registration once and attaches a
			// MutationObserver that re-hydrates <i data-lucide> on any DOM insertion,
			// including after client-side navigation swaps.
			self::register_lucide_script();
			wp_enqueue_script( 'mvs-lucide' );

			// wp-i18n exposes window.wp.i18n.__ which our Interactivity-API
			// view scripts (media-social, dashboard-view, shared-ui) call
			// via a runtime shim — script modules cannot import @wordpress/i18n
			// yet (WP limitation as of 6.6). Without wp-i18n present, the shim
			// falls back to the English source string, so this enqueue is the
			// difference between "user sees German toasts" and "user sees
			// English fallback toasts on a German site."
			wp_enqueue_script( 'wp-i18n' );

			// Registered (with mvsCardBuildersI18n) at the top of this method —
			// shared with the Pro feed shortcodes.
			wp_enqueue_script( 'mvs-load-more' );

			// Lightbox + shared UI store — needed on all MVS pages (logged in or out).
			// Use src/ (ESM source) not build/ (IIFE) — matches explore-view pattern.
			// register_shared_ui_module() owns the canonical dep list (includes the
			// interactivity-router dynamic dep); src/ is passed explicitly so the
			// first-registration wins with the ESM entry point on MVS pages.
			self::register_shared_ui_module( true, MVS_PLUGIN_URL . 'src/blocks/shared-ui/view.js', self::asset_version( 'src/blocks/shared-ui/view.js' ) );

			// Media social store — reactions, comments, favorites, follow, report on single media/album pages.
			wp_enqueue_script_module(
				'@mvs/media-social',
				MVS_PLUGIN_URL . 'src/blocks/media-social/view.js',
				array( array( 'id' => '@wordpress/interactivity' ) ),
				self::asset_version( 'src/blocks/media-social/view.js' )
			);

			// Media player store — playback analytics (play/pause/seek/complete).
			// templates/media-single.php renders its own <video>/<audio> bound to
			// this store, but the store otherwise ships only as the media-player
			// block's viewScriptModule, so the template path would bind to nothing and
			// mvs_play_events would stay empty.
			wp_enqueue_script_module(
				'@mvs/media-player',
				MVS_PLUGIN_URL . 'src/blocks/media-player/view.js',
				array( array( 'id' => '@wordpress/interactivity' ) ),
				self::asset_version( 'src/blocks/media-player/view.js' )
			);
			// ...and its stylesheet, for the player's shared states (e.g. the
			// "cannot play" notice) that the template renders with the same markup.
			if ( wp_style_is( 'mvs-media-player-style', 'registered' ) ) {
				wp_enqueue_style( 'mvs-media-player-style' );
			}

			wp_enqueue_style(
				'mvs-shared-ui-frame',
				MVS_PLUGIN_URL . 'assets/css/shared-ui-frame.css',
				array(),
				self::asset_version( 'assets/css/shared-ui-frame.css' )
			);

			// Lightbox is handled by shared-ui Interactivity API module — no legacy JS needed.
		} else {
			// Register for on-demand loading by blocks/shortcodes.
			wp_register_style(
				'mvs-frontend',
				MVS_PLUGIN_URL . 'assets/css/frontend.css',
				array(),
				self::asset_version( 'assets/css/frontend.css' )
			);

			// Lightbox store — registered globally (shared-handle contract,
			// same pattern as mvs-load-more above) so the Pro feed shortcodes
			// ([mvs_pro_flickr_feed] etc.) can enqueue it by id from their
			// Layout::enqueue_assets() on ordinary pages. Without this the
			// feed tiles' data-wp-on--click="actions.openLightbox" has no
			// store and the lightbox is dead off MVS pages. Uses build/ (compiled IIFE) — matches the
			// enqueue_shared_ui_assets() path; register-only here, so it is a
			// no-op on pages that never enqueue it by handle. The MVS-page
			// branch above intentionally keeps its own src/ enqueue, so this
			// global registration never pre-empts native-page behavior.
			// register_shared_ui_module() owns the canonical dep list (includes
			// the interactivity-router dynamic dep). build/ src and version are
			// read from view.asset.php so the compiled hash is honoured.
			$mvs_shared_ui_asset = file_exists( MVS_PLUGIN_DIR . 'build/blocks/shared-ui/view.asset.php' )
				? require MVS_PLUGIN_DIR . 'build/blocks/shared-ui/view.asset.php'
				: array( 'version' => MVS_VERSION );
			self::register_shared_ui_module(
				false,
				MVS_PLUGIN_URL . 'build/blocks/shared-ui/view.js',
				$mvs_shared_ui_asset['version'] ?? MVS_VERSION
			);

			// Lightbox dialog frame stylesheet — registered so the Pro feed
			// layouts (or any shortcode that forces the frame) can enqueue it
			// by handle. Register-only; harmless on pages that never use it.
			wp_register_style(
				'mvs-shared-ui-frame',
				MVS_PLUGIN_URL . 'assets/css/shared-ui-frame.css',
				array(),
				self::asset_version( 'assets/css/shared-ui-frame.css' )
			);
		}

		// BP-integration stylesheet is always registered (not enqueued) and
		// loaded by ProfileTabIntegration / GroupTabIntegration on their own
		// screens. Depending on `mvs-frontend` means it loads after the
		// shared tokens/components, so BP-scoped rules win the cascade and
		// our sub-tab/dropzone/grid-gap spacing is never defeated by a
		// theme stylesheet that happened to register later.
		wp_register_style(
			'mvs-bp-integration',
			MVS_PLUGIN_URL . 'assets/css/bp-integration.css',
			array( 'mvs-frontend' ),
			self::asset_version( 'assets/css/bp-integration.css' )
		);

		// Lucide is registered globally via the `wp_enqueue_scripts@1` hook
		// set up in Plugin::init(). No per-integration re-registration
		// needed anywhere else in the codebase.

		// Frontend confirmation modal — exposes window.mvsConfirm() as a
		// promise-based replacement for native window.confirm(). Loaded as a
		// dep of any frontend script that needs styled confirmation
		// (bp-actions, dashboard-connectors). Idempotent: if Pro admin's
		// ConfirmDialog has already installed window.mvsConfirm, this is a
		// no-op. See assets/js/frontend/mvs-confirm.js for API contract.
		wp_register_script(
			'mvs-confirm',
			MVS_PLUGIN_URL . 'assets/js/frontend/mvs-confirm.js',
			array(),
			self::asset_version( 'assets/js/frontend/mvs-confirm.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'mvs-confirm',
			'mvsConfirmI18n',
			array(
				'areYouSure' => __( 'Are you sure?', 'wpmediaverse' ),
				'confirm'    => __( 'Confirm', 'wpmediaverse' ),
				'cancel'     => __( 'Cancel', 'wpmediaverse' ),
				'delete'     => __( 'Delete', 'wpmediaverse' ),
			)
		);
		wp_register_style(
			'mvs-confirm',
			MVS_PLUGIN_URL . 'assets/css/mvs-confirm.css',
			array(),
			self::asset_version( 'assets/css/mvs-confirm.css' )
		);

		// Explore search (media/users tab switch + debounced user search).
		// Shared by the Free explore template and the Pro feed layouts, which
		// each enqueue this handle in place of a duplicated inline <script>.
		// Config + translated strings flow through wp_localize_script.
		wp_register_script(
			'mvs-explore-search',
			MVS_PLUGIN_URL . 'assets/js/frontend/explore-search.js',
			array( 'mvs-rest' ),
			self::asset_version( 'assets/js/frontend/explore-search.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'mvs-explore-search',
			'mvsExploreSearch',
			array(
				'restUrl' => esc_url_raw( rest_url( 'mvs/v1/users/search' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'searchUsers' => __( 'Search users...', 'wpmediaverse' ),
					'searchMedia' => __( 'Search media...', 'wpmediaverse' ),
					'noUsers'     => __( 'No users found.', 'wpmediaverse' ),
					/* translators: %s: number of media items. */
					'mediaOne'    => _n( '%s media', '%s media', 1, 'wpmediaverse' ),
					/* translators: %s: number of media items. */
					'media'       => _n( '%s media', '%s media', 2, 'wpmediaverse' ),
				),
			)
		);

		// Profile actions (Follow toggle + Message button). Shared by the
		// profile templates in place of the inline partials/profile-actions-js.
		// The follow button carries its own data-* config; only the toggle
		// labels are localized here.
		wp_register_script(
			'mvs-profile-actions',
			MVS_PLUGIN_URL . 'assets/js/frontend/profile-actions.js',
			array( 'mvs-rest' ),
			self::asset_version( 'assets/js/frontend/profile-actions.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'mvs-profile-actions',
			'mvsProfileActions',
			array(
				'i18n' => array(
					'following'    => __( 'Following', 'wpmediaverse' ),
					'follow'       => __( 'Follow', 'wpmediaverse' ),
					'requested'    => __( 'Requested', 'wpmediaverse' ),
					'block'        => __( 'Block', 'wpmediaverse' ),
					'unblock'      => __( 'Unblock', 'wpmediaverse' ),
					'blockAria'    => __( 'Block this member', 'wpmediaverse' ),
					'unblockAria'  => __( 'Unblock this member', 'wpmediaverse' ),
					'actionFailed' => __( 'That did not go through. Check your connection and try again.', 'wpmediaverse' ),
				),
			)
		);

		// Shared dropzone behaviour for the vanilla (non-Interactivity)
		// uploaders — single owner of panel toggle, click-to-pick, drag
		// feedback, drop and input-change. Consumed by mvs-album-upload and
		// mvs-bp-tab-upload; the Interactivity surfaces (shared-ui modal,
		// dashboard) use data-wp-on--drop directives instead and do not load
		// this. Extracted in 2.3.0 to collapse three parallel implementations
		// into one.
		wp_register_script(
			'mvs-dropzone',
			MVS_PLUGIN_URL . 'assets/js/frontend/dropzone.js',
			array(),
			self::asset_version( 'assets/js/frontend/dropzone.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Album upload (owner-only dropzone). Config is localized HERE, at
		// registration, not from inside templates/album.php — a template-body
		// wp_localize_script() emits its <script> in wp_footer, outside
		// [data-wp-router-region="mvs/main"], so a client-side navigation into
		// the album page swaps in the dropzone markup without ever delivering
		// the config. Only page-specific state (the album id) travels on a
		// data-* attribute inside the region, where the router does carry it.
		wp_register_script(
			'mvs-album-upload',
			MVS_PLUGIN_URL . 'assets/js/frontend/album-upload.js',
			array( 'mvs-rest', 'mvs-dropzone' ),
			self::asset_version( 'assets/js/frontend/album-upload.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'mvs-album-upload',
			'mvsAlbumUpload',
			array(
				'restUrl' => esc_url_raw( rest_url( 'mvs/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					/* translators: %1$d: current file number, %2$d: total number of files. */
					'uploadingN'      => __( 'Uploading %1$d of %2$d...', 'wpmediaverse' ),
					'addingToAlbum'   => __( 'Adding to album...', 'wpmediaverse' ),
					/* translators: %d: number of files added */
					'addedToAlbumOne' => _n( '%d file added to album!', '%d files added to album!', 1, 'wpmediaverse' ),
					/* translators: %d: number of files added */
					'addedToAlbum'    => _n( '%d file added to album!', '%d files added to album!', 2, 'wpmediaverse' ),
					'uploadFailed'    => __( 'Upload failed. Please try again.', 'wpmediaverse' ),
					/* translators: 1: files uploaded, 2: files that failed */
					'someFailed'      => __( '%1$d uploaded, %2$d failed.', 'wpmediaverse' ),
				),
			)
		);

		// Dismissible callouts (logged-out CTA banner, profile prompt). No data
		// or strings — pure localStorage hide-and-remember. Templates that emit
		// a dismissible enqueue this handle in place of an inline snippet.
		// Apply-on-change for `render_panel_toolbar()`. Registered globally beside
		// the other delegated helpers and enqueued on MVS pages below — that one
		// helper renders the toolbar on the drive, the dashboard panels, Explore
		// Media and Explore Documents, so one script covers all four.
		wp_register_script(
			'mvs-panel-toolbar',
			MVS_PLUGIN_URL . 'assets/js/frontend/panel-toolbar.js',
			array(),
			self::asset_version( 'assets/js/frontend/panel-toolbar.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Publishes --mvs-sticky-top (height of the WP admin bar + whatever
		// header the THEME pins at the top) so sticky MVS surfaces park below
		// that chrome instead of under it. Config-free and self-gating: it does
		// nothing on a page with no .mvs-bulk-bar.
		wp_register_script(
			'mvs-sticky-top',
			MVS_PLUGIN_URL . 'assets/js/frontend/sticky-top.js',
			array(),
			self::asset_version( 'assets/js/frontend/sticky-top.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		wp_register_script(
			'mvs-dismissible',
			MVS_PLUGIN_URL . 'assets/js/frontend/dismissible.js',
			array(),
			self::asset_version( 'assets/js/frontend/dismissible.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Messages page scroll-into-view + collection grid filter — small,
		// config-free behavioral scripts the respective templates enqueue.
		wp_register_script(
			'mvs-messages-scroll',
			MVS_PLUGIN_URL . 'assets/js/frontend/messages-scroll.js',
			array(),
			self::asset_version( 'assets/js/frontend/messages-scroll.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_register_script(
			'mvs-collection-filter',
			MVS_PLUGIN_URL . 'assets/js/frontend/collection-filter.js',
			array(),
			self::asset_version( 'assets/js/frontend/collection-filter.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// Album page scripts: audio playlist player + owner-only cover setter.
		// The album template enqueues each and localizes its page-specific data
		// (tracks / album id / rest url / nonce / labels) via wp_localize_script.
		wp_register_script(
			'mvs-album-playlist',
			MVS_PLUGIN_URL . 'assets/js/frontend/album-playlist.js',
			array(),
			self::asset_version( 'assets/js/frontend/album-playlist.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// Static config only. The album id is page-specific and is read from
		// the enclosing [data-album-id] inside the router region — a
		// template-body wp_localize_script() prints outside the region and
		// never survives a client-side navigation.
		wp_register_script(
			'mvs-album-cover',
			MVS_PLUGIN_URL . 'assets/js/frontend/album-cover.js',
			array( 'mvs-rest' ),
			self::asset_version( 'assets/js/frontend/album-cover.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_localize_script(
			'mvs-album-cover',
			'mvsAlbumCover',
			array(
				'restUrl' => esc_url_raw( rest_url( 'mvs/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'saving'     => __( 'Saving…', 'wpmediaverse' ),
					'setAsCover' => __( 'Set as cover', 'wpmediaverse' ),
					'error'      => __( 'Could not set cover', 'wpmediaverse' ),
				),
			)
		);

		self::register_album_order_script();

		// BP-integration script — wires up per-item delete/edit actions on
		// owner-visible grid cards. Declares `mvs-lucide` as a dep so the
		// `<i data-lucide="trash-2">` icons we emit on action buttons are
		// guaranteed to render even if the shared-ui shell didn't enqueue
		// it. Also depends on `mvs-confirm` because the destructive delete
		// flows call window.mvsConfirm() instead of window.confirm().
		// Config is injected inline so no extra request is needed.
		wp_register_script(
			'mvs-bp-actions',
			MVS_PLUGIN_URL . 'assets/js/frontend/bp-actions.js',
			array( 'mvs-rest', 'mvs-lucide', 'mvs-confirm' ),
			self::asset_version( 'assets/js/frontend/bp-actions.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		// BP profile / group Media tab — enqueue confirm + BP-integration CSS
		// early, inside wp_enqueue_scripts, so they land in <head>.
		// The scripts (mvs-bp-actions, mvs-confirm) are enqueued later by
		// BaseBPTabIntegration::enqueue_assets() inside bp_template_content,
		// but CSS has no footer fallback, so it must be in the queue before
		// wp_head() fires. The auto_enqueue_confirm_style() hook at priority
		// 100 fires before the BP screen function adds its late script enqueue,
		// so the auto-pair misses it on BP media tab pages.
		$is_bp_media_tab =
			( function_exists( 'bp_is_user' ) && bp_is_user()
				&& function_exists( 'bp_current_component' ) && 'media' === bp_current_component() )
			|| ( function_exists( 'bp_is_group' ) && bp_is_group()
				&& function_exists( 'bp_current_action' ) && 'media' === bp_current_action() );

		if ( $is_bp_media_tab ) {
			wp_enqueue_style( 'mvs-confirm' );
		}
	}

	/**
	 * Redirect to the Overview page once after plugin activation.
	 *
	 * The transient is set in Activator::activate() and has a 30-second TTL
	 * so it self-expires if somehow the redirect never fires.
	 */
	public static function maybe_redirect_after_activation(): void {
		if ( ! get_transient( 'mvs_activation_redirect' ) ) {
			return;
		}

		// Only redirect for human admin requests — not AJAX, CLI, or bulk activate.
		if ( wp_doing_ajax() || defined( 'WP_CLI' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['activate-multi'] ) ) {
			return;
		}

		delete_transient( 'mvs_activation_redirect' );

		// Redirect to setup wizard if first time, otherwise overview.
		if ( ! get_option( 'mvs_setup_complete' ) && current_user_can( 'manage_mvs_settings' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . SetupWizard::PAGE_SLUG ) );
		} else {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::ADMIN_SLUG ) );
		}
		exit;
	}

	/**
	 * Reorder the WPMediaVerse submenu for a logical admin experience.
	 *
	 * Groups (Wbcom Rule 2): Overview → Content → Moderation → Insights →
	 * Settings last. Pro extends this list via its own reorder when active;
	 * Free must still order every slug it shows in the sidebar so items like
	 * Documents / Tags do not land in a random middle bucket.
	 */
	public static function reorder_submenu(): void {
		global $submenu;

		$parent = self::ADMIN_SLUG;
		if ( empty( $submenu[ $parent ] ) ) {
			return;
		}

		// Explicit order. Unknown slugs append at the end (hidden Setup, etc.).
		$order = array(
			// Dashboard.
			self::ADMIN_SLUG,
			// Content.
			'mvs-media',
			'mvs-documents',
			'edit.php?post_type=mvs_album',
			'edit.php?post_type=mvs_collection',
			'mvs-tags',
			'edit-tags.php?taxonomy=mvs_category&post_type=mvs_album',
			// Moderation / trust & safety (reports are a Moderation tab).
			'mvs-moderation',
			// Insights.
			'mvs-stats',
			// Config — always last. Logs live under Tools, and Integrations
			// is reached from the Overview card, so neither is listed here.
			'mvs-settings',
		);

		$by_slug  = array();
		$leftover = array();
		foreach ( $submenu[ $parent ] as $item ) {
			$slug = $item[2] ?? '';
			if ( in_array( $slug, $order, true ) ) {
				$by_slug[ $slug ] = $item;
			} else {
				$leftover[] = $item;
			}
		}

		$sorted = array();
		foreach ( $order as $slug ) {
			if ( isset( $by_slug[ $slug ] ) ) {
				$sorted[] = $by_slug[ $slug ];
			}
		}

		$submenu[ $parent ] = array_merge( $sorted, $leftover ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Clean up dead BuddyPress component links when BuddyPress is not active.
	 *
	 * Only runs when BuddyPress is inactive (see the registration guard). Its job
	 * is to drop menu items that point at BP component archives (/members/,
	 * /groups/, /activity/) which would 404 once BuddyPress is gone, and to
	 * rewrite "My Profile" (/members/me/) to the media dashboard.
	 *
	 * Per Coding Rule #17 the plugin must never delete a site owner's authored,
	 * working navigation. So this never removes an item that resolves to a real
	 * published page, and it bails entirely when another community plugin (e.g.
	 * BuddyNext) owns these routes as live pages. Both the cleanup itself and the
	 * pattern list are filterable so any behavior can be restored (Production
	 * Rule #3).
	 *
	 * @since 1.0.0
	 * @since 1.7.1 No longer removes items that resolve to a real page or when a
	 *              sibling community plugin is active; added escape-hatch filters.
	 *
	 * @param array $items Sorted menu items.
	 * @return array Filtered menu items.
	 */
	public static function filter_nav_menu_objects( array $items ): array {
		// Defensive: even when explicitly opted in, never touch the menu while a
		// sibling community plugin (e.g. BuddyNext) owns /activity/ + /members/
		// as live pages — removing those would delete working navigation.
		/** This filter is documented in includes/Core/Plugin.php */
		if ( apply_filters( 'mvs_buddynext_active', false ) ) {
			return $items;
		}

		/**
		 * URL fragments treated as dead BuddyPress component links when BP is off.
		 *
		 * @since 1.8.0
		 * @param string[] $patterns Default members/groups/activity archives.
		 */
		$bp_patterns = (array) apply_filters(
			'mvs_dead_bp_link_patterns',
			array( '/members/', '/groups/', '/activity/' )
		);

		$dashboard_url = '';
		$dashboard_id  = (int) get_option( 'mvs_page_dashboard' );
		if ( $dashboard_id ) {
			$dashboard_url = get_permalink( $dashboard_id );
		}

		$filtered = array();
		foreach ( $items as $item ) {
			$url = isset( $item->url ) ? (string) $item->url : '';

			$is_bp_link = false;
			foreach ( $bp_patterns as $pattern ) {
				if ( '' !== $pattern && false !== strpos( $url, $pattern ) ) {
					$is_bp_link = true;
					break;
				}
			}

			// Keep non-BP links and any BP-pattern link that resolves to a real
			// published page (a live page is the owner's content, never dead).
			if ( ! $is_bp_link || 0 !== url_to_postid( $url ) ) {
				$filtered[] = $item;
				continue;
			}

			// "My Profile" (/members/me/) — rewrite to the dashboard if set.
			if ( false !== strpos( $url, '/members/me' ) && '' !== $dashboard_url ) {
				$item->url   = $dashboard_url;
				$item->title = __( 'My Media', 'wpmediaverse' );
				$filtered[]  = $item;
				continue;
			}

			// Genuinely dead BP component link — drop it.
		}

		return $filtered;
	}

	/**
	 * Resolve the Documents-screen meta capability.
	 *
	 * WordPress's `add_submenu_page()` takes ONE capability, and the answer here
	 * is genuinely "either of two": an administrator, or a role the owner
	 * delegated document administration to. Expressing that as a meta cap is the
	 * WordPress-shaped way — the alternative, hardcoding `manage_mvs_documents`
	 * on the menu, would take the screen away from any administrator on a site
	 * where the grant had not run.
	 *
	 * Free defines this even though Pro owns the primitive. `user_can()` on a
	 * capability nobody has granted is simply false, so on a Free-only site the
	 * mapping resolves to `manage_options` and nothing changes.
	 *
	 * @since 2.4.0
	 *
	 * @param string[] $caps    Primitive capabilities required.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @return string[]
	 */
	public static function map_document_screen_cap( $caps, $cap, $user_id ): array {
		$primitive = self::SCREEN_CAPS[ $cap ] ?? '';

		if ( '' === $primitive ) {
			return (array) $caps;
		}

		return user_can( (int) $user_id, $primitive )
			? array( $primitive )
			: array( 'manage_options' );
	}

	/**
	 * Meta capability => the plugin primitive that satisfies it.
	 *
	 * The $capability passed to add_submenu_page() governs BOTH menu visibility
	 * and user_can_access_admin_page(), so registering a screen with
	 * 'manage_options' locks out a delegated role before the render callback's
	 * own "manage_options || <primitive>" check ever runs - which is why those
	 * checks sat dead in seven callbacks. Registering the META cap instead lets
	 * this filter answer "administrator, OR a role the owner delegated this to".
	 *
	 * A map, not a per-screen method: adding a screen must not require
	 * remembering to add a matching filter somewhere else (Coding Rule 22).
	 *
	 * @since 2.4.2
	 * @var array<string,string>
	 */
	public const SCREEN_CAPS = array(
		'mvs_manage_documents_screen' => 'manage_mvs_documents',
		'mvs_settings_screen'         => 'manage_mvs_settings',
		'mvs_moderation_screen'       => 'moderate_mvs_media',
	);

	/**
	 * Whether anything on this site can actually show a document.
	 *
	 * Documents are a PRO feature. Free still has to KNOW what a document is —
	 * `MediaTypes::DOCUMENT_LIBRARY` is what keeps them out of every media grid,
	 * and `DocumentTypes` sits on Free's upload path — but Free must not put up
	 * surfaces for a feature it cannot deliver. A Free-only site was getting an
	 * `/explore-document/` page and a wp-admin Documents screen that could only
	 * ever be empty.
	 *
	 * A filter rather than a class_exists check: Free asks whether the capability
	 * is present and something else answers, which is the same seam the drive
	 * already uses and keeps the dependency pointing one way.
	 *
	 * @since 2.4.0
	 *
	 * @return bool
	 */
	public static function documents_enabled(): bool {
		/**
		 * Filter whether document surfaces are available.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $enabled Default false — Free alone cannot show a document.
		 */
		return (bool) apply_filters( 'mvs_documents_enabled', false );
	}

	/**
	 * Every privacy level a document may hold, tightest first.
	 *
	 * FREE CANNOT ASK PRO FOR THIS, which is the whole difficulty: Pro owns the
	 * document feature and declares the canonical list in
	 * `Documents\DocumentSettings::PRIVACY_VALUES`, but Pro may not be
	 * installed, and Free needs the list anyway — to bound the label filter and
	 * to allowlist the admin editor's save. So it is restated here and the two
	 * are asserted identical by Pro's `DocumentSettingsTest`, which is the side
	 * that can see both.
	 *
	 * `space` means "everyone who can read the drive this document sits on".
	 * Free never resolves it — that is Pro's ladder — but Free must not drop it
	 * on the way past.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const DOCUMENT_PRIVACY_VALUES = array( 'private', 'space', 'members', 'public' );

	/**
	 * The labels for the document privacy levels.
	 *
	 * One source, because the admin editor and the member's drive were writing
	 * their own copies of the same three options and had already drifted: the
	 * admin screen hardcoded its own wording while every other surface read
	 * `DocumentSettings::privacy_labels()`. Free cannot
	 * call that directly — Pro may not be installed — so it asks and Pro answers,
	 * the same seam `documents_enabled()` uses.
	 *
	 * `$context` exists because the same VALUE is not the same SENTENCE depending
	 * on who is reading it. A member setting their own document says "Only me". An
	 * administrator editing somebody else's document is not "me", and offering
	 * that wording on a screen whose next line already says "People the owner
	 * shared it with…" would have the screen contradict itself in two adjacent
	 * sentences. Values are identical in every context; only the wording moves.
	 *
	 * @since 2.4.0
	 *
	 * @param string $context 'self' (the owner is reading), 'owner' (somebody
	 *                        else is editing this member's document) or 'shared'
	 *                        (someone it was shared with is reading; since 2.8.3).
	 * @return array<string, string> Privacy value => label.
	 */
	public static function document_privacy_labels( string $context = 'self' ): array {
		$labels = array(
			'private' => array(
				'owner'  => __( 'Only the owner', 'wpmediaverse' ),
				'shared' => __( 'Shared with you', 'wpmediaverse' ),
			)[ $context ] ?? __( 'Only me', 'wpmediaverse' ),
			'space'   => __( 'Everyone on this drive', 'wpmediaverse' ),
			'members' => __( 'All site members', 'wpmediaverse' ),
			'public'  => __( 'Anyone', 'wpmediaverse' ),
		);

		/**
		 * Filter the document privacy labels.
		 *
		 * Pro answers this with its canonical vocabulary so the drive, the
		 * settings default and the admin editor cannot offer three different
		 * names for one setting.
		 *
		 * @since 2.4.0
		 *
		 * @param array<string, string> $labels  Privacy value => label.
		 * @param string                $context 'self', 'owner' or 'shared' (since 2.8.3).
		 */
		$labels = (array) apply_filters( 'mvs_document_privacy_labels', $labels, $context );

		// The VALUES are a contract — a HOST may reword a label, never invent a
		// level or drop one. `unlisted` reaching a dropdown is the exact thing
		// the runbook's must-never table forbids.
		//
		// This intersect is a gate on the FILTER, not a second opinion about the
		// vocabulary: when the plugin's own list grows, this must grow with it in
		// the same commit, or Pro offers a level the admin editor silently drops
		// — and a select rendered without the value it currently holds shows the
		// first option instead and writes it on the next save. That is a
		// privacy change nobody asked for, made by someone fixing a typo in a
		// title. `space` came within one edit of shipping exactly that way.
		return array_intersect_key( $labels, array_flip( self::DOCUMENT_PRIVACY_VALUES ) );
	}

	/**
	 * Whether a PARTICULAR member may use the document library.
	 *
	 * `documents_enabled()` answers "does this site have documents at all".
	 * This answers "are they for this person", and every member-facing document
	 * surface asks it: the drive, folder creation, upload, sharing, the
	 * dashboard section, the REST routes behind them.
	 *
	 * THE ANONYMOUS CASE IS DELIBERATE. With no user there is no role, so there
	 * is no role question to answer, and this falls back to the site-wide
	 * switch. Gating logged-out visitors on a capability would break every
	 * anonymous share link and empty the public Explore Documents listing —
	 * whether an already-public document can be read is a PRIVACY decision, made
	 * by `PermissionService::can_view()`, and this must not second-guess it. The
	 * consequence, stated plainly so nobody reads it as a bug: a member whose
	 * role has been switched off still sees public documents after logging out,
	 * exactly as any other visitor does.
	 *
	 * THE FILTER IS THE MEMBERSHIP SEAM. A role is the wrong shape for
	 * "documents are part of the paid tier" — membership levels are per user and
	 * change without the role changing. BuddyNext hooks `mvs_user_can_use_documents`
	 * and answers per user; the role remains the default when nothing else
	 * cares. That is why the filter runs LAST and can widen as well as narrow.
	 *
	 * @since 2.4.0
	 *
	 * @param int $user_id Optional. Defaults to the current user.
	 * @return bool
	 */
	public static function user_can_use_documents( int $user_id = 0 ): bool {
		if ( ! self::documents_enabled() ) {
			return false;
		}

		$user_id = $user_id > 0 ? $user_id : get_current_user_id();

		// No user, no role question — privacy decides from here.
		$can = $user_id > 0
			? user_can( $user_id, \WPMediaVerse\Capabilities\MediaCapabilities::USE_DOCUMENTS_CAP )
			: true;

		/**
		 * Filter whether a given user may use the document library.
		 *
		 * The seam for membership-driven access: answer per user to put
		 * documents behind a paid tier without touching WordPress roles.
		 * Returning true widens as readily as returning false narrows, so a
		 * membership plugin can grant documents to a role that does not have
		 * the capability.
		 *
		 * Only reached when documents are switched on site-wide — the master
		 * toggle is not overridable here by design.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $can     Whether the user's role allows document use.
		 * @param int  $user_id User being asked about; 0 for a logged-out visitor.
		 */
		return (bool) apply_filters( 'mvs_user_can_use_documents', $can, $user_id );
	}

	/**
	 * Register the dashboard's Documents tab.
	 *
	 * Only when the documents page actually exists. A tab pointing nowhere is
	 * worse than no tab: it teaches a member that part of the product is broken.
	 *
	 * @since 2.4.0
	 *
	 * @param array $tabs Registered tabs.
	 * @return array
	 */
	public static function register_documents_tab( array $tabs ): array {
		$helpers = self::container()->get( 'template_helpers' );

		// method_exists rather than a null check: the container always returns a
		// helper, and what actually varies is whether this build has the
		// document resolver at all.
		if ( ! method_exists( $helpers, 'resolve_documents_url' ) ) {
			return $tabs;
		}

		$url = $helpers->resolve_documents_url();

		if ( '' === $url ) {
			return $tabs;
		}

		$tabs[] = array(
			'slug'  => 'documents',
			'label' => __( 'Documents', 'wpmediaverse' ),
			'url'   => $url,
		);

		return $tabs;
	}

	/**
	 * Whether WPMediaVerse Pro is loaded. One answer for every caller.
	 *
	 * @since 2.6.2
	 */
	public static function is_pro_active(): bool {
		return defined( 'MVS_PRO_VERSION' );
	}

	/**
	 * Get the service container, building it if nothing has yet.
	 *
	 * ACTIVATION IS THE CASE THIS EXISTS FOR. `register_activation_hook` fires
	 * synchronously, in the same request as the click, and BEFORE this plugin's
	 * `plugins_loaded` callback — an inactive plugin never registered one, so
	 * `init()` has not run and the container was still null. The signature
	 * promises a `ServiceContainer`, so returning it threw a TypeError and
	 * WordPress reported the whole thing as "Plugin could not be activated
	 * because it triggered a fatal error", naming no line. On a fresh install
	 * without Pro that happened every time: activation was fully blocked, not
	 * just documents.
	 *
	 * Eight call sites across `Activator`, `Migrator` and `TemplateLoader` are on
	 * that path, so guarding the one that happened to be first would only have
	 * moved the fatal a few lines down.
	 *
	 * Building here is free and cannot run ahead of WordPress: `register_services()`
	 * only stores closures, and nothing inside one runs until `get()` asks for it.
	 * `init()` calls this too, so there is still exactly one container per request.
	 *
	 * @since 2.4.0 Builds on demand instead of returning null.
	 *
	 * @return ServiceContainer
	 */
	public static function container(): ServiceContainer {
		if ( ! self::$container instanceof ServiceContainer ) {
			self::$container = new ServiceContainer();
			self::register_services();
		}

		return self::$container;
	}

	// -------------------------------------------------------------------------
	// Plugin-level theme.json
	// -------------------------------------------------------------------------

	/**
	 * Register plugin-level theme.json design tokens.
	 *
	 * Uses wp_theme_json_data_default (WP 6.1+) so the active theme's
	 * theme.json always overrides these tokens. Pro can extend via
	 * the mvs_theme_json filter.
	 *
	 * @param \WP_Theme_JSON_Data $theme_json Default theme JSON data.
	 * @return \WP_Theme_JSON_Data
	 */
	public static function register_theme_json( $theme_json ) {
		$plugin_json_path = MVS_PLUGIN_DIR . 'theme.json';
		if ( ! file_exists( $plugin_json_path ) ) {
			return $theme_json;
		}

		$plugin_data = wp_json_file_decode( $plugin_json_path, array( 'associative' => true ) );
		if ( ! $plugin_data ) {
			return $theme_json;
		}

		/**
		 * Filter plugin theme.json data before merging.
		 *
		 * Pro can extend with premium design tokens (extra colors, spacing, etc).
		 *
		 * @since 1.0.0
		 *
		 * @param array $plugin_data Decoded theme.json array.
		 */
		$plugin_data = apply_filters( 'mvs_theme_json', $plugin_data );

		// update_with() REPLACES a preset list, it does not append to it. Handing it
		// only the mvs-* entries swapped WordPress's own default colours, font sizes
		// and spacing for ours, so black, vivid red and the rest vanished from every
		// site's global styles and any Cover overlay or button using one lost its
		// colour. Read what is already there and add ours after it.
		$current = $theme_json->get_data();
		foreach ( array(
			array( 'color', 'palette' ),
			array( 'typography', 'fontSizes' ),
			array( 'spacing', 'spacingSizes' ),
		) as $path ) {
			list( $group, $key ) = $path;
			if ( empty( $plugin_data['settings'][ $group ][ $key ] ) || ! is_array( $plugin_data['settings'][ $group ][ $key ] ) ) {
				continue;
			}

			// Core hands presets over keyed by origin ( palette.default = [ ... ] ); a plain
			// list is accepted too. Read whichever it is, and write back the same shape.
			$present   = isset( $current['settings'][ $group ][ $key ] ) && is_array( $current['settings'][ $group ][ $key ] )
				? $current['settings'][ $group ][ $key ]
				: array();
			$by_origin = isset( $present['default'] ) && is_array( $present['default'] );
			$existing  = $by_origin ? $present['default'] : $present;
			$taken     = array_column( $existing, 'slug' );
			$added     = array_filter(
				$plugin_data['settings'][ $group ][ $key ],
				static fn( $entry ) => is_array( $entry ) && ! in_array( $entry['slug'] ?? '', $taken, true )
			);
			$merged    = array_values( array_merge( $existing, $added ) );

			$plugin_data['settings'][ $group ][ $key ] = $by_origin ? array( 'default' => $merged ) : $merged;
		}

		// A plugin does not set the site's content width: themes and core own it. Left
		// in, it narrowed every constrained block to 720px on a theme with no
		// theme.json of its own.
		unset( $plugin_data['settings']['layout'] );

		$theme_json->update_with( $plugin_data );

		return $theme_json;
	}

	// -------------------------------------------------------------------------
	// Messaging
	// -------------------------------------------------------------------------

	/**
	 * Resolve an effective privacy/access level from a site-wide ceiling and
	 * a per-user override.
	 *
	 * Shared by the online-status filter and MessagingService::can_message()
	 * (and any future per-user "who can X me" setting) so the precedence rule
	 * lives in exactly one place: the per-user value may only NARROW the
	 * site-wide setting (make it more restrictive), never WIDEN it. Without
	 * this ceiling, an admin's site-wide "nobody" can be silently bypassed by
	 * a member's own (possibly stale) per-user meta value.
	 *
	 * @param string   $global_value Site-wide option value (already resolved
	 *                                via get_option() with its own default).
	 * @param mixed    $user_value   Per-user meta value. Empty string or
	 *                                `false` means "unset — inherit the global
	 *                                value" (the normal get_user_meta() empty
	 *                                return).
	 * @param string[] $rank         Valid values for this setting, ordered MOST
	 *                                permissive first, LEAST permissive
	 *                                (most restrictive) last, e.g.
	 *                                array( 'everyone', 'followers', 'nobody' ).
	 * @return string Effective value. Never more permissive than $global_value.
	 */
	public static function resolve_privacy_ceiling( string $global_value, $user_value, array $rank ): string {
		// Fail closed: an unrecognized global value is treated as the most
		// restrictive rank entry rather than silently falling open.
		if ( ! in_array( $global_value, $rank, true ) ) {
			$global_value = end( $rank );
		}

		if ( '' === $user_value || false === $user_value || ! is_string( $user_value ) || ! in_array( $user_value, $rank, true ) ) {
			return $global_value;
		}

		$global_index = array_search( $global_value, $rank, true );
		$user_index   = array_search( $user_value, $rank, true );

		// Higher index = more restrictive. Effective = whichever of the two is
		// MORE restrictive — the ceiling can be lowered by the user, never raised.
		return $user_index > $global_index ? $user_value : $global_value;
	}

	/**
	 * Initialize the DM/messaging engine.
	 */
	private static function init_messaging(): void {
		// Turning Messages on or off adds or removes the /messages/ rewrite rule.
		foreach ( array( 'add_option_', 'update_option_' ) as $prefix ) {
			add_action(
				$prefix . \WPMediaVerse\Admin\Settings\MessagingSettingsRegistrar::ENABLED_OPTION,
				static function () {
					set_transient( 'mvs_flush_rewrite', true );
				}
			);
		}

		$messaging_service = new \WPMediaVerse\Messaging\MessagingService();
		$listener          = new \WPMediaVerse\Messaging\NotificationListener( $messaging_service );

		// Before the switch: old chat files are public whether Messages is on or off.
		\WPMediaVerse\Messaging\ChatFiles::register();

		if ( ! self::messaging_enabled() ) {
			// Off: the engine never boots, so nothing listens (no routes, panel,
			// page or `messaging` service - BuddyNext reads that as "no messaging").
			// Members' stored messages stay exportable and erasable.
			$listener->init_privacy();
			add_action( 'admin_bar_menu', array( self::class, 'messages_off_admin_note' ), 100 );
			// The rule stays registered while off, so a flush now cannot lose it for later; the page is a 404.
			add_action( 'init', array( self::class, 'register_messages_rule' ) );
			add_action(
				'wp',
				static function () {
					if ( get_query_var( 'mvs_messages_page' ) ) {
						$GLOBALS['wp_query']->set_404();
						status_header( 404 );
					}
				}
			);
			return;
		}

		/**
		 * Filters the messaging transport object.
		 *
		 * Return another TransportInterface (for example a WebSocket transport) to replace REST polling.
		 *
		 * @since 1.0.0
		 *
		 * @param \WPMediaVerse\Messaging\TransportInterface $transport Default RestPollingTransport.
		 */
		$transport  = apply_filters(
			'mvs_messaging_transport',
			new \WPMediaVerse\Messaging\RestPollingTransport()
		);
		$controller = new \WPMediaVerse\Messaging\MessagingController( $messaging_service, $transport );

		add_action( 'rest_api_init', array( $controller, 'register_routes' ) );

		$listener->init();

		// Register the service in the container for other components.
		self::$container->register(
			'messaging',
			function () use ( $messaging_service ) {
				return $messaging_service;
			}
		);

		// Online status visibility — the target user's per-user setting wins,
		// falling back to the site-wide option. Applied with ($show, $viewer_id,
		// $target_id) by MessagingService.
		add_filter(
			'mvs_show_online_status',
			function ( $show, $viewer_id = 0, $target_id = 0 ) {
				$global_setting = get_option( 'mvs_show_online_status', 'everyone' );
				$user_setting   = $target_id ? get_user_meta( $target_id, '_mvs_show_online', true ) : '';

				// Site-wide setting is a CEILING: the target's own per-user choice
				// may only narrow it (e.g. "everyone" -> "nobody"), never widen it
				// (e.g. global "nobody" -> per-user "everyone"). Fixes the
				// online-status-leak where a looser per-user meta value bypassed
				// an admin's site-wide "nobody".
				$setting = self::resolve_privacy_ceiling(
					$global_setting,
					$user_setting,
					array( 'everyone', 'followers', 'nobody' )
				);

				if ( 'nobody' === $setting ) {
					return false;
				}
				if ( 'followers' === $setting ) {
					// Show only to people who follow the target. This branch was
					// missing, so "Followers only" fell through to `return $show`
					// and behaved exactly like "Everyone" — the privacy choice
					// did nothing (online status leaked to non-followers).
					if ( ! $viewer_id || ! $target_id ) {
						return false;
					}
					$mvs_follows = self::$container->get( 'follows' );
					return $show && $mvs_follows && $mvs_follows->is_following( (int) $viewer_id, (int) $target_id );
				}
				return $show;
			},
			5,
			3
		);

		// Frontend assets + chat panel (only for logged-in users).
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_messaging_assets' ) );
		add_action( 'wp_head', array( self::class, 'print_messaging_config' ), 1 );
		add_action( 'wp_footer', array( self::class, 'render_chat_panel' ) );
		add_action( 'init', array( self::class, 'register_messages_page' ) );
	}

	/**
	 * Whether this request loads the messaging bundle (CSS, JS module, inline config).
	 *
	 * One decision for the bundle, its config, the panel markup and the BuddyNext
	 * asset sweep, so they never disagree. The floating chat is the same with or
	 * without BuddyNext: it follows the Chat Panel Visibility setting and the
	 * `mvs_should_render_chat_panel` filter, which BuddyNext answers false on its
	 * own /messages/ page. MediaVerse's full /messages/ page also runs on this
	 * bundle, standalone only: with BuddyNext, /messages/ is BuddyNext's inbox.
	 * The mvs_pages / bp_pages scoping is applied where the markup prints.
	 *
	 * @return bool
	 */
	private static function chat_panel_wanted(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		if ( (int) get_query_var( 'mvs_messages_page' ) ) {
			/**
			 * Whether BuddyNext is the active community layer.
			 *
			 * BuddyNext's MediaVerse bridge returns true. MediaVerse then hands it the screens it owns
			 * (the /messages/ inbox, community notifications, front-end UI outside MediaVerse pages).
			 *
			 * @since 1.0.0
			 *
			 * @param bool $active Default false.
			 */
			return ! apply_filters( 'mvs_buddynext_active', false );
		}

		$visibility = (string) get_option( 'mvs_chat_panel_visibility', 'everywhere' );
		if ( 'disabled' === $visibility ) {
			return false;
		}

		/**
		 * Filter whether the floating chat panel shows on this request.
		 *
		 * Read when the assets load and again when the markup prints, so return the
		 * same answer at both. Use it for what the visibility setting can't express:
		 * hide on WooCommerce checkout, on given post IDs, by role, or on another
		 * plugin's own inbox page (BuddyNext returns false on its /messages/).
		 *
		 * @since 1.2.0
		 * @since 2.8.0 Also decides whether the chat's assets load.
		 *
		 * @param bool   $should_render Default true.
		 * @param string $visibility    The Chat Panel Visibility setting: `everywhere`,
		 *                              `mvs_pages` or `bp_pages`.
		 */
		return (bool) apply_filters( 'mvs_should_render_chat_panel', true, $visibility );
	}

	/**
	 * Enqueue messaging CSS + JS for logged-in users.
	 */
	public static function enqueue_messaging_assets(): void {
		if ( ! self::chat_panel_wanted() ) {
			return;
		}

		// Shared REST client. messaging.js dereferences window.mvsRest with no
		// guard, so this is a hard dependency of the module — but the only other
		// frontend enqueue of it sits inside the MVS-page branch of
		// enqueue_frontend_assets(). The chat FAB renders on every page (see
		// render_chat_panel()), so on a non-MVS page (Home, a blog post) the
		// panel would mount without a REST client and report "No conversations"
		// instead of failing loudly. Each module that needs mvsRest enqueues it
		// itself.
		wp_enqueue_script( 'mvs-rest' );

		wp_enqueue_style(
			'mvs-messaging',
			MVS_PLUGIN_URL . 'assets/css/messaging.css',
			array(),
			self::asset_version( 'assets/css/messaging.css' )
		);

		wp_register_script_module(
			'mvs-messaging',
			MVS_PLUGIN_URL . 'assets/js/messaging.js',
			array(
				array(
					'id'     => '@wordpress/interactivity',
					'import' => 'static',
				),
			),
			self::asset_version( 'assets/js/messaging.js' )
		);
		// NOTE: messaging.js reads its translated strings from
		// mvsMessagingConfig.i18n (seeded in print_messaging_config()), not from
		// an @wordpress/i18n import — it imports only @wordpress/interactivity —
		// so wp_set_script_module_translations() had nothing to feed and was
		// removed. Same PHP-injected-i18n approach as the Interactivity stores.
		wp_enqueue_script_module( 'mvs-messaging' );
	}

	/**
	 * Print messaging config as inline script in wp_head.
	 */
	public static function print_messaging_config(): void {
		if ( ! self::chat_panel_wanted() ) {
			return;
		}

		$user   = wp_get_current_user();
		$config = array(
			'restBase'           => esc_url_raw( rest_url( 'mvs/v1' ) ),
			'timeZone'           => \WPMediaVerse\Core\TemplateHelpers::display_timezone(),
			// Fluent emoji folder: known reaction characters render as the same
			// SVGs as media reactions (messaging.js EMOJI_FILES).
			'emojiBase'          => \WPMediaVerse\Core\TemplateHelpers::emoji_base_url(),
			// The reaction names the picker uses, for the chips' screen-reader labels.
			'reactionNames'      => \WPMediaVerse\Core\TemplateHelpers::reaction_labels(),
			// Group DM management (create/rename/add/remove/leave) lives in Pro's
			// GroupController. Free renders group threads on its own (title,
			// roster, sender names via /mvs/v1/me/conversations), but only Pro
			// exposes the management routes — so this key is empty on a Free-only
			// site and messaging.js hides "New group" + roster controls
			// accordingly. Same empty-string-when-Pro-absent pattern as
			// templates/media-single.php's analyticsUrl.
			'groupsRestBase'     => self::is_pro_active() ? esc_url_raw( rest_url( 'mvs-pro/v1/groups' ) ) : '',
			// Whether THIS member may start a group: "New group" is hidden, never shown then refused.
			'canCreateGroup'     => \WPMediaVerse\Messaging\MessagingController::can_create_group( get_current_user_id() ),
			// Checked before upload, so an over-limit video is refused at once
			// instead of after the member waits for the whole file to send.
			'attachmentMaxBytes' => \WPMediaVerse\Messaging\MessagingController::max_attachment_size(),
			'removeForMe'        => \WPMediaVerse\Messaging\MessagingService::can_remove_for_me( get_current_user_id() ),
			'attachmentAccept'   => \WPMediaVerse\Services\UploadService::accept_attribute( \WPMediaVerse\Messaging\MessagingController::allowed_attachment_types() ),
			'attachmentTooLarge' => \WPMediaVerse\Messaging\MessagingController::attachment_too_large_message(),
			'nonce'              => wp_create_nonce( 'wp_rest' ),
			'currentUser'        => array(
				'id'           => $user->ID,
				'display_name' => $user->display_name,
				'avatar_url'   => get_avatar_url( $user->ID, array( 'size' => 64 ) ),
			),
			/** This filter is documented in includes/Core/Plugin.php */
			'transport'          => apply_filters(
				'mvs_messaging_transport',
				new \WPMediaVerse\Messaging\RestPollingTransport()
			)->get_client_config(),
			// PHP-translated strings for messaging.js, keyed by their English
			// source (gettext-style). The module can't import @wordpress/i18n and
			// the frontend global wp.i18n carries no 'wpmediaverse' catalog, so
			// the store reads these instead.
			'i18n'               => array(
				'Request failed'                       => __( 'Request failed', 'wpmediaverse' ),
				'File too large.'                      => __( 'File too large.', 'wpmediaverse' ),
				'Could not open conversation.'         => __( 'Could not open conversation.', 'wpmediaverse' ),
				'Could not share media.'               => __( 'Could not share media.', 'wpmediaverse' ),
				'Upload failed'                        => __( 'Upload failed', 'wpmediaverse' ),
				/* translators: %s: file name */
				'Uploading %s…'                        => __( 'Uploading %s…', 'wpmediaverse' ),
				'This type of file cannot be sent in a message.' => __( 'This type of file cannot be sent in a message.', 'wpmediaverse' ),
				'Microphone access denied'             => __( 'Microphone access denied', 'wpmediaverse' ),
				'You reacted. Tap to remove.'          => __( 'You reacted. Tap to remove.', 'wpmediaverse' ),
				'Reacted'                              => __( 'Reacted', 'wpmediaverse' ),
				/* translators: 1: reaction name, e.g. Haha, 2: how many reacted. */
				'%1$s, %2$s'                           => __( '%1$s, %2$s', 'wpmediaverse' ),
				/* translators: 1: reaction name, e.g. Haha, 2: how many reacted. */
				'%1$s, %2$s, your reaction'            => __( '%1$s, %2$s, your reaction', 'wpmediaverse' ),
				'Reaction'                             => __( 'Reaction', 'wpmediaverse' ),
				// Sidebar preview placeholders for attachment-only messages —
				// mirror MessagingService::build_message_preview().
				'Voice message'                        => __( 'Voice message', 'wpmediaverse' ),
				'Photo'                                => __( 'Photo', 'wpmediaverse' ),
				'Video'                                => __( 'Video', 'wpmediaverse' ),
				'Audio'                                => __( 'Audio', 'wpmediaverse' ),
				'File'                                 => __( 'File', 'wpmediaverse' ),
				'Shared a media'                       => __( 'Shared a media', 'wpmediaverse' ),
				'Attachment'                           => __( 'Attachment', 'wpmediaverse' ),
				// Day separators in the message thread (2.3.0).
				'Today'                                => __( 'Today', 'wpmediaverse' ),
				'Yesterday'                            => __( 'Yesterday', 'wpmediaverse' ),
				// Mute control + voice-recording capability notice (2.3.0).
				'Mute notifications'                   => __( 'Mute notifications', 'wpmediaverse' ),
				'Unmute notifications'                 => __( 'Unmute notifications', 'wpmediaverse' ),
				'Voice messages need a secure (https) connection.' => __( 'Voice messages need a secure (https) connection.', 'wpmediaverse' ),
				// Chat header presence (2.5.1). Whole phrases, not glued
				// fragments: "Active " + date + " ago" produced "Active
				// 12/09/2026 ago" and could not be translated.
				'Online'                               => __( 'Online', 'wpmediaverse' ),
				/* translators: %s: a relative time in the page language, such as "5 minutes ago". */
				'Active %s'                            => __( 'Active %s', 'wpmediaverse' ),
				/* translators: %s: a date, formatted for the viewer's locale. */
				'Active on %s'                         => __( 'Active on %s', 'wpmediaverse' ),
				// Group DMs (2.6.0).
				'New Message'                          => __( 'New Message', 'wpmediaverse' ),
				'New Group'                            => __( 'New Group', 'wpmediaverse' ),
				'New group'                            => __( 'New group', 'wpmediaverse' ),
				'Group name (optional)'                => __( 'Group name (optional)', 'wpmediaverse' ),
				'Create'                               => __( 'Create', 'wpmediaverse' ),
				'Cancel'                               => __( 'Cancel', 'wpmediaverse' ),
				'Group info'                           => __( 'Group info', 'wpmediaverse' ),
				'Rename'                               => __( 'Rename', 'wpmediaverse' ),
				'Save'                                 => __( 'Save', 'wpmediaverse' ),
				'Members'                              => __( 'Members', 'wpmediaverse' ),
				'Admin'                                => __( 'Admin', 'wpmediaverse' ),
				'Add people'                           => __( 'Add people', 'wpmediaverse' ),
				'Search users…'                        => __( 'Search users…', 'wpmediaverse' ),
				'Remove member'                        => __( 'Remove member', 'wpmediaverse' ),
				'Remove this member from the group?'   => __( 'Remove this member from the group?', 'wpmediaverse' ),
				'Leave group'                          => __( 'Leave group', 'wpmediaverse' ),
				'Leave this group? You will no longer receive its messages.' => __( 'Leave this group? You will no longer receive its messages.', 'wpmediaverse' ),
				'Leave'                                => __( 'Leave', 'wpmediaverse' ),
				'Delete this message for everyone? This cannot be undone.' => __( 'Delete this message for everyone? This cannot be undone.', 'wpmediaverse' ),
				'Remove this message for you? Everyone else still sees it. This cannot be undone.' => __( 'Remove this message for you? Everyone else still sees it. This cannot be undone.', 'wpmediaverse' ),
				'Remove'                               => __( 'Remove', 'wpmediaverse' ),
				'Unsend this message for everyone? Any attached file is deleted too.' => __( 'Unsend this message for everyone? Any attached file is deleted too.', 'wpmediaverse' ),
				'Delete'                               => __( 'Delete', 'wpmediaverse' ),
				'Unsend'                               => __( 'Unsend', 'wpmediaverse' ),
				/* translators: %d: number of active group members. */
				'%d members'                           => __( '%d members', 'wpmediaverse' ),
				'A group can have at most 50 members.' => __( 'A group can have at most 50 members.', 'wpmediaverse' ),
				'Could not create the group.'          => __( 'Could not create the group.', 'wpmediaverse' ),
			),
		);

		wp_print_inline_script_tag(
			'window.mvsMessagingConfig = ' . wp_json_encode( $config ) . ';',
			array( 'id' => 'mvs-messaging-config' )
		);
	}

	/**
	 * Late-priority callback that pairs the `mvs-confirm` stylesheet with its
	 * script automatically. Any code path that calls
	 * wp_enqueue_script('mvs-confirm') (directly or via a dep chain like
	 * mvs-bp-actions → mvs-confirm) gets the matching stylesheet without
	 * having to remember a second wp_enqueue_style call. Runs on both
	 * frontend and admin so the helper styles correctly in every context.
	 */
	public static function auto_enqueue_confirm_style(): void {
		if ( wp_script_is( 'mvs-confirm', 'enqueued' ) && wp_style_is( 'mvs-confirm', 'registered' ) && ! wp_style_is( 'mvs-confirm', 'enqueued' ) ) {
			wp_enqueue_style( 'mvs-confirm' );
		}
	}

	/**
	 * Register the frontend + BP-integration stylesheets before BuddyPress runs.
	 *
	 * Hooked at `wp_enqueue_scripts@1` so both handles exist by the time
	 * BuddyPress fires `bp_enqueue_scripts` from its own priority-10 callback.
	 * See the comment at the `add_action` for the race this closes.
	 *
	 * Idempotent: `wp_register_style()` on an existing handle is a no-op, so
	 * the registrations still sitting in `enqueue_frontend_assets()` remain
	 * harmless and this cannot double-print anything.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public static function register_bp_shared_styles(): void {
		if ( ! wp_style_is( 'mvs-frontend', 'registered' ) ) {
			wp_register_style(
				'mvs-frontend',
				MVS_PLUGIN_URL . 'assets/css/frontend.css',
				array(),
				self::asset_version( 'assets/css/frontend.css' )
			);
		}

		if ( ! wp_style_is( 'mvs-bp-integration', 'registered' ) ) {
			wp_register_style(
				'mvs-bp-integration',
				MVS_PLUGIN_URL . 'assets/css/bp-integration.css',
				array( 'mvs-frontend' ),
				self::asset_version( 'assets/css/bp-integration.css' )
			);
		}
	}

	/**
	 * Register the `mvs-lucide` script + hydration inline once per request.
	 *
	 * Central helper so every integration that emits `<i data-lucide="…">`
	 * can call `Plugin::register_lucide_script()` + `wp_enqueue_script(
	 * 'mvs-lucide' )` without re-implementing the registration and without
	 * diverging on the hydration logic.
	 *
	 * The inline hydration does two things that a single `createIcons()`
	 * on `DOMContentLoaded` cannot do:
	 *
	 *   1. Hydrates on DCL (covers the static initial render).
	 *   2. Installs a MutationObserver that calls `createIcons()` again
	 *      whenever a fresh `<i data-lucide>` enters the DOM. This is the
	 *      fix for BP Nouveau's Backbone-driven composer re-render, the
	 *      WP Interactivity API dynamic inserts, and any future dynamic
	 *      surface that injects Lucide placeholders after initial load.
	 *
	 * Prior pattern: every integration duplicated a `wp_register_script(
	 * 'mvs-lucide', ... ) + wp_add_inline_script( ... )` block. Four such
	 * blocks existed and any one forgetting or diverging produced the
	 * "icon renders as an empty box" class of bug we kept re-fixing.
	 */
	public static function register_lucide_script(): void {
		if ( wp_script_is( 'mvs-lucide', 'registered' ) ) {
			return;
		}

		wp_register_script(
			'mvs-lucide',
			MVS_PLUGIN_URL . 'assets/js/vendor/lucide.min.js',
			array(),
			self::asset_version( 'assets/js/vendor/lucide.min.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);

		$inline = <<<'JS'
(function () {
	function run() {
		if ( window.lucide && typeof window.lucide.createIcons === 'function' ) {
			window.lucide.createIcons();
		}
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', run );
	} else {
		run();
	}
	if ( ! window.MutationObserver ) { return; }
	var scheduled = false;
	var observer = new MutationObserver( function ( mutations ) {
		if ( scheduled ) { return; }
		for ( var i = 0; i < mutations.length; i++ ) {
			var added = mutations[ i ].addedNodes;
			for ( var j = 0; j < added.length; j++ ) {
				var n = added[ j ];
				if ( n.nodeType !== 1 ) { continue; }
				var hasLucide =
					( n.matches && n.matches( 'i[data-lucide]' ) ) ||
					( n.querySelector && n.querySelector( 'i[data-lucide]' ) );
				if ( hasLucide ) {
					scheduled = true;
					( window.requestAnimationFrame || window.setTimeout )( function () {
						scheduled = false;
						run();
					} );
					return;
				}
			}
		}
	} );
	function attach() {
		if ( document.body ) {
			observer.observe( document.body, { childList: true, subtree: true } );
		} else {
			setTimeout( attach, 50 );
		}
	}
	attach();
} )();
JS;

		wp_add_inline_script( 'mvs-lucide', $inline );
	}

	/**
	 * Register the player guard (no right-click menu on a nodownload player).
	 *
	 * Registered early and globally, like mvs-lucide, so every MediaVerse and
	 * Pro surface that prints a player (TemplateHelpers::player_download_attr()
	 * enqueues it) shares one copy. BuddyNext owns its own players and guard.
	 *
	 * @since 2.6.3
	 */
	public static function register_player_guard_script(): void {
		if ( wp_script_is( 'mvs-player-guard', 'registered' ) ) {
			return;
		}

		wp_register_script(
			'mvs-player-guard',
			MVS_PLUGIN_URL . 'assets/js/frontend/player-guard.js',
			array(),
			self::asset_version( 'assets/js/frontend/player-guard.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Register (or enqueue) the @mvs/shared-ui script module with the canonical
	 * dependency array, including @wordpress/interactivity-router as a dynamic dep
	 * so the navigate action's dynamic import() is declared at module-registry time.
	 *
	 * This is the single source of truth for the dep list. All callers go
	 * through here instead of registering/enqueuing the module directly.
	 * Mirrors the register_lucide_script() consolidation pattern.
	 *
	 * @param bool   $enqueue  True to enqueue immediately; false to register only.
	 * @param string $src      URL to the compiled view.js. Defaults to build/.
	 * @param mixed  $version  Script version string or hash. Defaults to MVS_VERSION.
	 */
	public static function register_shared_ui_module( bool $enqueue = false, string $src = '', $version = MVS_VERSION ): void {
		if ( '' === $src ) {
			$src = MVS_PLUGIN_URL . 'build/blocks/shared-ui/view.js';
		}

		$deps = array(
			array( 'id' => '@wordpress/interactivity' ),
			array(
				'id'     => '@wordpress/interactivity-router',
				'import' => 'dynamic',
			),
		);

		// wp_register_script_module is idempotent (no-op if already registered
		// with the same handle). Re-registering with a different src/version is
		// a no-op too — first registration wins. Callers that need a specific
		// src (e.g. the MVS-page branch that intentionally uses src/ ESM) must
		// call wp_register_script_module directly before this helper runs, or
		// pass the src explicitly so the first-registration wins with the
		// correct URL.
		wp_register_script_module(
			'@mvs/shared-ui',
			$src,
			$deps,
			$version
		);

		if ( $enqueue ) {
			wp_enqueue_script_module( '@mvs/shared-ui' );
		}
	}

	/**
	 * Whether the current front-end request is a MediaVerse-owned surface.
	 *
	 * Covers single media, albums, collections, the album archive, MVS
	 * taxonomies, profile/edit-profile, the media archive, and the mapped
	 * Explore / Dashboard / Upload pages. Used to decide whether the shared
	 * UI frame (FAB, upload modal, lightbox) should mount: when BuddyNext is
	 * active it owns the media UX on its own and all other pages, so the
	 * engine only keeps its shared UI on these dedicated surfaces.
	 *
	 * @return bool True when the request is a MediaVerse-owned page.
	 */
	private static function is_mvs_frontend_context(): bool {
		$post_type = get_post_type();
		if ( in_array( $post_type, array( 'mvs_album', 'mvs_collection' ), true ) ) {
			return true;
		}

		if ( is_post_type_archive( 'mvs_album' ) || is_post_type_archive( 'mvs_collection' ) || is_tax( 'mvs_tag' ) || is_tax( 'mvs_category' ) ) {
			return true;
		}

		if ( ! empty( $GLOBALS['mvs_current_media'] )
			|| ! empty( $GLOBALS['mvs_is_media_archive'] )
			|| (bool) get_query_var( 'mvs_edit_profile' )
			|| (bool) get_query_var( 'mvs_profile_user' )
			|| (bool) get_query_var( 'mvs_media_archive' ) ) {
			return true;
		}

		// Pro competition surfaces (/compete/, /media/battles|challenges|tournaments/),
		// identified by the query vars the Pro GamificationTemplateLoader registers.
		// These pages need MediaVerse's own styles, so keep the frontend UI on them.
		if ( (bool) get_query_var( 'mvs_compete_page' )
			|| (bool) get_query_var( 'mvs_battles_page' )
			|| (bool) get_query_var( 'mvs_challenges_page' )
			|| (bool) get_query_var( 'mvs_tournaments_page' ) ) {
			return true;
		}

		// From the slot map. This decides whether MediaVerse stands its ENTIRE
		// frontend UI down on a BuddyNext site, so a page missing from the list
		// does not merely lose a stylesheet — it renders with every `mvs-*`
		// handle dequeued and deregistered by enforce_frontend_presence(), which
		// is how Explore Documents came to serve its own search icon at 1140px
		// square with no plugin CSS at all on this exact configuration.
		$mvs_page_ids = SettingsHelper::all_page_ids();

		return ! empty( $mvs_page_ids ) && is_page( $mvs_page_ids );
	}

	/**
	 * Whether MediaVerse must NOT paint its own front-end UI on this request.
	 *
	 * The single source of truth for the frontend-presence policy. When
	 * BuddyNext is the active community layer it owns the media UX on its own
	 * pages and every non-MediaVerse surface (blog, WooCommerce, landing
	 * pages); MediaVerse keeps its UI only on its own dedicated surfaces
	 * (see is_mvs_frontend_context()). The `mvs_suppress_frontend_ui` filter
	 * lets a site or Pro override the decision per request.
	 *
	 * @return bool True when MediaVerse front-end assets/markup must stand down.
	 */
	public static function frontend_ui_suppressed(): bool {
		/** This filter is documented in includes/Core/Plugin.php */
		$suppressed = apply_filters( 'mvs_buddynext_active', false )
			&& ! self::is_mvs_frontend_context();

		/**
		 * Whether MediaVerse keeps its own front-end UI off this request.
		 *
		 * The single source of truth for the front-end presence policy.
		 *
		 * @since 1.6.0
		 *
		 * @param bool $suppressed Default: BuddyNext is active and this is not a MediaVerse page.
		 */
		return (bool) apply_filters( 'mvs_suppress_frontend_ui', $suppressed );
	}

	/**
	 * Enforce the frontend-presence policy at one chokepoint.
	 *
	 * Runs on `wp_enqueue_scripts` at PHP_INT_MAX — after every class (free,
	 * Pro, and any future code) has registered its assets. When the policy
	 * says stand down, dequeue + deregister every enqueued handle prefixed
	 * `mvs-` and every script module id prefixed `@mvs/`. Keying on the
	 * handle-prefix naming contract means new enqueue points are covered
	 * automatically — no per-call guards to maintain.
	 *
	 * A MediaVerse block or shortcode on the page is content, not chrome: what it
	 * enqueued while rendering stays, and a block's own handles are only
	 * dequeued, never deregistered, so a block rendered later can load them.
	 *
	 * @return void
	 */
	public static function enforce_frontend_presence(): void {
		if ( is_admin() || ! self::frontend_ui_suppressed() ) {
			return;
		}

		$keep_handles = array( 'mvs-rest' );
		$keep_modules = array();
		// The floating chat shows on every page under BuddyNext too: keep it and the shared UI it opens dialogs in.
		if ( self::chat_panel_wanted() ) {
			$keep_handles = array_merge( $keep_handles, array( 'mvs-messaging', 'mvs-shared-ui-frame', 'mvs-lucide' ) );
			$keep_modules = array( '@mvs/shared-ui', 'mvs-messaging' );
		}

		/**
		 * Filters the script and style handles kept when MediaVerse suppresses its front-end UI.
		 *
		 * These are utilities, not UI: Pro modules depend on them (the shared `mvs-rest` client) even
		 * when MediaVerse stands down. Add a handle here when another module needs it.
		 *
		 * @since 1.8.0
		 * @since 2.8.0 The floating chat's handles are kept while it shows.
		 *
		 * @param string[] $handles Default array( 'mvs-rest' ), plus the chat's handles where it shows.
		 */
		$keep_handles = (array) apply_filters( 'mvs_frontend_presence_keep_handles', $keep_handles );

		// A MediaVerse block's own handles are only dequeued: a classic theme renders the block after
		// this sweep, and its render must still be able to enqueue them.
		$block_handles = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $block_name => $block_type ) {
			if ( 0 === strpos( (string) $block_name, 'mvs/' ) ) {
				$block_handles = array_merge( $block_handles, $block_type->style_handles, $block_type->view_style_handles, $block_type->script_handles, $block_type->view_script_handles );
			}
		}

		// Classic styles + scripts: dequeue and deregister anything `mvs-*` that is not the content's own.
		$registries = array(
			'style'  => wp_styles(),
			'script' => wp_scripts(),
		);
		foreach ( $registries as $type => $registry ) {
			if ( ! $registry instanceof \WP_Dependencies ) {
				continue;
			}
			$keep = self::with_dependencies( $registry, array_merge( $keep_handles, self::$content_handles[ $type ] ) );
			foreach ( (array) $registry->queue as $handle ) {
				if ( 0 === strpos( (string) $handle, 'mvs-' ) && ! in_array( $handle, $keep, true ) ) {
					$registry->dequeue( $handle );
					if ( ! in_array( $handle, $block_handles, true ) ) {
						$registry->remove( $handle );
					}
				}
			}
		}

		// Script modules (Interactivity API): `@mvs/...` ids. The modules
		// registry has no public queue accessor, so dequeue the known module
		// ids; registration is idempotent and dequeue of an unqueued id is a
		// no-op, so listing the engine's modules here is safe and complete.
		if ( function_exists( 'wp_dequeue_script_module' ) ) {
			foreach ( array_diff( array( '@mvs/shared-ui', '@mvs/media-social', '@mvs/media-player', 'mvs-messaging' ), $keep_modules ) as $module_id ) {
				wp_dequeue_script_module( $module_id );
			}
		}
	}

	/**
	 * Handles plus every dependency they load, so keeping a handle keeps what it needs to print.
	 *
	 * @param \WP_Dependencies $registry Style or script registry.
	 * @param string[]         $handles  Handles to keep.
	 * @return string[]
	 */
	private static function with_dependencies( \WP_Dependencies $registry, array $handles ): array {
		$all = array();
		while ( $handles ) {
			$handle = (string) array_pop( $handles );
			if ( isset( $all[ $handle ] ) ) {
				continue;
			}
			$all[ $handle ] = true;
			if ( isset( $registry->registered[ $handle ] ) ) {
				$handles = array_merge( $handles, (array) $registry->registered[ $handle ]->deps );
			}
		}
		return array_keys( $all );
	}

	/**
	 * The `mvs-*` style and script handles queued right now.
	 *
	 * @return array{style: string[], script: string[]}
	 */
	private static function queued_mvs_handles(): array {
		$queued     = array();
		$registries = array(
			'style'  => wp_styles(),
			'script' => wp_scripts(),
		);
		foreach ( $registries as $type => $registry ) {
			$queued[ $type ] = array_values(
				array_filter(
					(array) $registry->queue,
					static function ( $handle ) {
						return 0 === strpos( (string) $handle, 'mvs-' );
					}
				)
			);
		}
		return $queued;
	}

	/**
	 * Start noting what a MediaVerse render enqueues.
	 *
	 * @return void
	 */
	private static function content_render_start(): void {
		// A block theme renders before wp_enqueue_scripts: a handle not registered yet is not in the queue to note.
		self::register_bp_shared_styles();
		self::$content_marks[] = self::queued_mvs_handles();
	}

	/**
	 * Record what the MediaVerse render that is ending enqueued.
	 *
	 * @return void
	 */
	private static function content_render_end(): void {
		if ( ! self::$content_marks ) {
			return;
		}
		$before = array_pop( self::$content_marks );
		foreach ( self::queued_mvs_handles() as $type => $handles ) {
			self::$content_handles[ $type ] = array_values( array_unique( array_merge( self::$content_handles[ $type ], array_diff( $handles, $before[ $type ] ) ) ) );
		}
	}

	/**
	 * `pre_render_block` (last): a MediaVerse block is about to render.
	 *
	 * @param string|null          $pre          Short-circuit content; null renders the block.
	 * @param array<string, mixed> $parsed_block Parsed block.
	 * @return string|null Unchanged.
	 */
	public static function content_block_start( $pre, $parsed_block ) {
		if ( null === $pre && 0 === strpos( (string) ( $parsed_block['blockName'] ?? '' ), 'mvs/' ) ) {
			self::content_render_start();
		}
		return $pre;
	}

	/**
	 * `render_block`: a MediaVerse block has rendered and enqueued its assets.
	 *
	 * @param string               $content      Block HTML.
	 * @param array<string, mixed> $parsed_block Parsed block.
	 * @return string Unchanged.
	 */
	public static function content_block_end( $content, $parsed_block ) {
		if ( 0 === strpos( (string) ( $parsed_block['blockName'] ?? '' ), 'mvs/' ) ) {
			self::content_render_end();
		}
		return $content;
	}

	/**
	 * `pre_do_shortcode_tag` (last): a MediaVerse shortcode is about to render.
	 *
	 * @param false|string $output Short-circuit output; false renders the shortcode.
	 * @param string       $tag    Shortcode tag.
	 * @return false|string Unchanged.
	 */
	public static function content_shortcode_start( $output, $tag ) {
		if ( false === $output && 0 === strpos( (string) $tag, 'mvs_' ) ) {
			self::content_render_start();
		}
		return $output;
	}

	/**
	 * `do_shortcode_tag`: a MediaVerse shortcode has rendered and enqueued its assets.
	 *
	 * @param string $output Shortcode HTML.
	 * @param string $tag    Shortcode tag.
	 * @return string Unchanged.
	 */
	public static function content_shortcode_end( $output, $tag ) {
		if ( 0 === strpos( (string) $tag, 'mvs_' ) ) {
			self::content_render_end();
		}
		return $output;
	}

	/**
	 * Enqueue shared UI shell assets (FAB, upload modal, lightbox).
	 */
	public static function enqueue_shared_ui_assets(): void {
		if ( ! is_user_logged_in() || is_admin() ) {
			return;
		}

		// Single policy: stand down on non-MediaVerse surfaces when BuddyNext
		// owns the UX, unless the floating chat shows here: its confirm, report
		// and toast dialogs live in the shared UI. The PHP_INT_MAX enforcer is the
		// catch-all; bailing here too avoids registering assets dequeued later.
		if ( self::frontend_ui_suppressed() && ! self::chat_panel_wanted() ) {
			return;
		}

		wp_enqueue_style(
			'mvs-shared-ui-frame',
			MVS_PLUGIN_URL . 'assets/css/shared-ui-frame.css',
			array(),
			self::asset_version( 'assets/css/shared-ui-frame.css' )
		);

		// Deprecation shim: third-party callers using the legacy
		// `mvs-shared-ui-shell` handle still resolve to the new file. The
		// handle name itself is internal — no surface re-uses it — so the
		// shim is register-only (won't emit a `<link id="mvs-shared-ui-shell-css">`
		// unless someone explicitly enqueues it). Slated for removal in 1.3.0.
		// Customer ask (Crisp #NZRSBX): WAFs flag any "shell" token, so this
		// alias exists strictly so an unrelated theme/plugin enqueueing
		// `mvs-shared-ui-shell` doesn't 404 during the migration window.
		wp_register_style(
			'mvs-shared-ui-shell',
			MVS_PLUGIN_URL . 'assets/css/shared-ui-frame.css',
			array( 'mvs-shared-ui-frame' ),
			self::asset_version( 'assets/css/shared-ui-frame.css' )
		);

		// Lucide is already registered on `wp_enqueue_scripts@1` globally.
		wp_enqueue_script( 'mvs-lucide' );

		$mvs_shared_ui_asset = file_exists( MVS_PLUGIN_DIR . 'build/blocks/shared-ui/view.asset.php' )
			? require MVS_PLUGIN_DIR . 'build/blocks/shared-ui/view.asset.php'
			: array( 'version' => MVS_VERSION );
		// register_shared_ui_module() owns the canonical dep list (includes
		// the interactivity-router dynamic dep); enqueue = true here.
		self::register_shared_ui_module(
			true,
			MVS_PLUGIN_URL . 'build/blocks/shared-ui/view.js',
			$mvs_shared_ui_asset['version'] ?? MVS_VERSION
		);
	}

	/**
	 * Render the shared UI frame in wp_footer (FAB, upload modal, lightbox).
	 */
	public static function render_shared_ui_frame(): void {
		static $rendered = false;

		if ( is_admin() || $rendered ) {
			return;
		}

		// Single policy (same predicate as the asset enforcer): do not print
		// the MediaVerse app shell on non-MVS surfaces when BuddyNext owns UX,
		// unless the floating chat shows here and needs its dialogs.
		if ( self::frontend_ui_suppressed() && ! self::chat_panel_wanted() ) {
			return;
		}

		// Render on all MVS frontend pages (lightbox needed for all users).
		// The template itself handles hiding upload FAB for logged-out users.
		$post_type  = get_post_type();
		$is_mvs     = in_array( $post_type, array( 'mvs_album', 'mvs_collection' ), true );
		$is_archive = is_post_type_archive( 'mvs_album' ) || is_post_type_archive( 'mvs_collection' );
		$is_mvs_tax = is_tax( 'mvs_tag' ) || is_tax( 'mvs_category' );
		$is_mvs_tpl = ! empty( $GLOBALS['mvs_current_media'] ) || ! empty( $GLOBALS['mvs_is_media_archive'] );

		// Detect mapped MVS pages.
		$mvs_frame_page_ids = array_filter(
			array_map(
				'absint',
				array(
					get_option( 'mvs_page_explore', 0 ),
					get_option( 'mvs_page_dashboard', 0 ),
					get_option( 'mvs_page_upload', 0 ),
				)
			)
		);
		$is_mvs_frame_page  = ! empty( $mvs_frame_page_ids ) && is_page( $mvs_frame_page_ids );

		// Pro feed shortcodes / blocks placed on an ordinary page force the
		// frame so their lightbox-trigger tiles have a dialog to open
		// The frame's FAB stays gated to MVS pages
		// (handled inside the partial); only the lightbox dialog is needed
		// here.
		$forced = self::$force_shared_ui_frame;

		if ( ! $forced && ! is_user_logged_in() && ! $is_mvs && ! $is_archive && ! $is_mvs_tax && ! $is_mvs_tpl && ! $is_mvs_frame_page ) {
			return;
		}

		$template = \WPMediaVerse\Core\TemplateLoader::locate( 'shared-ui-frame.php', 'partials' );
		if ( ! $template ) {
			$template = MVS_PLUGIN_DIR . 'templates/partials/shared-ui-frame.php';
		}
		if ( file_exists( $template ) ) {
			$rendered = true;

			/**
			 * Fires when the shared UI frame - and with it the lightbox - is printed.
			 *
			 * The lightbox loads its content over REST, where wp_enqueue_style() is
			 * a no-op, so anything that renders INTO it must have its stylesheet on
			 * the page already. Pro hangs the document viewer's sheet here.
			 *
			 * @since 2.5.0
			 */
			do_action( 'mvs_shared_ui_frame' );

			include $template;
		}
	}

	/**
	 * Render the slide-out chat panel in wp_footer for logged-in members.
	 *
	 * The compact DM UI: the floating chat button and the panel it opens. The
	 * same with or without BuddyNext. Skipped when chat_panel_wanted() says no
	 * (visitor, Chat Panel Visibility = disabled, the `mvs_should_render_chat_panel`
	 * filter), on any /messages/ page (MediaVerse's full page draws its own chat;
	 * a second mount would double-init the mvs/messaging store), and outside the
	 * pages the `mvs_pages` / `bp_pages` setting scopes it to.
	 */
	public static function render_chat_panel(): void {
		if ( (int) get_query_var( 'mvs_messages_page' ) || ! self::chat_panel_wanted() ) {
			return;
		}

		$visibility = (string) get_option( 'mvs_chat_panel_visibility', 'everywhere' );
		if ( 'mvs_pages' === $visibility && ! self::is_mvs_page() ) {
			return;
		}
		if ( 'bp_pages' === $visibility && ! self::is_bp_page() ) {
			return;
		}

		$template = MVS_PLUGIN_DIR . 'templates/partials/chat-panel.php';
		if ( file_exists( $template ) ) {
			include $template;
		}
	}

	/**
	 * Is the current request a WPMediaVerse-owned page surface?
	 *
	 * Used by `render_chat_panel()` when visibility = 'mvs_pages'.
	 * Recognises: media archive (Explore), single media, album CPT,
	 * collection CPT, dashboard page, upload page, member profile when
	 * the Media tab is the current sub-nav.
	 *
	 * @return bool
	 */
	private static function is_mvs_page(): bool {
		if ( ! empty( $GLOBALS['mvs_current_media'] ) ) {
			return true;
		}
		if ( ! empty( $GLOBALS['mvs_is_media_archive'] ) ) {
			return true;
		}
		if ( is_singular( array( 'mvs_album', 'mvs_collection' ) ) ) {
			return true;
		}
		// Plugin-owned WP Pages — IDs come from the standard slot map.
		$page_ids = array_filter(
			array(
				(int) get_option( 'mvs_page_dashboard', 0 ),
				(int) get_option( 'mvs_page_explore', 0 ),
				(int) get_option( 'mvs_page_explore_documents', 0 ),
				(int) get_option( 'mvs_page_upload', 0 ),
			)
		);
		if ( $page_ids && is_page( $page_ids ) ) {
			return true;
		}
		// BP member profile with the MVS Media tab active.
		if ( function_exists( 'bp_is_user' ) && bp_is_user() && function_exists( 'bp_current_component' ) && 'media' === bp_current_component() ) {
			return true;
		}
		// BP group with the Media tab active.
		if ( function_exists( 'bp_is_group' ) && bp_is_group() && function_exists( 'bp_current_action' ) && 'media' === bp_current_action() ) {
			return true;
		}
		return false;
	}

	/**
	 * Is the current request any BuddyPress page?
	 *
	 * @return bool
	 */
	private static function is_bp_page(): bool {
		return function_exists( 'is_buddypress' ) && is_buddypress();
	}

	/**
	 * The messaging engine for code that works on stored conversations whatever the Messages switch says
	 * (reports, account deletion, data erasure). With Messages off the `messaging` service is not registered,
	 * so this builds one; the tables and their rows are kept while the switch is off.
	 *
	 * @since 2.8.2
	 * @return \WPMediaVerse\Messaging\MessagingService
	 */
	public static function messaging_service(): \WPMediaVerse\Messaging\MessagingService {
		$container = self::container();
		return $container->has( 'messaging' ) ? $container->get( 'messaging' ) : new \WPMediaVerse\Messaging\MessagingService();
	}

	/**
	 * Whether private messaging is on (Settings > Messages, filterable).
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function messaging_enabled(): bool {
		/**
		 * Whether private messaging is on for this site.
		 *
		 * Defaults to the Settings > Messages switch. Off, the messaging engine
		 * does not boot at all; stored conversations are kept.
		 *
		 * @since 2.6.0
		 *
		 * @param bool $enabled Whether messaging is on.
		 */
		return (bool) apply_filters(
			'mvs_messaging_enabled',
			(bool) get_option( \WPMediaVerse\Admin\Settings\MessagingSettingsRegistrar::ENABLED_OPTION, true )
		);
	}

	/**
	 * Turn private messaging on or off - the same switch as Settings > Messages.
	 *
	 * The door an add-on uses to offer the owner a one-click "Turn on messages"
	 * (BuddyNext does) instead of sending them to this plugin's settings. The
	 * caller checks the capability; stored conversations are kept either way.
	 *
	 * @since 2.6.3
	 *
	 * @param bool $enabled Whether messaging is on.
	 * @return void
	 */
	public static function set_messaging_enabled( bool $enabled ): void {
		$key = \WPMediaVerse\Admin\Settings\MessagingSettingsRegistrar::ENABLED_OPTION;
		// Never saved: update_option() would compare false with get_option()'s own "not found" false and save nothing,
		// leaving the default (on). add_option() makes the row; false is stored as '' and reads as off.
		if ( null === get_option( $key, null ) ) {
			add_option( $key, $enabled );
			return;
		}
		update_option( $key, $enabled );
	}

	/**
	 * Tell an administrator why /messages/ is a 404 while Messages is off.
	 *
	 * An admin-bar item, so it reaches only people who can change the setting
	 * and needs no front-end styles of its own.
	 *
	 * @since 2.6.0
	 *
	 * @param \WP_Admin_Bar $bar Admin bar.
	 * @return void
	 */
	public static function messages_off_admin_note( $bar ): void {
		global $wp;

		if ( ! is_404() || ! current_user_can( 'manage_options' ) || self::messages_slug() !== trim( (string) ( $wp->request ?? '' ), '/' ) ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'mvs-messages-off',
				'title' => esc_html__( 'Messages is turned off', 'wpmediaverse' ),
				'href'  => admin_url( 'admin.php?page=' . \WPMediaVerse\Admin\Settings\SettingsPage::PAGE_SLUG ) . '#social',
				'meta'  => array( 'title' => esc_attr__( 'Turn it on in Settings > Messages', 'wpmediaverse' ) ),
			)
		);
	}

	/**
	 * The slug of the standalone messages page.
	 *
	 * ONE source for a path that three call sites would otherwise spell out
	 * independently: this rewrite, the client-navigation deny-list, and the
	 * direct-message notification link; they would agree only by coincidence. The
	 * deny-list already resolves MAPPED pages through their permalink for
	 * exactly this reason - "so admin-renamed slugs stay correct without
	 * touching the deny-list" - and messages, being a virtual route rather
	 * than a mapped page, has no equivalent, so this is the one place the
	 * literal lives.
	 *
	 * Filtering this moves the route; flush permalinks afterwards, since the
	 * rewrite rule is stored.
	 *
	 * @since 2.4.2
	 *
	 * @return string Slug, no surrounding slashes.
	 */
	public static function messages_slug(): string {
		/**
		 * Filters the route slug of the standalone messages page.
		 *
		 * Without slashes. Flush permalinks after changing it.
		 *
		 * @since 2.5.0
		 *
		 * @param string $slug Default 'messages'.
		 */
		return trim( (string) apply_filters( 'mvs_messages_slug', 'messages' ), '/' );
	}

	/**
	 * The absolute URL of the standalone messages page.
	 *
	 * Anything linking a member to their messages reads this, so the link
	 * follows the route instead of restating it.
	 *
	 * @since 2.4.2
	 *
	 * @return string
	 */
	public static function messages_url(): string {
		/**
		 * Filters the absolute URL of the standalone messages page.
		 *
		 * Every link to a member's messages reads this.
		 *
		 * @since 2.5.0
		 *
		 * @param string $url Default: the home URL plus the messages slug.
		 */
		return (string) apply_filters( 'mvs_messages_url', home_url( '/' . self::messages_slug() . '/' ) );
	}

	/**
	 * Query vars of every page MediaVerse draws from its own tables, not from a post.
	 *
	 * These routes skip the blog query and its 404 (Plugin::register_messages_page()
	 * and TemplateLoader::prevent_virtual_route_404()). Pro adds its competition pages.
	 *
	 * @since 2.6.2
	 *
	 * @return string[]
	 */
	public static function virtual_route_vars(): array {
		/**
		 * Filters the query vars that mark a MediaVerse virtual route.
		 *
		 * @since 2.6.2
		 *
		 * @param string[] $vars Query vars.
		 */
		return (array) apply_filters( 'mvs_virtual_route_query_vars', array( 'mvs_messages_page', 'mvs_media_slug', 'mvs_media_archive', 'mvs_profile_user', 'mvs_edit_profile' ) );
	}

	/**
	 * The /messages/ rewrite rule and its query var, registered whether Messages is on or off.
	 *
	 * Registered only while on, a rewrite flush made while off (a permalinks save, another
	 * plugin) dropped the rule, and turning Messages back on through `mvs_messaging_enabled`
	 * never flushed it back: the inbox link then landed on a 404 or another page.
	 *
	 * @since 2.8.0
	 */
	public static function register_messages_rule(): void {
		add_rewrite_rule(
			'^' . preg_quote( self::messages_slug() ) . '/?$',
			'index.php?mvs_messages_page=1',
			'top'
		);

		add_filter(
			'query_vars',
			function ( $vars ) {
				$vars[] = 'mvs_messages_page';
				return $vars;
			}
		);
	}

	/**
	 * Register the /messages/ page rewrite rule.
	 */
	public static function register_messages_page(): void {
		self::register_messages_rule();

		// A main query carrying only our route vars reads to WordPress as the blog
		// home: is_home() went true, body_class printed "home blog", and themes
		// styled the page as the front page (BuddyX slid its header under the admin
		// bar). True of every virtual route, not just /messages/.
		add_action(
			'parse_query',
			static function ( \WP_Query $query ) {
				if ( ! $query->is_main_query() ) {
					return;
				}
				foreach ( self::virtual_route_vars() as $var ) {
					if ( $query->get( $var ) ) {
						$query->is_home = false;
						// No blog posts either: the page comes from our own tables, and a theme
						// header that prints the current post's title showed the first blog
						// post ("Hello world!") over Messages and the profile (Reign). pre_handle_404
						// keeps the empty result from becoming a 404.
						$query->set( 'post__in', array( 0 ) );
						return;
					}
				}
			}
		);

		add_action(
			'template_redirect',
			function () {
				if ( ! get_query_var( 'mvs_messages_page' ) ) {
					return;
				}

				// Suppress when BuddyNext handles DM UI.
				/** This filter is documented in includes/Core/Plugin.php */
				if ( apply_filters( 'mvs_buddynext_active', false ) ) {
					return;
				}

				add_filter(
					'document_title_parts',
					static function ( $parts ) {
						return \WPMediaVerse\Core\TemplateLoader::title_parts( (array) $parts, __( 'Messages', 'wpmediaverse' ) );
					}
				);

				// A visitor gets the in-page login gate every other member-only page shows,
				// not a bounce to wp-login.php. That gate lives in our own template, so a
				// theme's older copy of messages.php is only used for members.
				$template = is_user_logged_in() ? \WPMediaVerse\Core\TemplateLoader::locate( 'messages.php' ) : '';
				if ( ! $template ) {
					$template = MVS_PLUGIN_DIR . 'templates/messages.php';
				}
				if ( file_exists( $template ) ) {
					\WPMediaVerse\Core\TemplateLoader::serve_as_found();
					// Render through template_include like every other MediaVerse
					// route, not `include; exit;` here: exiting inside
					// template_redirect skipped every later callback themes and
					// builders hang on it.
					add_filter(
						'template_include',
						static function () use ( $template ) {
							return $template;
						},
						100
					);
				}
			}
		);
	}
}
