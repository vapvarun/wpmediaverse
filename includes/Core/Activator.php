<?php
/**
 * Plugin activator.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

use WPMediaVerse\Capabilities\MediaCapabilities;

/**
 * Plugin activation handler.
 */
class Activator {

	/**
	 * The version this site last ran the upgrade routine for.
	 *
	 * Deliberately NOT `mvs_rewrite_version`, which exists for the same shape of
	 * question but a different answer: rewrites are flushed on every version
	 * change including ones that touch nothing, and reusing it would make the
	 * two decisions impossible to change independently.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	const VERSION_OPTION = 'mvs_installed_version';

	/**
	 * Set on activation; Jobs::requeue_after_activation() reads it.
	 *
	 * @since 2.7.0
	 */
	public const REQUEUE_TRANSIENT = 'mvs_requeue_unheard_jobs';

	/**
	 * Run activation routines.
	 */
	public static function activate(): void {
		// Jobs a runner failed while MediaVerse was off are queued again on the next scheduling request.
		set_transient( self::REQUEUE_TRANSIENT, 1, WEEK_IN_SECONDS );

		// Run database migrations.
		$migrator = new Migrator();
		$migrator->run();
		// Tables dropped while the version option stayed (the migrator skips then): switching the plugin off and on
		// is what an owner tries first, so it has to rebuild them.
		$migrator->repair_missing_tables();

		// Deactivation cleared the daily job; the migrator only arms it on an upgrade.
		Maintenance::request_arm();
		\WPMediaVerse\Messaging\ChatFiles::reset_retries();

		// Add capabilities to roles.
		MediaCapabilities::add_caps();

		// Set default options.
		self::set_defaults();

		// Create frontend pages if they don't exist.
		self::create_pages();

		// Point those pages at the active theme's no-sidebar page template so a
		// member's media library never renders beside the theme's blog sidebar.
		TemplateLoader::sync_app_page_templates();
		update_option( 'mvs_app_page_templates_synced', 2, false );

		// Protect upload directory from direct access.
		self::protect_upload_directory();

		// Flush rewrite rules on next load.
		set_transient( 'mvs_flush_rewrite', true );

		// Stamp the version so `maybe_upgrade()` does not repeat everything above
		// on the very next page load of a fresh install.
		if ( defined( 'MVS_VERSION' ) ) {
			update_option( self::VERSION_OPTION, MVS_VERSION, false );
		}

		// Signal that we should redirect to the overview on next admin load.
		set_transient( 'mvs_activation_redirect', true, 30 );
	}

	/**
	 * Do the activation work an UPGRADE also needs.
	 *
	 * `register_activation_hook` does not fire when a plugin is updated — only
	 * when it is switched on. Everything in `activate()` that creates something
	 * a new release depends on therefore never happens on the sites that matter
	 * most: the ones already running the product.
	 *
	 * 2.4.0 is where that stopped being theoretical. The release adds a
	 * Documents page, and on every upgrading site it simply was not there: the
	 * dashboard's Documents tab, the drive and every single-document back link
	 * point at a page WordPress had never been asked to create. A fresh install
	 * was fine, which is exactly why it survived testing.
	 *
	 * Runs at most once per version, and the second branch covers the case a
	 * version check alone misses: Free was already current when Pro was switched
	 * on later, so nothing changed version and the page documents need still did
	 * not exist. Both conditions are option reads — the query inside
	 * `documents_page_needed()` is only reached once those pass.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		if ( ! defined( 'MVS_VERSION' ) ) {
			return;
		}

		$stored  = (string) get_option( self::VERSION_OPTION, '' );
		$changed = MVS_VERSION !== $stored;

		// Pro switched on after Free was already up to date.
		$missing_documents_page = Plugin::documents_enabled()
			&& ! (int) get_option( 'mvs_page_explore_documents', 0 );

		if ( ! $changed && ! $missing_documents_page ) {
			return;
		}

		self::create_pages();
		TemplateLoader::sync_app_page_templates();

		if ( $changed ) {
			update_option( self::VERSION_OPTION, MVS_VERSION, false );
		}
	}

	/**
	 * Whether the documents page has anything to be for.
	 *
	 * True when Pro can show documents, or when the site holds quarantined
	 * legacy documents that have no other surface.
	 *
	 * @since 2.4.0
	 *
	 * @return bool
	 */
	public static function documents_page_needed(): bool {
		if ( Plugin::documents_enabled() ) {
			return true;
		}

		// Through the repository — Rule 7. `status => ''` keeps every lifecycle
		// state in scope: a quarantined legacy row is the thing being looked for,
		// and it is not necessarily published.
		return \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->query_count(
				array(
					'media_types' => array( 'legacy_document' ),
					'status'      => '',
					'privacy'     => 'any',
				)
			) > 0;
	}

