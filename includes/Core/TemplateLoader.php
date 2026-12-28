<?php
/**
 * Template loader.
 *
 * Serves media pages via rewrite rules + template_redirect.
 * Albums/Collections still use CPT template filters.
 * Themes can override by placing templates in a wpmediaverse/ directory.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

use WPMediaVerse\Repository\MediaRepository;

/**
 * Handles template loading with theme override support.
 */
class TemplateLoader {

	/**
	 * Template directory name in themes.
	 *
	 * @var string
	 */
	const THEME_DIR = 'wpmediaverse';

	/**
	 * Paths the My Media page used to live at, newest first (max 5).
	 *
	 * @since 2.6.0
	 *
	 * @var string
	 */
	const OLD_DASHBOARD_PATHS_OPTION = 'mvs_dashboard_old_paths';

	/**
	 * Ask for the rewrite rules to be rebuilt on the next request.
	 *
	 * @since 2.6.0
	 */
	public static function queue_rewrite_flush(): void {
		set_transient( 'mvs_flush_rewrite', true );
	}

	/**
	 * Rebuild the rules when the My Media page's path changes.
	 *
	 * Its path is its slug plus every ancestor's, so a change to the page OR to
	 * any page above it moves the dashboard.
	 *
	 * @since 2.6.0
	 *
	 * @param int      $post_id Updated post.
	 * @param \WP_Post $after   Post after the update.
	 * @param \WP_Post $before  Post before the update.
	 */
	public static function flush_when_dashboard_path_changes( int $post_id, $after, $before ): void {
		$dashboard = (int) get_option( 'mvs_page_dashboard', 0 );
		if ( ! $dashboard || 'page' !== $after->post_type ) {
			return;
		}

		if ( $post_id !== $dashboard && ! in_array( $post_id, get_post_ancestors( $dashboard ), true ) ) {
			return;
		}

		if ( $after->post_name !== $before->post_name || (int) $after->post_parent !== (int) $before->post_parent ) {
			self::queue_rewrite_flush();

			// Remember where the page used to live, the way WordPress remembers
			// a post's old slug, so links saved elsewhere (a nav menu, a
			// bookmark) still reach their section.
			// ponytail: an ANCESTOR's rename is not recorded (core does not
			// either); add it if owners hit it.
			if ( $post_id === $dashboard ) {
				$old  = ( $before->post_parent ? get_page_uri( (int) $before->post_parent ) . '/' : '' ) . $before->post_name;
				$list = array_values( array_diff( (array) get_option( self::OLD_DASHBOARD_PATHS_OPTION, array() ), array( $old, get_page_uri( $dashboard ) ) ) );
				array_unshift( $list, $old );
				update_option( self::OLD_DASHBOARD_PATHS_OPTION, array_slice( $list, 0, 5 ), false );
			}
		}
	}

	/**
	 * 301 a request for an old My Media path to the page's current path.
	 *
	 * Only a request that is about to 404 is touched, so a page that now owns
	 * the old address always wins.
	 *
	 * @since 2.6.0
	 */
	public function redirect_old_dashboard_path(): void {
		if ( ! is_404() ) {
			return;
		}

		$dashboard = (int) get_option( 'mvs_page_dashboard', 0 );
		$old_paths = (array) get_option( self::OLD_DASHBOARD_PATHS_OPTION, array() );
		if ( ! $dashboard || ! $old_paths ) {
			return;
		}

		$request = trim( (string) ( $GLOBALS['wp']->request ?? '' ), '/' );
		foreach ( $old_paths as $old ) {
			$old = trim( (string) $old, '/' );
			if ( '' === $old || ( $request !== $old && 0 !== strpos( $request, $old . '/' ) ) ) {
				continue;
			}

			$url = home_url( user_trailingslashit( get_page_uri( $dashboard ) . substr( $request, strlen( $old ) ) ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET state carried over.
			$query = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
			wp_safe_redirect( $query ? add_query_arg( urlencode_deep( $query ), $url ) : $url, 301 );
			exit;
		}
	}

	/**
	 * Send /media/ to the owner's Explore page when one is mapped.
	 *
	 * Mapping a page as Explore left /media/ live as a second, indexable copy
	 * of the same archive. The owner's page wins; paging
	 * and the query string (search, tag, type) carry over. Unmapped sites keep
	 * /media/ as Explore. Singles stay at /media/<slug>/.
	 *
	 * @since 2.6.0
	 */
	public function redirect_archive_to_explore_page(): void {
		if ( ! get_query_var( 'mvs_media_archive' ) ) {
			return;
		}

		$page = (int) get_option( 'mvs_page_explore', 0 );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return;
		}

		/**
		 * Whether /media/ redirects to the mapped Explore page.
		 *
		 * Return false to keep /media/ serving Explore alongside the mapped page.
		 *
		 * @since 2.6.0
		 *
		 * @param bool $redirect Default true.
		 * @param int  $page     Mapped Explore page id.
		 */
		if ( ! apply_filters( 'mvs_redirect_media_archive_to_explore_page', true, $page ) ) {
			return;
		}

		$url   = (string) get_permalink( $page );
		$paged = (int) get_query_var( 'paged' );
		if ( $paged > 1 ) {
			$url = get_option( 'permalink_structure' )
				? trailingslashit( $url ) . user_trailingslashit( 'page/' . $paged, 'paged' )
				: add_query_arg( 'paged', $paged, $url );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only GET filters carried to the new address.
		$query = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		// `s` would turn the page into the site's own search; Explore reads `q`.
		if ( isset( $query['s'] ) ) {
			$query[ TemplateHelpers::EXPLORE_SEARCH_PARAM ] = $query['s'];
			unset( $query['s'] );
		}
		if ( $query ) {
			$url = add_query_arg( urlencode_deep( $query ), $url );
		}

		wp_safe_redirect( $url, 301 );
		exit;
	}

	/**
	 * Initialize template hooks.
	 */
	public function init(): void {
		// Rewrite rules for media pages (no CPT needed).
		add_action( 'init', array( $this, 'register_rewrite_rules' ) );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );

		// The dashboard rules are built from the mapped page's path, so mapping
		// another page, renaming it or moving it under a parent must rebuild them.
		add_action( 'add_option_mvs_page_dashboard', array( self::class, 'queue_rewrite_flush' ) );
		add_action( 'update_option_mvs_page_dashboard', array( self::class, 'queue_rewrite_flush' ) );
		add_action( 'post_updated', array( self::class, 'flush_when_dashboard_path_changes' ), 10, 3 );
		add_action( 'template_redirect', array( $this, 'redirect_old_dashboard_path' ), 4 );

		// Send off-site sections to where they actually live. Before
		// load_media_templates, or the dead panel renders first.
		add_action( 'template_redirect', array( $this, 'redirect_offsite_section' ), 4 );

		// One Explore address: a mapped Explore page replaces /media/.
		add_action( 'template_redirect', array( $this, 'redirect_archive_to_explore_page' ), 4 );

		// The member's drive has one home: the dashboard's documents section.
		add_action( 'template_redirect', array( $this, 'redirect_legacy_drive_query' ), 4 );

		// Serve media templates via template_redirect.
		add_action( 'template_redirect', array( $this, 'load_media_templates' ), 5 );

		// Prevent WordPress from redirecting our /media/{slug}/ URLs to
		// attachment file URLs when slug matches a WP attachment post.
		add_filter( 'redirect_canonical', array( $this, 'prevent_attachment_redirect' ), 10, 2 );

		// A hidden album or collection has no oEmbed card: core's embed route and the editor's Embed block ask this.
		add_filter( 'oembed_request_post_id', array( $this, 'hide_private_embed' ) );
		// An embed WordPress saved before the album went hidden: core keeps serving that copy, so check it when drawn.
		add_filter( 'embed_oembed_html', array( $this, 'hide_saved_private_embed' ), 10, 2 );

		// Stop core soft-404ing our virtual routes before we render them.
		add_filter( 'pre_handle_404', array( $this, 'prevent_virtual_route_404' ), 10, 2 );

		// Give a virtual route the Explore page as its WordPress identity, before any template_redirect gate.
		add_action( 'wp', array( $this, 'align_route_identity' ) );

		// CPT template filters — albums and collections only.
		add_filter( 'single_template', array( $this, 'load_single_template' ) );
		add_filter( 'archive_template', array( $this, 'load_archive_template' ) );
		add_filter( 'taxonomy_template', array( $this, 'load_taxonomy_template' ) );
		add_filter( '404_template', array( $this, 'load_unknown_term_template' ) );

		// Own the page layout for the pages THIS plugin created, so a member's
		// media library is not rendered beside the theme's blog sidebar. Each of
		// the three Wbcom themes removes the sidebar its own way — we use the
		// theme's mechanism, not a bare wrapper that discards the theme's shell:
		//
		// - BuddyX / BuddyX-Pro map the page to a no-sidebar page template.
		// That is a persisted page attribute (visible + editable in the block
		// editor as "Template: Page No Sidebar"), synced below.
		// - Reign reads its layout from post-meta, stamped by sync_app_page_templates().
		// - Any other theme falls through to use_app_template()'s bare shell.

		// Keep the page-template attribute in step with the active theme: stamp it
		// when switching to a theme that ships a no-sidebar template, clear a stale
		// one when switching to a theme that doesn't. Also runs once on upgrade to
		// backfill pages created before this existed.
		add_action( 'after_switch_theme', array( self::class, 'sync_app_page_templates' ) );
		add_action( 'init', array( self::class, 'maybe_backfill_app_page_templates' ), 20 );

		// Fallback only: a theme with no no-sidebar page template and not Reign.
		add_filter( 'template_include', array( $this, 'use_app_template' ), 99 );

		// Render whatever load_media_templates() resolved at priority 5.
		add_filter( 'template_include', array( $this, 'use_resolved_template' ), 100 );

		// Body class signal for BuddyX and other themes.
		add_action( 'wp', array( $this, 'maybe_add_mvs_body_class' ) );

		// Populate the client-nav deny-list with routes that require a full-load.
		add_filter( 'mvs_client_nav_deny_paths', array( $this, 'add_deny_paths' ), 10, 1 );
	}

	/**
	 * Append Free plugin routes to the client-nav deny-list.
	 *
	 * These are URL path prefixes. The navigate action prefix-matches
	 * `link.pathname` against this list and falls back to a full browser
	 * navigation for matched paths (needed for routes that use polling,
	 * typeahead, or file-upload on first load).
	 *
	 * Merged into the incoming $paths array; never overwrites it.
	 * Pro appends competition routes on top via a higher-priority callback.
	 *
	 * @param string[] $paths Existing deny-path prefixes.
	 * @return string[]
	 */
	public function add_deny_paths( array $paths ): array {
		// Fixed rewrite-based routes that must always full-load.
		$fixed = array(
			'/' . Plugin::messages_slug() . '/', // Messaging: polling, typeahead, file-upload.
			'/media/edit-profile/', // Profile-edit composer form.
			'/album/',          // Album CPT single (rewrite slug = 'album').
			// wp-admin is never a front page: an admin-post link (Cancel deletion) does its work and redirects.
			(string) wp_parse_url( admin_url( '/' ), PHP_URL_PATH ),
		);

		// Mapped-page routes: resolve the WP page permalink to a path so
		// admin-renamed slugs stay correct without touching the deny-list.
		$mapped_options = array(
			'mvs_page_upload',
			'mvs_page_dashboard',
		);

		$mapped = array();
		foreach ( $mapped_options as $option ) {
			$page_id = (int) get_option( $option, 0 );
			if ( $page_id <= 0 ) {
				continue;
			}
			$permalink = get_permalink( $page_id );
			if ( ! $permalink ) {
				continue;
			}
			$path = wp_parse_url( $permalink, PHP_URL_PATH );
			if ( $path && '/' !== $path ) {
				$mapped[] = $path;
			}
		}

		$merged = array_merge( $paths, $fixed, $mapped );
		// Deduplicate and remove empties.
		$merged = array_values( array_unique( array_filter( $merged ) ) );

		return $merged;
	}

	/**
	 * Register rewrite rules for media pages.
	 *
	 * Routes:
	 *   /media/                          — Explore (archive)
	 *   /media/page/{n}/                 — Explore paginated
	 *   /media/{slug}/                   — Single media item (by slug)
	 *   /media/{id}/                     — Single media item (by numeric ID)
	 *   /media/@{username}/              — User profile media
	 *   /media/@{username}/page/{n}/     — User profile paginated
	 *   /media/edit-profile/             — Profile edit
	 */
	public function register_rewrite_rules(): void {
		// The member's documents, as a real path.
		//
		// `/my-media/?drive=my-drive&folder=69#documents` was three mechanisms
		// doing one job: a query var left over from when the drive lived on the
		// public page, a raw database id, and a hash the server never sees. A
		// folder id in a URL is also a number a member can edit — the guard
		// refuses it, but offering it at all invites the attempt.
		//
		// `/my-media/documents/contracts/2026/` instead: the path IS the folder
		// path, it survives being shared, and the server can render the right
		// folder on first paint rather than after JavaScript runs.
		$mvs_dashboard = (int) get_option( 'mvs_page_dashboard', 0 );

		if ( $mvs_dashboard ) {
			// The page's full PATH, not its post_name: as a child page it lives at
			// parent/my-media/, and a rule built from `my-media` never matched, so
			// every section 404'd.
			$mvs_dashboard_slug = get_page_uri( $mvs_dashboard );

			if ( $mvs_dashboard_slug ) {
				// RESERVED SEGMENTS FIRST. `documents/(.+?)` below matches any path,
				// so a view living at `documents/shared/` has to be declared ahead of
				// it — otherwise the drive spends the request hunting for a folder
				// called "shared", fails to find one, and falls back to the root,
				// which a member reads as the tab doing nothing at all.
				//
				// These exist because ONE LIST PER URL: the shared listing needs its
				// own address so it can carry its own `page/N/` without colliding
				// with the drive's. Two lists on one URL cannot both paginate.
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/shared/page/([0-9]+)/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_show=shared&mvs_doc_page=$matches[1]',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/shared/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_show=shared',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/trash/page/([0-9]+)/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_show=trash&mvs_doc_page=$matches[1]',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/trash/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_show=trash',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/page/([0-9]+)/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_page=$matches[1]',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/(.+?)/page/([0-9]+)/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_path=$matches[1]&mvs_doc_page=$matches[2]',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/(.+?)/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1&mvs_doc_path=$matches[1]',
					'top'
				);
				add_rewrite_rule(
					'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/documents/?$',
					'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_doc_view=1',
					'top'
				);

				// Every other section gets a URL too. A section that exists only
				// as JavaScript state cannot be linked, bookmarked or returned
				// to — and "send me your albums" is a thing people say.
				//
				// Built FROM THE REGISTRY rather than from a literal list. The
				// literal said `media|albums|favorites|collections|challenges|
				// battles|tournaments`, while `DashboardSections::url()` builds
				// `/my-media/<slug>/` for whatever is declared — so declaring a
				// section through the documented filter produced a rail item
				// linking to a 404, and the registry's whole promise is that
				// declaring a section is all you do. `documents` only escaped it
				// by owning separate rewrites for its folder paths.
				//
				// Rewrites are cached in the `rewrite_rules` option, so a plugin
				// that adds a section must flush on activation — as Pro already
				// does for its own document paths.
				$mvs_section_slugs = array_map(
					static fn( $slug ) => preg_quote( $slug, '/' ),
					\WPMediaVerse\Core\DashboardSections::slugs()
				);

				if ( $mvs_section_slugs ) {
					add_rewrite_rule(
						'^' . preg_quote( (string) $mvs_dashboard_slug, '/' ) . '/(' . implode( '|', $mvs_section_slugs ) . ')/?$',
						'index.php?pagename=' . $mvs_dashboard_slug . '&mvs_section=$matches[1]',
						'top'
					);
				}
			}
		}

		// Media archive (explore).
		add_rewrite_rule(
			'^media/page/([0-9]+)/?$',
			'index.php?mvs_media_archive=1&paged=$matches[1]',
			'top'
		);
		add_rewrite_rule(
			'^media/?$',
			'index.php?mvs_media_archive=1',
			'top'
		);

		// Profile edit — must be before slug rule to avoid being caught as a media slug.
		add_rewrite_rule(
			'^media/edit-profile/?$',
			'index.php?mvs_edit_profile=1',
			'top'
		);

		// User profile: /media/@{username}/.
		add_rewrite_rule(
			'^media/@([^/]+)/page/([0-9]+)/?$',
			'index.php?mvs_profile_user=$matches[1]&paged=$matches[2]',
			'top'
		);
		add_rewrite_rule(
			'^media/@([^/]+)/?$',
			'index.php?mvs_profile_user=$matches[1]',
			'top'
		);

		// Single media by slug (non-numeric) must be the LAST rule so it does not catch these paths.
		/**
		 * Filters the sub-paths under /media/ that are not media slugs.
		 *
		 * Pro and other plugins add their own /media/{feature}/ pages here so the single-media
		 * route does not catch them.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $paths Default: the built-in reserved paths.
		 */
		$reserved = apply_filters(
			'mvs_reserved_media_paths',
			array(
				'battles',
				'challenges',
				'tournaments',
				'leaderboard',
				'edit-profile',
				'page',
			)
		);
		$exclude  = implode( '|', array_map( static fn( $p ) => preg_quote( $p, '#' ), $reserved ) );
		add_rewrite_rule(
			'^media/(?!' . $exclude . '/)([a-z0-9][a-z0-9_\-]*)/?$',
			'index.php?mvs_media_slug=$matches[1]',
			'top'
		);
	}

