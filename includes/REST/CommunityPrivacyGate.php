<?php
/**
 * Community-wide REST privacy gate.
 *
 * MediaVerse's own routes enforce PER-ITEM privacy (a private album/media checks
 * access), but many read routes are intentionally public (`permission_callback`
 * is `__return_true`) so a public gallery works logged-out. That is correct for a
 * standalone MediaVerse.
 *
 * When MediaVerse runs inside a community that the owner has marked PRIVATE, that
 * assumption flips: nothing should be readable logged-out, and per-item privacy is
 * not enough because public items are still enumerable. MediaVerse has no
 * community-privacy setting of its own — the community layer (BuddyNext) owns
 * that. So this gate is default-OPEN and driven entirely by two filters the
 * community layer sets:
 *
 *   - `mvs_rest_require_auth`  (bool, default false) — is the whole mvs/v1 surface
 *                              login-only right now?
 *   - `mvs_rest_can_access`    (bool, default is_user_logged_in()) — may THIS
 *                              visitor through? Lets a membership plugin refine
 *                              "logged in" to "logged in AND a member".
 *
 * BuddyNext maps these to its existing `buddynext_private_community` setting and
 * its `buddynext_private_community_can_access` seam, so one toggle gates BuddyNext
 * AND MediaVerse without MediaVerse depending on BuddyNext or gaining a duplicate
 * setting. Standalone MediaVerse is unaffected: nobody sets the filter, so the
 * gate never fires.
 *
 * Routes whose credential travels WITH the request (the HMAC-signed `/serve`
 * media route, token-authenticated webhooks) are exempt via
 * `mvs_rest_gate_exempt_route_prefixes` — a cookie-session gate is the wrong
 * auth model for them and blocks legitimate callers (see gate() body).
 *
 * @package WPMediaVerse\REST
 */

namespace WPMediaVerse\REST;

use WPMediaVerse\PostTypes\PublicListing;
use WPMediaVerse\Services\ProfileService;

defined( 'ABSPATH' ) || exit;

/**
 * Blocks mvs/v1 for unauthorised visitors when the host community is private.
 */
class CommunityPrivacyGate {

	/**
	 * Settings > General "Members only" switch for a standalone site.
	 *
	 * @since 2.6.0
	 *
	 * @var string
	 */
	public const MEMBERS_ONLY_OPTION = 'mvs_members_only';

	/**
	 * Wire the pre-dispatch gate and the page-layer gate.
	 *
	 * The template_redirect@3 hook runs before Pro's compete loader (@4) and
	 * Free's TemplateLoader (@5), so a gated visitor is redirected before any
	 * MVS template can emit media markup.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'gate' ), 10, 3 );
		add_action( 'template_redirect', array( self::class, 'gate_page' ), 3 );
		add_filter( 'rest_attachment_query', array( self::class, 'mark_media_route_query' ) );
		add_filter( 'posts_where', array( self::class, 'leave_out_profile_pictures' ), 10, 2 );

		// Priority 1: the owner's own switch is the starting answer, and a host
		// community plugin answering at the default priority replaces it. The
		// host always decides, so the two never fight (owner decision 2026-09-27).
		add_filter( 'mvs_rest_require_auth', array( self::class, 'members_only_setting' ), 1 );
	}

	/**
	 * Answer the private-community signal from the Members only setting.
	 *
	 * Standalone sites had no way to arm this gate: only BuddyNext's private
	 * mode did.
	 *
	 * @since 2.6.0
	 *
	 * @param bool $required Answer so far.
	 * @return bool
	 */
	public static function members_only_setting( $required ): bool {
		return (bool) $required || (bool) get_option( self::MEMBERS_ONLY_OPTION, false );
	}