	/**
	 * The pages MediaVerse creates, keyed by the option that stores each page id.
	 *
	 * Read by activation (create_pages) and by the Overview's page lists, so both
	 * name the same pages. The documents page is left out where it is not created.
	 *
	 * @since 2.8.0
	 *
	 * @return array<string, array{title:string, slug:string, shortcode:string}>
	 */
	public static function page_definitions(): array {
		// Page titles stored in wp_posts.post_title at insert time; admins can
		// rename freely afterwards. NOT wrapped in __() because the activation
		// hook fires before `init` and translation lookups at that point trigger
		// the WP 6.7+ `_load_textdomain_just_in_time was called incorrectly`
		// notice. Titles are not re-translated on each page render anyway.
		$pages = array(
			'mvs_page_explore'           => array(
				'title'     => 'Explore Media',
				'slug'      => 'explore-media',
				// NO columns/count. render_gallery() accepts type, category, tag,
				// orderby, order and user_id - and deliberately takes columns and
				// per-page from mvs_grid_columns / mvs_items_per_page so a
				// shortcode cannot override an admin setting. Shipping them here
				// taught an API the plugin refuses to have: an owner edited
				// columns="3" to "4", saved, and nothing moved.
				// Existing pages keep their copy; the attributes are inert, and
				// rewriting a page an owner may have edited is not ours to do.
				'shortcode' => '[mvs_gallery]',
			),
			'mvs_page_dashboard'         => array(
				'title'     => 'My Media',
				'slug'      => 'my-media',
				'shortcode' => '[mvs_dashboard]',
			),
			'mvs_page_upload'            => array(
				'title'     => 'Upload Media',
				'slug'      => 'upload-media',
				'shortcode' => '[mvs_upload]',
			),
			// Documents get their OWN listing page, not a corner of Explore.
			// (Owner, 2026-08-09.) A media grid draws pictures; a PDF has none, so
			// a document in one renders as a broken tile — which is what a
			// screenshot of `/explore-media` showed. This page renders documents
			// as rows with a type chip, and it is also where a single document's
			// back link goes, so a member is never sent to a grid their item is
			// not in.
			//
			// Documents are a PRO feature, so this page is NOT created on a
			// Free-only site — with one exception that matters more than the
			// rule. After Migrator v27 a site that upgraded can hold
			// `legacy_document` rows: real files a member uploaded before 2.4.0,
			// now excluded from every media grid because a PDF in a grid is a
			// broken tile. This page is the only surface that lists them.
			//
			// Gating it unconditionally would therefore not make documents
			// Pro-only; it would take away files people already had. So the page
			// exists when Pro can show documents, OR when the site has legacy
			// documents that would otherwise be unreachable.
			'mvs_page_explore_documents' => array(
				'title'     => 'Explore Documents',
				'slug'      => 'explore-document',
				'shortcode' => '[mvs_documents]',
			),
		);

		if ( ! self::documents_page_needed() ) {
			unset( $pages['mvs_page_explore_documents'] );
		}

		return $pages;
	}