	/**
	 * Register custom query variables.
	 *
	 * @param string[] $vars Existing query vars.
	 * @return string[]
	 */
	public function register_query_vars( array $vars ): array {
		// The member's documents view and the folder path within it.
		$vars[] = 'mvs_doc_view';
		$vars[] = 'mvs_doc_path';
		$vars[] = 'mvs_doc_page';
		$vars[] = 'mvs_doc_show';
		$vars[] = 'mvs_section';

		$vars[] = 'mvs_media_archive';
		$vars[] = 'mvs_media_slug';
		$vars[] = 'mvs_profile_user';
		$vars[] = 'mvs_edit_profile';
		return $vars;
	}

	/**
	 * Prevent WordPress canonical redirect on MVS media URLs.
	 *
	 * When a media slug matches a WP attachment post, WordPress tries to
	 * redirect /media/{slug}/ to the raw file URL. This filter cancels
	 * that redirect when our custom query vars are active.
	 *
	 * The short address of an album or collection (/?p=ID) is a 404 that WordPress
	 * sends on to the page with the name in it. A visitor who may not open the item
	 * gets no redirect, so the name stays hidden, as on the page itself.
	 *
	 * @param string $redirect_url The canonical URL WordPress wants to redirect to.
	 * @param string $requested_url The original requested URL.
	 * @return string|false The redirect URL, or false to cancel.
	 */
	public function prevent_attachment_redirect( $redirect_url, $requested_url ) {
		if ( self::is_virtual_route() ) {
			return false;
		}
		$post_id = (int) max( get_query_var( 'p' ), get_query_var( 'page_id' ), get_query_var( 'attachment_id' ) );
		if ( self::is_hidden_space( $post_id, false ) ) {
			return false;
		}
		return $redirect_url;
	}

	/**
	 * Give core's oEmbed no post for an album or collection a signed-out visitor may not see, so it answers 404.
	 *
	 * Asked as a visitor, never as the current user: WordPress saves an embed's HTML with the post that links to
	 * it and shows that copy to every reader, so an owner's or admin's answer would leak the name to all of them.
	 *
	 * @param int $post_id The post core resolved from the embed URL.
	 * @return int The post ID, or 0 when it is hidden.
	 */
	public function hide_private_embed( $post_id ) {
		return self::is_hidden_space( (int) $post_id, true ) ? 0 : $post_id;
	}