	/**
	 * Whether another plugin answers the private-community signal.
	 *
	 * When one does (BuddyNext's private mode), its answer replaces the
	 * Members only setting, so the settings screen shows that plugin's answer
	 * instead of a switch that would do nothing.
	 *
	 * @since 2.6.0
	 *
	 * @return bool
	 */
	public static function host_decides(): bool {
		global $wp_filter;

		if ( empty( $wp_filter['mvs_rest_require_auth'] ) ) {
			return false;
		}

		foreach ( $wp_filter['mvs_rest_require_auth']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( array( self::class, 'members_only_setting' ) !== $callback['function'] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Redirect unauthorised visitors off MediaVerse's server-rendered pages
	 * while the host community is private.
	 *
	 * The REST gate alone cannot seal the surface: the explore archive,
	 * profile and single-media pages are server-rendered with working signed
	 * media URLs in the HTML, so a logged-out visitor would read a private
	 * community's media without ever touching a gated JSON route.
	 *
	 * @return void
	 */
	public static function gate_page(): void {
		if ( ! self::page_needs_login() ) {
			return;
		}

		global $wp;
		$current = home_url( '/' . ltrim( (string) ( $wp->request ?? '' ), '/' ) );

		/**
		 * Filter the login destination for visitors turned away from a private
		 * community's MediaVerse pages.
		 *
		 * Defaults to wp-login.php with a return-to. A community layer with its
		 * own auth surface (BuddyNext's /login/ hub) points this at that page,
		 * matching where its native gated pages send guests.
		 *
		 * @since 2.3.2
		 *
		 * @param string $login_url Destination URL.
		 * @param string $current   The URL the visitor asked for.
		 */
		$login_url = (string) apply_filters( 'mvs_community_login_url', wp_login_url( $current ), $current );

		nocache_headers();
		wp_safe_redirect( $login_url );
		exit;
	}

	/**
	 * Is the whole community private, and this visitor not let in?
	 *
	 * @return bool
	 */
	public static function is_closed_to_visitor(): bool {
		// Default false: standalone MediaVerse has no community-wide privacy gate.
		/** This filter is documented in includes/REST/CommunityPrivacyGate.php */
		if ( ! apply_filters( 'mvs_rest_require_auth', false, null ) ) {
			return false;
		}
		/** This filter is documented in includes/REST/CommunityPrivacyGate.php */
		return ! apply_filters( 'mvs_rest_can_access', is_user_logged_in(), null );
	}

	/**
	 * Should the current front-end request be redirected to login?
	 *
	 * Same two community filters as the REST gate; scope is MediaVerse's own
	 * server-rendered surfaces only (virtual routes, the mapped explore page,
	 * tag and category pages, album/collection singles, archives and feeds). Blocks placed by the owner on arbitrary WP
	 * pages are deliberately NOT gated here — redirecting a homepage because
	 * it embeds a media grid would take the whole site hostage; their DATA is
	 * still behind the REST gate, and their server-rendered tiles are the
	 * owner's explicit choice of public placement.
	 *
	 * @return bool
	 */
	public static function page_needs_login(): bool {
		if ( ! self::is_closed_to_visitor() ) {
			return false;
		}

		$is_gated_page = (bool) (
			get_query_var( 'mvs_media_slug' )
			|| get_query_var( 'mvs_media_archive' )
			|| get_query_var( 'mvs_profile_user' )
			|| get_query_var( 'mvs_edit_profile' )
			|| is_singular( PublicListing::POST_TYPES )
			// Every list of them: the archive, its feed, and a post type named in the address.
			|| array_intersect( (array) get_query_var( 'post_type' ), PublicListing::POST_TYPES )
			// A tag or category page is Explore, filtered.
			|| is_tax( array( 'mvs_tag', 'mvs_category' ) )
		);

		// A virtual route reads as the Explore page (TemplateLoader::align_route_identity()); it is not Explore.
		if ( ! $is_gated_page && ! \WPMediaVerse\Core\TemplateLoader::is_virtual_route() ) {
			// Both Explore pages: media, and documents (2.6.0,
			$explore_page_ids = array_filter(
				array(
					(int) get_option( 'mvs_page_explore', 0 ),
					(int) get_option( 'mvs_page_explore_documents', 0 ),
				)
			);
			if ( $explore_page_ids && is_page( $explore_page_ids ) ) {
				$is_gated_page = true;
			}
		}

		/**
		 * Declare additional pages gated by the private community.
		 *
		 * Pro puts its compete pages (/media/battles/ etc.) behind the same
		 * gate via this filter; a host can add its own surfaces.
		 *
		 * @since 2.3.2
		 *
		 * @param bool $is_gated_page Whether the current request is a gated MVS page.
		 */
		return (bool) apply_filters( 'mvs_community_gated_page', $is_gated_page );
	}

	/**
	 * Mark WordPress's own media list (wp/v2/media) while the community is closed to this visitor.
	 *
	 * Members' profile pictures are ordinary WordPress media, so that list names them; the site's
	 * other media stays listed.
	 *
	 * @since 2.8.2
	 *
	 * @param array<string, mixed> $args Query args.
	 * @return array<string, mixed>
	 */
	public static function mark_media_route_query( $args ) {
		if ( self::is_closed_to_visitor() ) {
			$args['mvs_no_profile_pictures'] = true;
		}
		return $args;
	}

	/**
	 * Leave members' profile pictures out of a marked media list, its total included.
	 *
	 * @since 2.8.2
	 *
	 * @param string    $where SQL WHERE.
	 * @param \WP_Query $query Query.
	 * @return string
	 */
	public static function leave_out_profile_pictures( $where, $query ) {
		if ( ! $query->get( 'mvs_no_profile_pictures' ) ) {
			return $where;
		}
		global $wpdb;
		// Not correlated, so the database reads the members' pictures once, however many files the list holds.
		return $where . $wpdb->prepare(
			" AND {$wpdb->posts}.ID NOT IN ( SELECT CAST( meta_value AS UNSIGNED ) FROM {$wpdb->usermeta} WHERE meta_key = %s )",
			ProfileService::AVATAR_META_KEY
		);
	}

	/**
	 * Is this WordPress's own media route for one member's profile picture?
	 *
	 * @param string $route Lower-cased route.
	 * @return bool
	 */
	private static function is_profile_picture_route( string $route ): bool {
		return preg_match( '#^/wp/v2/media/(\d+)#', $route, $match )
			&& get_users(
				array(
					'meta_key'    => ProfileService::AVATAR_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one picture, signed-out visitors of a closed community only.
					'meta_value'  => $match[1], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
					'number'      => 1,
					'fields'      => 'ID',
					'count_total' => false,
					'blog_id'     => 0,
				)
			);
	}

	/**
	 * Return 401 for any mvs/v1 route when the community is private and the
	 * visitor is not authorised.
	 *
	 * Runs before the controller callback, so no data is assembled for a blocked
	 * request. Only the prefixes returned by `mvs_rest_gated_route_prefixes` are
	 * touched (Free's own namespace by default; Pro appends its namespace via the
	 * filter). Third-party namespaces are left to their own gates.
	 *
	 * @param mixed            $result  Pre-dispatch short-circuit (WP_Error/response) or null.
	 * @param mixed            $server  REST server (unused).
	 * @param \WP_REST_Request $request Current request.
	 * @return mixed Unchanged result, or a 401 WP_Error for a gated route.
	 */
	public static function gate( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- $server is part of the rest_pre_dispatch signature.
		if ( null !== $result || ! ( $request instanceof \WP_REST_Request ) ) {
			return $result;
		}

		/**
		 * Whether the community is private: visitors who are not logged in are refused.
		 *
		 * Default false: standalone MediaVerse has no community-wide privacy gate. A
		 * community plugin (BuddyNext's private mode) or the Members only setting
		 * returns true. Also asked outside a REST request (front-end redirects, the
		 * settings screen, Pro's share links), where `$request` is null.
		 *
		 * @since 2.2.0
		 *
		 * @param bool                  $require Whether a login is required. Default false.
		 * @param \WP_REST_Request|null $request Current REST request, or null outside one.
		 */
		if ( ! apply_filters( 'mvs_rest_require_auth', false, $request ) ) {
			return $result;
		}

		/**
		 * Route prefixes covered by the private-community gate.
		 *
		 * Defaults to Free's own namespace. Pro appends `/mvs-pro/v1/` via this
		 * filter (same product, same privacy expectations - e.g. public
		 * tournament-bracket reads must not leak on a private community).
		 * Third-party namespaces stay out; they own their own gates.
		 *
		 * @since 2.2.0
		 *
		 * @param string[]         $prefixes Gated route prefixes.
		 * @param \WP_REST_Request $request  Current request.
		 */
		$prefixes = (array) apply_filters( 'mvs_rest_gated_route_prefixes', array( '/mvs/v1/' ), $request );

		// Normalised ONCE, and every comparison below uses this value.
		//
		// WordPress matches routes case-insensitively (`preg_match( '@^' . $route
		// . '$@i', $path )`), but get_route() hands back the path exactly as it
		// was sent. A case-sensitive prefix test therefore said "not ours" for
		// `/MVS/v1/albums` while core happily dispatched it to the real
		// controller - and since this gate is the only thing forcing auth on
		// routes that are deliberately `__return_true`, a signed-out visitor
		// read a private community's albums and media by changing the case of
		// the namespace. Reported by kta1kri; same bug class as the BuddyNext
		// fix bea05103. CWE-863. 2.5.1.
		$route = strtolower( (string) $request->get_route() );
		$gated = false;
		foreach ( $prefixes as $prefix ) {
			$prefix = strtolower( (string) $prefix );

			if ( '' !== $prefix && 0 === strpos( $route, $prefix ) ) {
				$gated = true;
				break;
			}
		}
		if ( ! $gated && ! self::is_profile_picture_route( $route ) ) {
			return $result;
		}

		/**
		 * Route prefixes EXEMPT from the private-community gate.
		 *
		 * For routes whose credential is carried by the request itself rather
		 * than the cookie session. `/serve` is the built-in case: browsers
		 * fetch it as a subresource (<img>, <video>) which sends cookies but
		 * can never send X-WP-Nonce, and core anonymizes cookie-authed REST
		 * requests without a nonce — so a session gate 401s every media file
		 * for members and guests alike. The route's real auth is the HMAC
		 * signature on the URL, validated in serve_file() together with a
		 * per-item privacy re-check; signed URLs are only minted through
		 * surfaces the gate (or the host community's page gate) covers.
		 *
		 * The pre-signed-URL tradeoff is deliberate: a signed link to a
		 * PUBLIC item keeps working for whoever holds it, exactly like an S3
		 * pre-signed URL. A site wanting a harder line can remove the
		 * exemption here; other plugins with token-authenticated routes
		 * (e.g. a payment webhook) append theirs.
		 *
		 * `/app/config` is the second built-in case, added in 2.4.0, and it is a
		 * BOOTSTRAP problem rather than a policy one: that route is where a
		 * native client learns how to sign in — the `auth` block naming the
		 * connect URL and whether password login is available. Gating it makes
		 * private-community mode unenterable from an app: the client needs the
		 * config to authenticate, and needed to authenticate to read the config.
		 *
		 * Found while building P4.4's ETag check, where an armed gate returned
		 * 401 to an anonymous config request.
		 *
		 * It carries no member content — branding, feature flags, legal URLs, the
		 * auth block and the document capability list, all of which a login
		 * screen needs before anyone has logged in. A site wanting the harder
		 * line can drop it through this same filter.
		 *
		 * `/mvs/v1/auth/app-password` is the SAME bootstrap problem as
		 * `/app/config`, one step later in the same flow: it is where a native
		 * client exchanges a WordPress password for an Application Password.
		 * Gating it is the identical catch-22 — the client needs an app
		 * password to carry an authenticated session, and needs to be
		 * authenticated to be issued one — so a Members Only site could read
		 * its own `/app/config` (which advertises password login as
		 * available) but could never actually complete it.
		 *
		 * @since 2.3.2
		 * @since 2.6.0 Added `/mvs/v1/auth/app-password`.
		 *
		 * @param string[]         $exempt  Exempt route prefixes.
		 * @param \WP_REST_Request $request Current request.
		 */
		$exempt = (array) apply_filters(
			'mvs_rest_gate_exempt_route_prefixes',
			array( '/mvs/v1/serve', '/mvs/v1/app/config', '/mvs/v1/auth/app-password' ),
			$request
		);

		foreach ( $exempt as $prefix ) {
			// Lower-cased for the same reason the gate prefixes are: $route was
			// normalised above, so an exemption carrying any upper case would
			// silently stop matching the route it names.
			$prefix = strtolower( (string) $prefix );

			// Match on a PATH BOUNDARY, not a bare string prefix. A plain
			// strpos() makes every exemption wider than the route it names:
			// `/mvs/v1/app/config` would also exempt a future
			// `/mvs/v1/app/configuration`, silently, and an exemption that grows
			// on its own is how a privacy gate develops a hole nobody added.
			// Caught by the test written for the 2.4.0 config exemption.
			$matches = ( '' !== $prefix )
				&& ( $route === $prefix || 0 === strpos( $route, rtrim( $prefix, '/' ) . '/' ) );

			if ( $matches ) {
				return $result;
			}
		}

		// The community layer decides who counts as authorised (default: logged in).
		/**
		 * Whether the current visitor may see a private community.
		 *
		 * Asked only when `mvs_rest_require_auth` is true. A community plugin can let
		 * more than logged-in members through (or fewer). Also asked for front-end
		 * page redirects, where `$request` is null.
		 *
		 * @since 2.2.0
		 *
		 * @param bool                  $can_access Default: whether the visitor is logged in.
		 * @param \WP_REST_Request|null $request    Current REST request, or null outside one.
		 */
		if ( (bool) apply_filters( 'mvs_rest_can_access', is_user_logged_in(), $request ) ) {
			return $result;
		}

		return new \WP_Error(
			'mvs_community_private',
			is_user_logged_in() ? __( 'This community is private, and your account does not have access to it.', 'wpmediaverse' ) : __( 'This community is private. Please log in to view it.', 'wpmediaverse' ),
			// 403 for a signed-in member the community refuses: the apps end the session on a 401.
			array( 'status' => rest_authorization_required_code() )
		);
	}
}
