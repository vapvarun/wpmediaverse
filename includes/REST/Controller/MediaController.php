<?php
/**
 * Media REST controller.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\REST\Controller;

use WPMediaVerse\Core\MediaTypes;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPMediaVerse\Core\Plugin;
use WPMediaVerse\REST\Idempotency;
use WPMediaVerse\REST\RateLimiter;
use WPMediaVerse\Services\PrivacyService;

/**
 * REST controller for media items.
 */
class MediaController extends WP_REST_Controller {

	/**
	 * REST API namespace.
	 *
	 * @var string
	 */
	protected $namespace = 'mvs/v1';

	/**
	 * REST API base route.
	 *
	 * @var string
	 */
	protected $rest_base = 'media';

	/**
	 * Privacy service instance.
	 *
	 * @var PrivacyService
	 */
	private $privacy;

	/**
	 * Constructor.
	 *
	 * @param PrivacyService $privacy Privacy service instance.
	 */
	public function __construct( PrivacyService $privacy ) {
		$this->privacy = $privacy;
	}

	/**
	 * Arguments of the media update route.
	 *
	 * Declare every editable field so OPTIONS documents the real
	 * contract (the planned mobile app + BuddyNext rely on the
	 * schema) and REST validates types. None are required:
	 * update_item treats an omitted key as "leave unchanged" and
	 * still sanitizes each value itself — these are the schema
	 * layer, not a replacement for that. `privacy` is left as a
	 * free string (no enum) because the privacy set is extensible
	 * via the mvs_privacy_can_view filter; a hard enum would
	 * reject Pro/extension-added levels.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function update_item_args(): array {
		return array(
			'id'             => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
			'title'          => array(
				'type'        => 'string',
				'minLength'   => 1,
				'description' => __( 'Media title. Cannot be empty when supplied; omit the field to leave the title unchanged.', 'wpmediaverse' ),
			),
			'description'    => array(
				'type'        => 'string',
				'description' => __( 'Media description (post HTML allowed).', 'wpmediaverse' ),
			),
			'slug'           => array(
				'type'        => 'string',
				'description' => __( 'Explicit URL slug. Omit to keep the current slug.', 'wpmediaverse' ),
			),
			'privacy'        => array(
				'type'        => 'string',
				'description' => __( 'Privacy level (public, members, loggedin, friends, group, space, private, custom, or an extension-added level). "space" is honoured only when the media is on a Space drive (see the mvs_media_drive filter); on a personal drive it resolves to private.', 'wpmediaverse' ),
			),
			'custom_users'   => self::people_arg(),
			'allow_download' => array(
				'type'        => 'boolean',
				'description' => __( 'Whether viewers may download the original file.', 'wpmediaverse' ),
			),
			'allow_comments' => array(
				'type'        => 'boolean',
				'description' => __( 'Whether members may add new comments. Existing comments stay visible.', 'wpmediaverse' ),
			),
			'tags'           => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'Tag names. Send [] to clear.', 'wpmediaverse' ),
			),
			'categories'     => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'description' => __( 'Category term IDs. Send [] to clear.', 'wpmediaverse' ),
			),
		);
	}

	/**
	 * The people list every write that takes a privacy accepts.
	 *
	 * @since 2.8.2
	 *
	 * @return array<string, mixed>
	 */
	public static function people_arg(): array {
		return array(
			'type'        => 'array',
			'items'       => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
			'description' => __( 'User IDs who may see the item. Required when privacy changes to "custom" (Specific People); ignored for any other level.', 'wpmediaverse' ),
		);
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		// PUBLIC_OK on the four __return_true callbacks in this controller
		// (GET /media, POST /media/{id}/view, GET /media/{id}/access,
		// GET /media/{id}/group):
		// - GET /media — handler SQL at line 254-262 enforces
		// `moderation_status='approved' AND (privacy='public' OR
		// privacy='members' OR post_author=$current)`. Privacy gate
		// in the query, not the callback.
		// - POST /media/{id}/view — deliberate analytics ingest; counts
		// anonymous views by intent. Rate-limited inside record_view().
		// Hardening flagged for v1.3 (require session token); not a bug
		// today.
		// - GET /media/{id}/access — read-only access boolean. Returns
		// {can_view: bool} only — non-disclosive in itself.
		// - GET /media/{id}/group — gallery navigation; inherits the
		// privacy filter via MediaRepository.
		// Triaged 2026-05-01 (Item 5). All write routes
		// (POST /media, PUT/DELETE /media/{id}, POST /media/{id}/replace)
		// carry proper permission_callbacks.
		// GET /media — list, POST /media — create.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => Idempotency::args() + array( 'custom_users' => self::people_arg() ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		// GET/PUT/DELETE /media/{id}.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->update_item_args(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'whole_post' => array(
							'description' => __( 'Delete the whole post: every photo or file of the gallery the item is in.', 'wpmediaverse' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
			)
		);

		// POST /media/{id}/replace — replace the file for an existing media item.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/replace',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'replace_file' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		$this->register_item_info_routes();