	/**
	 * Draw a plain link instead of a saved or fresh embed card of a hidden album or collection on this site.
	 *
	 * WordPress serves an embed it saved with a post for as long as the post is not re-saved, and keeps that copy
	 * even when a new answer fails. Checking at draw time hides an old card at once and changes no stored row, so
	 * the card comes back if the item is made public again.
	 *
	 * @param string|false $html The embed HTML.
	 * @param string       $url  The embedded address.
	 * @return string|false
	 */
	public function hide_saved_private_embed( $html, $url ) {
		static $post_ids = array();

		// Same host test as core's own embeds: any letter case, a leading www. optional.
		$host = static function ( $address ): string {
			return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( (string) $address, PHP_URL_HOST ) ) );
		};
		if ( ! is_string( $url ) || '' === $host( $url ) || $host( $url ) !== $host( home_url() ) ) {
			return $html; // Other sites (YouTube and the like) cost nothing.
		}
		$parts = wp_parse_url( $url );
		if ( ! isset( $post_ids[ $url ] ) ) {
			// Every item the address names: an album or collection form (read by slug, which url_to_postid() cannot
			// do) and core's own lookup on the site's host (url_to_postid() compares hosts case-sensitively). An
			// address can name several, so each is checked and none overrides another.
			$site_root        = (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url() );
			$post_ids[ $url ] = array_merge(
				self::spaces_from_address( $parts ),
				array( url_to_postid( $site_root . ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' ) ) )
			);
		}
		// Only IDs are cached: privacy can change mid-request. An album or collection reference that matches no item
		// (renamed, trashed) and an ID whose post was deleted may still carry a saved name.
		$hidden = false;
		foreach ( $post_ids[ $url ] as $id ) {
			if ( -1 === $id || ( $id > 0 && ( ! get_post( $id ) || self::is_hidden_space( $id, true ) ) ) ) {
				$hidden = true;
				break;
			}
		}
		return $hidden ? sprintf( '<a href="%1$s">%1$s</a>', esc_url( $url ) ) : $html;
	}

	/**
	 * Every album and collection an address names, by ?mvs_album= / ?mvs_collection= or by the permalink base.
	 *
	 * @param array<string, string>|false $parts The address, split by wp_parse_url().
	 * @return int[] Post IDs, with -1 for each reference that matches no item; empty for any other address.
	 */
	private static function spaces_from_address( $parts ): array {
		if ( ! is_array( $parts ) ) {
			return array();
		}
		$home_path = trailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		$path      = (string) ( $parts['path'] ?? '' );
		wp_parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$ids = array();
		foreach ( array( 'mvs_album', 'mvs_collection' ) as $type ) {
			$object = get_post_type_object( $type );
			if ( ! $object ) {
				continue;
			}
			$slugs  = array();
			$prefix = is_array( $object->rewrite ) ? $home_path . trim( (string) $object->rewrite['slug'], '/' ) . '/' : '';
			if ( is_string( $object->query_var ) && isset( $query[ $object->query_var ] ) ) {
				$slugs[] = is_scalar( $query[ $object->query_var ] ) ? (string) $query[ $object->query_var ] : '';
			}
			if ( '' !== $prefix && 0 === stripos( $path, $prefix ) ) {
				$slugs[] = trim( substr( $path, strlen( $prefix ) ), '/' );
			}
			foreach ( $slugs as $slug ) {
				// An array, or core adds attachments to the lookup.
				$post  = '' !== $slug ? get_page_by_path( $slug, OBJECT, array( $type ) ) : null;
				$ids[] = $post instanceof \WP_Post && $type === $post->post_type ? (int) $post->ID : -1;
			}
		}
		return $ids;
	}

	/**
	 * Is this an album or collection that must not be shown?
	 *
	 * @param int  $post_id    Post ID.
	 * @param bool $as_visitor Answer for a signed-out visitor instead of the current user.
	 * @return bool
	 */
	private static function is_hidden_space( int $post_id, bool $as_visitor ): bool {
		if ( ! $post_id || ! in_array( get_post_type( $post_id ), array( 'mvs_album', 'mvs_collection' ), true ) ) {
			return false;
		}
		// A private community lets no signed-out visitor in; its own can_access answer is about the current user.
		$community_closed = $as_visitor
			/** This filter is documented in includes/REST/CommunityPrivacyGate.php */
			? (bool) apply_filters( 'mvs_rest_require_auth', false, null )
			: \WPMediaVerse\REST\CommunityPrivacyGate::is_closed_to_visitor();
		return $community_closed
			|| ! Plugin::container()->get( 'privacy' )->can_view( $post_id, $as_visitor ? 0 : get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT );
	}

	/**
	 * Is the current request one of our virtual routes?
	 *
	 * @return bool
	 */
	public static function is_virtual_route(): bool {
		foreach ( Plugin::virtual_route_vars() as $var ) {
			// Messages is not ours when BuddyNext draws the inbox, or a page at all while messaging is off.
			/** This filter is documented in includes/Core/Plugin.php */
			if ( get_query_var( $var ) && ( 'mvs_messages_page' !== $var || ( Plugin::messaging_enabled() && ! apply_filters( 'mvs_buddynext_active', false ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stop WordPress marking our virtual routes as 404 before we render them.
	 *
	 * `WP::handle_404()` runs on the `wp` action and 404s any request whose main
	 * query found no posts. Our virtual pages have no posts by design — the
	 * content comes from our own tables — so every page beyond the first
	 * (`/media/page/2/`, `/media/@user/page/2/`) was served as a soft-404: the
	 * correct page, correct title, correct items, under HTTP 404.
	 *
	 * render_template() already tried to heal this by calling status_header(200),
	 * but it runs on template_redirect — long after `wp` — and its "never
	 * downgrade an explicit 4xx" guard could not tell core's incidental 404 from
	 * a deliberate 403 set by the members-only gate, so it correctly refused to
	 * touch either. Preventing the 404 at source fixes the cause instead of
	 * fighting the symptom, and leaves that guard doing exactly its intended job:
	 * a real 403 still survives to the response.
	 *
	 * Soft-404s deindex paginated archives and make caches and CDNs skip the
	 * page, so on a 60-item library only page 1 was reachable to search engines.
	 *
	 * @since 2.3.0
	 *
	 * @param bool      $preempt  Whether to short-circuit core's 404 handling.
	 * @param \WP_Query $wp_query The query that triggered the check.
	 * @return bool
	 */
	public function prevent_virtual_route_404( $preempt, $wp_query ) {
		if ( $preempt ) {
			return $preempt;
		}

		// Only the main query, and only our own routes.
		if ( ! $wp_query instanceof \WP_Query || ! $wp_query->is_main_query() ) {
			return $preempt;
		}

		return self::is_virtual_route() ? true : $preempt;
	}

	/**
	 * Make a virtual route read as the mapped Explore page, and point SEO output at the route.
	 *
	 * A virtual route has no post, so every WordPress conditional is false. Divi's Theme Builder resolves its
	 * header and footer from the main query and gives up on a request it cannot classify, so the site's global
	 * header and footer vanished on single media, profiles and Messages. With the Explore page as the queried
	 * object the route is a singular page: builders apply their site-wide layouts, themes read their per-page
	 * layout from that page, and MediaVerse still renders the content. BuddyNext's hub routes do the same
	 * (PageRouter::align_hub_page_conditionals()), so both plugins answer builders one way.
	 *
	 * Runs on `wp`, before any template_redirect gate reads the conditionals.
	 *
	 * @since 2.8.0
	 */
	public function align_route_identity(): void {
		if ( is_admin() || ! self::is_virtual_route() ) {
			return;
		}

		// SEO plugins and core describe the route, not the page behind it.
		$request   = isset( $GLOBALS['wp']->request ) ? (string) $GLOBALS['wp']->request : '';
		$canonical = home_url( user_trailingslashit( $request ) );
		$url_cb    = static function () use ( $canonical ) {
			return $canonical;
		};
		add_filter( 'get_canonical_url', $url_cb, 20 );
		add_filter( 'wpseo_canonical', $url_cb, 20 );
		add_filter( 'wpseo_opengraph_url', $url_cb, 20 );
		add_filter( 'rank_math/frontend/canonical', $url_cb, 20 );
		foreach ( array( 'wpseo_title', 'wpseo_opengraph_title', 'wpseo_twitter_title', 'rank_math/frontend/title', 'rank_math/opengraph/facebook/og_title', 'rank_math/opengraph/twitter/twitter_title' ) as $mvs_title_hook ) {
			add_filter( $mvs_title_hook, array( self::class, 'route_seo_title' ), 20 );
		}
		$route_title = static function ( $title ) {
			return self::route_seo_title( $title );
		};
		self::feed_other_seo_plugins(
			array(
				'title'    => $route_title,
				'og_title' => $route_title,
				'url'      => $canonical,
			),
			20
		);
		// A route has no posts in the main query; The SEO Framework reads that as an empty archive and noindexes it.
		add_filter( 'the_seo_framework_enable_noindex_no_posts', '__return_false' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );

		$page_id = SettingsHelper::get_page_id( 'explore' );
		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		if ( ! $page instanceof \WP_Post || 'publish' !== $page->post_status ) {
			self::refresh_rank_math();
			return;
		}

		global $wp_query;
		$wp_query->queried_object    = $page;
		$wp_query->queried_object_id = $page_id;
		$wp_query->is_page           = true;
		$wp_query->is_singular       = true;
		$wp_query->is_home           = false;
		if ( ! $wp_query->post instanceof \WP_Post ) {
			$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- singular readers (body_class, builders) need a post.
			$wp_query->post  = $page;
		}

		// An Explore page set as the front page would make every route the front page.
		if ( (int) get_option( 'page_on_front' ) === $page_id ) {
			add_filter( 'pre_option_page_on_front', '__return_zero' );
		}

		// The admin bar would offer to edit the Explore page from a media item.
		add_action(
			'admin_bar_menu',
			static function ( \WP_Admin_Bar $bar ): void {
				$bar->remove_node( 'edit' );
			},
			999
		);

		self::refresh_rank_math();
	}

	/**
	 * Whether an SEO plugin owns the head, so MediaVerse prints no social tags of its own.
	 *
	 * @since 2.8.0
	 *
	 * @return bool
	 */
	public static function seo_plugin_active(): bool {
		$active = defined( 'WPSEO_VERSION' )           // Yoast SEO.
			|| class_exists( 'RankMath' )              // Rank Math.
			|| defined( 'AIOSEO_VERSION' )             // All in One SEO.
			|| defined( 'SEOPRESS_VERSION' )           // SEOPress.
			|| defined( 'THE_SEO_FRAMEWORK_VERSION' ); // The SEO Framework.

		/**
		 * Filters whether an SEO plugin owns the head on MediaVerse pages.
		 *
		 * True: MediaVerse prints no Open Graph or Twitter tags and hands the SEO plugin its
		 * values through that plugin's filters. False: MediaVerse prints its own tags.
		 *
		 * @since 2.8.0
		 *
		 * @param bool $active Whether a known SEO plugin is active.
		 */
		return (bool) apply_filters( 'mvs_seo_plugin_active', $active );
	}

	/**
	 * What a share preview of one media item shows.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $media      Media row.
	 * @param string              $media_type image, video, audio or document.
	 * @return array{title:string,description:string,image:string,url:string,type:string}
	 */
	private static function share_descriptor( array $media, string $media_type ): array {
		$description = isset( $media['description'] ) ? wp_strip_all_tags( (string) $media['description'] ) : '';
		if ( strlen( $description ) > 280 ) {
			$description = substr( $description, 0, 277 ) . '…';
		}

		// Signed for a visitor WITH the privacy check: a scraper is a visitor, and a
		// link signed past the check would open a non-public item to whoever copies it.
		$signed = Plugin::container()->get( 'signed_urls' );
		$image  = $signed ? (string) $signed->generate_thumbnail( (int) $media['media_id'], 0, 'large', 0, false ) : '';

		$types = array(
			'video' => 'video.other',
			'audio' => 'music.song',
		);

		return array(
			'title'       => (string) ( $media['title'] ? $media['title'] : __( 'Media', 'wpmediaverse' ) ),
			'description' => $description,
			'image'       => $image,
			'url'         => (string) Plugin::container()->get( 'media_repository' )->get_permalink( (int) $media['media_id'] ),
			'type'        => $types[ $media_type ] ?? 'article',
		);
	}

	/**
	 * Put an item's share preview in the head: through Yoast and Rank Math when one is active, else ours.
	 *
	 * Never removes another plugin's output. With an SEO plugin active it prints the tags and
	 * MediaVerse only hands over the item's values; with none, MediaVerse prints its own set.
	 *
	 * @since 2.8.0
	 *
	 * @param array{title:string,description:string,image:string,url:string,type:string} $d Share descriptor.
	 */
	public static function apply_share_meta( array $d ): void {
		if ( ! self::seo_plugin_active() ) {
			add_action(
				'wp_head',
				static function () use ( $d ): void {
					self::print_share_tags( $d );
				},
				5
			);
			return;
		}

		$values = array(
			'wpseo_opengraph_title'                       => $d['title'],
			'wpseo_twitter_title'                         => $d['title'],
			'rank_math/opengraph/facebook/og_title'       => $d['title'],
			'rank_math/opengraph/twitter/twitter_title'   => $d['title'],
			'wpseo_metadesc'                              => $d['description'],
			'wpseo_opengraph_desc'                        => $d['description'],
			'wpseo_twitter_description'                   => $d['description'],
			'rank_math/frontend/description'              => $d['description'],
			'rank_math/opengraph/facebook/og_description' => $d['description'],
			'rank_math/opengraph/twitter/twitter_description' => $d['description'],
			'wpseo_opengraph_type'                        => $d['type'],
			'rank_math/opengraph/type'                    => $d['type'],
		);
		foreach ( $values as $hook => $value ) {
			if ( '' !== $value ) {
				add_filter(
					$hook,
					static function () use ( $value ): string {
						return $value;
					},
					20
				);
			}
		}

		// Added before the page's own image is collected, so the item's image leads.
		$image = $d['image'];
		if ( '' !== $image ) {
			add_filter(
				'wpseo_add_opengraph_images',
				static function ( $images ) use ( $image ) {
					if ( is_object( $images ) && method_exists( $images, 'add_image_by_url' ) ) {
						$images->add_image_by_url( $image );
					}
					return $images;
				}
			);
			// Rank Math drops a URL with a query string or no image extension (a signed link) unless its
			// image filter supplied it, so the item's image goes through that filter: one image, the item's.
			foreach ( array( 'facebook', 'twitter' ) as $network ) {
				add_filter(
					"rank_math/opengraph/{$network}/image",
					static function () use ( $image ): string {
						return $image;
					}
				);
				add_filter(
					"rank_math/opengraph/{$network}/image_array",
					static function ( $attachment ) use ( $d ) {
						if ( is_array( $attachment ) && empty( $attachment['alt'] ) ) {
							$attachment['alt'] = $d['title'];
						}
						return $attachment;
					}
				);
				add_action(
					"rank_math/opengraph/{$network}/add_images",
					static function ( $images ): void {
						if ( is_object( $images ) && method_exists( $images, 'add_image' ) ) {
							$images->add_image();
						}
					}
				);
			}
		}

		self::feed_other_seo_plugins(
			array(
				'og_title'    => $d['title'],
				'description' => $d['description'],
				'image'       => $d['image'],
				'type'        => $d['type'],
			),
			20
		);
		self::refresh_rank_math();
	}

	/**
	 * Keep a gated page (the "log in to view" prompt) out of search: noindex, and no canonical or share link.
	 *
	 * With an SEO plugin active it prints the robots tag and MediaVerse hands it the values; with
	 * none, MediaVerse prints its own. Runs after align_route_identity()'s canonical filters.
	 *
	 * @since 2.8.0
	 */
	private static function apply_gated_meta(): void {
		add_filter( 'get_canonical_url', '__return_empty_string', 30 );

		if ( ! self::seo_plugin_active() ) {
			// Core's own robots tag, so the page carries one tag, not two.
			add_filter(
				'wp_robots',
				static function (): array {
					return array(
						'noindex'  => true,
						'nofollow' => true,
					);
				},
				30
			);
			return;
		}

		foreach ( array( 'wpseo_canonical', 'wpseo_opengraph_url', 'rank_math/frontend/canonical', 'rank_math/opengraph/url' ) as $hook ) {
			add_filter( $hook, '__return_empty_string', 30 );
		}
		add_filter(
			'wpseo_robots',
			static function (): string {
				return 'noindex, nofollow';
			},
			30
		);
		add_filter(
			'rank_math/frontend/robots',
			static function ( $robots ): array {
				return array_merge(
					(array) $robots,
					array(
						'index'  => 'noindex',
						'follow' => 'nofollow',
					)
				);
			},
			30
		);
		self::feed_other_seo_plugins(
			array(
				'url'     => '',
				'noindex' => true,
			),
			30
		);
		self::refresh_rank_math();
	}

	/**
	 * Hand All in One SEO, SEOPress and The SEO Framework a MediaVerse page's values.
	 *
	 * Each plugin keeps printing its own tags; MediaVerse only replaces the values, in the
	 * shape that plugin's filter takes. Keys, each optional: title (the title tag), og_title,
	 * description, image, type, url (canonical and og:url; '' removes both) and noindex.
	 * A title may be a Closure that receives the plugin's own value.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $v        Values.
	 * @param int                 $priority Filter priority.
	 */
	private static function feed_other_seo_plugins( array $v, int $priority ): void {
		// og:* and twitter:* values: null removes the tag.
		$tags = array();
		foreach ( array( 'og', 'twitter' ) as $net ) {
			if ( self::seo_has( $v, 'og_title' ) ) {
				$tags[ "{$net}:title" ] = static function ( $own ) use ( $v ) {
					return self::seo_value( $v, 'og_title', $own );
				};
			}
			if ( self::seo_has( $v, 'description' ) ) {
				$tags[ "{$net}:description" ] = (string) $v['description'];
			}
			if ( self::seo_has( $v, 'image' ) ) {
				$tags[ "{$net}:image" ] = (string) $v['image'];
			}
		}
		if ( self::seo_has( $v, 'type' ) ) {
			$tags['og:type'] = (string) $v['type'];
		}
		if ( self::seo_has( $v, 'url' ) ) {
			$tags['og:url'] = '' === $v['url'] ? null : (string) $v['url'];
		}

		self::feed_aioseo( $v, $tags, $priority );
		self::feed_seopress( $v, $tags, $priority );
		self::feed_the_seo_framework( $v, $tags, $priority );
	}

	/**
	 * A value for an SEO plugin: the string, or what a Closure makes of the plugin's own value.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $v   Values.
	 * @param string              $key Key.
	 * @param mixed               $own The plugin's own value.
	 */
	private static function seo_value( array $v, string $key, $own = '' ): string {
		return $v[ $key ] instanceof \Closure ? (string) $v[ $key ]( $own ) : (string) $v[ $key ];
	}

	/**
	 * Whether a value was given; an empty url means "remove", so it counts.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $v   Values.
	 * @param string              $key Key.
	 */
	private static function seo_has( array $v, string $key ): bool {
		return isset( $v[ $key ] ) && ( '' !== $v[ $key ] || 'url' === $key );
	}

	/**
	 * A social tag's value: the string, null to remove it, or what a Closure makes of the plugin's own.
	 *
	 * @since 2.8.0
	 *
	 * @param mixed $tag Tag value.
	 * @param mixed $own The plugin's own value.
	 * @return string|null
	 */
	private static function seo_tag_value( $tag, $own ) {
		return $tag instanceof \Closure ? (string) $tag( (string) $own ) : $tag;
	}

	/**
	 * All in One SEO: plain strings, and key => content arrays for the social tags.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $v        Values, as feed_other_seo_plugins() takes them.
	 * @param array<string,mixed> $tags     og:* and twitter:* values; null removes the tag.
	 * @param int                 $priority Filter priority.
	 */
	private static function feed_aioseo( array $v, array $tags, int $priority ): void {
		if ( self::seo_has( $v, 'title' ) ) {
			add_filter(
				'aioseo_title',
				static function ( $own ) use ( $v ) {
					return self::seo_value( $v, 'title', $own );
				},
				$priority
			);
		}
		if ( self::seo_has( $v, 'description' ) ) {
			add_filter(
				'aioseo_description',
				static function () use ( $v ) {
					return (string) $v['description'];
				},
				$priority
			);
		}
		if ( self::seo_has( $v, 'url' ) ) {
			add_filter(
				'aioseo_canonical_url',
				static function () use ( $v ) {
					return (string) $v['url'];
				},
				$priority
			);
		}
		foreach ( array(
			'aioseo_facebook_tags' => 'og:',
			'aioseo_twitter_tags'  => 'twitter:',
		) as $hook => $prefix ) {
			add_filter(
				$hook,
				static function ( $meta ) use ( $tags, $prefix ) {
					$meta = (array) $meta;
					foreach ( $tags as $key => $tag ) {
						if ( 0 !== strpos( $key, $prefix ) ) {
							continue;
						}
						if ( "{$prefix}image" === $key ) {
							unset( $meta['og:image:secure_url'], $meta['og:image:width'], $meta['og:image:height'] );
						}
						$tag = self::seo_tag_value( $tag, $meta[ $key ] ?? '' );
						if ( null === $tag ) {
							unset( $meta[ $key ] );
						} else {
							$meta[ $key ] = $tag;
						}
					}
					return $meta;
				},
				$priority
			);
		}
		if ( ! empty( $v['noindex'] ) ) {
			add_filter(
				'aioseo_robots_meta',
				static function ( $attributes ) {
					return array_merge(
						(array) $attributes,
						array(
							'noindex'  => 'noindex',
							'nofollow' => 'nofollow',
						)
					);
				},
				$priority
			);
		}
	}

	/**
	 * SEOPress: the title and description as text, every other value as its whole tag.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $v        Values, as feed_other_seo_plugins() takes them.
	 * @param array<string,mixed> $tags     og:* and twitter:* values; null removes the tag.
	 * @param int                 $priority Filter priority.
	 */
	private static function feed_seopress( array $v, array $tags, int $priority ): void {
		if ( self::seo_has( $v, 'title' ) ) {
			add_filter(
				'seopress_titles_title',
				static function ( $own ) use ( $v ) {
					return esc_html( self::seo_value( $v, 'title', $own ) ); // SEOPress prints this one as it is.
				},
				$priority
			);
		}
		if ( self::seo_has( $v, 'description' ) ) {
			add_filter(
				'seopress_titles_desc',
				static function () use ( $v ) {
					return (string) $v['description'];
				},
				$priority
			);
		}
		if ( self::seo_has( $v, 'url' ) ) {
			add_filter(
				'seopress_titles_canonical',
				static function () use ( $v ) {
					return '' === $v['url'] ? '' : '<link rel="canonical" href="' . esc_url( (string) $v['url'] ) . '" />' . "\n";
				},
				$priority
			);
		}
		$seopress = array(
			'og:title'            => 'seopress_social_og_title',
			'og:description'      => 'seopress_social_og_desc',
			'og:image'            => 'seopress_social_og_thumb',
			'og:url'              => 'seopress_social_og_url',
			'og:type'             => 'seopress_social_og_type',
			'twitter:title'       => 'seopress_social_twitter_card_title',
			'twitter:description' => 'seopress_social_twitter_card_desc',
			'twitter:image'       => 'seopress_social_twitter_card_thumb',
		);
		foreach ( $tags as $key => $tag ) {
			add_filter(
				$seopress[ $key ],
				static function ( $own ) use ( $key, $tag ) {
					$tag = self::seo_tag_value( $tag, '' );
					if ( null === $tag ) {
						return '';
					}
					$attr    = 0 === strpos( $key, 'og:' ) ? 'property' : 'name';
					$content = false !== strpos( $key, 'image' ) || 'og:url' === $key ? esc_url( $tag ) : esc_attr( $tag );
					return '<meta ' . $attr . '="' . $key . '" content="' . $content . '" />' . "\n";
				},
				$priority
			);
		}
		if ( ! empty( $v['noindex'] ) ) {
			add_filter(
				'seopress_titles_robots',
				static function () {
					return '<meta name="robots" content="noindex, nofollow" />' . "\n";
				},
				$priority
			);
		}
	}

	/**
	 * The SEO Framework: the title through its document title, every tag through its render data.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string,mixed> $v        Values, as feed_other_seo_plugins() takes them.
	 * @param array<string,mixed> $tags     og:* and twitter:* values; null removes the tag.
	 * @param int                 $priority Filter priority.
	 */
	private static function feed_the_seo_framework( array $v, array $tags, int $priority ): void {
		if ( self::seo_has( $v, 'title' ) ) {
			add_filter(
				'the_seo_framework_pre_get_document_title',
				static function ( $own ) use ( $v ) {
					return self::seo_value( $v, 'title', $own );
				},
				$priority
			);
		}
		add_filter(
			'the_seo_framework_meta_render_data',
			static function ( $data ) use ( $v, $tags ) {
				$data = (array) $data;
				if ( self::seo_has( $v, 'image' ) ) {
					foreach ( array_keys( $data ) as $key ) {
						if ( 0 === strpos( (string) $key, 'og:image' ) || 0 === strpos( (string) $key, 'twitter:image' ) ) {
							unset( $data[ $key ] );
						}
					}
				}
				foreach ( $tags as $key => $tag ) {
					$tag = self::seo_tag_value( $tag, $data[ $key ]['attributes']['content'] ?? '' );
					if ( null === $tag ) {
						unset( $data[ $key ] );
						continue;
					}
					$data[ $key ] = array(
						'attributes' => array(
							( 0 === strpos( $key, 'og:' ) ? 'property' : 'name' ) => $key,
							'content' => $tag,
						),
					);
				}
				if ( self::seo_has( $v, 'description' ) ) {
					$data['description'] = array(
						'attributes' => array(
							'name'    => 'description',
							'content' => (string) $v['description'],
						),
					);
				}
				if ( self::seo_has( $v, 'url' ) ) {
					if ( '' === $v['url'] ) {
						unset( $data['canonical'] );
					} elseif ( isset( $data['canonical'] ) ) {
						$data['canonical']['attributes']['href'] = (string) $v['url'];
					}
				}
				if ( ! empty( $v['noindex'] ) ) {
					$data['robots'] = array(
						'attributes' => array(
							'name'    => 'robots',
							'content' => 'noindex,nofollow',
						),
					);
				}
				return $data;
			},
			$priority
		);
	}

	/**
	 * MediaVerse's own Open Graph and Twitter tags, for a site with no SEO plugin.
	 *
	 * @since 2.8.0
	 *
	 * @param array{title:string,description:string,image:string,url:string,type:string} $d Share descriptor.
	 */
	private static function print_share_tags( array $d ): void {
		echo "\n<!-- MediaVerse Open Graph -->\n";
		echo '<meta property="og:title" content="' . esc_attr( $d['title'] ) . '" />' . "\n";
		echo '<meta property="og:type" content="' . esc_attr( $d['type'] ) . '" />' . "\n";
		echo '<meta property="og:url" content="' . esc_url( $d['url'] ) . '" />' . "\n";
		echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '" />' . "\n";
		if ( '' !== $d['description'] ) {
			echo '<meta property="og:description" content="' . esc_attr( $d['description'] ) . '" />' . "\n";
		}
		if ( '' !== $d['image'] ) {
			echo '<meta property="og:image" content="' . esc_url( $d['image'] ) . '" />' . "\n";
			echo '<meta property="og:image:alt" content="' . esc_attr( $d['title'] ) . '" />' . "\n";
		}
		echo '<meta name="twitter:card" content="' . esc_attr( '' !== $d['image'] ? 'summary_large_image' : 'summary' ) . '" />' . "\n";
		echo '<meta name="twitter:title" content="' . esc_attr( $d['title'] ) . '" />' . "\n";
		if ( '' !== $d['description'] ) {
			echo '<meta name="twitter:description" content="' . esc_attr( $d['description'] ) . '" />' . "\n";
		}
		if ( '' !== $d['image'] ) {
			echo '<meta name="twitter:image" content="' . esc_url( $d['image'] ) . '" />' . "\n";
		}
		echo "<!-- /MediaVerse Open Graph -->\n";
	}

	/**
	 * Make Rank Math rebuild its title, description and canonical with the filters MediaVerse just added.
	 *
	 * Rank Math builds them once at `wp`; without a rebuild a route keeps the Explore page's values.
	 *
	 * @since 2.8.0
	 */
	private static function refresh_rank_math(): void {
		$reset = array( 'RankMath\\Paper\\Paper', 'reset' );
		if ( is_callable( $reset ) ) {
			$reset();
		}
	}

	/**
	 * A route's SEO title: the title MediaVerse gave the route (document_title_parts), with the site name.
	 *
	 * @since 2.8.0
	 *
	 * @param string $title Title the SEO plugin built.
	 * @return string
	 */
	public static function route_seo_title( $title ) {
		$parts = (array) apply_filters( 'document_title_parts', array( 'title' => '' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's hook, read for the route's title.
		if ( '' === trim( (string) ( $parts['title'] ?? '' ) ) ) {
			return $title;
		}

		/**
		 * Filters the separator between the page title and the site name on MediaVerse routes.
		 *
		 * @since 2.1.0
		 *
		 * @param string $separator Default '-'.
		 */
		$sep = (string) apply_filters( 'mvs_seo_title_separator', '-' );
		return trim( (string) $parts['title'] ) . ' ' . $sep . ' ' . get_bloginfo( 'name' );
	}

	/**
	 * Send /<dashboard>/<slug>/ to where an off-site section actually lives.
	 *
	 * Every declared section gets a dashboard route (see register_rewrite_rules)
	 * so it can be linked and bookmarked. A section that ALSO declares its own
	 * `url` lives somewhere else entirely, and its local route had nothing bound
	 * to it: the panels rendered into the DOM and stayed hidden forever, so the
	 * URL answered 200 with a blank content column. Pro's `compete` is the case
	 * that surfaced it — its panels bind to `activeTab === 'challenges'` while
	 * the section slug is `compete`, so nothing ever matched.
	 *
	 * Fixed here, at the routing layer, rather than by teaching one panel one
	 * extra slug: the registry already knows a section is off-site, so every
	 * present and future section of that shape is covered by this one rule.
	 * Redirecting rather than 404ing keeps stale bookmarks working.
	 *
	 * 302 and not 301 on purpose — sections are declared through a filter, so a
	 * site can stop being off-site at any time, and a permanent redirect cached
	 * in every visitor's browser would outlive the declaration that caused it.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function redirect_offsite_section(): void {
		$slug = sanitize_key( (string) get_query_var( 'mvs_section', '' ) );

		if ( '' === $slug ) {
			return;
		}

		$section = DashboardSections::all()[ $slug ] ?? null;

		if ( ! $section || '' === (string) $section['url'] ) {
			return;
		}

		$target = DashboardSections::url( $slug );

		// A section whose declared url IS this route would redirect to itself.
		if ( '' === $target || untrailingslashit( $target ) === untrailingslashit( home_url( add_query_arg( array() ) ) ) ) {
			return;
		}

		// The target comes from a server-side section declaration, never from the
		// request, so an off-domain one is trusted — but wp_safe_redirect would
		// silently drop it on the home page, which is this same blank-screen bug
		// wearing a different hat. Widen the allow-list for THIS redirect only,
		// so every other caller keeps its open-redirect protection.
		$host = wp_parse_url( $target, PHP_URL_HOST );

		if ( $host ) {
			add_filter(
				'allowed_redirect_hosts',
				static function ( array $hosts ) use ( $host ): array {
					$hosts[] = $host;

					return $hosts;
				}
			);
		}

		wp_safe_redirect( $target, 302 );
		exit;
	}

	/**
	 * Send `?drive=my-drive|shared|recent` on the documents page to the dashboard.
	 *
	 * A member's drive must not answer at two addresses: the dashboard's
	 * documents section and the public Explore Documents page with a `?drive=`
	 * query. Same drive, two URLs, two sets of chrome - and the page title would say
	 * "Explore Documents" over a member's private files. The dashboard section
	 * is the one home; the old query keeps working as a 302 so bookmarks
	 * and links already out there still land somewhere real.
	 *
	 * Only when the dashboard page exists and this member can see its documents
	 * section - otherwise there is nowhere better to go, and the shortcode's own
	 * `?drive=` branch (kept, not removed) renders as before.
	 *
	 * @since 2.6.0
	 *
	 * @return void
	 */
	public function redirect_legacy_drive_query(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$drive = isset( $_GET['drive'] ) ? sanitize_key( wp_unslash( $_GET['drive'] ) ) : '';

		if ( ! in_array( $drive, array( 'my-drive', 'shared', 'recent' ), true ) || ! is_singular() ) {
			return;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post || ! has_shortcode( (string) $post->post_content, 'mvs_documents' ) ) {
			return;
		}

		if ( ! (int) get_option( 'mvs_page_dashboard', 0 ) || ! DashboardSections::exists( 'documents' ) ) {
			return;
		}

		/**
		 * Whether `?drive=` on the documents page redirects to the dashboard.
		 *
		 * Return false to keep rendering the drive on the documents page.
		 *
		 * @since 2.6.0
		 *
		 * @param bool   $redirect Default true.
		 * @param string $drive    Requested drive root.
		 */
		if ( ! apply_filters( 'mvs_redirect_legacy_drive_query', true, $drive ) ) {
			return;
		}

		$target = DashboardSections::url( 'documents' );

		// `documents/shared/` is a real route; with plain permalinks there is no
		// path to append, so the drive root is the honest landing.
		if ( 'shared' === $drive && get_option( 'permalink_structure' ) ) {
			$target = trailingslashit( $target ) . 'shared/';
		}

		wp_safe_redirect( $target, 302 );
		exit;
	}

	/**
	 * Serve media templates via template_redirect.
	 *
	 * Handles single media, explore archive, user profile, and profile edit.
	 */
	public function load_media_templates(): void {
		// Gate single album/collection privacy here (template_redirect@5), BEFORE
		// the theme renders. The in-template gates in album.php / collection.php
		// run after get_header(), so a members/private album's or collection's
		// document <title> and breadcrumbs still leaked its name to non-owners.
		// Rendering the branded 404 now — before the theme sets the title — closes
		// that. The in-template gates stay as defense-in-depth.
		if ( is_singular( array( 'mvs_album', 'mvs_collection' ) ) ) {
			$mvs_cpt_id = get_queried_object_id();
			if ( $mvs_cpt_id && ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $mvs_cpt_id, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
				$mvs_ctx = ( 'mvs_collection' === get_post_type( $mvs_cpt_id ) ) ? 'collection' : 'album';
				self::render_branded_404( $mvs_ctx, (string) get_post_field( 'post_name', $mvs_cpt_id ) );
				return; // render_branded_404() exits; return keeps control flow explicit.
			}
		}

		// Single media by slug.
		$slug = get_query_var( 'mvs_media_slug' );
		if ( $slug ) {
			$this->serve_single_media( $slug );
			return;
		}

		// Media archive (explore) — via rewrite rule or mapped page.
		$explore_page_id = (int) get_option( 'mvs_page_explore', 0 );
		if ( get_query_var( 'mvs_media_archive' ) || ( $explore_page_id && is_page( $explore_page_id ) && ! self::is_virtual_route() ) ) {
			$this->serve_media_archive();
			return;
		}

		// User profile.
		$profile_user = get_query_var( 'mvs_profile_user' );
		if ( $profile_user ) {
			$this->serve_user_profile( $profile_user );
			return;
		}

		// Profile edit.
		if ( get_query_var( 'mvs_edit_profile' ) ) {
			$this->serve_profile_edit();
			return;
		}
	}

	/**
	 * Template resolved on template_redirect, rendered later via template_include.
	 *
	 * @since 2.4.2
	 * @var string
	 */
	private $resolved_template = '';

	/**
	 * Answer 200 for a MediaVerse virtual page WordPress resolved as a 404.
	 *
	 * Except when the caller already set an error status (e.g. the members-only
	 * gate's 403): never downgrade a 4xx to 200, or the gate would advertise
	 * itself as a normal indexable page.
	 *
	 * @since 2.6.2
	 */
	public static function serve_as_found(): void {
		$current_status = http_response_code();
		if ( ! is_int( $current_status ) || $current_status < 400 ) {
			status_header( 200 );
		}
		if ( isset( $GLOBALS['wp_query'] ) && $GLOBALS['wp_query'] instanceof \WP_Query ) {
			$GLOBALS['wp_query']->is_404 = false;
		}
	}

	/**
	 * Render a full MVS virtual page and stop.
	 *
	 * Our virtual pages (explore archive, profile, single media, profile edit)
	 * render real content, so they must return HTTP 200 even when WordPress's
	 * main query is empty - e.g. /media/page/2/ where paged > 1 leaves the core
	 * query with no posts and WP would otherwise emit a soft-404. A soft-404
	 * deindexes paginated archives and makes page caches / CDNs skip the page.
	 *
	 * @param string $template Absolute path to the located template file.
	 */
	private function render_template( string $template ): void {
		self::serve_as_found();
		// Hold it for template_include instead of `include $template; exit;`.
		//
		// exit here ended the request inside template_redirect at priority 5, so
		// every callback other plugins had legitimately registered at a later
		// priority simply never ran. Elementor registers Frontend::init() at the
		// default 10, and that is what adds the Google-Fonts printer, the
		// body_class filter, and the wp_footer chain Elementor Pro hangs its
		// widget handlers on - so on our own routes a Pro header lost its fonts,
		// its Menu Cart toggle and its Search widget.
		//
		// Returning through template_include - the hook that exists to choose a
		// template - fixes it for every builder rather than for Elementor
		// specifically. The privacy gates stay exactly where they are, early on
		// template_redirect@5; only the rendering moves later.
		$this->resolved_template = $template;
	}

	/**
	 * Return the template resolved on template_redirect, if any.
	 *
	 * Priority 100 so it wins over use_app_template() at 99, which is the
	 * fallback for WP pages using one of our page templates - a different path
	 * from our own virtual routes.
	 *
	 * @since 2.4.2
	 *
	 * @param string $template Template WordPress chose.
	 * @return string
	 */
	public function use_resolved_template( $template ) {
		return '' !== $this->resolved_template ? $this->resolved_template : $template;
	}

	/**
	 * Serve a single media item page.
	 *
	 * @param string $slug Media slug (or numeric ID).
	 */
	private function serve_single_media( string $slug ): void {
		$media = self::find_single_media( $slug );

		if ( ! $media ) {
			self::render_branded_404( 'media', $slug );
			return;
		}

		// Read once — four branches below ask what this is, and a fifth (the
		// redirect filter) now tells a host so it can answer differently for a
		// document than for a photo.
		$mvs_media_type = (string) ( $media['media_type'] ?? '' );

		// A document, on a site with documents switched off, is not a page.
		//
		// Found in the browser: with the master toggle unticked the drive tab and
		// the admin screen went away, and this page carried on rendering a
		// document card with a Download button — pointing at a delivery route
		// that is one of the surfaces the switch takes down, so the button 404'd
		// while the page around it looked fine. Answering 404 for the whole page
		// is the honest version of what the owner asked for, and it is the same
		// answer a Free-only site has always given.
		//
		// The row is untouched. Switching documents back on brings the page back.
		if (
			in_array( $mvs_media_type, array( 'document', 'legacy_document' ), true )
			&& ! \WPMediaVerse\Core\Plugin::documents_enabled()
		) {
			self::render_branded_404( 'media', $slug );
			return;
		}

		// Who may see this, decided BEFORE any redirect: a host redirect that runs
		// first would send a signed-out visitor on a private photo to the
		// owner's profile, which tells them whose it is.
		//
		// A viewer who cannot see the item gets one of two answers:
		// - a signed-out visitor on an item that signing in could open
		// (members, friends, group) gets a "Log in to view" page that names
		// nothing: no title, owner, image or description;
		// - everyone else (signed-in viewers, private items, documents) gets
		// the same 404 as a missing slug, so the page cannot confirm that the
		// item exists. A document's filename can carry a client's name, which
		// is why documents never get the prompt.
		$can_view = $this->can_view_media( $media );

		if ( ! $can_view ) {
			// Only a published, approved Members / Followers / Friends / Group item: signing in
			// can open those. A private, custom-list, pending or rejected item
			// answers like a missing one (QA, 2.6.0).
			$mvs_signing_in_could_help = ! is_user_logged_in()
				&& in_array( (string) ( $media['privacy'] ?? '' ), array( 'members', 'loggedin', 'followers', 'friends', 'group', 'space' ), true )
				&& in_array( (string) ( $media['moderation_status'] ?? 'approved' ), array( '', 'approved' ), true )
				&& 'publish' === (string) ( $media['status'] ?? 'publish' )
				&& ! in_array( $mvs_media_type, array( 'document', 'legacy_document' ), true );

			if ( ! $mvs_signing_in_could_help ) {
				self::render_branded_404( 'media', $slug );
				return;
			}
		}

		/**
		 * Let a host redirect single-media URLs somewhere else instead of rendering
		 * the standalone page. BuddyNext uses this to send /media/{slug}/ to the
		 * activity the media was posted in, so media lives in the community feed
		 * rather than as a separate public page. Return '' (the default, and always
		 * the case for standalone WPMediaVerse) to render the native single page.
		 *
		 * @since 1.9.0 The media type is passed so a host can answer differently
		 *              for a document than for a photo.
		 *
		 * @param string $redirect_url Target URL, or '' to render the native page.
		 * @param int    $media_id     The media item's id.
		 * @param string $slug         The requested slug (or numeric id).
		 * @param string $media_type   image|video|audio|document|legacy_document.
		 */
		$redirect_url = $can_view ? (string) apply_filters( 'mvs_single_media_redirect', '', (int) $media['media_id'], (string) $slug, $mvs_media_type ) : '';

		// A DOCUMENT IS NOT A FEED OBJECT, so it does not follow a redirect meant
		// for one. The filter above predates documents and was written for the
		// community-feed case in its own docblock: send a photo to the activity it
		// was posted in rather than to a separate public page. A document has no
		// such activity to go to — most are uploaded straight into a drive, and a
		// private one cannot be posted to a feed at all — so a host resolving the
		// redirect walks its fallback chain and lands the viewer on a photo surface
		// that shows no documents.
		//
		// This plugin's own surfaces are what break: the drive rows, the Explore
		// Documents listing and Shared-with-me all link to /media/{slug}/. Free
		// generates the link and then the redirect dead-ends it, so every document
		// in the product is unopenable from the place the product sends you. That
		// is broken regardless of which consumer is installed, which is why the
		// default changes here rather than in any one host.
		//
		// The escape hatch keeps Production Rule 3: a host that genuinely wants
		// documents redirected re-asserts it and gets exactly the old behaviour.
		if ( '' !== $redirect_url && in_array( $mvs_media_type, array( 'document', 'legacy_document' ), true ) ) {
			/**
			 * Whether a document permalink may be redirected away from its own page.
			 *
			 * Default false: a document renders its own page. Answer true to follow
			 * `mvs_single_media_redirect` for documents as well as for media.
			 *
			 * @since 2.4.0
			 *
			 * @param bool   $allow        Default false.
			 * @param int    $media_id     The document's id.
			 * @param string $redirect_url The target the redirect filter resolved.
			 */
			if ( ! apply_filters( 'mvs_redirect_documents', false, (int) $media['media_id'], $redirect_url ) ) {
				$redirect_url = '';
			}
		}

		if ( '' !== $redirect_url ) {
			// A member's answer depends on who they are, so their browser must not keep it.
			wp_safe_redirect( $redirect_url, is_user_logged_in() ? 302 : 301 );
			exit;
		}

		// Set globals for the template.
		$GLOBALS['mvs_current_media']  = $media;
		$GLOBALS['mvs_media_can_view'] = $can_view;

		// Denied viewers: mark the page non-indexable and forbidden, but keep
		// rendering the media container so the message lands where the media
		// would have.
		if ( ! $can_view ) {
			status_header( 403 );
			nocache_headers();
			self::apply_gated_meta();
		}

		// Set page title.
		add_filter(
			'document_title_parts',
			function ( $title ) use ( $media, $can_view ) {
				// The prompt page names nothing, the tab title included.
				$mvs_page_title = $can_view ? ( $media['title'] ?: __( 'Media', 'wpmediaverse' ) ) : __( 'Log in to view', 'wpmediaverse' );
				return self::title_parts( (array) $title, $mvs_page_title );
			}
		);

		// Share previews, never for denied viewers so a shared link cannot leak gated media.
		if ( $can_view ) {
			self::apply_share_meta( self::share_descriptor( $media, (string) $mvs_media_type ) );
		}

		$template = self::locate( 'media-single.php' );
		if ( $template ) {
			$this->render_template( $template );
		}
	}

	/**
	 * Title parts for a MediaVerse route: the page title plus the site name.
	 *
	 * These routes are virtual, so WordPress reads them as the blog home and
	 * drops the site name (and adds the tagline) from the tab title: a media
	 * page showed just "Coffee Cheers". Every route filter goes through here so
	 * they all read "Page - Site" like the theme's own pages (2.6.0).
	 *
	 * @since 2.6.0
	 *
	 * @param array  $parts Title parts from document_title_parts.
	 * @param string $title Page title.
	 * @return array
	 */
	public static function title_parts( array $parts, string $title ): array {
		unset( $parts['tagline'] );
		$parts['title'] = $title;
		$parts['site']  = get_bloginfo( 'name', 'display' );
		return $parts;
	}

	/**
	 * Serve the media archive (explore) page.
	 */
	private function serve_media_archive(): void {
		$GLOBALS['mvs_is_media_archive'] = true;

		// Only the virtual /media/ route needs a title of its own. A mapped
		// Explore page is a real page: WordPress and SEO plugins already title it
		// from the owner's page (the front-page title when it is the front page),
		// and forcing "Explore Media" there overrode the name the owner chose
		if ( get_query_var( 'mvs_media_archive' ) ) {
			add_filter(
				'document_title_parts',
				function ( $title ) {
					return self::title_parts( (array) $title, __( 'Explore Media', 'wpmediaverse' ) );
				}
			);
		}

		// A theme copy of explore.php (or a Pro layout) from before 2.6.0 reads
		// the search term from $_GET['s']; Explore now sends `q`. Hand the term
		// to that old copy too, so its search keeps working. This runs after
		// WordPress parsed the request, so it cannot turn the page into a site
		// search. ponytail: remove in 3.0.0, once theme copies had two majors
		// to re-copy (Production Rule 1).
		$mvs_search = Plugin::container()->get( 'template_helpers' )->explore_search();
		if ( '' !== $mvs_search && ! isset( $_GET['s'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
			$_GET['s'] = $mvs_search;
		}

		$template = self::locate( 'explore.php' );
		if ( $template ) {
			$this->render_template( $template );
		}
	}

	/**
	 * Serve a user's media profile page.
	 *
	 * @param string $username Username (without @).
	 */
	private function serve_user_profile( string $username ): void {
		// Canonical: new links are nicename-based (see TemplateHelpers::
		// get_user_profile_url()). sanitize_title() matches how WP derives/stores
		// user_nicename, so this is an exact-match lookup, not a fuzzy one.
		$user = get_user_by( 'slug', sanitize_title( $username ) );

		// Back-compat: pre-fix URLs (bookmarks, shared links, search-engine index,
		// emails already sent) were login-based. Keep resolving them so existing
		// links never 404. sanitize_user() mirrors the original lookup exactly.
		if ( ! $user ) {
			$user = get_user_by( 'login', sanitize_user( $username, true ) );
		}

		// A member paused for deletion is hidden from everyone but themselves and the site's moderators.
		if ( $user && get_current_user_id() !== (int) $user->ID && \WPMediaVerse\Services\AccountDeletionService::is_paused( (int) $user->ID ) && ! current_user_can( 'moderate_mvs_media' ) ) {
			$user = false;
		}

		if ( ! $user ) {
			self::render_branded_404( 'profile', $username );
			return;
		}

		$GLOBALS['mvs_profile_user']     = $user;
		$GLOBALS['mvs_is_media_archive'] = true;

		add_filter(
			'document_title_parts',
			function ( $title ) use ( $user ) {
				/* translators: %s: user display name */
				return self::title_parts( (array) $title, sprintf( __( '%s: Media', 'wpmediaverse' ), $user->display_name ) );
			}
		);
		/* translators: %s: user display name */

		// Try user-profile.php first (Pro provides Instagram-style version), fall back to explore.php.
		$template = self::locate( 'user-profile.php' );
		if ( ! $template ) {
			$template = self::locate( 'explore.php' );
		}
		if ( $template ) {
			$this->render_template( $template );
		}
	}

	/**
	 * Serve the profile edit page.
	 */
	private function serve_profile_edit(): void {
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( \WPMediaVerse\Core\TemplateHelpers::login_url( home_url( '/media/edit-profile/' ) ) );
			exit;
		}

		// One profile editor: the dashboard's profile section. This page stays
		// (themes may override the template), but members are sent to the one
		// home so the two forms cannot drift apart again.
		if ( (int) get_option( 'mvs_page_dashboard', 0 ) && DashboardSections::exists( 'profile' ) ) {
			/**
			 * Whether /media/edit-profile/ redirects to the dashboard profile section.
			 *
			 * Return false to keep serving the standalone editor.
			 *
			 * @since 2.6.0
			 *
			 * @param bool $redirect Default true.
			 */
			if ( apply_filters( 'mvs_profile_edit_redirect', true ) ) {
				wp_safe_redirect( DashboardSections::url( 'profile' ), 302 );
				exit;
			}
		}

		add_filter(
			'document_title_parts',
			function ( $title ) {
				return self::title_parts( (array) $title, __( 'Edit Profile', 'wpmediaverse' ) );
			}
		);

		$template = self::locate( 'profile-edit.php' );
		if ( $template ) {
			$this->render_template( $template );
		}
	}

	/**
	 * The media row a single-media URL names: by numeric id or slug, published or held for review.
	 *
	 * Through the repository (Rule 7). A trashed item or an ordinary draft is null, so it 404s.
	 *
	 * @param string $slug Media slug (or numeric ID).
	 * @return array<string,mixed>|null
	 */
	private static function find_single_media( string $slug ): ?array {
		$repo = Plugin::container()->get( 'media_repository' );

		// The link name first, then the media number (MediaRepository::find_by_link, shared with REST).
		$media = $repo->find_by_link( $slug );

		// An upload held for review has a page for those who may see it (its
		// author and moderators), so its tile is not a dead link. can_view_media()
		// decides who; everyone else gets the missing-item 404.
		if ( ! $media ) {
			$held = $repo->get_by_slug( $slug, 'draft' );
			if ( ! $held && Text::is_digits( $slug ) ) {
				$held = $repo->get_batch( array( (int) $slug ) )[ (int) $slug ] ?? null;
			}
			$media = $held && self::is_held( (array) $held ) ? $held : null;
		}

		return $media ? (array) $media : null;
	}

	/**
	 * Whether a media row is an upload held for review: a draft awaiting approval,
	 * never an ordinary composer draft.
	 *
	 * @param array<string,mixed> $media Media row.
	 * @return bool
	 */
	private static function is_held( array $media ): bool {
		return 'draft' === (string) ( $media['status'] ?? '' ) && 'pending' === (string) ( $media['moderation_status'] ?? '' );
	}

	/**
	 * Check if the current user can view a media item based on privacy.
	 *
	 * @param array $media Media index row.
	 * @return bool
	 */
	private function can_view_media( array $media ): bool {
		$media_id = (int) ( $media['media_id'] ?? 0 );
		if ( ! $media_id ) {
			return false;
		}

		// Delegate to the single canonical gate. A local check would miss
		// friends/group/custom — so a legitimate friend or group member would be
		// wrongly 404'd on a friends-only/group media page — and add one more
		// privacy reimplementation. PrivacyService
		// covers every level (friends via friendship, group via membership,
		// custom via grants) in one place.
		return \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $media_id, get_current_user_id() );
	}

	/**
	 * Load single template for Album/Collection CPTs (NOT media).
	 *
	 * @param string $template Current template path.
	 * @return string
	 */
	public function load_single_template( string $template ): string {
		$post_type = get_post_type();

		$map = array(
			'mvs_album'      => 'album.php',
			'mvs_collection' => 'collection.php',
		);

		if ( isset( $map[ $post_type ] ) ) {
			$found = self::locate( $map[ $post_type ] );
			if ( $found ) {
				return $found;
			}
		}

		return $template;
	}

	/**
	 * Load archive template for Album and Collection CPTs.
	 *
	 * Both CPTs share the dedicated cpt-archive.php template which queries
	 * the correct post_type, paginates, and renders CPT-specific cards.
	 * explore.php remains the /media/ feed and is not used for archives.
	 *
	 * @param string $template Current template path.
	 * @return string
	 */
	public function load_archive_template( string $template ): string {
		$map = array(
			'mvs_album'      => 'cpt-archive.php',
			'mvs_collection' => 'cpt-archive.php',
		);

		foreach ( $map as $post_type => $tpl_file ) {
			if ( is_post_type_archive( $post_type ) ) {
				$found = self::locate( $tpl_file );
				if ( $found ) {
					return $found;
				}
				break;
			}
		}

		return $template;
	}

	/**
	 * Load explore template for MVS taxonomy archives (tags, categories).
	 *
	 * @param string $template Current template path.
	 * @return string
	 */
	public function load_taxonomy_template( string $template ): string {
		if ( is_tax( 'mvs_tag' ) || is_tax( 'mvs_category' ) ) {
			$found = self::locate( 'explore.php' );
			if ( $found ) {
				return $found;
			}
		}

		return $template;
	}

	/**
	 * An unknown tag or category (/media-tag/<slug>/, ?mvs_tag=<slug>) shows the explore empty state, which offers
	 * the way back, instead of the theme's 404 page. The status stays 404: the term does not exist, and a 200 would
	 * let any made-up slug become an indexable page.
	 *
	 * @since 2.7.0
	 *
	 * @param string $template Current template path.
	 * @return string
	 */
	public function load_unknown_term_template( string $template ): string {
		if ( '' === (string) get_query_var( 'mvs_tag' ) && '' === (string) get_query_var( 'mvs_category' ) ) {
			return $template;
		}
		$found = self::locate( 'explore.php' );

		return $found ? $found : $template;
	}

	/**
	 * Add mvs-page body class on all WPMediaVerse frontend pages.
	 */
	public function maybe_add_mvs_body_class(): void {
		$is_mvs_page = (
			is_singular( array( 'mvs_album', 'mvs_collection' ) )
			|| is_post_type_archive( 'mvs_album' )
			|| is_post_type_archive( 'mvs_collection' )
			|| is_tax( 'mvs_tag' )
			|| is_tax( 'mvs_category' )
			|| '' !== (string) get_query_var( 'mvs_tag' )
			|| '' !== (string) get_query_var( 'mvs_category' )
			|| (bool) get_query_var( 'mvs_edit_profile' )
			|| (bool) get_query_var( 'mvs_profile_user' )
			|| (bool) get_query_var( 'mvs_media_archive' )
			|| (bool) get_query_var( 'mvs_media_slug' )
			|| (bool) get_query_var( 'mvs_messages_page' )
		);

		// Shortcode pages (e.g. dashboard): match current page ID against any mvs_page_* option.
		if ( ! $is_mvs_page && is_singular() ) {
			$queried_id = (int) get_queried_object_id();
			if ( $queried_id > 0 ) {
				$all_options = wp_load_alloptions();
				foreach ( $all_options as $option_key => $option_value ) {
					if (
						str_starts_with( $option_key, 'mvs_page_' )
						&& (int) $option_value === $queried_id
					) {
						$is_mvs_page = true;
						break;
					}
				}
			}
		}

		if ( ! $is_mvs_page ) {
			return;
		}

		// Pages where the member is looking at one item. On phones the + upload
		// button steps aside there (frontend.css): it covered the reactions and
		// comment box, and viewing a post is not where people upload.
		$is_view_page = (bool) get_query_var( 'mvs_media_slug' ) || is_singular( array( 'mvs_album', 'mvs_collection' ) );

		add_filter(
			'body_class',
			static function ( array $classes ) use ( $is_view_page ): array {
				if ( $is_view_page ) {
					$classes[] = 'mvs-view-page';
				}
				/**
				 * Filters the body classes added to WPMediaVerse pages.
				 *
				 * @since 1.0.0
				 *
				 * @param string[] $mvs_classes MVS-specific body classes.
				 */
				$mvs_classes = apply_filters( 'mvs_body_classes', array( 'mvs-page', 'no-sidebar' ) );

				foreach ( $mvs_classes as $cls ) {
					if ( ! in_array( $cls, $classes, true ) ) {
						$classes[] = $cls;
					}
				}
				return $classes;
			}
		);
	}

	/**
	 * Render the plugin-branded 404 for a plugin-owned URL and exit.
	 *
	 * Replaces the `set_404() + status_header(404) + return` pattern used
	 * throughout this loader. Loading the plugin template keeps the user
	 * inside the MediaVerse experience and offers a Browse-all CTA, instead
	 * of bouncing to the theme's generic 404.php.
	 *
	 * @param string $context    One of 'media' | 'profile' | 'album' | 'collection'.
	 * @param string $identifier Optional slug/username the user requested.
	 */
	public static function render_branded_404( string $context = 'media', string $identifier = '' ): void {
		global $wp_query;

		$wp_query->set_404();
		// set_404() resets the flags but leaves the queried item in place, so a
		// theme header still printed a private album's title over "not found"
		// (QA, 2.6.0). A hidden item must look exactly like a missing one.
		$wp_query->posts             = array();
		$wp_query->post              = null;
		$wp_query->post_count        = 0;
		$wp_query->queried_object    = null;
		$wp_query->queried_object_id = 0;
		$GLOBALS['post']             = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the album must not reach the theme.
		status_header( 404 );
		nocache_headers();

		$GLOBALS['mvs_404_context']    = $context;
		$GLOBALS['mvs_404_identifier'] = $identifier;

		// Ensure the 404 template renders with the plugin's design system.
		// `template_redirect` fires before `wp_enqueue_scripts`, so enqueuing
		// here lands in the normal dependency resolution window.
		if ( wp_style_is( 'mvs-frontend', 'registered' ) ) {
			wp_enqueue_style( 'mvs-frontend' );
		}

		// Lucide is registered via Plugin::register_lucide_script() on
		// `wp_enqueue_scripts@1`, which runs before `wp_head`. Even though
		// `template_redirect@5` is before wp_enqueue_scripts fires in the
		// request lifecycle, the 404 template calls `get_header()` which
		// triggers the asset-enqueue chain — so the script is registered by
		// the time any output happens. Just enqueue.
		if ( ! wp_script_is( 'mvs-lucide', 'registered' ) ) {
			\WPMediaVerse\Core\Plugin::register_lucide_script();
		}
		wp_enqueue_script( 'mvs-lucide' );

		$template = self::locate( '404.php' );
		if ( $template ) {
			include $template;
			exit;
		}
		// No plugin template — let WP fall through to the theme's 404.
	}

	/**
	 * The pages this plugin created on activation and therefore owns the layout of.
	 *
	 * Activator::create_pages() inserts /my-media/, /explore-media/ and
	 * /upload-media/ as ordinary WP pages. On a theme whose default page template
	 * carries a sidebar (BuddyX's blog template does), that renders a member's
	 * media library beside "Recent Posts" / "Recent Comments". We inserted those
	 * pages, so the sidebar is our doing, not WordPress's — own the template
	 * rather than CSS-hide the chrome. Hidden chrome still queries widgets, still
	 * gets announced by screen readers, still gets indexed, and still takes Tab
	 * focus.
	 *
	 * Keyed on the mvs_page_* options Activator writes (SettingsHelper's slot
	 * map); a page the plugin never created is never routed here.
	 *
	 * @since 2.0.0
	 *
	 * @return int[] Post IDs of the plugin-owned app pages.
	 */
	public static function app_page_ids(): array {
		// From SettingsHelper's slot map, not a second copy of it — Explore
		// Documents was missing here and so rendered with the theme's sidebar
		// and no app template.
		$ids = SettingsHelper::all_page_ids();

		/**
		 * Filters the pages that render with the plugin's full-bleed app template.
		 *
		 * A site owner can add a page (e.g. a custom landing page built from mvs
		 * blocks) or remove one to restore the theme's default template.
		 *
		 * @since 2.0.0
		 *
		 * @param int[] $ids Post IDs of the plugin-owned app pages.
		 */
		return array_values( array_unique( (array) apply_filters( 'mvs_app_page_ids', $ids ) ) );
	}

	/**
	 * Whether a post is one of the plugin-owned app pages.
	 *
	 * @since 2.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_app_page( int $post_id ): bool {
		return $post_id > 0 && in_array( $post_id, self::app_page_ids(), true );
	}

	/**
	 * Route the plugin's own pages to a sidebar-free layout.
	 *
	 * We use each theme's OWN full-width mechanism so the content renders inside
	 * the theme's container, header hooks and responsive rules — not a bare
	 * wrapper that throws the theme's shell away:
	 *
	 *   - Reign drives layout from post-meta, so its own template stays and the
	 *     meta sync_app_page_templates() stamped does the work. Leave $template untouched.
	 *   - BuddyX / BuddyX-Pro (and any theme shipping a "no sidebar" page
	 *     template) → render inside the theme's full-width-container template.
	 *   - Any other theme → the plugin's own templates/app-page.php.
	 *
	 * A theme or site owner overrides all of this with the mvs_app_template filter,
	 * and removes a page from routing entirely with mvs_app_page_ids.
	 *
	 * @since 2.0.0
	 *
	 * @param string|mixed $template The template WordPress resolved. Not type-hinted:
	 *                                another `template_include` filter running before us
	 *                                can hand back null (or any value), and a bad actor
	 *                                upstream must not turn into a fatal in our callback.
	 * @return string|mixed The layout template for a plugin page, else $template untouched.
	 */
	public function use_app_template( $template ) {
		if ( ! is_string( $template ) || ! is_page() || self::is_virtual_route() || ! self::is_app_page( (int) get_queried_object_id() ) ) {
			return $template;
		}

		$post_id = (int) get_queried_object_id();

		// The page has an explicit, resolvable page template — our synced
		// "Page No Sidebar" mapping on BuddyX/BuddyX-Pro, or one the admin chose
		// in the editor. WordPress already resolved it; respect it, do not
		// second-guess a visible page attribute.
		$assigned = (string) get_page_template_slug( $post_id );
		if ( '' !== $assigned && 'default' !== $assigned && locate_template( $assigned ) ) {
			return $template;
		}

		// Reign: its own page template stays; the stamped layout meta makes it full-width.
		if ( self::is_reign_theme() ) {
			return $template;
		}

		// Somebody upstream already substituted a template. A page builder's
		// global header/footer layout arrives exactly this way — Elementor Pro
		// Theme Builder, Divi, Beaver Themer, Bricks and Oxygen all filter
		// template_include at a lower priority than ours, so by the time we run
		// $template is theirs rather than the one WordPress resolved.
		//
		// Overwriting it costs the owner twice: the builder's chrome disappears,
		// and so does its CSS/JS, because a builder enqueues those only when its
		// own template or location actually renders. Nothing fails to load; it is
		// never requested. They own the page, so stand down.
		if ( ! self::is_untouched_by_upstream( $template ) ) {
			return $template;
		}

		// No usable no-sidebar page template on this theme, and not Reign — fall
		// back to the plugin's own sidebar-free shell so the sidebar never leaks
		// through on a non-Wbcom theme.
		$resolved = self::locate( 'app-page.php' );
		if ( ! $resolved ) {
			return $template;
		}

		/**
		 * Filters the fallback app-page template path.
		 *
		 * @since 2.0.0
		 *
		 * @param string $resolved Absolute template path.
		 * @param int    $post_id  The app page being rendered.
		 */
		return (string) apply_filters( 'mvs_app_template', $resolved, $post_id );
	}

	/**
	 * Whether WordPress resolved this template on its own, with no other
	 * `template_include` filter substituting one first.
	 *
	 * The two theme kinds need different baselines. A block theme routes every
	 * singular view through `wp-includes/template-canvas.php` and ships no
	 * `page.php`, so `locate_template()` answers nothing there; a classic theme
	 * resolves down the page/singular/index chain.
	 *
	 * @since 2.4.2
	 *
	 * @param string $template Template path as handed to `template_include`.
	 * @return bool True when untouched, false when something upstream replaced it.
	 */
	private static function is_untouched_by_upstream( string $template ): bool {
		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			// Core hands every unsubstituted singular view the block canvas.
			// Matched by basename so this needs no ABSPATH/WPINC constants —
			// nothing else in a request is named template-canvas.php.
			return 'template-canvas.php' === basename( $template );
		}

		$default = locate_template( array( 'page.php', 'singular.php', 'index.php' ) );

		// A classic theme carrying none of the three gives us nothing to compare
		// against. Assume untouched rather than silently dropping our own layout.
		return '' === $default || $template === $default;
	}

	/**
	 * The active theme's "no sidebar" page template slug, or '' if it has none.
	 *
	 * BuddyX and BuddyX-Pro both ship page-templates/full-width-container.php
	 * ("Page No Sidebar" — keeps the content container) and
	 * page-templates/full-width.php ("Page Full Screen" — edge to edge). We
	 * prefer the contained one. Resolved against the theme's registered page
	 * templates so a theme that renamed or dropped the file is handled correctly.
	 *
	 * @since 2.0.0
	 *
	 * @return string Page-template slug (e.g. 'page-templates/full-width-container.php'), or ''.
	 */
	public static function theme_no_sidebar_template(): string {
		$candidates = array(
			'page-templates/full-width-container.php',
			'page-templates/full-width.php',
		);

		/**
		 * Filters the page-template slugs treated as "no sidebar" for app pages.
		 *
		 * @since 2.0.0
		 *
		 * @param string[] $candidates Ordered candidate slugs; first match wins.
		 */
		$candidates = (array) apply_filters( 'mvs_no_sidebar_templates', $candidates );

		$registered = wp_get_theme()->get_page_templates( null, 'page' );
		foreach ( $candidates as $slug ) {
			if ( isset( $registered[ $slug ] ) ) {
				return $slug;
			}
		}
		return '';
	}

	/**
	 * Point every app page at the active theme's no-sidebar page template.
	 *
	 * Sets the visible, editable _wp_page_template attribute so the block editor
	 * shows "Template: Page No Sidebar" and the theme renders the page natively.
	 * When the active theme has no such template (e.g. Reign, which uses meta),
	 * clears any full-width slug WE previously stamped — but never touches a slug
	 * an admin chose. On Reign it stamps Reign's own layout meta instead.
	 * Idempotent; safe on every theme switch.
	 *
	 * @since 2.0.0
	 */
	public static function sync_app_page_templates(): void {
		$slug  = self::theme_no_sidebar_template();
		$reign = self::is_reign_theme();

		foreach ( self::app_page_ids() as $post_id ) {
			if ( $reign ) {
				self::stamp_reign_full_width( $post_id );
			}

			$current = (string) get_post_meta( $post_id, '_wp_page_template', true );

			if ( '' !== $slug ) {
				// Only stamp when unset/default or already one of ours — never
				// overwrite an admin's explicit non-full-width choice.
				if ( '' === $current || 'default' === $current || self::is_full_width_slug( $current ) ) {
					update_post_meta( $post_id, '_wp_page_template', $slug );
				}
			} elseif ( self::is_full_width_slug( $current ) ) {
				// New theme has no such template; drop the now-dangling slug we set
				// so WordPress falls to the default (Reign meta / app-page fallback
				// then does the work).
				delete_post_meta( $post_id, '_wp_page_template' );
			}
		}
	}

	/**
	 * Whether a stored page-template slug is one of the full-width ones we manage.
	 *
	 * @since 2.0.0
	 *
	 * @param string $slug Stored _wp_page_template value.
	 * @return bool
	 */
	private static function is_full_width_slug( string $slug ): bool {
		return in_array(
			$slug,
			array( 'page-templates/full-width-container.php', 'page-templates/full-width.php' ),
			true
		);
	}

	/**
	 * Backfill the app-page template attribute once, for pages that predate it.
	 *
	 * @since 2.0.0
	 */
	public static function maybe_backfill_app_page_templates(): void {
		// 2 = Reign layout meta stamped too (2.8.0); sites synced at 1 run once more.
		if ( (int) get_option( 'mvs_app_page_templates_synced' ) >= 2 ) {
			return;
		}
		self::sync_app_page_templates();
		update_option( 'mvs_app_page_templates_synced', 2, false );
	}

	/**
	 * Whether the active theme is Reign (or a Reign child).
	 *
	 * @since 2.0.0
	 *
	 * @return bool
	 */
	public static function is_reign_theme(): bool {
		return false !== strpos( (string) get_template(), 'reign' );
	}

	/**
	 * Give an app page Reign's full-width layout, through the meta Reign's own page settings save.
	 *
	 * Stored, so the owner sees and can change it in Reign's page settings. Only fills an unset or
	 * default layout, so a layout the owner chose stays. Reign does the same for FluentCart pages.
	 *
	 * @since 2.8.0
	 *
	 * @param int $post_id App page ID.
	 */
	private static function stamp_reign_full_width( int $post_id ): void {
		$meta = get_post_meta( $post_id, 'reign_wbcom_metabox_data', true );
		if ( ! is_array( $meta ) ) {
			$meta = array();
		}
		if ( ! isset( $meta['layout'] ) || ! is_array( $meta['layout'] ) ) {
			$meta['layout'] = array();
		}

		$current = (string) ( $meta['layout']['site_layout'] ?? '0' );
		if ( '' !== $current && '0' !== $current ) {
			return;
		}
		$meta['layout']['site_layout'] = 'full_width';
		update_post_meta( $post_id, 'reign_wbcom_metabox_data', $meta );
	}

	/**
	 * Locate a template file.
	 *
	 * Checks theme first, then plugin templates directory.
	 *
	 * @param string $template_name Template file name.
	 * @param string $template_path Optional subdirectory within the theme override folder.
	 * @return string Full path to template or empty string if not found.
	 */
	public static function locate( string $template_name, string $template_path = '' ): string {
		$theme_path = self::THEME_DIR . '/';
		if ( $template_path ) {
			$theme_path .= trailingslashit( $template_path );
		}

		$template = locate_template(
			array(
				$theme_path . $template_name,
			)
		);

		if ( ! $template ) {
			$plugin_path = MVS_PLUGIN_DIR . 'templates/';
			if ( $template_path ) {
				$plugin_path .= trailingslashit( $template_path );
			}

			$file = $plugin_path . $template_name;
			if ( file_exists( $file ) ) {
				$template = $file;
			}
		}

		/**
		 * Filters the located template path.
		 *
		 * @since 1.0.0
		 *
		 * @param string $template      Full template path.
		 * @param string $template_name Template file name.
		 * @param string $template_path Subdirectory path.
		 */
		return apply_filters( 'mvs_locate_template', $template, $template_name, $template_path );
	}

	/**
	 * Load a template part with data.
	 *
	 * @param string $template_name Template file name.
	 * @param array  $args          Data to pass to the template.
	 */
	public static function get_template( string $template_name, array $args = array() ): void {
		$template = self::locate( $template_name );

		if ( ! $template ) {
			return;
		}

		/**
		 * Filters template variables before rendering.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $args          Template variables.
		 * @param string $template_name Template file name.
		 */
		$args = apply_filters( 'mvs_template_variables', $args, $template_name );

		if ( ! empty( $args ) ) {
			extract( $args, EXTR_SKIP ); // phpcs:ignore WordPress.PHP.DontExtract.extract_extract
		}

		/**
		 * Fires before a template part is rendered.
		 *
		 * @since 1.0.0
		 *
		 * @param string $template_name Template file name.
		 * @param array  $args          Template variables.
		 */
		do_action( 'mvs_before_template_render', $template_name, $args );

		include $template;

		/**
		 * Fires after a template part is rendered.
		 *
		 * @since 1.0.0
		 *
		 * @param string $template_name Template file name.
		 * @param array  $args          Template variables.
		 */
		do_action( 'mvs_after_template_render', $template_name, $args );
	}
}
