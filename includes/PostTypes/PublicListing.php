<?php
/**
 * Keeps non-public albums and collections out of WordPress's own listings.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\PostTypes;

defined( 'ABSPATH' ) || exit;

/**
 * Albums and collections are public post types, so core lists them in their
 * archive, their RSS feed and the XML sitemap without asking MediaVerse about
 * their privacy. Those listings show only public
 * ones and never a member's Favorites collection. Single pages keep their own
 * gate (TemplateLoader); site search leaves them out through
 * `exclude_from_search` on the post types.
 *
 * @since 2.6.2
 */
final class PublicListing {

	const POST_TYPES = array( 'mvs_album', 'mvs_collection' );

	/**
	 * Hook the archive/feed query and the sitemap query.
	 */
	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'filter_listing' ) );
		add_action( 'pre_get_posts', array( self::class, 'filter_author_listing' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'filter_sitemap' ), 10, 2 );
		add_filter( 'wp_sitemaps_users_query_args', array( self::class, 'filter_users_sitemap' ) );
		add_filter( 'rest_user_query', array( self::class, 'filter_rest_users' ) );
		// Every REST post type's list query, whether registered before this runs or after.
		foreach ( get_post_types( array( 'show_in_rest' => true ), 'objects' ) as $post_type => $object ) {
			self::hook_rest_post_query( $post_type, $object );
		}
		add_action( 'registered_post_type', array( self::class, 'hook_rest_post_query' ), 10, 2 );
		add_action( 'bp_pre_user_query_construct', array( self::class, 'hide_paused_bp_members' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'hide_paused_rest_user' ), 10, 3 );
		add_action( 'template_redirect', array( self::class, 'hide_paused_member_page' ), 1 );
	}

	/**
	 * The author archive (/?author=<id>) and the BuddyPress member page of a member paused for deletion answer as for
	 * no such member, except to the member and the site's moderators.
	 */
	public static function hide_paused_member_page(): void {
		$user_id = is_author() ? (int) get_queried_object_id() : ( function_exists( 'bp_displayed_user_id' ) ? (int) bp_displayed_user_id() : 0 );
		if ( ! $user_id || ! \WPMediaVerse\Services\AccountDeletionService::hidden_from_viewer( $user_id ) ) {
			return;
		}
		if ( function_exists( 'buddypress' ) ) {
			// What BuddyPress does for an unknown member slug: no displayed member, no component.
			buddypress()->displayed_user    = new \stdClass();
			buddypress()->current_component = '';
		}
		global $wp_query;
		$wp_query->set_404();
		// set_404() keeps is_feed and the posts: the author feed would still print them, with the name.
		$wp_query->is_feed     = false;
		$wp_query->posts       = array();
		$wp_query->post        = null;
		$wp_query->post_count  = 0;
		$wp_query->found_posts = 0;
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Core's REST user list leaves out a member paused for deletion too, except for viewers who may list users.
	 *
	 * @param array<string, mixed> $args WP_User_Query args.
	 * @return array<string, mixed>
	 */
	public static function filter_rest_users( $args ) {
		return current_user_can( 'list_users' ) ? $args : self::filter_users_sitemap( $args );
	}

	/**
	 * Hook a REST post type's list query (/wp/v2/posts?author=..., pages, attachments, ours).
	 *
	 * @param string        $post_type Post type.
	 * @param \WP_Post_Type $object    Its object.
	 */
	public static function hook_rest_post_query( $post_type, $object ): void {
		if ( ! empty( $object->show_in_rest ) ) {
			add_filter( "rest_{$post_type}_query", array( self::class, 'filter_rest_posts' ) );
		}
	}

	/**
	 * A REST post list (with or without ?author= / ?author_exclude=) leaves out the members paused for deletion, the
	 * same as the front-end lists, except for the member and viewers who may list users.
	 *
	 * @param array<string, mixed> $args WP_Query args.
	 * @return array<string, mixed>
	 */
	public static function filter_rest_posts( $args ) {
		$hidden = current_user_can( 'list_users' ) ? array() : \WPMediaVerse\Services\AccountDeletionService::hidden_from_viewer_ids();
		if ( $hidden ) {
			self::narrow_authors( $args, static fn( array $left ): array => array_merge( $left, $hidden ) );
		}
		return $args;
	}

	/**
	 * BuddyPress member lists (the Members directory and its search, GET /buddypress/v1/members) leave out the members
	 * paused for deletion, except for the member and viewers who may list users.
	 *
	 * @param object $query BP_User_Query, before it runs.
	 */
	public static function hide_paused_bp_members( $query ): void {
		$hidden = current_user_can( 'list_users' ) ? array() : \WPMediaVerse\Services\AccountDeletionService::hidden_from_viewer_ids();
		if ( ! $hidden ) {
			return;
		}
		// A user_ids list skips the query, and with it the exclude.
		$user_ids = $query->query_vars['user_ids'] ?? false;
		if ( false !== $user_ids ) {
			$query->query_vars['user_ids'] = array_values( array_diff( wp_parse_id_list( $user_ids ), $hidden ) ) ?: array( 0 );
		}
		$query->query_vars['exclude'] = array_merge( wp_parse_id_list( $query->query_vars['exclude'] ?? array() ), $hidden );
	}

	/**
	 * GET or HEAD naming a paused member answers as for no such user, except to the member, moderators and viewers
	 * who may list users. One rule, so every current and future sub-route is covered:
	 *  - /wp/v2/users/<id> and its sub-routes: the path id and the id the controller reads (id, or user_id below it);
	 *  - any /buddypress/ route: the members/<id> path id and the id a members route reads, the <user_id> ending
	 *    xprofile/<field>/data/<user_id>, and any user_id argument (xprofile fields and groups, avatar, cover, ...).
	 * A query argument beats the path in the controller, so both are checked, after routing.
	 *
	 * @param mixed            $response Response so far.
	 * @param array<mixed>     $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function hide_paused_rest_user( $response, $handler, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- rest_request_before_callbacks signature.
		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$route = (string) $request->get_route();
		$ids   = array();
		if ( preg_match( '#^/wp/v2/users/(\d+)(/.*)?$#i', $route, $m ) ) {
			$ids = array( (int) $m[1], (int) $request[ empty( $m[2] ) || '/' === $m[2] ? 'id' : 'user_id' ] );
		} elseif ( 0 === stripos( $route, '/buddypress/' ) ) {
			$ids[] = (int) $request['user_id'];
			if ( preg_match( '#^/buddypress/v[12]/members/(\d+)(/.*)?$#i', $route, $m ) ) {
				$ids[] = (int) $m[1];
				$ids[] = empty( $m[2] ) || '/' === $m[2] ? (int) $request['id'] : 0;
			} elseif ( preg_match( '#^/buddypress/v[12]/xprofile/\d+/data/(\d+)/?$#i', $route, $m ) ) {
				$ids[] = (int) $m[1];
			}
		}
		if ( ! array_filter( $ids ) || current_user_can( 'list_users' ) ) {
			return $response;
		}
		if ( array_intersect( $ids, \WPMediaVerse\Services\AccountDeletionService::hidden_from_viewer_ids() ) ) {
			return new \WP_Error( 'rest_user_invalid_id', __( 'User not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}
		return $response;
	}

	/**
	 * Core's users sitemap lists every author of a public post type, albums included: a member paused for deletion
	 * is left out, the same as everywhere else.
	 *
	 * @param array<string, mixed> $args WP_User_Query args.
	 * @return array<string, mixed>
	 */
	public static function filter_users_sitemap( $args ) {
		global $wpdb;
		// A clause, not an exclude list: WP_User_Query ANDs it with everything else, so include= cannot name them.
		$args                 = (array) $args;
		$args['meta_query']   = (array) ( $args['meta_query'] ?? array() ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- NOT EXISTS on one usermeta key.
		$args['meta_query'][] = array(
			'key'     => $wpdb->get_blog_prefix() . \WPMediaVerse\Services\AccountDeletionService::PAUSE_OPTION,
			'compare' => 'NOT EXISTS',
		);
		return $args;
	}

	/**
	 * Meta query matching albums and collections anyone may see.
	 *
	 * @return array
	 */
	public static function meta_query(): array {
		return array(
			'relation' => 'AND',
			array(
				'relation' => 'OR',
				array(
					'key'   => \WPMediaVerse\Services\AlbumService::PRIVACY_META,
					'value' => 'public',
				),
				array(
					'key'     => \WPMediaVerse\Services\AlbumService::PRIVACY_META,
					'compare' => 'NOT EXISTS',
				),
			),
			array(
				'key'     => \WPMediaVerse\Social\FavoriteService::FAVORITES_META,
				'compare' => 'NOT EXISTS',
			),
		);
	}

	/**
	 * Add the members hidden from this viewer to the authors a listing leaves out.
	 *
	 * @param mixed[] $authors Authors already left out.
	 * @return int[]
	 */
	private static function hidden_authors( array $authors ): array {
		$viewer = get_current_user_id();
		return \WPMediaVerse\Services\PrivacyService::staff_sees( $viewer )
			? $authors
			: array_merge( $authors, \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer ) );
	}

	/**
	 * Archive and feed of an album/collection type: public ones only.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_listing( $query ): void {
		if ( is_admin() || ! ( $query->is_main_query() || $query->is_feed() ) || $query->is_singular() ) {
			return;
		}
		if ( ! array_intersect( (array) $query->get( 'post_type' ), self::POST_TYPES ) ) {
			return;
		}
		$existing = (array) $query->get( 'meta_query' );
		$query->set(
			'meta_query',
			$existing
				? array(
					'relation' => 'AND',
					$existing,
					self::meta_query(),
				)
				: self::meta_query()
		);
		self::narrow_authors( $query->query_vars, array( self::class, 'hidden_authors' ) );
	}

	/**
	 * Front-end author lists and feeds of any post type (?author=1,<id>, author__in) leave out the members paused for
	 * deletion. A single-author page is left to hide_paused_member_page(), which answers 404.
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function filter_author_listing( $query ): void {
		if ( is_admin() || ! ( $query->is_main_query() || $query->is_feed() ) || $query->is_singular()
			|| array_intersect( (array) $query->get( 'post_type' ), self::POST_TYPES ) // filter_listing() covers these.
			|| '' !== (string) $query->get( 'author_name' ) ) { // /author/<name>/: one member, the 404 gate's job.
			return;
		}
		$paused = \WPMediaVerse\Services\AccountDeletionService::hidden_from_viewer_ids();
		if ( ! $paused || ( ! $query->get( 'author' ) && ! $query->get( 'author__in' ) ) ) {
			return;
		}
		if ( preg_match( '/^\d+$/D', (string) $query->get( 'author' ) ) && ! $query->get( 'author__in' ) ) {
			return; // ?author=<id>: one member, the 404 gate's job.
		}
		self::narrow_authors( $query->query_vars, static fn( array $left ): array => array_merge( $left, $paused ) );
	}

	/**
	 * Leave the hidden members out of a query's authors.
	 *
	 * @param array<string, mixed> $vars WP_Query vars ($query->query_vars, or the REST query args).
	 * @param callable             $hide Authors already left out => every author to leave out.
	 */
	private static function narrow_authors( array &$vars, callable $hide ): void {
		// Read `author` the way WP_Query does: a list where a minus sign, a zero or an empty entry leaves out.
		$raw    = urldecode( (string) ( $vars['author'] ?? '' ) );
		$listed = in_array( $raw, array( '', '0' ), true ) ? array() : array_map( 'intval', (array) preg_split( '/[,\s]+/', $raw ) );
		$named  = array_merge( array_filter( $listed, static fn( int $id ): bool => $id > 0 ), array_map( 'intval', (array) ( $vars['author__in'] ?? array() ) ) );
		$left   = array_merge( array_map( 'intval', (array) ( $vars['author__not_in'] ?? array() ) ), array_map( 'abs', array_filter( $listed, static fn( int $id ): bool => $id <= 0 ) ) );
		$hidden = $hide( $left );
		if ( $named && ! $left && ! array_intersect( $named, $hidden ) ) {
			return;
		}
		// WP_Query drops the authors it is asked for once anyone is left out, so it gets one list, never both.
		$vars['author']         = '';
		$vars['author__in']     = $named ? ( array_values( array_diff( $named, $hidden ) ) ?: array( 0 ) ) : array();
		$vars['author__not_in'] = $named ? array() : $hidden;
	}

	/**
	 * XML sitemap of an album/collection type: public ones only.
	 *
	 * @param array  $args      WP_Query args.
	 * @param string $post_type Post type of this sitemap.
	 * @return array
	 */
	public static function filter_sitemap( $args, $post_type ) {
		if ( in_array( $post_type, self::POST_TYPES, true ) ) {
			$args['meta_query']     = self::meta_query(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by the sitemap page size.
			$args['author__not_in'] = self::hidden_authors( (array) ( $args['author__not_in'] ?? array() ) );
			// A community closed to this visitor names none of them.
			if ( \WPMediaVerse\REST\CommunityPrivacyGate::is_closed_to_visitor() ) {
				$args['post__in'] = array( 0 );
			}
		}
		return $args;
	}
}