		// GET /media/{id}/group — get all items in same gallery group.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/group',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_group_items' ),
				'permission_callback' => '__return_true',
				'args'                => $this->group_route_args(),
			)
		);

		// GET /me/media — current user's media.
		register_rest_route(
			$this->namespace,
			'/me/media',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_items' ),
				'permission_callback' => function () {
					return is_user_logged_in();
				},
				'args'                => $this->get_collection_params(),
			)
		);
	}

	/**
	 * Routes that answer about one item without returning it: view, download and
	 * share events, linked spaces, a viewability check.
	 *
	 * @since 2.6.2
	 */
	private function register_item_info_routes(): void {
		// POST /media/{id}/view — record a view.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/view',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_view' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// POST /media/{id}/download — record a download event + increment downloads stat.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/download',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_download' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// POST /media/{id}/share — record a share event + increment shares stat.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/share',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_share' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// GET /media/{id}/spaces - the spaces an item is linked into (2.6.2), for
		// a community plugin that shows where a document lives.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/spaces',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_item_spaces' ),
				'permission_callback' => array( $this, 'get_item_permissions_check' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// GET /media/{id}/access — check access.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/access',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'check_access' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Whether the media feed may still serve documents.
	 *
	 * Production Rule 3 escape hatch. Until 2.4.0 `GET /media?media_type=document`
	 * returned document rows, and the parameter has advertised `document` in its
	 * enum since the first release — so a site or client depending on that can
	 * restore it with one line:
	 *
	 *     add_filter( 'mvs_media_feed_allows_documents', '__return_true' );
	 *
	 * Restoring it re-opens the two problems described in `get_items()`, so it is
	 * a migration aid rather than a supported configuration. The filter stays for
	 * at least two majors; removal no earlier than 4.0.
	 *
	 * @since 2.4.0
	 *
	 * @return bool True when documents may be served by the media feed.
	 */
	public static function media_feed_allows_documents(): bool {
		/**
		 * Filters whether the media feed may serve document rows.
		 *
		 * @since 2.4.0
		 *
		 * @param bool $allowed Default false — documents are read through the
		 *                      document routes, not the media feed.
		 */
		return (bool) apply_filters( 'mvs_media_feed_allows_documents', false );
	}

	/**
	 * GET /media?slug=: the one item behind a link slug, as a one-item list, or an empty list.
	 *
	 * @since 2.8.2 Split out of get_items().
	 *
	 * @param string          $slug    Slug as sent.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	private function get_items_by_slug( string $slug, $request ) {
		$mvs_by_slug = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )
			->find_by_link( sanitize_title( $slug ) );

		$found_id = $mvs_by_slug['media_id'] ?? 0;
		// Same gate as the id route and the include branch: a slug
		// must not reveal an item the viewer may not see.
		if ( $found_id && $this->privacy->can_view( (int) $found_id, get_current_user_id() ) ) {
			$item = $this->prepare_item_for_response( (int) $found_id, $request );
			return rest_ensure_response( $item ? array( $item ) : array() );
		}
		return rest_ensure_response( array() );
	}

	/**
	 * GET /media?include=: full objects for an id list, privacy-gated per item, request order kept, at most 100.
	 *
	 * @since 2.8.2 Split out of get_items().
	 *
	 * @param mixed           $include Ids as sent.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	private function get_included_items( $include, $request ) {
		$ids = array_slice( array_values( array_unique( array_filter( array_map( 'intval', (array) $include ) ) ) ), 0, 100 );
		if ( empty( $ids ) ) {
			return rest_ensure_response( array() );
		}
		$viewer = get_current_user_id();
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( $ids );
		self::prime_viewer_state( $ids, $viewer );
		$items = array();
		foreach ( $ids as $mid ) {
			if ( ! $this->privacy->can_view( $mid, $viewer ) ) {
				continue;
			}
			$item = $this->prepare_item_for_response( $mid, $request );
			if ( $item ) {
				$items[] = $item;
			}
		}
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) count( $items ) );
		return $response;
	}

	/**
	 * Get collection of media items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		// Rate limit public reads: 120/min per user/IP to prevent scraping.
		$rate_check = RateLimiter::check( 'media_read', 120, 60 );

		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		global $wpdb;

		// Slug lookup — return single item by slug column in mvs_media_index.
		//
		// TYPE-CHECKED, not just truthy. `slug` is not a declared arg on this
		// collection route, so `get_param()` is not guaranteed to hand back a
		// string — and a non-string is TRUTHY, so the old `if ( $slug )` let it
		// through to `sanitize_title()`, which fataled the whole route:
		//
		// GET /mvs/v1/media?slug=  ->  500
		// Uncaught TypeError: preg_match(): Argument #2 ($subject) must be of
		// type string, WP_REST_Request given
		//
		// Pre-existing and unrelated to the repository migration — verified by
		// reproducing it with this file reverted. The same param is already
		// handled this way further down in this class; this is that pattern.
		$slug = $request->get_param( 'slug' );
		if ( is_string( $slug ) && '' !== trim( $slug ) ) {
			return $this->get_items_by_slug( $slug, $request );
		}

		// Batch fetch by explicit IDs — lets the app resolve an ID list (album
		// items, etc.) into full canonical media objects in ONE call instead of
		// N. Privacy-gated per item, request order preserved, capped at 100.
		$include = $request->get_param( 'include' );
		if ( ! empty( $include ) ) {
			return $this->get_included_items( $include, $request );
		}

		$per_page = \WPMediaVerse\REST\Pagination::resolve_per_page( $request );
		$page     = \WPMediaVerse\REST\Pagination::resolve_page( $request );
		$offset   = ( $page - 1 ) * $per_page;
		$user_id  = get_current_user_id();

		$media_type = $request->get_param( 'media_type' );
		$author     = $request->get_param( 'author' );

		// No media_type != '' guard: it would only hide the privacy-only stub rows
		// albums and collections once left in mvs_media_index, and Migrator v26
		// evicted those rows entirely. What filters below is a positive type
		// group, which is a different and stronger guarantee.
		// status = 'publish' is NOT optional here, and its absence is why a trashed
		// item kept appearing at the top of the feed with a working signed URL: the
		// owner removed it and every member -- and the mobile app, which reads this
		// same route -- went on being served it.
		//
		// The column is a lifecycle field with several legitimate non-publish
		// values (trash, and scheduled rows from before 2.6.2), so this must
		// assert publish rather than exclude trash; != 'trash' would leak scheduled
		// items instead. MediaRepository's shared query builder already defaults to
		// exactly this, which is why the slug lookup and the album-items query were
		// never affected -- this route hand-builds its WHERE and simply omitted it.
		$where  = array( 'status = %s', 'moderation_status = %s' );
		$params = array( 'publish', 'approved' );

		// The owner and moderators also see held, flagged and rejected items (each marked), by the same rule as the
		// profile's tiles and count (MediaRepository::author_listing_scope()), so count, grid and Load More agree.
		$mvs_viewer_id = get_current_user_id();
		$mvs_scope     = $author ? \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->author_listing_scope( (int) $author, $mvs_viewer_id, 'publish', '' ) : null;
		if ( $mvs_scope && '' === $mvs_scope['moderation_status'] ) {
			$where[1] = "moderation_status IN ( 'approved', 'flagged', 'pending', 'rejected' )";
			array_pop( $params );
		}
		if ( $mvs_scope && $mvs_scope['with_held'] ) {
			$where[0] = "( status = %s OR ( status = 'draft' AND moderation_status = 'pending' ) )";
		}

		// POSITIVE INCLUSION, never exclusion. This clause must not read
		// media_type != '' — which answers "what do I not want today" and passes
		// every future type straight through. `document` rows would land in
		// this feed, and in the mobile app that reads the same route, without a line
		// of code changing. The trashed-media leak was the same shape: it
		// too carried a media_type predicate and still leaked.
		//
		// An explicit ?media_type= is honoured for the MEDIA vocabulary, and it is
		// validated against the known types rather than passed through, so an
		// unknown value narrows to nothing instead of silently widening the feed.
		//
		// `document` is REFUSED here, and that is a deliberate reversal. The
		// comment this replaced read "that is how a document surface asks for
		// documents", but the document library does not ask through this route:
		//
		// 1. It reads documents under MEDIA privacy (public / members / author).
		// Document access is grants-first through the folder ancestor chain
		// (design §5), so once PermissionService lands this route resolves the
		// wrong answer by construction — an ACL bypass, not a stale filter.
		//
		// 2. On a document, `public` means UNLISTED — reachable by URL, never
		// discoverable (design §5). A feed that enumerates public documents to
		// anonymous callers breaks that, and this route is read by the mobile
		// app, so the leak would ship to every client at once.
		//
		// Documents are read through the Pro document routes instead.
		// media_type takes one type or a comma list ("video,audio", the Media Player
		// picker); validate_media_type() refuses an unknown name. None = the media library.
		$mvs_types           = array_values( array_filter( array_map( 'trim', explode( ',', (string) $media_type ) ), array( MediaTypes::class, 'is_known' ) ) );
		$mvs_wants_documents = (bool) array_intersect( $mvs_types, MediaTypes::DOCUMENTS );
		if ( $mvs_wants_documents && ! self::media_feed_allows_documents() ) {
			return new WP_Error(
				'mvs_document_route',
				__( 'Documents are not served by the media feed. Use the document routes instead.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		list( $mvs_type_sql, $mvs_type_params ) = MediaTypes::in_clause( $mvs_types ? $mvs_types : MediaTypes::MEDIA_LIBRARY );
		$where[]                                = $mvs_type_sql;
		$params                                 = array_merge( $params, $mvs_type_params );

		// Privacy filtering via index table: the one listing rule Explore and the
		// activity feed share, so the three cannot drift apart again.
		list( $mvs_priv_sql, $mvs_priv_params ) = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->explore_privacy_clause( '', (int) $user_id, (int) $author );
		list( $mvs_priv_sql, $mvs_priv_params ) = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->group_scope_clause( 'i', absint( $request->get_param( 'group' ) ), (int) $user_id, $mvs_priv_sql, $mvs_priv_params );
		$where[]                                = $mvs_priv_sql;
		$params                                 = array_merge( $params, $mvs_priv_params );

		if ( $author ) {
			$where[]  = 'post_author = %d';
			$params[] = (int) $author;
		}

		// Tag filter (by slug).
		$join_clauses = array();
		$tag_slug     = $request->get_param( 'tag' );
		if ( $tag_slug ) {
			$tag_term = get_term_by( 'slug', $tag_slug, 'mvs_tag' );
			if ( $tag_term ) {
				$join_clauses[] = $wpdb->prepare(
					"INNER JOIN {$wpdb->term_relationships} mvs_tr ON mvs_tr.object_id = i.media_id AND mvs_tr.term_taxonomy_id = %d",
					$tag_term->term_taxonomy_id
				);
			}
		}

		// Category filter (by slug).
		$cat_slug = $request->get_param( 'category' );
		if ( $cat_slug ) {
			$cat_term = get_term_by( 'slug', $cat_slug, 'mvs_category' );
			if ( $cat_term ) {
				$join_clauses[] = $wpdb->prepare(
					"INNER JOIN {$wpdb->term_relationships} mvs_cr ON mvs_cr.object_id = i.media_id AND mvs_cr.term_taxonomy_id = %d",
					$cat_term->term_taxonomy_id
				);
			}
		}

		// Interest filter (activation cold-start) — `interests=auto` narrows the
		// feed to the viewer's chosen interest categories so a new user's first
		// scroll is relevant, not just globally popular. Silently no-ops for
		// anonymous viewers or those with no saved interests (never empty).
		if ( 'auto' === $request->get_param( 'interests' ) && $user_id ) {
			$interest_ids = get_user_meta( $user_id, 'mvs_interests', true );
			$interest_ids = is_array( $interest_ids ) ? array_filter( array_map( 'intval', $interest_ids ) ) : array();
			if ( $interest_ids ) {
				$ti_ph  = implode( ',', array_fill( 0, count( $interest_ids ), '%d' ) );
				$tt_ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = 'mvs_category' AND term_id IN ({$ti_ph})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						...array_values( $interest_ids )
					)
				);
				$tt_ids = array_filter( array_map( 'intval', (array) $tt_ids ) );
				if ( $tt_ids ) {
					$tt_in          = implode( ',', $tt_ids ); // Integers from the DB — safe to inline.
					$join_clauses[] = "INNER JOIN {$wpdb->term_relationships} mvs_ir ON mvs_ir.object_id = i.media_id AND mvs_ir.term_taxonomy_id IN ($tt_in)"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
			}
		}

		// Search filter — FULLTEXT index when supported, LIKE fallback otherwise.
		// FULLTEXT swap is the 100k-readiness fix (Phase 3B): LIKE '%term%' on
		// 100k rows is a sequential scan, MATCH/AGAINST hits the index.
		// `media_search_ft` is created in Migrator::migrate_to_13.
		$search = trim( (string) $request->get_param( 's' ) );
		if ( '' !== $search ) {
			// One search rule for Explore and the admin list (MediaRepository::search_clause()).
			list( $mvs_search_sql, $mvs_search_params ) = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->search_clause( $search );
			$where[]                                    = $mvs_search_sql;
			$params                                     = array_merge( $params, $mvs_search_params );
		}

		// Scope filter. The feed blocks (Instagram/Dribbble/Flickr/Pinterest)
		// offer Public / Followers / My uploads; only 'public' was implemented
		// here, so 'followers' and 'self' silently did nothing on every layout.
		// self/followers need a logged-in viewer; anonymous falls through to the
		// public-only privacy gate above.
		$scope = $request->get_param( 'scope' );
		if ( 'public' === $scope ) {
			$where[]  = 'privacy = %s';
			$params[] = 'public';
		} elseif ( 'self' === $scope && $user_id ) {
			$where[]  = 'post_author = %d';
			$params[] = $user_id;
		} elseif ( 'followers' === $scope && $user_id ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$where[]  = "post_author IN ( SELECT following_id FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND status = 'active' )";
			$params[] = $user_id;
		}

		// Exclude media from anyone on either side of a block with the viewer.
		list( $hidden_sql, $hidden_params ) = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->hidden_authors_clause( '', (int) $user_id );
		if ( '' !== $hidden_sql ) {
			$where[] = $hidden_sql;
			$params  = array_merge( $params, $hidden_params );
		}

		// Exclude non-cover gallery group items from feeds (only when explicitly requested).
		$group_covers = $request->get_param( 'group_covers' );
		if ( $group_covers ) {
			// The repository's gallery rule, matched against this feed's own conditions.
			list( $mvs_gallery_sql, $mvs_gallery_params ) = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_hidden_clause(
				'i',
				$join_clauses ? implode( ' ', $join_clauses ) : '',
				implode( ' AND ', $where ),
				$params
			);
			$where[]                                      = $mvs_gallery_sql;
			$params                                       = array_merge( $params, $mvs_gallery_params );
		}

		// Filter by specific media group ID.
		$media_group_param = sanitize_text_field( $request->get_param( 'media_group' ) ?? '' );
		if ( $media_group_param ) {
			$where[]  = "i.media_id IN (SELECT media_id FROM {$wpdb->prefix}mvs_media_meta WHERE meta_key = 'media_group' AND meta_value = %s)";
			$params[] = $media_group_param;
		}

		// `since` / `after` (2.8.2). A cursor only means something in date order, newest first.
		$delta        = \WPMediaVerse\REST\Delta::from_request( $request );
		$cursor_order = in_array( $request->get_param( 'orderby' ), array( 'date', 'created_at' ), true ) && 'asc' !== $request->get_param( 'order' );
		if ( $delta['after'] > 0 ) {
			if ( ! $cursor_order ) {
				return new \WP_Error( 'rest_invalid_param', __( 'The after cursor needs the newest-first date order.', 'wpmediaverse' ), array( 'status' => 400 ) );
			}
			$offset = 0;
		}
		// Only an item this viewer may see lends its time; any other cursor falls back to id order, so it reveals nothing.
		$cursor_row                       = $delta['after'] > 0 && $this->privacy->can_view( $delta['after'], get_current_user_id() ) ? \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_all( $delta['after'] ) : array();
		list( $delta_sql, $delta_params ) = \WPMediaVerse\REST\Delta::where( 'i.created_at', 'i.media_id', $delta['since'], $delta['after'], (string) ( $cursor_row['created_at'] ?? '' ) );
		$where                            = array_merge( $where, $delta_sql );
		$params                           = array_merge( $params, $delta_params );

		$where_sql = implode( ' AND ', $where );

		/**
		 * Filters the media feed query arguments.
		 *
		 * @since 1.0.0
		 *
		 * @param array           $query_args {
		 *     @type string[] $where    WHERE clause fragments.
		 *     @type array    $params   Prepared statement parameters.
		 *     @type string   $orderby  Sort order (date|trending|popular).
		 *     @type int      $per_page Items per page.
		 *     @type int      $offset   Query offset.
		 * }
		 * @param WP_REST_Request $request REST request object.
		 */
		$feed_args = apply_filters(
			'mvs_feed_query_args',
			array(
				'where'    => $where,
				'params'   => $params,
				'orderby'  => $request->get_param( 'orderby' ),
				'order'    => $request->get_param( 'order' ),
				'per_page' => $per_page,
				'offset'   => $offset,
			),
			$request
		);

		// Re-extract in case the filter modified them.
		$where    = $feed_args['where'];
		$params   = $feed_args['params'];
		$per_page = $feed_args['per_page'];
		$offset   = $feed_args['offset'];

		// The fragments above are the published contract of `mvs_feed_query_args`; the
		// EXECUTION belongs to the repository, which owns the table (coding Rule 7).
		$feed_page = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->feed_page(
			array(
				'where'      => $where,
				'params'     => $params,
				'join'       => ! empty( $join_clauses ) ? ' ' . implode( ' ', $join_clauses ) : '',
				'orderby'    => $request->get_param( 'orderby' ),
				'order'      => $feed_args['order'] ?? $request->get_param( 'order' ),
				'per_page'   => $per_page,
				'offset'     => $offset,
				// Exact count only for one member's listing (Media tab, dashboard); the rest look one row ahead.
				'with_total' => (bool) $author,
			)
		);

		$total   = $feed_page['total'];
		$int_ids = $feed_page['ids'];
		$sql_ids = $int_ids;

		/**
		 * Filter the final list of media IDs returned by the feed query.
		 *
		 * Allows Pro to reorder results (e.g. promote boosted media).
		 *
		 * @since 1.1.0
		 *
		 * @param int[]           $int_ids Media IDs in display order.
		 * @param WP_REST_Request $request REST request object.
		 */
		$int_ids = apply_filters( 'mvs_feed_media_ids', $int_ids, $request );

		// Batch-load the media rows + meta and the access-rules presence flag
		// for the whole page BEFORE the per-item prepare loop below, mirroring
		// the template grids (explore.php/album.php/collection.php) since
		// 1.7.0. Without this, prepare_item_for_response() -> get_all() and
		// -> sign_file_url() -> can_view() each fire one
		// query per item (this was the REST-path gap; templates were fixed).
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$repo->prefetch( $int_ids );

		// Viewer favourites/reactions for the page in 2 queries, so prepare stays bounded.
		self::prime_viewer_state( $int_ids, get_current_user_id() );
		self::prime_preview_comments( $int_ids, get_current_user_id() ); // Home's feed shows one comment under each post.
		$repo->gallery_tile_counts( $int_ids, null, $this->gallery_filter( $request ) ); // Badges count under this feed's filter.

		$items = array();
		foreach ( $int_ids as $media_id ) {
			$item = $this->prepare_item_for_response( $media_id, $request );
			if ( $item ) {
				$items[] = $item;
			}
		}

		$response = rest_ensure_response( $items );
		// Without an author nothing was counted, so there is no total to state: only whether a page follows.
		if ( $author ) {
			$response->header( 'X-WP-Total', $total );
		}
		$response->header( 'X-WP-TotalPages', (int) ceil( $total / $per_page ) );
		// Only the newest-first date order takes `after`. The cursor is the last id the query read, before
		// `mvs_feed_media_ids` (a boost can add an older item) or prepare (an item can drop out) changed the page.
		if ( $cursor_order ) {
			\WPMediaVerse\REST\Delta::next_header( $response, $feed_page['has_more'] && $sql_ids ? (int) end( $sql_ids ) : 0 );
		}

		return $response;
	}

	/**
	 * Get a single media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$media_id = (int) $request->get_param( 'id' );
		// A trashed photo reads as missing to anyone its links would 403 for (its owner included).
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id )
			|| \WPMediaVerse\Core\Plugin::container()->get( 'signed_urls' )->refuses_trashed( $media_id, get_current_user_id() ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		// Only a published public item skips the check; a story or draft answers to can_view.
		if ( 'public' !== $repo->get( $media_id, 'privacy' ) || 'publish' !== $repo->get( $media_id, 'status' ) ) {
			$viewer_id = get_current_user_id();
			if ( ! $this->privacy->can_view( $media_id, $viewer_id ) ) {
				// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
				return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
			}
		}

		$data = $this->prepare_item_for_response( $media_id, $request );
		// A signed link that saves the file (Content-Disposition: attachment), for the app on the web, where a link
		// to another site cannot save. Same rule as POST /media/{id}/download: signed in, may view, downloads allowed.
		if ( is_array( $data ) && ! empty( $data['allow_download'] ) && is_user_logged_in() ) {
			$download             = \WPMediaVerse\Core\Plugin::container()->get( 'signed_urls' )->generate( $media_id, get_current_user_id(), 0, true );
			$data['download_url'] = is_string( $download ) ? $download : '';
		}
		if ( is_array( $data ) ) {
			// What this viewer may do here, for the lightbox and the app. On the single item only: a host answers per item.
			$data['can_take_part'] = PrivacyService::can_take_part( $media_id, get_current_user_id() );
			$data['can_comment']   = \WPMediaVerse\Social\CommentService::can_comment( $media_id, get_current_user_id() );
			$data['can_react']     = \WPMediaVerse\Social\ReactionService::can_react( $media_id, get_current_user_id() );
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Args of GET /media/{id}/group: the item, and the listing's filter so the
	 * lightbox opens the set its badge counted.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function group_route_args(): array {
		return array(
			'id'         => array(
				'type'              => 'integer',
				'required'          => true,
				'sanitize_callback' => 'absint',
			),
			'media_type' => array( 'type' => 'string' ),
			'tag'        => array( 'type' => 'string' ),
			'category'   => array( 'type' => 'string' ),
			's'          => array( 'type' => 'string' ),
			'group'      => array( 'type' => 'integer' ),
		);
	}

	/**
	 * The listing filter a request carries, as query args (MediaRepository::gallery_filter_args()).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function gallery_filter( $request ): array {
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_filter_args(
			array(
				'media_type' => (string) $request->get_param( 'media_type' ),
				'tag'        => (string) $request->get_param( 'tag' ),
				'category'   => (string) $request->get_param( 'category' ),
				's'          => (string) $request->get_param( 's' ),
				'group'      => (int) $request->get_param( 'group' ),
			)
		);
	}

	/**
	 * Get all media items in the same gallery group.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_group_items( $request ) {
		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// The route is PUBLIC (permission_callback __return_true) because a public
		// gallery must open for a signed-out visitor. The privacy gate therefore
		// lives here, exactly as it does in get_item(). Without it, an anonymous
		// caller walking the id space harvests the title,
		// description, owner, filename, tags and stats of every private and
		// members-only item on the site. 404, not 403: the sibling routes answer
		// 404 for what you may not see, and an existence oracle is a leak of its
		// own.
		$mvs_viewer_id = get_current_user_id();
		if ( ! $this->privacy->can_view( $media_id, $mvs_viewer_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$repo    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$members = $repo->gallery_members( $media_id, $mvs_viewer_id, $this->gallery_filter( $request ) );
		if ( count( $members ) < 2 ) {
			return rest_ensure_response( array( $this->prepare_item_for_response( $media_id, $request ) ) );
		}

		// The badge's own set (MediaRepository::gallery_rows()), in position order.
		$repo->prefetch( $members );
		$items = array();
		foreach ( $members as $gid ) {
			$item = $this->prepare_item_for_response( (int) $gid, $request );
			if ( $item ) {
				$items[] = $item;
			}
		}

		return rest_ensure_response( $items );
	}

	/**
	 * Create a media item via file upload.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return Idempotency::run(
			'media',
			$request,
			fn() => $this->create_item_once( $request ),
			function ( int $media_id ) use ( $request ) {
				$repo = Plugin::container()->get( 'media_repository' );
				return $repo->exists( $media_id ) && get_current_user_id() === (int) $repo->get_author( $media_id )
					? $this->prepare_item_for_response( $media_id, $request )
					: null;
			}
		);
	}

	/**
	 * Create one media item from the uploaded file (create_item() runs it once per idempotency key).
	 *
	 * @since 2.8.2 Split out of create_item().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function create_item_once( $request ) {
		$rate_check = RateLimiter::check( 'media_create', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$files       = $request->get_file_params();
		$mvs_refusal = \WPMediaVerse\Services\UploadService::reject_upload_error( $files['file'] ?? null );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}
		$file = $files['file'];

		$upload_service = Plugin::container()->get( 'upload' );
		$args           = array(
			'title'       => \WPMediaVerse\Core\TemplateHelpers::title_to_save( $request->get_param( 'title' ) ),
			'description' => \WPMediaVerse\Core\TemplateHelpers::description_to_save( $request->get_param( 'description' ) ),
			// A client picks draft or publish only; any other status comes from the create-args filter.
			'status'      => 'draft' === $request->get_param( 'status' ) ? 'draft' : 'publish',
		);

		// Only set privacy if explicitly provided; otherwise UploadService uses the default option.
		$privacy_param = $request->get_param( 'privacy' );
		if ( 'dm' === $privacy_param ) {
			// Chat attachments have their own route, with the chat type list and size limit. Sending dm here used to
			// pick those limits instead of the owner's.
			return new \WP_Error(
				'mvs_invalid_privacy',
				__( 'Chat attachments are uploaded through the messages route.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}
		if ( ! empty( $privacy_param ) ) {
			$args['privacy'] = sanitize_text_field( $privacy_param );
		}
		// Asked before the file is stored. With privacy locked by the owner the level is not the member's, so neither is the list.
		$people = 'custom' === ( $args['privacy'] ?? '' ) && PrivacyService::user_may_choose_privacy() ? PrivacyService::people_to_save( $request->get_param( 'custom_users' ) ) : null;
		if ( is_wp_error( $people ) ) {
			return $people;
		}

		// Carousel / gallery-post membership travels WITH the upload rather than
		// being written after it returns. Listeners on mvs_media_uploaded have to
		// be able to see that this item is part of a group — the BuddyPress
		// activity recorder bundles on it.
		$media_group_param = sanitize_text_field( $request->get_param( 'media_group' ) ?? '' );
		if ( '' !== $media_group_param ) {
			$args['media_group']    = $media_group_param;
			$args['group_position'] = absint( $request->get_param( 'group_position' ) );
		}

		/**
		 * Filters the insert arguments of POST mvs/v1/media before the file is stored.
		 *
		 * Lets an extension act on a request parameter of its own, for example by
		 * setting a status the client may not pick itself. Return a WP_Error to
		 * refuse the upload before anything is stored.
		 *
		 * @since 2.8.2
		 *
		 * @param array<string,mixed>|WP_Error $args Arguments for UploadService::handle(); a WP_Error refuses.
		 * @param WP_REST_Request     $request The create request.
		 */
		$args = apply_filters( 'mvs_rest_media_create_args', $args, $request );
		if ( is_wp_error( $args ) ) {
			return $args;
		}
		if ( rest_sanitize_boolean( $request->get_param( 'story' ) ) && 'story' !== ( $args['status'] ?? '' ) ) {
			return new WP_Error( 'mvs_stories_unavailable', __( 'Stories are not available on this site.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$media_id = $upload_service->handle( $file, get_current_user_id(), $args );

		if ( is_wp_error( $media_id ) ) {
			return $media_id;
		}

		/**
		 * Filters the outcome of POST mvs/v1/media once the item exists.
		 *
		 * Return a WP_Error to refuse the upload: the new item is deleted through
		 * the repository's delete path and the error is the response.
		 *
		 * @since 2.8.2
		 *
		 * @param null|WP_Error   $refusal  Null to keep the item.
		 * @param int             $media_id The new media id.
		 * @param WP_REST_Request $request  The create request.
		 */
		$refusal = apply_filters( 'mvs_rest_media_created', null, $media_id, $request );
		if ( is_wp_error( $refusal ) ) {
			Plugin::container()->get( 'media_repository' )->delete_all( $media_id );
			return $refusal;
		}

		Plugin::container()->get( 'upload' )->apply_client_poster( $media_id, $files );
		if ( $people ) {
			PrivacyService::save_people( (int) $media_id, 'custom', $people );
		}

		// Comments and downloads chosen at upload, with the same rules as an edit.
		$switches = $this->item_switches( $request, (int) $media_id );
		if ( $switches ) {
			Plugin::container()->get( 'media_repository' )->set_many( (int) $media_id, $switches );
		}

		// Apply tags and categories if provided.
		$tags = $request->get_param( 'tags' );
		if ( $tags ) {
			// Accept comma-separated string or array.
			if ( is_string( $tags ) ) {
				$tags = array_map( 'trim', explode( ',', $tags ) );
			}
			$tags = array_filter( array_map( 'sanitize_text_field', $tags ) );
			if ( $tags ) {
				wp_set_object_terms( $media_id, $tags, 'mvs_tag' );
				\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'tags', wp_json_encode( array_values( $tags ) ) );
			}
		}

		$categories = $request->get_param( 'categories' );
		if ( $categories && is_array( $categories ) ) {
			wp_set_object_terms( $media_id, array_map( 'absint', $categories ), 'mvs_category' );
			$cat_terms = wp_get_object_terms( $media_id, 'mvs_category' ); // Not get_the_terms(): media are not posts.
			if ( $cat_terms && ! is_wp_error( $cat_terms ) ) {
				\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'category', wp_json_encode( array_values( wp_list_pluck( $cat_terms, 'name' ) ) ) );
			}
		}

		// Media group (gallery post) metadata is written by UploadService before
		// mvs_media_uploaded fires — see $args['media_group'] above. Nothing to do
		// here; writing it a second time would be a no-op at best.

		// Set group association if group_id is provided and user is a member.
		$group_id = absint( $request->get_param( 'group_id' ) );
		if ( $group_id > 0 && function_exists( 'groups_is_user_member' ) && groups_is_user_member( get_current_user_id(), $group_id ) ) {
			// privacy is an index column — \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set writes directly to mvs_media_index.
			\WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->apply_requested_privacy( $media_id, 'group' );
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'group_id', $group_id );

			/**
			 * Fires after media is assigned to a group.
			 *
			 * @since 1.0.0
			 *
			 * @param int $media_id Media ID.
			 * @param int $group_id Group ID.
			 */
			do_action( 'mvs_media_group_assigned', $media_id, $group_id );
		}

		$data = $this->prepare_item_for_response( $media_id, $request );

		// Surface a duplicate upload warning ("warn" mode) so the client can display a notice.
		$duplicate_of = $upload_service->get_last_duplicate_warning();
		if ( $duplicate_of > 0 ) {
			$data['duplicate_warning'] = true;
			$data['existing_media_id'] = $duplicate_of;
			// The uploader's own earlier copy: a link the note can offer.
			$data['existing_media_link'] = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $duplicate_of );
		}

		$response = rest_ensure_response( $data );
		$response->set_status( 201 );

		return $response;
	}


	/**
	 * The item's comments and downloads switches, as sent on upload or edit; a field left out is not returned.
	 *
	 * @since 2.8.2 Shared by create_item_once() and update_item().
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param int             $media_id Media ID.
	 * @return array<string,string> allow_download and/or allow_comments, as '1' or '0'.
	 */
	private function item_switches( $request, int $media_id ): array {
		$switches = array();

		// Per-item download flag from any body encoding; null is "absent", false stores '0'. Ignored while the site
		// switch is off: responses then report false for every item, and a client saving back what it read (the
		// edit modal does) would otherwise lock the item's downloads once the switch is back on. Never written for a
		// document: documents follow their own switch, not a per-item flag.
		$allow_download_param = $request->get_param( 'allow_download' );
		$is_document          = in_array( (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'media_type' ), MediaTypes::DOCUMENTS, true );
		if ( null !== $allow_download_param && ! $is_document && (bool) get_option( 'mvs_allow_downloads', true ) ) {
			$switches['allow_download'] = rest_sanitize_boolean( is_bool( $allow_download_param ) ? $allow_download_param : (string) $allow_download_param ) ? '1' : '0';
		}

		$allow_comments_param = $request->get_param( 'allow_comments' );
		if ( null !== $allow_comments_param ) {
			$switches['allow_comments'] = rest_sanitize_boolean( is_bool( $allow_comments_param ) ? $allow_comments_param : (string) $allow_comments_param ) ? '1' : '0';
		}

		return $switches;
	}

	/**
	 * The privacy an edit asks for, checked, with nothing written yet.
	 *
	 * @since 2.8.2
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param int             $media_id Media ID.
	 * @return array{0: string, 1: int[]|null}|WP_Error|null Level and, for "custom", the people; null when nothing changes.
	 */
	private function privacy_choice( $request, int $media_id ) {
		// VALIDATED HERE, not just on upload. Without it this route would store whatever
		// string it is handed: `banana` would persist and then fail closed in
		// PrivacyService's default arm, and `space` would persist on a personal-drive
		// item where check_space() can never resolve it — 200 OK, never applied,
		// member believes it saved. The vocabulary is
		// PrivacyService's single filterable list, so upload and update cannot
		// drift apart.
		$privacy = $request->get_param( 'privacy' );
		if ( ! $privacy ) {
			return null;
		}
		$clean_privacy = sanitize_text_field( $privacy );
		$current       = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'privacy' );

		// The people list decides who sees the item too; the one already stored, sent again, is no change.
		$sent           = 'custom' === $clean_privacy ? $request->get_param( 'custom_users' ) : null;
		$stored         = PrivacyService::custom_access_ids( $media_id );
		$people_changed = null !== $sent && ( array_diff( $sent, $stored ) || array_diff( $stored, $sent ) );

		// The owner may have locked privacy (Settings > General > Allow Users
		// to Set Privacy). The edit screens hide the picker then, but still
		// send the item's CURRENT level with every save, so only a change is
		// refused - and refused out loud, never silently dropped (Rule 20).
		if ( ! PrivacyService::user_may_choose_privacy() && ( $clean_privacy !== $current || $people_changed ) ) {
			return new WP_Error(
				'mvs_privacy_locked',
				__( 'Privacy is set by the site owner, so it cannot be edited here.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		// A file sent in a message stays a chat file, and nothing becomes one
		// after upload: 'dm' is uploaded by the message rules. MediaRepository refuses it too; this says so out loud.
		if ( $clean_privacy !== $current && ( 'dm' === $current || 'dm' === $clean_privacy ) ) {
			return new WP_Error(
				'mvs_privacy_dm_fixed',
				__( 'A file sent in a message keeps the privacy of its conversation.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		if ( ! in_array( $clean_privacy, PrivacyService::supported_levels(), true ) ) {
			return new WP_Error(
				'mvs_privacy_unsupported',
				__( 'That privacy level is not available on this site.', 'wpmediaverse' ),
				array( 'status' => 400 )
			);
		}

		// `space` means "the members of the Space this lives on", and a media
		// item is bound to a Space at UPLOAD, by the drive bridge. There is no
		// move-between-drives route yet, so on a personal-drive item the level
		// is unhonourable — refuse rather than store it and read as private.
		if ( 'space' === $clean_privacy ) {
			$repo       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$drive_type = (string) $repo->get( $media_id, 'drive_type' );
			$drive_id   = (int) $repo->get( $media_id, 'drive_id' );

			if ( 'user' === $drive_type || $drive_id <= 0 ) {
				return new WP_Error(
					'mvs_privacy_space_requires_drive',
					__( 'This media is not in a Space, so it cannot be limited to a Space\'s members.', 'wpmediaverse' ),
					array( 'status' => 400 )
				);
			}
		}

		// The edit screens send the CURRENT level with every save - for a
		// photo in an album that is the album's - so an unchanged value is
		// not a choice and must not overwrite the one set aside.
		if ( $clean_privacy === $current && ! $people_changed ) {
			return null;
		}

		$people = 'custom' === $clean_privacy ? PrivacyService::people_to_save( $sent ) : null;
		return is_wp_error( $people ) ? $people : array( $clean_privacy, $people );
	}

	/**
	 * Update a media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$rate_check = RateLimiter::check( 'media_update', 60, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$update_data = array();

		$title = $request->get_param( 'title' );
		if ( null !== $title ) {
			$clean_title = \WPMediaVerse\Core\TemplateHelpers::title_to_save( $title );

			// An explicitly-sent empty title is a mistake, not "leave it
			// alone" — silently ignoring it would let the edit modal appear
			// to save while the old title stayed, which is worse than saying
			// no. Refuse it (Coding Rule 20: a refusal is never a success
			// response) so the caller can show why. Whitespace-only counts as
			// empty; " " is not a name.
			//
			// The guard belongs here and not only in the UI: without it any
			// REST client — including the planned native app — can leave a
			// media item with no name at all, which is exactly how the
			// pre-existing empty-title rows on QA sites were produced.
			if ( '' === trim( $clean_title ) ) {
				return new WP_Error(
					'mvs_empty_title',
					__( 'Media title cannot be empty.', 'wpmediaverse' ),
					array( 'status' => 400 )
				);
			}

			$update_data['title'] = $clean_title;
			// IMPORTANT: do NOT regenerate slug from the title. Title edits
			// must NOT change the public URL — that breaks inbound links,
			// shared OG cards, search-engine cache, and the URL the user
			// just had in their address bar (which would 404 on reload).
			// Callers that want to change the slug pass it explicitly via
			// the `slug` param below; everyone else gets URL stability.
		}

		// Explicit slug change — only when the caller explicitly supplies a
		// slug. Sanitized + uniqueness-checked against every other row.
		$slug_param = $request->get_param( 'slug' );
		if ( null !== $slug_param && '' !== trim( (string) $slug_param ) ) {
			$repo                = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
			$requested_slug      = sanitize_title( (string) $slug_param );
			$update_data['slug'] = $repo->generate_unique_slug( $requested_slug, $media_id );
		}

		$description = $request->get_param( 'description' );
		if ( null !== $description ) {
			$update_data['description'] = \WPMediaVerse\Core\TemplateHelpers::description_to_save( $description );
		}

		$choice = $this->privacy_choice( $request, $media_id );
		if ( is_wp_error( $choice ) ) {
			return $choice;
		}

		// JSON body inspection — used by the tags/categories block further
		// down to distinguish "key omitted" (leave alone) from "key sent as
		// null/empty" (intentional clear).
		$json_params = $request->get_json_params();
		$json_params = is_array( $json_params ) ? $json_params : array();

		$sent_categories = array_key_exists( 'categories', $json_params ) && is_array( $request->get_param( 'categories' ) ) ? $request->get_param( 'categories' ) : null;
		$refused         = self::unknown_categories( (array) $sent_categories );
		if ( $refused ) {
			return $refused;
		}

		$update_data = array_merge( $update_data, $this->item_switches( $request, $media_id ) );

		$before       = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->edit_snapshot( $media_id );
		$text_refusal = \WPMediaVerse\Services\MemberText::refusal( 'media', $media_id, get_current_user_id(), array_intersect_key( $update_data, array_flip( array( 'title', 'description' ) ) ), array(), $before );
		if ( $text_refusal ) {
			return $text_refusal;
		}

		// Every refusal above ran before any write; from here on the edit lands.

		$privacy_changed = false;
		if ( $choice ) {
			PrivacyService::save_people( $media_id, ...$choice );
			// A photo in an album shows with the album's privacy; the member's
			// choice is kept for when it leaves the album.
			if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->keep_own_privacy_if_in_album( $media_id, $choice[0] ) ) {
				$update_data['privacy'] = $choice[0];
				$privacy_changed        = true;
			}
		}

		// Write all index/meta changes in one call.
		if ( ! empty( $update_data ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set_many( $media_id, $update_data );
		}

		if ( isset( $update_data['description'] ) ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'mentions' )->sync_description( $media_id );
		}

		// The privacy answer this request already gave is now stale. PrivacyService
		// memoises can_view() per media:user for the request, and the response
		// prepared below asks it again — without this, an item just made private
		// can still be described as viewable in the very response that changed it.
		if ( $privacy_changed ) {
			$this->privacy->flush_cache();
		}

		if ( array_key_exists( 'tags', $json_params ) && is_array( $request->get_param( 'tags' ) ) ) {
			self::save_tags( $media_id, $request->get_param( 'tags' ) );
		}

		$refused = null === $sent_categories ? null : self::save_categories( $media_id, $sent_categories );

		// Announced before a refusal too: the fields written above did change.
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->announce_edit( $media_id, $before, get_current_user_id() );
		\WPMediaVerse\Services\MemberText::saved( 'media', $media_id, get_current_user_id() );
		if ( $refused ) {
			return $refused;
		}

		return rest_ensure_response( self::with_tag_urls( $this->prepare_item_for_response( $media_id, $request ), $media_id, array_key_exists( 'tags', $json_params ) ) );
	}

	/**
	 * Save an edit's tags: the taxonomy and the cached name list.
	 *
	 * @since 2.8.2
	 *
	 * @param int          $media_id Media ID.
	 * @param array<mixed> $tags     Tag names as sent.
	 */
	private static function save_tags( int $media_id, array $tags ): void {
		$tags = array_map( 'sanitize_text_field', $tags );
		wp_set_object_terms( $media_id, $tags, 'mvs_tag' );
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'tags', wp_json_encode( array_values( $tags ) ) );
	}

	/**
	 * Refuse an edit that names a category that does not exist: WordPress drops an unknown id in
	 * silence, so the item would lose the categories it has.
	 *
	 * @since 2.8.2
	 *
	 * @param array<mixed> $categories Category term IDs as sent.
	 * @return WP_Error|null The refusal, or null when every category exists.
	 */
	public static function unknown_categories( array $categories ): ?WP_Error {
		$unknown = array_filter( $categories, static fn( $id ): bool => ! get_term( absint( $id ), 'mvs_category' ) instanceof \WP_Term );
		if ( ! $unknown ) {
			return null;
		}
		return new WP_Error(
			'mvs_unknown_category',
			sprintf(
				/* translators: %s: comma-separated category ids. */
				__( 'No such category: %s. Nothing was changed.', 'wpmediaverse' ),
				implode( ', ', array_map( 'absint', $unknown ) )
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Save an edit's categories: the taxonomy and the cached name list.
	 *
	 * @since 2.8.0
	 *
	 * @param int          $media_id   Media ID.
	 * @param array<mixed> $categories Category term IDs as sent.
	 * @return WP_Error|null The refusal, or null when saved.
	 */
	private static function save_categories( int $media_id, array $categories ): ?WP_Error {
		$category_ids = array_values( array_unique( array_filter( array_map( 'absint', $categories ) ) ) );

		$set_result = wp_set_object_terms( $media_id, $category_ids, 'mvs_category' );
		if ( is_wp_error( $set_result ) ) {
			// Surface the failure instead of returning a silent HTTP 200
			// that didn't persist (the "saved but not applied" contract bug).
			return new WP_Error(
				'mvs_categories_not_saved',
				__( 'Could not save categories for this media item.', 'wpmediaverse' ),
				array( 'status' => 500 )
			);
		}

		// Derive the cached name list straight from the IDs we just
		// wrote - NOT from a get_the_terms() re-read. On sites with a
		// persistent object cache the relationship cache can momentarily
		// miss right after wp_set_object_terms(), which would send
		// this code down a destructive else-branch that wipes the saved
		// category list to [] even though the taxonomy assignment
		// succeeds: categories
		// vanish on read-back for a subset of items (HTTP 200, not
		// applied). Resolving names from the submitted IDs keeps the
		// cached meta in lockstep with the relationship table for every
		// item, and an empty array still correctly clears the list.
		$category_names = array();
		foreach ( $category_ids as $term_id ) {
			$term = get_term( $term_id, 'mvs_category' );
			if ( $term instanceof \WP_Term ) {
				$category_names[] = $term->name;
			}
		}

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set( $media_id, 'category', wp_json_encode( array_values( $category_names ) ) );

		return null;
	}

	/**
	 * Add each tag's term address (keyed by tag name) to an edit response that changed the tags.
	 *
	 * Only an edit carries it: the page that saved the tags shows them in place and links them exactly as a
	 * reload would. Kept out of the shared item shape so lists add no per-item query.
	 *
	 * @param mixed $item       Prepared item.
	 * @param int   $media_id   Media ID.
	 * @param bool  $tags_saved Whether this request set the tags.
	 * @return mixed
	 */
	private static function with_tag_urls( $item, int $media_id, bool $tags_saved ) {
		if ( ! $tags_saved || ! is_array( $item ) ) {
			return $item;
		}

		$urls = array();
		foreach ( (array) wp_get_object_terms( $media_id, 'mvs_tag' ) as $term ) {
			$link = $term instanceof \WP_Term ? get_term_link( $term ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$urls[ $term->name ] = $link;
			}
		}

		$item['tag_urls'] = $urls;

		return $item;
	}


	/**
	 * Replace swaps the file of an item for a new version of the same thing, so the kind cannot change: an audio
	 * post replaced with a photo would keep its title, link, comments and reactions under different content.
	 *
	 * @param string $current Kind of the item now (image|video|audio).
	 * @param string $new     Kind of the replacement file.
	 * @return WP_Error|null The refusal, or null when the kinds match.
	 */
	public static function reject_kind_change( string $current, string $new ): ?WP_Error {
		if ( '' === $current || $current === $new ) {
			return null;
		}
		$labels = \WPMediaVerse\Core\TemplateHelpers::media_kind_labels();
		return new WP_Error(
			'mvs_replace_kind_mismatch',
			sprintf(
				/* translators: 1: kind of the item, e.g. "Audio"; 2: kind of the picked file, e.g. "Photo". */
				__( 'Replace this item with a file of the same kind (%1$s). To share this file (%2$s), upload it as new media.', 'wpmediaverse' ),
				$labels[ $current ] ?? $current,
				$labels[ $new ] ?? $new
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Refuse to replace a document through the media route.
	 *
	 * Documents are replaced through the Pro document route, which keeps the old version
	 * (`_mvs_replaced_from`) and checks folder grants. Here the new bytes would be stored in the
	 * MEDIA tree on the active driver (a public cloud bucket), the row re-typed from its MIME, and
	 * the old file deleted through the cloud driver while the local copy stayed on disk. Same
	 * refusal as the media feed.
	 *
	 * @since 2.8.3
	 *
	 * @param int $media_id Media item.
	 * @return \WP_Error|null Null when the item is not a document.
	 */
	private static function document_replace_refusal( int $media_id ): ?\WP_Error {
		if ( ! in_array( (string) Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'media_type' ), MediaTypes::DOCUMENTS, true ) ) {
			return null;
		}
		return new \WP_Error(
			'mvs_document_route',
			__( 'Documents are replaced through the document routes, not the media routes.', 'wpmediaverse' ),
			array( 'status' => 400 )
		);
	}

	/**
	 * Replace the file of an existing media item.
	 *
	 * Accepts a new file upload, stores it, updates the media index,
	 * and deletes the old file. Preserves all metadata, reactions, and comments.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function replace_file( $request ) {
		$rate_check = RateLimiter::check( 'media_replace', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new \WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$mvs_refusal = self::document_replace_refusal( $media_id );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}

		$files       = $request->get_file_params();
		$mvs_refusal = \WPMediaVerse\Services\UploadService::reject_upload_error( $files['file'] ?? null );
		if ( $mvs_refusal ) {
			return $mvs_refusal;
		}
		$file = $files['file'];

		// The SAME type check as a new upload (one door: UploadService::reject_disallowed_type()).
		$upload_service = Plugin::container()->get( 'upload' );
		$mime           = $upload_service->detect_mime( $file['tmp_name'], (string) ( $file['name'] ?? '' ) );
		$mvs_refusal    = $upload_service::reject_blocked_extension( (string) ( $file['name'] ?? '' ) )
			?? $upload_service->host_refusal( $file, get_current_user_id(), array( '_replace' => $media_id ) )
			?? $upload_service->reject_empty_file( $file )
			?? $upload_service->reject_disallowed_type( $mime, get_current_user_id() )
			?? self::reject_kind_change( (string) Plugin::container()->get( 'media_repository' )->get_raw( $media_id, 'media_type' ), $upload_service->get_media_type_public( $mime ) )
			?? ( 0 === strpos( $mime, 'image/' ) ? $upload_service->reject_hostile_image( $file['tmp_name'], $mime ) : null );
		$normal         = $mvs_refusal ?? \WPMediaVerse\Services\HeicConverter::normalise( $file, $mime );
		if ( is_wp_error( $normal ) ) {
			return $normal;
		}
		list( $file, $mime ) = $normal;

		// The SAME quota gate as a fresh upload, for the same reason as the MIME
		// guard above: without it a member who is out
		// of quota could not upload but could still push new bytes in through
		// Replace. A package limit an owner sells has to hold on every write path.
		//
		// Runs BEFORE anything touches disk - store(), the watermark stamp and the
		// EXIF pass are all below - so a refusal leaves the existing file intact.

		/*
		 * Two deliberate differences from handle():
		 *
		 * context 'replace' - a replacement creates no new item, so the per-type
		 * ITEM cap must not apply. Without this a member at "5 of 5 images" could
		 * never fix a bad photo, which reads as a bug and is not what a quota is
		 * for. Pro's QuotaService skips that branch on this context.
		 *
		 * the byte DELTA, not the file size - the old bytes are about to be
		 * freed, so only growth counts against the storage limit. A same-size
		 * replacement consumes nothing; a smaller one is always allowed.
		 */
		$mvs_new_size = (int) ( filesize( $file['tmp_name'] ) ?: 0 );
		$mvs_old_size = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'file_size' );

		// The SAME max-size guard as UploadService::handle(), not a mirror of
		// it — same reason as the MIME guard above: a size cap the owner sets
		// has to hold on every write path, not just fresh uploads. Checked
		// against the new file's own size, not the storage delta below (a
		// smaller replacement of an over-limit file must still be refused).
		$mvs_size_refusal = $upload_service->reject_oversized_file( $mvs_new_size, get_current_user_id() );
		if ( $mvs_size_refusal ) {
			return $mvs_size_refusal;
		}

		/** This filter is documented in includes/Services/UploadService.php */
		$mvs_replace_args = apply_filters(
			'mvs_upload_args',
			array(
				'mime'       => $mime,
				'media_type' => $upload_service->get_media_type_public( $mime ),
				'file_size'  => max( 0, $mvs_new_size - $mvs_old_size ),
				'file_name'  => $file['name'],
				'context'    => 'replace',
			),
			get_current_user_id()
		);

		if ( is_wp_error( $mvs_replace_args ) ) {
			return $mvs_replace_args;
		}

		// Store the new file on local disk, like a fresh upload (UploadService::handle()): the cloud copy is
		// queued below, so the member does not wait on cloud round trips (20 s for one photo on Bunny). The
		// privacy rule still decides whether it may go to the cloud at all (get_driver_for_media()).
		$storage      = Plugin::container()->get( 'storage' );
		$local_driver = $storage->get_local_driver();
		$defer_cloud  = get_class( $storage->get_driver_for_media( $media_id ) ) !== get_class( $local_driver );
		$driver       = $local_driver;
		$dest_sub     = gmdate( 'Y/m' );
		// Route through FilenameStrategy exactly like the primary upload path
		// (UploadService::handle) so the configured strategy — hashed by
		// default since 1.6.0 — applies to replacements too. Calling
		// sanitize_file_name() directly would leak the
		// original filename in the URL even on hashed sites.
		$filename_pick = \WPMediaVerse\Services\FilenameStrategy::pick(
			(string) $file['name'],
			wp_upload_dir()['basedir'] . '/wpmediaverse/' . $dest_sub,
			get_current_user_id()
		);
		$filename      = $filename_pick['stored'];
		$dest_path     = $dest_sub . '/' . $filename;

		// Hash the member's SOURCE bytes before anything rewrites the file in
		// place. Mirrors UploadService::handle(), where dup detection matches the
		// upload as the user supplied it rather than the post-encode bytes.
		$source_hash = (string) hash_file( 'sha256', $file['tmp_name'] );

		// Same index-first rewrite as a fresh upload (UploadService::handle()),
		// after the source hash, so a re-upload of the original still matches.
		\WPMediaVerse\Services\Mp4Faststart::apply( $file['tmp_name'], (string) $mime );

		// Normalise EXIF orientation before ANY of the re-encode steps below,
		// exactly as UploadService::handle() does for a fresh upload. This path
		// reimplements the ingest pipeline instead of calling handle(), so it
		// does not inherit that step and a replaced iPhone portrait would land
		// sideways even though a newly-uploaded one is correct.
		//
		// Calls the same UploadService seam rather than repeating the logic —
		// two copies of a rotation is how the paths drift apart again.
		$upload_service->apply_exif_orientation( $file['tmp_name'], $mime );

		// Then strip, on the same owner switch as a fresh upload, so a replacement keeps no GPS either.
		if ( get_option( 'mvs_strip_exif', true ) && 0 === strpos( (string) $mime, 'image/' ) ) {
			$upload_service->strip_exif( $file['tmp_name'] );
		}
		$refused = 0 === strpos( (string) $mime, 'image/' ) ? \WPMediaVerse\Services\ImageMetadataStripper::refusal( $file['tmp_name'], (string) $mime ) : null;
		if ( $refused ) {
			return $refused;
		}

		// A replacement is new member bytes, so it stamps like a fresh upload. This MUST run before store():
		// the WebP/AVIF siblings are cut from the same temp file later, and stamping afterwards would ship a
		// clean original alongside watermarked siblings.
		Plugin::container()->get( 'watermark' )->stamp_new_upload(
			$file['tmp_name'],
			$mime,
			get_current_user_id()
		);

		if ( ! $driver->store( $file['tmp_name'], $dest_path ) ) {
			return new \WP_Error( 'mvs_storage_failed', __( 'Failed to store the file.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}

		// Every file the old version owns (original, sizes, WebP/AVIF, poster),
		// read before the rows below are rewritten. Whatever the new version no
		// longer uses is deleted once the pipeline has run (end of this method).
		$old_paths = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_stored_file_paths( $media_id );

		// Update media index with new file data.
		//
		// Through UploadService, not inline - this endpoint must not reimplement
		// a step of the ingest pipeline (filename strategy, EXIF orientation and
		// the MIME guard above are the others). An inline resolver would be the
		// pre-1.2.3 catch-all, where anything not image/video/audio became
		// `document`, while `get_media_type()` is an allowlist.
		//
		// `reject_unsupported_mime()` above already refuses every MIME this
		// resolver answers '' for, so the '' case cannot reach this line.
		$media_type = $upload_service->get_media_type_public( $mime );

		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set_many(
			$media_id,
			array(
				'file_url'   => $driver->url( $dest_path ),
				'file_path'  => $dest_path,
				'file_type'  => $mime,
				'file_size'  => filesize( $file['tmp_name'] ) ?: 0,
				'file_hash'  => $source_hash,
				'media_type' => $media_type,
			)
		);
		\WPMediaVerse\Core\Plugin::container()->get( 'moderation' )->recheck_replaced( $media_id, get_current_user_id(), $media_type );

		// Keep original_filename in sync with the replacement: store the new
		// display name when the strategy hashed the on-disk basename (so
		// downloads + Content-Disposition stay correct), and clear any stale
		// value otherwise so a hashed-then-replaced-with-readable file doesn't
		// keep the old display name. Mirrors UploadService::handle.
		if ( 'hashed' === $filename_pick['strategy'] && '' !== $filename_pick['original'] ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->set(
				$media_id,
				'original_filename',
				$filename_pick['original']
			);
		} else {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->delete( $media_id, 'original_filename' );
		}

		// Clear stale thumbnail, variant, and media-metadata rows so the
		// pipeline below writes fresh values rather than leaving old paths
		// (pointing at now-deleted files) mixed with new ones.
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		foreach ( array( 'large', 'medium', 'thumb' ) as $size ) {
			foreach ( array( '', '_path', '_webp', '_webp_path', '_avif', '_avif_path' ) as $suffix ) {
				$repo->delete( $media_id, 'thumb_' . $size . $suffix );
			}
		}
		foreach ( array(
			'original_webp',
			'original_webp_path',
			'original_avif',
			'original_avif_path',
			\WPMediaVerse\Services\ImageOptimizationService::META_OPTIMIZED_AT,
			\WPMediaVerse\Services\ImageOptimizationService::META_BYTES_BEFORE,
			\WPMediaVerse\Services\ImageOptimizationService::META_BYTES_AFTER,
			'width',
			'height',
			'duration',
			'bitrate',
			'codec',
			'artist',
			'album_name',
		) as $meta_key ) {
			$repo->delete( $media_id, $meta_key );
		}

		// Run image optimization + WebP/AVIF emit on the temp file BEFORE
		// process_stored_file() so cloud drivers receive the optimized bytes
		// (mirrors the order in UploadService::handle). Only applies to images.
		if ( 0 === strpos( $mime, 'image/' ) ) {
			$image_opt   = Plugin::container()->get( 'image_optimization' );
			$user_id     = get_current_user_id();
			$opt_context = array(
				'media_id' => $media_id,
				'variant'  => 'original',
				'mime'     => $mime,
				'user_id'  => $user_id,
			);
			$image_opt->optimize( $file['tmp_name'], $opt_context );
			clearstatcache( true, $file['tmp_name'] );
			$opt_size = (int) filesize( $file['tmp_name'] );
			if ( $opt_size > 0 ) {
				// Update the already-persisted file_size to the post-optimization value.
				$repo->set( $media_id, 'file_size', $opt_size );
			}

			// Emit WebP / AVIF siblings from the optimized temp file and push
			// them to the same driver used for the replacement file.
			$webp_local = $image_opt->emit_webp_sibling( $file['tmp_name'], $opt_context );
			$avif_local = $image_opt->emit_avif_sibling( $file['tmp_name'], $opt_context );
			$dest_dir   = dirname( $dest_path );

			if ( null !== $webp_local && file_exists( $webp_local ) ) {
				$webp_dest = $dest_dir . '/' . pathinfo( $dest_path, PATHINFO_FILENAME ) . '.webp';
				if ( $driver->store( $webp_local, $webp_dest ) ) {
					$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP, (string) $driver->url( $webp_dest ) );
					$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_WEBP_PATH, $webp_dest );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $webp_local );
			}
			if ( null !== $avif_local && file_exists( $avif_local ) ) {
				$avif_dest = $dest_dir . '/' . pathinfo( $dest_path, PATHINFO_FILENAME ) . '.avif';
				if ( $driver->store( $avif_local, $avif_dest ) ) {
					$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_AVIF, (string) $driver->url( $avif_dest ) );
					$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_ORIGINAL_AVIF_PATH, $avif_dest );
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				@unlink( $avif_local );
			}

			$repo->set( $media_id, \WPMediaVerse\Services\ImageOptimizationService::META_OPTIMIZED_AT, time() );
		}

		// Seed a local working copy from the still-available temp file so
		// process_stored_file() can open the optimized bytes via WP_Image_Editor
		// without having to re-download from the cloud driver.
		$upload_dir   = wp_upload_dir();
		$local_source = trailingslashit( $upload_dir['basedir'] ) . 'wpmediaverse/' . $dest_path;
		if ( ! file_exists( $local_source ) && file_exists( $file['tmp_name'] ) ) {
			wp_mkdir_p( dirname( $local_source ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy
			@copy( $file['tmp_name'], $local_source );
		}

		// Run the shared post-store pipeline: extract dimensions / duration /
		// codec and regenerate thumbnails (+ video poster / audio cover art).
		$upload_service = Plugin::container()->get( 'upload' );
		$upload_service->process_stored_file( $media_id, $dest_path, $media_type, $mime );
		if ( 'video' === $media_type ) {
			Plugin::container()->get( 'upload' )->apply_client_poster( $media_id, $files );
		}

		$file_data = array(
			'file_url'   => $driver->url( $dest_path ),
			'file_path'  => $dest_path,
			'file_type'  => $mime,
			'media_type' => $media_type,
		);

		/**
		 * Fires after a file replacement has been fully processed.
		 *
		 * Use this hook (not mvs_media_uploaded) for replace-specific reactions
		 * such as re-queuing transcoding or re-generating captions. Deliberately
		 * NOT mvs_media_uploaded to avoid double-counting Pro quota (the item's
		 * count was already incremented on the original upload and must not be
		 * incremented again; only a genuinely new upload should do that).
		 *
		 * @since 1.8.0
		 *
		 * @param int    $media_id  The media ID whose file was replaced.
		 * @param array  $file_data File metadata. Keys: file_url, file_path,
		 *                          file_type, media_type.
		 * @param int    $user_id   The user who performed the replacement.
		 * @param string $media_type Resolved media type ('image' | 'video' | 'audio' | 'document').
		 */
		do_action( 'mvs_media_replaced', $media_id, $file_data, get_current_user_id(), $media_type );

		// The cloud copy of the new set, queued like a fresh upload's, once the sizes and siblings exist.
		if ( $defer_cloud && $storage->is_cloud_eligible( $media_id ) ) {
			\WPMediaVerse\Services\UploadService::queue_cloud_sync( $media_id );
		}

		// Reclaim the files the old version owned and the new one does not use. Replace is how members take an
		// image down, and an old size URL is served straight from disk, so the local copies go now. The cloud
		// copies (and their CDN edge) go in the storage-cleanup job, which retries. Comparing against the paths
		// stored now keeps anything the new version still uses (a same-named file, a kept video cover).
		$mvs_dropped = array_values( array_diff( (array) $old_paths, (array) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_stored_file_paths( $media_id ) ) );
		foreach ( $mvs_dropped as $mvs_path ) {
			$local_driver->delete( (string) $mvs_path );
		}
		if ( $mvs_dropped ) {
			/** This action is documented in includes/Repository/MediaRepository.php */
			do_action( 'mvs_media_files_orphaned', $media_id, $mvs_dropped );
		}

		return rest_ensure_response( $this->prepare_item_for_response( $media_id, $request ) );
	}

	/**
	 * Delete a media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$rate_check = RateLimiter::check( 'media_delete', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		// whole_post: the member deletes the post, so every photo or file of its
		// gallery goes with it. Without it only the named item is deleted (a
		// library list, where each file is its own row).
		$ids = $request->get_param( 'whole_post' ) ? $repo->post_media_ids( $media_id ) : array( $media_id );

		// delete_all() -> delete_cascade() fires `mvs_media_files_orphaned` first, so
		// StorageCleanupService reclaims the original AND every variant (thumbnails,
		// WebP/AVIF, posters) from local + cloud asynchronously, clears
		// mvs_tag/mvs_category term relationships and, through mvs_media_deleted,
		// the item's activity. A sibling the member may not edit stays.
		$user_id = get_current_user_id();
		$deleted = array();
		foreach ( $ids as $id ) {
			if ( $id === $media_id || \WPMediaVerse\Capabilities\MediaCapabilities::can_edit_media( $id, $user_id, 'delete_mvs_medias', 'delete_others_mvs_medias' ) ) {
				$repo->delete_all( $id );
				$deleted[] = $id;
			}
		}

		// mvs_media_deleted is now fired inside MediaRepository::delete_cascade()
		// (the single funnel for every delete path), so it is NOT fired here —
		// doing so would double-fire it on the REST path (audit 2026-06-04).

		// A post's items can show as separate tiles (an album page): the ids tell the page every tile to take away.
		if ( $request->get_param( 'whole_post' ) ) {
			return new WP_REST_Response( array( 'deleted' => $deleted ), 200 );
		}
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Has this visitor already produced this event for this item, recently?
	 *
	 * Views, downloads and shares dedup the same way: a visitor counts once per
	 * window, not once per click. The three had drifted - views and downloads
	 * each carried a copy of this (and the download copy still asked for 'view'
	 * rows, so a download was dropped whenever the visitor had merely viewed the
	 * item), and shares had no dedup at all. One rule, one place. 2.5.1.
	 *
	 * @since 2.5.1
	 *
	 * @param int    $media_id   Media item.
	 * @param int    $user_id    Viewer, 0 when signed out.
	 * @param string $ip_hash    Salted IP hash, used when signed out.
	 * @param string $event_type view, download or share.
	 * @param int    $window     Seconds to look back; 0 disables dedup.
	 * @return bool
	 */
	private function seen_recently( int $media_id, int $user_id, string $ip_hash, string $event_type, int $window ): bool {
		if ( $window <= 0 ) {
			return false;
		}

		global $wpdb;

		$mvs_since = gmdate( 'Y-m-d H:i:s', time() - $window );

		if ( $user_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
			return (bool) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}mvs_media_views WHERE media_id = %d AND user_id = %d AND event_type = %s AND created_at > %s LIMIT 1",
					$media_id,
					$user_id,
					$event_type,
					$mvs_since
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}mvs_media_views WHERE media_id = %d AND user_id IS NULL AND ip_hash = %s AND event_type = %s AND created_at > %s LIMIT 1",
				$media_id,
				$ip_hash,
				$event_type,
				$mvs_since
			)
		);
	}

	/**
	 * Record a view for a media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function record_view( $request ) {
		// Rate limit: 60 views/min per user/IP to prevent view count manipulation.
		$rate_check = RateLimiter::check( 'record_view', 60, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Check view access.
		$user_id = get_current_user_id();
		if ( ! $this->privacy->can_view( $media_id, $user_id ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		global $wpdb;

		$ip_hash = hash( 'sha256', self::get_client_ip() . wp_salt() );

		/**
		 * How long the same visitor's repeat views of one item are ignored.
		 *
		 * @since 2.5.0
		 *
		 * @param int $window Seconds. Default 30 minutes.
		 */
		$mvs_view_window = (int) apply_filters( 'mvs_view_dedup_window', 30 * MINUTE_IN_SECONDS );

		// Count a visitor once per window, not once per page load. There was no
		// dedup at all: every reload of a media page inserted another row and
		// incremented the counter, so a member refreshing their own item inflated
		// it at will. The RateLimiter above only caps abuse volume at 60/min - far
		// above normal reloading - so it never stood in for this.
		//
		// Keyed on the logged-in user when there is one, else the salted IP hash,
		// and it uses the media_user_date index the table already carries for
		// exactly this lookup.
		if ( $mvs_view_window > 0 ) {
			if ( $this->seen_recently( $media_id, $user_id, $ip_hash, 'view', $mvs_view_window ) ) {
				// Already counted. Return the current total so the client still
				// renders a number rather than treating this as a failure.
				return rest_ensure_response(
					array(
						'success' => true,
						'counted' => false,
						'views'   => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
							$wpdb->prepare( "SELECT views FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", $media_id )
						),
					)
				);
			}
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_views',
			array(
				'media_id'   => $media_id,
				'user_id'    => $user_id ? $user_id : null,
				'ip_hash'    => $ip_hash,
				'event_type' => 'view',
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);

		// Ensure stats row exists, then increment.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}mvs_media_stats (media_id, views, updated_at) VALUES (%d, 1, %s)
				ON DUPLICATE KEY UPDATE views = views + 1, updated_at = VALUES(updated_at)",
				$media_id,
				current_time( 'mysql', true )
			)
		);

		return rest_ensure_response( array( 'recorded' => true ) );
	}

	/**
	 * Record a download event for a media item and increment the downloads
	 * stat. Mirrors `record_view` but writes `event_type='download'` to
	 * `mvs_media_views` and increments the `downloads` column on
	 * `mvs_media_stats`. Public callers (anonymous viewers) can record
	 * downloads — same surface as views.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function record_download( $request ) {
		// Rate limit: 30 downloads/min per user/IP — half the view rate
		// since downloads are higher-cost operations.
		$rate_check = RateLimiter::check( 'record_download', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Privacy gate: callers without view access can't record a download.
		$user_id = get_current_user_id();
		if ( ! $this->privacy->can_view( $media_id, $user_id ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// The one download rule (site switch and per-item opt-out for media, the documents switch for documents),
		// checked after privacy so a hidden item still answers 404. A direct caller cannot count a download the
		// Download button would not offer.
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		if ( ! $repo->downloads_allowed( $media_id ) ) {
			$blocked_by_owner = '0' === (string) $repo->get( $media_id, 'allow_download' ) && (bool) get_option( 'mvs_allow_downloads', true );
			return $blocked_by_owner && ! in_array( (string) $repo->get( $media_id, 'media_type' ), MediaTypes::DOCUMENTS, true )
				? new WP_Error( 'mvs_download_blocked', __( 'The owner has disabled downloads for this media.', 'wpmediaverse' ), array( 'status' => 403 ) )
				: new WP_Error( 'mvs_downloads_disabled', __( 'Downloads are disabled on this site.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}

		global $wpdb;

		$ip_hash = hash( 'sha256', self::get_client_ip() . wp_salt() );

		/** This filter is documented in includes/REST/Controller/MediaController.php */
		$mvs_view_window = (int) apply_filters( 'mvs_view_dedup_window', 30 * MINUTE_IN_SECONDS );

		// Count a visitor once per window, not once per page load. There was no
		// dedup at all: every reload of a media page inserted another row and
		// incremented the counter, so a member refreshing their own item inflated
		// it at will. The RateLimiter above only caps abuse volume at 60/min - far
		// above normal reloading - so it never stood in for this.
		//
		// Keyed on the logged-in user when there is one, else the salted IP hash,
		// and it uses the media_user_date index the table already carries for
		// exactly this lookup.
		if ( $mvs_view_window > 0 ) {
			if ( $this->seen_recently( $media_id, $user_id, $ip_hash, 'download', $mvs_view_window ) ) {
				// Already counted. Return the current total so the client still
				// renders a number rather than treating this as a failure.
				return rest_ensure_response(
					array(
						'success'   => true,
						'counted'   => false,
						// Downloads, not views. This dedup block was copied from
						// record_view() and kept its event type and column, so a
						// download went unrecorded whenever the same visitor had
						// merely VIEWED the item inside the window, and the reply
						// reported the view total. 2.5.1.
						'downloads' => (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
							$wpdb->prepare( "SELECT downloads FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", $media_id )
						),
					)
				);
			}
		}

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_media_views',
			array(
				'media_id'   => $media_id,
				'user_id'    => $user_id ? $user_id : null,
				'ip_hash'    => $ip_hash,
				'event_type' => 'download',
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);

		// Ensure stats row exists, then increment downloads.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}mvs_media_stats (media_id, downloads, updated_at) VALUES (%d, 1, %s)
				ON DUPLICATE KEY UPDATE downloads = downloads + 1, updated_at = VALUES(updated_at)",
				$media_id,
				current_time( 'mysql', true )
			)
		);

		return rest_ensure_response( array( 'recorded' => true ) );
	}

	/**
	 * Record a share event for a media item and increment the shares stat.
	 * Mirrors record_download but writes shares instead. Same privacy gate.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function record_share( $request ) {
		// Rate limit: 30 shares/min per user/IP (same as downloads).
		$rate_check = RateLimiter::check( 'record_share', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$user_id = get_current_user_id();
		if ( ! $this->privacy->can_view( $media_id, $user_id ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		if ( ! PrivacyService::can_take_part( $media_id, $user_id ) ) {
			return new WP_Error( 'mvs_cannot_take_part', __( 'You can view this item, but not share it.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}

		global $wpdb;

		// Shares were the one event with NO dedup, so a counter was inflatable
		// indefinitely at the rate limit (30/min). Views and downloads dedup off
		// mvs_media_views, but that table's event_type is enum('view','download')
		// and widening it means an ALTER on the fastest-growing table in the
		// schema - not something to ship in a patch for a counter. A transient
		// keyed like the row lookup gives the same one-per-window behaviour at
		// no upgrade cost. 2.5.1.
		/** This filter is documented in includes/REST/Controller/MediaController.php */
		$mvs_share_window = (int) apply_filters( 'mvs_view_dedup_window', 30 * MINUTE_IN_SECONDS );

		if ( $mvs_share_window > 0 ) {
			$mvs_share_key = 'mvs_share_' . md5(
				$media_id . '|' . ( $user_id ? 'u' . $user_id : 'i' . hash( 'sha256', self::get_client_ip() . wp_salt() ) )
			);

			if ( get_transient( $mvs_share_key ) ) {
				return rest_ensure_response( array( 'recorded' => false ) );
			}

			set_transient( $mvs_share_key, 1, $mvs_share_window );
		}

		// Ensure stats row exists, then increment shares.
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}mvs_media_stats (media_id, shares, updated_at) VALUES (%d, 1, %s)
				ON DUPLICATE KEY UPDATE shares = shares + 1, updated_at = VALUES(updated_at)",
				$media_id,
				current_time( 'mysql', true )
			)
		);

		/**
		 * Fires when a media item is shared.
		 *
		 * Listeners include `CacheService::on_media_stat_change` (drops the
		 * cached stats row so the next read sees the incremented count).
		 *
		 * @since 1.2.0
		 *
		 * @param int $media_id Media post ID that was shared.
		 * @param int $user_id  User who shared (0 for anonymous).
		 */
		do_action( 'mvs_share_recorded', $media_id, $user_id );

		return rest_ensure_response( array( 'recorded' => true ) );
	}

	/**
	 * Check access for a media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function check_access( $request ) {
		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$user_id  = get_current_user_id();
		$can_view = $this->privacy->can_view( $media_id, $user_id );
		$is_owner = $user_id && \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( $media_id ) === $user_id;

		// Only expose privacy details to users who can view or own the media.
		if ( $can_view || $is_owner ) {
			$privacy_meta = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'privacy' );
			return rest_ensure_response(
				array(
					'media_id' => $media_id,
					'can_view' => $can_view,
					'privacy'  => $privacy_meta ? $privacy_meta : 'public',
					'is_owner' => $is_owner,
				)
			);
		}

		// Hidden looks exactly like missing: "can_view: false" confirmed that a
		// private item exists (QA, 2.6.0).
		return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
	}

	/**
	 * Get current user's media items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_my_items( $request ) {
		$request->set_param( 'author', get_current_user_id() );
		return $this->get_items( $request );
	}

	/**
	 * Permissions: create item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'upload_mvs_media' ) ) {
			return new WP_Error( 'mvs_forbidden', __( 'You do not have permission to upload media.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * The spaces an item is linked into that the viewer may open (GET /media/{id}/spaces).
	 *
	 * @since 2.6.2
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_item_spaces( $request ): WP_REST_Response {
		$media_id = (int) $request->get_param( 'id' );
		$viewer   = get_current_user_id();
		$spaces   = array();

		// Only spaces this viewer may open: a link into a private space must not
		// tell an outsider that the space exists.
		foreach ( (array) \WPMediaVerse\Core\Plugin::container()->get( 'media_space_repository' )->spaces_for_media( $media_id ) as $space_id ) {
			if ( 'none' !== \WPMediaVerse\Services\PrivacyService::media_drive_access( 'space', (int) $space_id, $viewer ) ) {
				$spaces[] = (int) $space_id;
			}
		}

		return rest_ensure_response(
			array(
				'media_id'  => $media_id,
				'space_ids' => $spaces,
			)
		);
	}

	/**
	 * Permissions: get item (privacy check).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		$media_id = (int) $request->get_param( 'id' );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$user_id = get_current_user_id();

		if ( ! $this->privacy->can_view( $media_id, $user_id ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}
		return true;
	}

	/**
	 * Permissions: update item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->owner_or_refuse( $request, 'edit_mvs_medias', 'edit_others_mvs_medias', __( 'You do not have permission to edit this media item.', 'wpmediaverse' ) );
	}

	/**
	 * Permissions: delete item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->owner_or_refuse( $request, 'delete_mvs_medias', 'delete_others_mvs_medias', __( 'You do not have permission to delete this media item.', 'wpmediaverse' ) );
	}

	/**
	 * The owner holding $own_cap, or anyone holding $others_cap, may act.
	 *
	 * Anyone else is refused, and a member who cannot even see the item gets
	 * the missing-item answer rather than a 403 that confirms it exists.
	 *
	 * @since 2.6.0
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param string          $own_cap    Capability for the owner's own item.
	 * @param string          $others_cap Capability for anyone's item.
	 * @param string          $forbidden  Refusal message for a visible item.
	 * @return true|WP_Error
	 */
	private function owner_or_refuse( $request, string $own_cap, string $others_cap, string $forbidden ) {
		$media_id  = (int) $request->get_param( 'id' );
		$user_id   = get_current_user_id();
		$not_found = new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return $not_found;
		}

		if ( \WPMediaVerse\Capabilities\MediaCapabilities::can_edit_media( $media_id, $user_id, $own_cap, $others_cap ) ) {
			return true;
		}

		return $this->privacy->can_view( $media_id, $user_id )
			? new WP_Error( 'mvs_forbidden', $forbidden, array( 'status' => 403 ) )
			: $not_found;
	}

	/**
	 * Per-request prefill of the viewer's favorite state, media_id => true.
	 *
	 * @var array<int,bool>
	 */
	private static array $viewer_fav_set = array();

	/**
	 * Per-request prefill of the viewer's reactions, media_id => reaction_type.
	 *
	 * @var array<int,string>
	 */
	private static array $viewer_reaction_map = array();

	/**
	 * Viewer ID the prefill maps were primed for, or null when not primed.
	 *
	 * @var int|null
	 */
	private static ?int $viewer_state_primed_for = null;

	/**
	 * media_id => preview comment, filled by prime_preview_comments(); null when this listing did not ask for one.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static ?array $preview_comment_map = null;

	/**
	 * Engagement stats per media id, filled by prime_stats().
	 *
	 * @var array<int, array|null>
	 */
	private static $stats_map = array();

	/**
	 * Load mvs_media_stats for many media in one query.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $media_ids Media ids.
	 */
	private static function prime_stats( array $media_ids ): void {
		global $wpdb;

		$ids = array();
		foreach ( $media_ids as $mid ) {
			$mid = (int) $mid;
			if ( $mid > 0 && ! array_key_exists( $mid, self::$stats_map ) ) {
				$ids[ $mid ]             = true;
				self::$stats_map[ $mid ] = null;
			}
		}
		if ( ! $ids ) {
			return;
		}

		$ids          = array_keys( $ids );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT media_id, views, reactions, comments FROM {$wpdb->prefix}mvs_media_stats WHERE media_id IN ({$placeholders})", $ids ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			self::$stats_map[ (int) $row['media_id'] ] = $row;
		}
	}

	/**
	 * Batch-load the current viewer's favorite + reaction state for a page of
	 * media so prepare_item_for_response() resolves is_favorited / viewer_reaction
	 * from a set instead of one query per tile (big-site: 2 queries/page, not 2N).
	 *
	 * Call once, before looping prepare_item_for_response() over a list. The
	 * single-item path falls back to a per-item lookup when not primed.
	 *
	 * @since 1.9.0
	 *
	 * @param int[] $media_ids Media IDs on this page.
	 * @param int   $viewer_id Current user ID (0 = anonymous; clears the maps).
	 */
	public static function prime_viewer_state( array $media_ids, int $viewer_id ): void {
		self::$viewer_state_primed_for = $viewer_id;
		self::$preview_comment_map     = null; // Only the feeds that call prime_preview_comments() carry the field.
		self::$viewer_fav_set          = array();
		self::$viewer_reaction_map     = array();

		// Page-level batches every list needs regardless of viewer: engagement
		// stats and the authors' user records. prepare_item_for_response() ran
		// one stats query and one user lookup per tile (2.6.0, big-site pass).
		self::$stats_map = array();
		self::prime_stats( $media_ids );
		$repo = Plugin::container()->get( 'media_repository' );
		$repo->gallery_tile_counts( $media_ids ); // One batch for every tile's group_count.
		$authors = array();
		foreach ( $media_ids as $mid ) {
			$author = (int) $repo->get( (int) $mid, 'post_author' );
			if ( $author > 0 ) {
				$authors[ $author ] = true;
			}
		}
		if ( $authors ) {
			$mvs_primed_ids = array_keys( $authors );
			cache_users( $mvs_primed_ids );
			/** This action is documented in includes/Messaging/MessagingService.php */
			do_action( 'mvs_users_primed', $mvs_primed_ids );
		}

		if ( $viewer_id <= 0 ) {
			return;
		}

		self::$viewer_fav_set      = Plugin::container()->get( 'favorites' )->get_favorited_set( $viewer_id, $media_ids );
		self::$viewer_reaction_map = Plugin::container()->get( 'reactions' )->get_user_reactions_map( $viewer_id, $media_ids );
	}

	/**
	 * One preview comment per media for a feed page: the newest top-level comment the viewer may see.
	 *
	 * Approved and top-level only (CommentService::get_previews_for_media()), with any author the viewer
	 * blocked, or who blocked the viewer, skipped. A fixed handful of queries for the whole page. Call it
	 * after prime_viewer_state(); prepare_item_for_response() then adds `preview_comment` (null when none).
	 *
	 * @since 2.8.2
	 *
	 * @param int[] $media_ids Media IDs on this page.
	 * @param int   $viewer_id Current user ID (0 = anonymous).
	 */
	public static function prime_preview_comments( array $media_ids, int $viewer_id ): void {
		self::$preview_comment_map = array();
		$container                 = Plugin::container();
		foreach ( $container->get( 'comments' )->get_previews_for_media( $media_ids, 1, $viewer_id ) as $media_id => $comments ) {
			$comment = $comments[0];

			self::$preview_comment_map[ (int) $media_id ] = array(
				'id'            => (int) $comment['id'],
				'author_name'   => (string) $comment['author_name'],
				'author_avatar' => (string) $comment['author_avatar'],
				'content'       => wp_html_excerpt( wp_strip_all_tags( (string) $comment['content'] ), 140, '…' ),
			);
		}
	}

	/**
	 * The album a photo is in, for the response: id, title and privacy.
	 *
	 * Built from the photo's album_id (loaded with the row) and the post cache,
	 * so a listing adds no membership query per photo.
	 *
	 * @since 2.6.0
	 *
	 * @param int         $album_id    Photo's album pointer.
	 * @param string|null $own_privacy The member's own choice, or null to omit it.
	 * @param int         $media_id    Photo.
	 * @return array<string, mixed>|null
	 */
	private function album_summary( int $album_id, ?string $own_privacy, int $media_id ): ?array {
		$album = $album_id > 0 ? get_post( $album_id ) : null;
		if ( ! $album || 'mvs_album' !== $album->post_type || 'publish' !== $album->post_status ) {
			return null;
		}

		$summary = array(
			'id'               => $album_id,
			'title'            => $album->post_title,
			'privacy'          => \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->get_privacy( $album_id ),
			'link'             => (string) get_permalink( $album ),
			// False on a host's space album: the photo keeps its own privacy there, so an edit form leaves it open.
			'inherits_privacy' => \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->inherits_privacy( $album_id, array( $media_id ) ),
		);
		if ( null !== $own_privacy ) {
			$summary['own_privacy'] = '' !== $own_privacy ? $own_privacy : null;
		}

		return $summary;
	}

	/**
	 * An item's stored fields, read after any rename queued earlier in this request is done, so the
	 * links in a reply never point at files a privacy change has just moved.
	 *
	 * @param int $media_id Media id.
	 * @return array<string, mixed>
	 */
	private function get_all_settled( int $media_id ): array {
		\WPMediaVerse\Services\MediaFileRotator::settle( $media_id );
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_all( $media_id );
	}

	/**
	 * The response fields only some media types carry: duration, bitrate and codec (video, audio), width and
	 * height (video, image), artist and album name (audio).
	 *
	 * @since 2.8.2 Split out of prepare_item_for_response().
	 *
	 * @param string              $media_type_value Media type.
	 * @param array<string,mixed> $all              Stored item fields.
	 * @return array<string,mixed>
	 */
	private static function type_fields( string $media_type_value, array $all ): array {
		$data = array();
		if ( in_array( $media_type_value, array( 'video', 'audio' ), true ) ) {
			$data['duration'] = ! empty( $all['duration'] ) ? (float) $all['duration'] : null;
			$data['bitrate']  = ! empty( $all['bitrate'] ) ? (int) $all['bitrate'] : null;
			$data['codec']    = ! empty( $all['codec'] ) ? $all['codec'] : null;
		}

		if ( in_array( $media_type_value, array( 'video', 'image' ), true ) ) {
			$data['width']  = ! empty( $all['width'] ) ? (int) $all['width'] : null;
			$data['height'] = ! empty( $all['height'] ) ? (int) $all['height'] : null;
		}

		if ( 'audio' === $media_type_value ) {
			$data['artist']     = ! empty( $all['artist'] ) ? $all['artist'] : null;
			$data['album_name'] = ! empty( $all['album_name'] ) ? $all['album_name'] : null;
		}
		return $data;
	}

	/**
	 * Prepare a media item for REST response.
	 *
	 * Builds the response entirely from the mvs_media_index and mvs_media_meta
	 * custom tables — no WP_Post dependency.
	 *
	 * @param int             $media_id Media ID (row in mvs_media_index).
	 * @param WP_REST_Request $request  Request.
	 * @return array|null
	 */
	public function prepare_item_for_response( $media_id, $request ) {
		global $wpdb;

		$media_id = (int) $media_id;
		$all      = $this->get_all_settled( $media_id );

		if ( empty( $all ) ) {
			return null;
		}

		// Always-signed via MediaRepository — Phase 0a item 5 consolidated
		// signing into the data layer; this controller is now a thin emitter.
		$mvs_repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$file_url = ! empty( $all['file_url'] ) ? (string) $mvs_repo->get( $media_id, 'file_url' ) : '';
		// Grid/feed tile: use the admin-configured size (default medium), not a
		// hardcoded 'large'. Lightbox below keeps the original. (1.7.0)
		$grid_size     = \WPMediaVerse\Core\SettingsHelper::get_grid_thumb_size_key();
		$thumbnail_url = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'thumb_' . $grid_size );
		if ( '' === $thumbnail_url ) {
			$thumbnail_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_thumb_url( $media_id, $grid_size );
		}

		// Per-size image URLs so the app can pick a size tier per context
		// thumb (~150), medium (~640), large (~1080),
		// plus the original as full_url. Each resolves exactly like
		// thumbnail_url above — the stored signed variant first, generating
		// only when that size is absent. Public media resolves to
		// render-stable URLs (1.7.0), so a list stays cheap; the per-size
		// signing cost is bounded to private rows, which a large list already
		// pays once for thumbnail_url.
		$mvs_tpl      = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' );
		$mvs_size_url = static function ( string $size ) use ( $mvs_repo, $mvs_tpl, $media_id ): string {
			$stored = (string) $mvs_repo->get( $media_id, 'thumb_' . $size );
			return '' !== $stored ? $stored : (string) $mvs_tpl->get_thumb_url( $media_id, $size );
		};

		// Lightbox URL respects the admin-chosen image source.
		//
		// `?? ''` because the key is NOT guaranteed — twelve lines up the same
		// key is read behind `! empty()`, and this line was reading it raw, so
		// any row without a stored `file_url` emitted a PHP warning on every
		// media list. It fires on the boot smoke today, which is how it was
		// found. The raw stored value is passed deliberately rather than the
		// signed `$file_url` above: the helper resolves the lightbox source
		// itself, and handing it a signed URL would sign it twice.
		$lightbox_url      = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_lightbox_url( $media_id, (string) ( $all['file_url'] ?? '' ) );
		$lightbox_webp_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_lightbox_webp_url( $media_id, $lightbox_url );
		$lightbox_avif_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_lightbox_avif_url( $media_id, $lightbox_url );

		$media_type_value = ! empty( $all['media_type'] ) ? $all['media_type'] : '';

		// Card #1: a video with no generated poster must not ship an empty
		// thumbnail_url — it renders as a blank/black tile in grids. Fall back to
		// the bundled default video poster, the same asset the server-rendered
		// grid uses via media_thumbnail(). (1.7.0)
		if ( '' === $thumbnail_url && 'video' === $media_type_value ) {
			$thumbnail_url = \WPMediaVerse\Core\TemplateHelpers::default_video_poster_url();
		}

		$privacy_value    = ! empty( $all['privacy'] ) ? $all['privacy'] : 'public';
		$moderation_value = ! empty( $all['moderation_status'] ) ? $all['moderation_status'] : 'approved';

		$author_id_raw = ! empty( $all['post_author'] ) ? (int) $all['post_author'] : 0;
		$viewer_id     = get_current_user_id();
		$is_own        = $viewer_id > 0 && $viewer_id === $author_id_raw;

		// Mirror update_item_permissions_check() / delete_item_permissions_check()
		// exactly: own item needs edit_mvs_medias, someone else's needs
		// edit_others_mvs_medias. The old test was ownership-or-manage_options,
		// which ignored the permission matrix entirely — so revoking "Edit" left
		// the button on screen and a member clicking it got a 403 from the API
		// while a delegated "Edit Others" role had no
		// affordance at all.
		$can_edit   = \WPMediaVerse\Capabilities\MediaCapabilities::can_edit_media( (int) $media_id, $viewer_id );
		$can_delete = \WPMediaVerse\Capabilities\MediaCapabilities::can_edit_media( (int) $media_id, $viewer_id, 'delete_mvs_medias', 'delete_others_mvs_medias' );

		// The same rule the /download route enforces, so the app never shows a Download button that gets a 403.
		$allow_download_raw = isset( $all['allow_download'] ) ? (string) $all['allow_download'] : '';
		$allow_download     = \WPMediaVerse\Repository\MediaRepository::download_rule( $media_type_value, $allow_download_raw, (int) $media_id );

		// Viewer-relative interaction state (1.9.0, additive). Resolved from the
		// per-request prefill when a list endpoint primed it (2 queries/page),
		// else a single lookup for standalone single-item reads. false/null for
		// anonymous viewers.
		$is_favorited    = false;
		$viewer_reaction = null;
		if ( $viewer_id > 0 ) {
			if ( self::$viewer_state_primed_for === $viewer_id ) {
				$is_favorited    = isset( self::$viewer_fav_set[ $media_id ] );
				$viewer_reaction = self::$viewer_reaction_map[ $media_id ] ?? null;
			} else {
				$is_favorited    = \WPMediaVerse\Core\Plugin::container()->get( 'favorites' )->is_favorited( $media_id, $viewer_id );
				$viewer_reaction = \WPMediaVerse\Core\Plugin::container()->get( 'reactions' )->get_user_reaction( $media_id, $viewer_id );
			}
		}

		// Per-type document glyph + friendly label, resolved once from the single
		// DocumentTypes map so the app and the media lightbox bind these instead
		// of re-deriving an icon and a label from the raw MIME — the lightbox would
		// otherwise hardcode the file-text glyph and print the raw MIME. Empty for non-documents.
		$mvs_doc_icon   = '';
		$mvs_doc_label  = '';
		$mvs_doc_viewer = '';
		if ( 'document' === $media_type_value ) {
			$mvs_doc_mime  = (string) ( $all['file_type'] ?? '' );
			$mvs_doc_group = \WPMediaVerse\Core\DocumentTypes::group_for_mime( $mvs_doc_mime );
			$mvs_doc_icon  = \WPMediaVerse\Core\DocumentTypes::icon_for_mime( $mvs_doc_mime );
			$mvs_doc_label = $mvs_doc_group ? \WPMediaVerse\Core\DocumentTypes::label( $mvs_doc_group ) : '';
			$mvs_doc_bytes = (int) ( $all['file_size'] ?? 0 );
			if ( $mvs_doc_bytes > 0 ) {
				$mvs_doc_label = trim( $mvs_doc_label . ( '' !== $mvs_doc_label ? ' · ' : '' ) . size_format( $mvs_doc_bytes ) );
			}

			// The same viewer the single-media page renders, so the two surfaces
			// stop disagreeing about the same file: favourite a text document,
			// open it in the lightbox, and you got less than by opening its page.
			//
			// Free asks; whoever answers decides what it can safely return here.
			// Which document types have a script-free preview is Pro's knowledge,
			// and duplicating that list in Free would be two lists to keep in
			// step. Pro returns '' for anything it cannot render inside a REST
			// request, and the lightbox falls back to the doc card - which is the
			// correct rendering for a binary anyway.
			/** This filter is documented in templates/media-single.php */
			$mvs_doc_viewer = (string) apply_filters( 'mvs_document_viewer_html', '', $media_id, $mvs_doc_mime );
		}

		$data = array(
			'id'                => $media_id,
			'title'             => ! empty( $all['title'] ) ? $all['title'] : '',
			// The grid's alt text (AI description, else title), for the lightbox.
			'alt'               => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->alt_text( $media_id ),
			'description'       => ! empty( $all['description'] ) ? $all['description'] : '',
			'author'            => $author_id_raw,
			'date'              => ! empty( $all['created_at'] ) ? $all['created_at'] : '',
			'date_label'        => \WPMediaVerse\Core\TemplateHelpers::date_label( (string) ( $all['created_at'] ?? '' ) ),
			'link'              => \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $media_id ),
			'file_url'          => $file_url,
			'file_size'         => ! empty( $all['file_size'] ) ? (int) $all['file_size'] : 0,
			'file_type'         => ! empty( $all['file_type'] ) ? $all['file_type'] : '',
			'media_type'        => $media_type_value,
			// Document glyph slug + friendly label (empty for non-documents).
			'doc_icon'          => $mvs_doc_icon,
			'doc_label'         => $mvs_doc_label,
			'privacy'           => $privacy_value,
			// The album this photo is in, whose privacy it shows with, or null. own_privacy (what the member chose,
			// back in force when the photo leaves the album) only for whoever may edit the photo.
			'album'             => $this->album_summary( (int) ( $all['album_id'] ?? 0 ), $can_edit ? (string) ( $all['own_privacy'] ?? '' ) : null, $media_id ),
			'allow_download'    => $allow_download,
			'allow_comments'    => '0' !== ( isset( $all['allow_comments'] ) ? (string) $all['allow_comments'] : '' ),
			// Display filename — original user-provided name when the upload
			// strategy hashed the on-disk basename (1.2.1+). Falls back to the
			// stored file_path basename for older uploads / sanitized strategy.
			'original_filename' => ! empty( $all['original_filename'] )
				? (string) $all['original_filename']
				: ( ! empty( $all['file_path'] ) ? basename( (string) $all['file_path'] ) : '' ),
			'moderation_status' => $moderation_value,
			'tags'              => self::parse_meta_list( $all['tags'] ?? '' ),
			'categories'        => self::parse_meta_list( $all['category'] ?? '' ),
			'thumbnail_url'     => $thumbnail_url,
			// srcset-style size tiers for the app to choose per context.
			'thumb_url'         => $mvs_size_url( 'thumb' ),
			'medium_url'        => $mvs_size_url( 'medium' ),
			'large_url'         => $mvs_size_url( 'large' ),
			'full_url'          => $file_url,
			'lightbox_url'      => $lightbox_url,
			'lightbox_webp_url' => $lightbox_webp_url,
			'lightbox_avif_url' => $lightbox_avif_url,
			// A representative average colour ('#rrggbb') for the app to paint as
			// a lazy-load placeholder before the image arrives — the low-cost
			// alternative to a blurhash, computed once at upload (empty when the
			// media predates it or is not an image).
			'placeholder_color' => ! empty( $all['placeholder_color'] ) ? (string) $all['placeholder_color'] : '',
			'doc_viewer_html'   => $mvs_doc_viewer,
			'can_edit'          => $can_edit,
			'can_delete'        => $can_delete,
			'is_favorited'      => $is_favorited,
			'viewer_reaction'   => $viewer_reaction,
		);

		// Add author data for lightbox sidebar.
		// `name` is the plain display name — safe in aria-label / alt contexts.
		// `badge_html` carries optional trusted decoration (verified-member
		// badge, VIP/role badges, anything any plugin registers via the
		// `mvs_user_badge_html` filter) rendered in a sibling node via
		// `data-wp-html`. Keeping the two fields separate means the plain
		// value stays escapable for attribute use; the lightbox path (REST →
		// `data-wp-text`) would bypass the `mvs_user_display_name`
		// filter chain, so the badge would never reach the popup.
		// `get_the_author_meta( 'display_name' )` flows through
		// `bp_core_get_user_displayname` — which bp-verified-member hooks
		// to append its badge `<span>`. The legacy `$data['author_name']`
		// field keeps that combined string (PHP consumers rely on it). For
		// the lightbox payload we strip tags so `author_data.name` is plain
		// text safe to bind via `data-wp-text`, and surface decorations
		// separately through `author_data.badge_html`.
		$author_id         = $data['author'];
		$author_name       = get_the_author_meta( 'display_name', $author_id );
		$author_name_plain = wp_strip_all_tags( (string) $author_name );
		$author_avatar     = get_avatar_url( $author_id, array( 'size' => 64 ) );
		$author_url        = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( $author_id );

		/**
		 * Accumulated badge HTML for a user. Listeners append their own
		 * decoration markup (verified badge, VIP badge, role badge, etc.)
		 * to the running string and return it. Returned HTML is rendered
		 * as a sibling to the display name in the media lightbox via
		 * `data-wp-html`, so it must be trusted markup — never echo
		 * untrusted input through this filter.
		 *
		 * @since 1.3.0
		 *
		 * @param string $badges_html Accumulated badge HTML (initially '').
		 * @param int    $user_id     User the badges are being collected for.
		 */
		$author_badge_html     = (string) apply_filters( 'mvs_user_badge_html', '', (int) $author_id );
		$data['author_name']   = $author_name;
		$data['author_avatar'] = $author_avatar;
		$data['author_url']    = $author_url;
		$data['author_data']   = array(
			'name'        => $author_name_plain,
			'badge_html'  => $author_badge_html,
			'avatar'      => $author_avatar,
			'profile_url' => $author_url,
		);

		// Add media group (gallery post) data.
		$media_group = ! empty( $all['media_group'] ) ? $all['media_group'] : '';
		if ( $media_group ) {
			$data['media_group']    = $media_group;
			$data['group_position'] = ! empty( $all['group_position'] ) ? (int) $all['group_position'] : 0;
			$data['group_cover']    = ! empty( $all['group_cover'] ) ? (bool) $all['group_cover'] : false;

			// Items this tile stands for: a cover counts the members it hides,
			// any other item 0, so a split member opens alone in the lightbox.
			$data['group_count'] = (int) ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_counts( array( (int) $media_id ), null, $this->gallery_filter( $request ) )[ (int) $media_id ] ?? 0 );
			// The kinds inside a cover, so its badge can show a mixed gallery (same pass, already cached).
			$data['group_kinds'] = $data['group_count'] > 1 ? ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->gallery_tile_kinds( array( (int) $media_id ), null, $this->gallery_filter( $request ) )[ (int) $media_id ] ?? array() ) : array();
		}

		// Add media-type-specific metadata.
		$data = array_merge( $data, self::type_fields( (string) $media_type_value, $all ) );

		// Include engagement stats for card builders (batched by prime_stats()
		// when the list primed its page; one query otherwise).
		$stats_row = array_key_exists( $media_id, self::$stats_map )
			? self::$stats_map[ $media_id ]
			: $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT views, reactions, comments FROM {$wpdb->prefix}mvs_media_stats WHERE media_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$media_id
				),
				ARRAY_A
			);

		$data['stats'] = self::item_stats( (array) $stats_row );

		if ( null !== self::$preview_comment_map ) {
			$data['preview_comment'] = self::$preview_comment_map[ $media_id ] ?? null;
		}

		/**
		 * Filter the media item REST response data.
		 *
		 * @since 1.0.0
		 *
		 * @param array $data     Response data.
		 * @param int   $media_id Media ID.
		 */
		return apply_filters( 'mvs_media_response', $data, $media_id );
	}

	/**
	 * The stats block of a media item, with a ready-made plural views label for JS-built cards (Load More).
	 *
	 * @since 2.7.0
	 *
	 * @param array<string, mixed> $row views, reactions, comments.
	 * @return array{views:int, reactions:int, comments:int, views_label:string}
	 */
	private static function item_stats( array $row ): array {
		$views = (int) ( $row['views'] ?? 0 );
		return array(
			'views'       => $views,
			'reactions'   => (int) ( $row['reactions'] ?? 0 ),
			'comments'    => (int) ( $row['comments'] ?? 0 ),
			'views_label' => \WPMediaVerse\Core\TemplateHelpers::count_label( 'views', $views ),
		);
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return \WPMediaVerse\REST\Delta::args() + array(
			'include'      => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'integer' ),
				'default'     => array(),
				'description' => __( 'Resolve specific media IDs to full objects in one call (e.g. album items). Max 100, privacy-gated, order preserved.', 'wpmediaverse' ),
			),
			'per_page'     => array(
				'type'    => 'integer',
				'default' => 20,
				'minimum' => 1,
				/**
				 * Filters the maximum items per page for media feed REST requests.
				 *
				 * @since 1.0.0
				 *
				 * @param int $maximum Maximum per_page value.
				 */
				'maximum' => apply_filters( 'mvs_rest_pagination_max', 100 ),
			),
			'page'         => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			// `document` stays in the enum on purpose. Dropping it would make WP
			// answer a document request with a generic rest_invalid_param before
			// the handler ever runs, which tells a client nothing about where
			// documents actually live — and it would also make the
			// `mvs_media_feed_allows_documents` escape hatch unreachable, since
			// the value would be rejected upstream of the filter. The handler
			// refuses it with `mvs_document_route` instead. @deprecated 2.4.0
			'media_type'   => array(
				'type'              => 'string',
				'enum'              => array( 'image', 'video', 'audio', 'document' ),
				'validate_callback' => array( self::class, 'validate_media_type' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			'author'       => array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'slug'         => array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					// NOT `sanitize_title` directly. WP calls a sanitize_callback as
					// ( $value, $request, $param ), and sanitize_title's SECOND
					// parameter is $fallback_title — so an empty slug made it return
					// the WP_REST_Request object, which is truthy and then fataled
					// downstream on preg_match(). An array value fataled inside WP's
					// own sanitize_params() before any handler ran. Both answered 500
					// on a public route:
					//
					// GET /mvs/v1/media?slug=     -> 500 TypeError (preg_match)
					// GET /mvs/v1/media?slug[]=x  -> 500 TypeError (strip_tags)
					//
					// Taking only the value, and refusing a non-scalar, closes both.
					return is_scalar( $value ) ? sanitize_title( (string) $value ) : '';
				},
			),
			'orderby'      => array(
				'type'              => 'string',
				'default'           => 'date',
				/**
				 * Filters the available sort options for the media feed.
				 *
				 * @since 1.0.0
				 *
				 * @param string[] $options Sort option slugs.
				 */
				// created_at / title / views match the Explore toolbar, so Load More
				// continues whatever order the visitor chose.
				'enum'              => apply_filters( 'mvs_feed_sort_options', array( 'date', 'trending', 'popular', 'created_at', 'title', 'views' ) ),
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'order'        => array(
				'type'              => 'string',
				'enum'              => array( 'asc', 'desc' ),
				'default'           => 'desc',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
			'tag'          => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'category'     => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			's'            => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'scope'        => array(
				'type'              => 'string',
				// self = my uploads, followers = people I follow. Both need a
				// signed-in viewer; a visitor gets the public list.
				'enum'              => array( 'public', 'all', 'self', 'followers' ),
				'default'           => 'all',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'group'        => array(
				'description'       => __( 'Limit to one BuddyPress group\'s media. Group members also get items shared with the group.', 'wpmediaverse' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'sanitize_callback' => 'absint',
			),
			'group_covers' => array(
				'type'              => 'boolean',
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
		);
	}

	/**
	 * Validate media_type: one type or a comma list, each from the route's enum.
	 *
	 * The enum alone cannot do it: the Media Player picker asks for
	 * "video,audio", which a plain enum check refuses. An unknown or
	 * mis-cased name answers WordPress's standard 400 rest_invalid_param
	 * instead of silently widening the feed to every type.
	 *
	 * @since 2.8.0
	 *
	 * @param mixed           $value   Raw value.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Parameter name.
	 * @return true|WP_Error
	 */
	public static function validate_media_type( $value, $request, $param ) {
		if ( ! is_string( $value ) ) {
			return rest_validate_request_arg( $value, $request, $param );
		}
		if ( '' === $value ) {
			return true;
		}
		$args = $request->get_attributes()['args'][ $param ] ?? array();
		foreach ( explode( ',', $value ) as $type ) {
			$valid = rest_validate_value_from_schema( trim( $type ), $args, $param );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		return true;
	}

	/**
	 * Parse a meta value that may be JSON array or comma-separated into a flat array.
	 *
	 * @param string $raw Raw meta value.
	 * @return string[]
	 */
	private static function parse_meta_list( string $raw ): array {
		if ( '' === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			return array_values( array_filter( array_map( 'trim', $decoded ) ) );
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', $raw ) ) ) );
	}

	/**
	 * Get client IP.
	 *
	 * @return string
	 */
	private static function get_client_ip(): string {
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
		}
		return '127.0.0.1';
	}
}