	/**
	 * Create the default frontend pages for Explore, Dashboard, and Upload.
	 *
	 * Pages are only created when the stored option is missing or points to a
	 * non-existent page, so re-activation is safely idempotent.
	 *
	 * The three pages match the canonical slot map in
	 * `Core\SettingsHelper::PAGE_SLOT_OPTIONS` (`dashboard` / `explore` /
	 * `upload`). Site owners must NOT see blank/zero defaults that require
	 * manual configuration before the plugin's main UI surfaces work — these
	 * pages back the Explore feed, the per-user dashboard, and the front-end
	 * upload form respectively.
	 *
	 * Public so the run-setup ability creates missing pages the same way.
	 */
	public static function create_pages(): void {
		// Menus with "Automatically add new top-level pages" enabled
		// (nav_menu_options auto_add) grab every published page via
		// _wp_auto_add_pages_to_menu on transition_post_status. Detach it
		// while we create OUR pages so activating the plugin never edits the
		// site's navigation (reported: plugin "added pages directly in menu").
		// Re-attached after the loop; admins add the pages to menus themselves.
		$auto_add_detached = remove_action( 'transition_post_status', '_wp_auto_add_pages_to_menu', 10 );

		$pages = self::page_definitions();

		foreach ( $pages as $option_key => $page_data ) {

			// 1. If the option already points to a live page with our shortcode, nothing to do.
			$existing_id = (int) get_option( $option_key );
			if ( $existing_id > 0 && 'publish' === get_post_status( $existing_id ) ) {
				if ( self::page_has_shortcode( $existing_id, $page_data['shortcode'] ) ) {
					continue;
				}
			}

			// 2 and 3 adopt an existing page ONLY when it already carries our
			// shortcode. Matching on slug or title alone took over an owner's own
			// page that happened to be called "My Media" and pointed the plugin
			// at content it cannot render.

			// 2. Try to find an existing published page with the expected slug.
			$found = get_page_by_path( $page_data['slug'], OBJECT, 'page' );
			if ( $found && 'publish' === $found->post_status && self::page_has_shortcode( $found->ID, $page_data['shortcode'] ) ) {
				update_option( $option_key, $found->ID );
				continue;
			}

			// 3. Try to find an existing published page by title (handles slug variants like my-media-2).
			$by_title_query = new \WP_Query(
				array(
					'post_type'              => 'page',
					'title'                  => $page_data['title'],
					'post_status'            => 'publish',
					'posts_per_page'         => 1,
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$by_title       = $by_title_query->have_posts() ? $by_title_query->posts[0] : null;
			if ( $by_title && 'publish' === $by_title->post_status && self::page_has_shortcode( $by_title->ID, $page_data['shortcode'] ) ) {
				update_option( $option_key, $by_title->ID );
				continue;
			}

			// 4. No existing page found — create one with an explicit slug.
			$content = '<!-- wp:shortcode -->' . $page_data['shortcode'] . '<!-- /wp:shortcode -->';
			$page_id = wp_insert_post(
				array(
					'post_title'     => $page_data['title'],
					'post_name'      => $page_data['slug'],
					'post_content'   => $content,
					'post_status'    => 'publish',
					'post_type'      => 'page',
					'comment_status' => 'closed',
				)
			);

			if ( $page_id && ! is_wp_error( $page_id ) ) {
				update_option( $option_key, $page_id );
			}
		}

		if ( $auto_add_detached ) {
			add_action( 'transition_post_status', '_wp_auto_add_pages_to_menu', 10, 3 );
		}
	}

	/**
	 * Whether a page's content carries the given shortcode's tag.
	 *
	 * Matches the tag, not the exact string, so pages created by older releases
	 * with attributes (`[mvs_gallery columns="3"]`) still count as ours.
	 * has_shortcode() cannot be used: shortcodes are not registered yet when the
	 * activation hook runs.
	 *
	 * @param int    $page_id   Page ID.
	 * @param string $shortcode Shortcode as written, e.g. `[mvs_gallery]`.
	 * @return bool
	 */
	private static function page_has_shortcode( int $page_id, string $shortcode ): bool {
		$tag = trim( $shortcode, '[]' );

		return 1 === preg_match( '/\[' . preg_quote( $tag, '/' ) . '[\s\]\/]/', (string) get_post_field( 'post_content', $page_id ) );
	}

	/**
	 * Add .htaccess and index.php to the upload directory to prevent direct browsing.
	 */
	private static function protect_upload_directory(): void {
		$upload_dir = wp_upload_dir();
		$mvs_dir    = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/';

		if ( ! wp_mkdir_p( $mvs_dir ) ) {
			return;
		}

		\WPMediaVerse\Services\DirectDelivery::ensure_htaccess( $mvs_dir );

		$index = $mvs_dir . 'index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Set default option values.
	 */
	private static function set_defaults(): void {
		$defaults = array(
			// General.
			'mvs_max_upload_size'     => SettingsHelper::default_max_upload_size(),
			// PDF dropped from default in 1.2.3 — see SettingsRegistrar::DEFAULT_ALLOWED_FILE_TYPES note.
			'mvs_allowed_file_types'  => SettingsHelper::DEFAULT_ALLOWED_FILE_TYPES,
			// Members Only on a private community: public files are reachable by
			// anyone with the address. Only written when the
			// option is missing, so an owner's saved choice is never replaced.
			'mvs_default_privacy'     => \WPMediaVerse\Admin\PrivateCommunityDefault::default_privacy(),
			'mvs_duplicate_action'    => 'warn',
			'mvs_strip_exif'          => true,
			'mvs_storage_driver'      => 'local',
			// AI cost guardrails.
			// Conservative monthly cap so a fresh install can never silently
			// run an unbounded OpenAI bill. Site owners who want unlimited
			// spend can set this to 0 in the AI settings tab — that intent is
			// then explicit and recorded in wp_options. add_option() below
			// only inserts when the row is missing, so existing installs that
			// already chose 0 (or any other value) are not overwritten.
			'mvs_ai_monthly_budget'   => 10,
			// Watermark (Pro controls the UI; free seeds defaults).
			'mvs_watermark_enabled'   => false,
			'mvs_watermark_apply'     => 'all',
			'mvs_watermark_type'      => 'text',
			'mvs_watermark_text'      => get_bloginfo( 'name' ),
			'mvs_watermark_image_id'  => 0,
			'mvs_watermark_position'  => 'bottom-right',
			'mvs_watermark_opacity'   => 40,
			'mvs_watermark_font_size' => 24,
			'mvs_watermark_color'     => '#ffffff',
		);

		foreach ( $defaults as $key => $value ) {
			if ( false === get_option( $key ) ) {
				add_option( $key, $value );
			}
		}

		// Filename strategy — hashed is the default for NEW uploads on every
		// install since 1.6.0 (fresh AND upgrade). Original client filenames in
		// the media URL are an info-leak + enumeration vector. Existing on-disk files are NEVER renamed; only the
		// strategy applied to new uploads changes. `add_option` no-ops on
		// existing keys, so a site that previously persisted
		// 'original_sanitized' keeps its explicit choice. Sites that want
		// readable filenames restore the old default with one line:
		// add_filter( 'mvs_filename_strategy_upgrade_default', fn() => 'original_sanitized' );
		// or force it for every upload via the 'mvs_filename_strategy' filter.
		if ( false === get_option( \WPMediaVerse\Services\FilenameStrategy::SETTING ) ) {
			add_option(
				\WPMediaVerse\Services\FilenameStrategy::SETTING,
				\WPMediaVerse\Services\FilenameStrategy::effective_default()
			);
		}
	}
}
