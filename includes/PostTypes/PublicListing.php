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
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'filter_sitemap' ), 10, 2 );
		add_filter( 'wp_sitemaps_users_query_args', array( self::class, 'filter_users_sitemap' ) );
		add_filter( 'rest_user_query', array( self::class, 'filter_rest_users' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'hide_paused_rest_user' ), 10, 3 );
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
	 * GET /wp/v2/users/<id> for a paused member answers as core does for no such user, except to the member and to
	 * viewers who may list users.
	 *
	 * @param mixed            $result  Response so far.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function hide_paused_rest_user( $result, $server, $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- rest_pre_dispatch signature.
		if ( null !== $result || ! $request instanceof \WP_REST_Request || 'GET' !== $request->get_method()
			|| ! preg_match( '#^/wp/v2/users/(\d+)/?$#i', untrailingslashit( (string) $request->get_route() ), $match ) ) {
			return $result;
		}
		$user_id = (int) $match[1];
		if ( get_current_user_id() === $user_id || current_user_can( 'list_users' ) || ! \WPMediaVerse\Services\AccountDeletionService::is_paused( $user_id ) ) {
			return $result;
		}
		return new \WP_Error( 'rest_user_invalid_id', __( 'Invalid user ID.', 'default' ), array( 'status' => 404 ) ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- core's own words for no such user.
	}

	/**
	 * Core's users sitemap lists every author of a public post type, albums included: a member paused for deletion
	 * is left out, the same as everywhere else.
	 *
	 * @param array<string, mixed> $args WP_User_Query args.
	 * @return array<string, mixed>
	 */
	public static function filter_users_sitemap( $args ) {
		$paused = \WPMediaVerse\Services\AccountDeletionService::paused_ids();
		if ( $paused ) {
			$args['exclude'] = array_merge( (array) ( $args['exclude'] ?? array() ), $paused );
		}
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
	 * @param array $authors Authors already left out.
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
		// Read `author` the way WP_Query does: a list where a minus sign, a zero or an empty entry leaves out.
		$raw    = urldecode( (string) $query->get( 'author' ) );
		$listed = in_array( $raw, array( '', '0' ), true ) ? array() : array_map( 'intval', (array) preg_split( '/[,\s]+/', $raw ) );
		$named  = array_merge( array_filter( $listed, static fn( int $id ): bool => $id > 0 ), array_map( 'intval', (array) $query->get( 'author__in' ) ) );
		$left   = array_merge( (array) $query->get( 'author__not_in' ), array_map( 'abs', array_filter( $listed, static fn( int $id ): bool => $id <= 0 ) ) );
		$hidden = self::hidden_authors( $left );
		if ( $named && ! $left && ! array_intersect( $named, $hidden ) ) {
			return;
		}
		// WP_Query drops the authors it is asked for once anyone is left out, so it gets one list, never both.
		$query->set( 'author', '' );
		$query->set( 'author__in', $named ? ( array_values( array_diff( $named, $hidden ) ) ?: array( 0 ) ) : array() );
		$query->set( 'author__not_in', $named ? array() : $hidden );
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
