<?php
/**
 * Album REST controller.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\REST\Controller;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPMediaVerse\REST\RateLimiter;
use WPMediaVerse\Services\AlbumService;
use WPMediaVerse\Services\PrivacyService;

/**
 * REST controller for albums.
 */
class AlbumController extends WP_REST_Controller {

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
	protected $rest_base = 'albums';

	/**
	 * Album service instance.
	 *
	 * @var AlbumService
	 */
	private $albums;

	/**
	 * Privacy service instance.
	 *
	 * @var PrivacyService
	 */
	private $privacy;

	/**
	 * Constructor.
	 *
	 * @param AlbumService   $albums  Album service.
	 * @param PrivacyService $privacy Privacy service.
	 */
	public function __construct( AlbumService $albums, PrivacyService $privacy ) {
		$this->albums  = $albums;
		$this->privacy = $privacy;
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		// PUBLIC_OK on both __return_true callbacks below (GET /albums and
		// GET /albums/{id}): album reads enforce privacy at the SQL/service
		// layer. Private albums 404 for non-owners (no info disclosure). The
		// `__return_true` is correct because the gate lives in the query.
		// Triaged 2026-05-01 (Item 5). All write routes (POST/PUT/DELETE,
		// reorder, items add/remove) carry proper permission_callbacks.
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
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => '__return_true',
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
					'args'                => array(
						'id'             => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'cover_media_id' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
							'minimum'           => 0,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
				),
			)
		);

		// PUT /albums/{id}/reorder.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/reorder',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'reorder_items' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
				'args'                => array(
					'id'    => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'order' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array( 'type' => 'integer' ),
					),
				),
			)
		);

		// GET + POST /albums/{id}/items.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/items',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_album_items' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'id'       => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'minimum'           => 1,
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'minimum'           => 1,
							'maximum'           => 100,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'add_items' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => array(
						'id'        => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'media_ids' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'integer' ),
						),
					),
				),
			)
		);

		// DELETE /albums/{id}/items/{media_id}.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/items/(?P<media_id>[\d]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'remove_item' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
				'args'                => array(
					'id'       => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'media_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// PUT /albums/{id}/cover.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/cover',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'set_cover' ),
				'permission_callback' => array( $this, 'update_item_permissions_check' ),
				'args'                => array(
					'id'       => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'media_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * List albums.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = \WPMediaVerse\REST\Pagination::resolve_per_page( $request );
		$per_page = $per_page ? (int) $per_page : 20;
		$page     = $request->get_param( 'page' );
		$page     = $page ? (int) $page : 1;

		// Allowlisted, never passed through: `orderby` reaches SQL through
		// WP_Query and an arbitrary string there is an injection surface.
		$orderby = (string) $request->get_param( 'orderby' );
		$orderby = in_array( $orderby, array( 'date', 'title' ), true ) ? $orderby : 'date';
		$order   = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'ASC' : 'DESC';

		$args = array(
			'post_type'      => 'mvs_album',
			'post_status'    => 'publish',
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => $orderby,
			'order'          => $order,
		);

		$search = (string) $request->get_param( 's' );

		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$author = $request->get_param( 'author' );
		if ( $author ) {
			$args['author'] = (int) $author;
		}

		$album_type = $request->get_param( 'album_type' );
		if ( $album_type ) {
			$args['meta_key']   = '_mvs_album_type'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			$args['meta_value'] = sanitize_text_field( $album_type ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		}

		$user_id = get_current_user_id();

		// The only privacy gate on this endpoint: the rule is in SQL so the
		// totals match what the viewer sees. Same helper
		// as the /album/ archive and the BuddyPress albums tab.
		$query = PrivacyService::query_listable_spaces( $args, (int) $user_id );

		// Privacy is fully enforced by the SQL clause above (public / members /
		// own via wp_posts.post_author; private/friends/group/custom are owner-
		// only in the list, matching how media explore treats them). The old
		// per-item can_view() re-check was REMOVED here on purpose: album index
		// rows carry an unreliable post_author (0 or stale), so can_view() —
		// which keys on the index author for indexed albums — wrongly dropped an
		// owner's own non-public album, re-introducing the found_posts vs
		// returned-count mismatch this fix exists to kill. wp_posts.post_author
		// (used by the SQL clause) is the authoritative album author.
		// A list carries counts, not every album's item ids: 20 albums of 2,000
		// photos checked 80,000 items per request. A
		// client that still wants the ids asks with ?with_items=1.
		/**
		 * Filters whether GET /albums includes each album's item ids by default.
		 *
		 * Return true to restore the pre-2.6.2 list shape for a client that reads
		 * `items` from the list instead of asking with ?with_items=1.
		 *
		 * @since 2.6.2
		 *
		 * @param bool            $include Whether to include item ids. Default false.
		 * @param WP_REST_Request $request The list request.
		 */
		$with_items = (bool) $request->get_param( 'with_items' ) || (bool) apply_filters( 'mvs_album_list_include_items', false, $request );
		$items      = array();
		// Counts, covers and their thumbnails for the whole page in a fixed handful of queries.
		$this->albums->prime_list( wp_list_pluck( $query->posts, 'ID' ) );
		foreach ( $query->posts as $post ) {
			$items[] = $this->prepare_album_response( $post, $with_items );
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', $query->found_posts );
		$response->header( 'X-WP-TotalPages', $query->max_num_pages );

		return $response;
	}

	/**
	 * Get a single album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$post = get_post( $request->get_param( 'id' ) );
		if ( ! $post || 'mvs_album' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Privacy enforcement.
		if ( ! $this->privacy->can_view( $post->ID, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( $this->prepare_album_response( $post, true, true ) );
	}

	/**
	 * Get an album's media items, in album order, paginated.
	 *
	 * `GET /albums/{id}/items`. A POST-only route would 404 for
	 * every client asking for an album's contents and render an
	 * empty album — the mobile app's album screen among them. `GET /albums/{id}`
	 * returns bare media IDs; this returns the hydrated rows a grid needs.
	 *
	 * Paginated deliberately: an album is unbounded, and hydrating every row
	 * would put an unbounded ID list into `get_batch()`'s prepared statement.
	 *
	 * @since 2.3.1
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_album_items( $request ) {
		$post = get_post( $request->get_param( 'id' ) );
		if ( ! $post || 'mvs_album' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Same gate as get_item() — a private album's contents are private.
		if ( ! $this->privacy->can_view( $post->ID, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$per_page = (int) $request->get_param( 'per_page' );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		// get_items() already excludes trashed media and orders by position, so
		// the slice below is the album's real order, not a re-sort.
		// One rule, in AlbumService: a viewable album does not make its contents
		// viewable, and every surface listing membership must apply the same
		// filter. The renderer had its own copy of the query without it.
		$all_ids = $this->albums->viewable_item_ids( $post->ID );

		// Counted after filtering: an honest total over a filtered page is its own
		// disclosure - it tells a stranger how much is being withheld.
		$total    = count( $all_ids );
		$page_ids = array_slice( $all_ids, ( $page - 1 ) * $per_page, $per_page );

		$items = array();
		if ( ! empty( $page_ids ) ) {
			// One batched read for the page, then the shared media formatter —
			// no per-tile query, and no second copy of the response shape.
			MediaController::prime_viewer_state( $page_ids, get_current_user_id() );
			$media_controller = new MediaController( $this->privacy );
			foreach ( $page_ids as $media_id ) {
				$prepared = $media_controller->prepare_item_for_response( $media_id, $request );
				if ( null !== $prepared ) {
					$items[] = $prepared;
				}
			}
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) ( $per_page > 0 ? (int) ceil( $total / $per_page ) : 0 ) );

		return $response;
	}

	/**
	 * Create an album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$rate_check = RateLimiter::check( 'album_create', 20, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$album_id = \WPMediaVerse\Core\Plugin::container()->get( 'albums' )->create(
			get_current_user_id(),
			array(
				'title'       => $request->get_param( 'title' ) ?? '',
				'description' => $request->get_param( 'description' ) ?? '',
				'privacy'     => $request->get_param( 'privacy' ) ?? 'public',
				'album_type'  => $request->get_param( 'album_type' ) ?? 'default',
				'group_id'    => $request->get_param( 'group_id' ),
			)
		);

		if ( is_wp_error( $album_id ) ) {
			return $album_id;
		}

		$response = rest_ensure_response( $this->prepare_album_response( get_post( $album_id ) ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Update an album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$rate_check = RateLimiter::check( 'album_update', 60, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$album_id = $request->get_param( 'id' );
		$post     = get_post( $album_id );

		if ( ! $post || 'mvs_album' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Owner's privacy lock: album privacy cascades onto the album's items
		// (AlbumService::set_privacy()), so changing it is changing theirs. Same
		// contract as PATCH /media/{id}: the edit screens hide the picker but still
		// send the current level, so only a CHANGE is refused, out loud (Rule 20),
		// and before any other field is written.
		$privacy = $request->get_param( 'privacy' );
		if ( $privacy
			&& ! PrivacyService::user_may_choose_privacy()
			&& sanitize_text_field( $privacy ) !== $this->albums->get_privacy( (int) $album_id ) ) {
			return new WP_Error(
				'mvs_privacy_locked',
				__( 'Privacy is set by the site owner, so it cannot be edited here.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		// Post fields go through AlbumService::update() rather than being assembled
		// here, so the album -> post-field mapping (description => post_content)
		// lives in one place and any other caller gets the same contract.
		$post_fields = array();

		$title = $request->get_param( 'title' );
		if ( null !== $title ) {
			$post_fields['title'] = (string) $title;
		}

		$description = $request->get_param( 'description' );
		if ( null !== $description ) {
			$post_fields['description'] = (string) $description;
		}

		if ( ! empty( $post_fields ) ) {
			$result = $this->albums->update( $album_id, $post_fields );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		if ( $privacy ) {
			$this->albums->set_privacy( $album_id, sanitize_text_field( $privacy ) );
		}

		// Read the raw JSON body so "not sent" can be told apart from "explicitly sent
		// as 0" for cover_media_id — get_param() alone cannot make that distinction.
		$json_params = (array) $request->get_json_params();

		// Cover image — only act when the caller explicitly sends cover_media_id
		// (0 = clear the pinned cover; >0 = set to that media item).
		// Delegates to AlbumService::set_cover() which validates post type, file
		// type, and atomically adds the item when it's not already in the album.
		if ( array_key_exists( 'cover_media_id', $json_params ) ) {
			$cover_media_id = (int) $request->get_param( 'cover_media_id' );
			$cover_result   = $this->albums->set_cover( $album_id, $cover_media_id );
			if ( is_wp_error( $cover_result ) ) {
				return $cover_result;
			}
		}

		return rest_ensure_response( $this->prepare_album_response( get_post( $album_id ) ) );
	}

	/**
	 * Delete an album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$rate_check = RateLimiter::check( 'album_delete', 20, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$album_id = $request->get_param( 'id' );
		$post     = get_post( $album_id );

		if ( ! $post || 'mvs_album' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Album items (and each item's album_id pointer) are released by
		// Album::on_before_delete(), which wp_delete_post() fires below - the one
		// path admin deletes and user deletion share with this route.

		// No taxonomy cleanup here. Albums no longer carry categories (2.4.0), and this
		// call was itself a data-loss vector: an album's post ID can equal a real
		// media_id, and wp_delete_object_term_relationships() keys on that shared
		// object_id space — so deleting an album wiped the colliding photo's categories.
		// Legacy album term rows are cleared once by Migrator v26.

		$deleted = wp_delete_post( $album_id, true );

		if ( ! $deleted ) {
			return new WP_Error( 'mvs_delete_failed', __( 'Failed to delete album.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Reorder album items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder_items( $request ) {
		$album_id = $request->get_param( 'id' );
		$order    = $request->get_param( 'order' );

		if ( ! is_array( $order ) ) {
			return new WP_Error( 'mvs_invalid_order', __( 'Order must be an array of media IDs.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$this->albums->reorder( $album_id, $order );

		return rest_ensure_response( array( 'reordered' => true ) );
	}

	/**
	 * Add media items to an album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function add_items( $request ) {
		$rate_check = RateLimiter::check( 'album_add_items', 60, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$album_id  = $request->get_param( 'id' );
		$media_ids = $request->get_param( 'media_ids' );

		if ( ! is_array( $media_ids ) || empty( $media_ids ) ) {
			return new WP_Error( 'mvs_invalid_ids', __( 'media_ids must be a non-empty array.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$added = $this->albums->add_items( $album_id, $media_ids );

		return rest_ensure_response( array( 'added' => $added ) );
	}

	/**
	 * Remove a media item from an album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function remove_item( $request ) {
		$album_id = $request->get_param( 'id' );
		$media_id = $request->get_param( 'media_id' );

		$removed = $this->albums->remove_item( $album_id, $media_id );

		if ( ! $removed ) {
			return new WP_Error( 'mvs_not_found', __( 'Item not found in album.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Set album cover image.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_cover( $request ) {
		$album_id = (int) $request->get_param( 'id' );
		$media_id = (int) $request->get_param( 'media_id' );

		$result = $this->albums->set_cover( $album_id, $media_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response(
			array(
				'album_id'  => $album_id,
				'media_id'  => $media_id,
				'cover_url' => $this->albums->get_cover_url( $album_id ),
			)
		);
	}

	/**
	 * Permissions: create album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'upload_mvs_media' ) ) {
			return new WP_Error( 'mvs_forbidden', __( 'You do not have permission to create albums.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Permissions: update album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->owner_or_refuse( $request, 'manage_mvs_settings', __( 'You do not have permission to edit this album.', 'wpmediaverse' ) );
	}

	/**
	 * Permissions: delete album.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		// Moderators remove albums; only the owner or a site manager edits one.
		return PrivacyService::may_remove_space( (int) $request->get_param( 'id' ), get_current_user_id() ) && 'mvs_album' === get_post_type( (int) $request->get_param( 'id' ) )
			? true
			: $this->owner_or_refuse( $request, 'manage_mvs_settings', __( 'You do not have permission to delete this album.', 'wpmediaverse' ) );
	}

	/**
	 * The album's owner, or anyone holding $others_cap, may act.
	 *
	 * Anyone else is refused, and a member who cannot even see the album gets
	 * the missing-album answer rather than a 403 that confirms it exists.
	 *
	 * @since 2.6.0
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param string          $others_cap Capability for anyone's album.
	 * @param string          $forbidden  Refusal message for a visible album.
	 * @return true|WP_Error
	 */
	private function owner_or_refuse( $request, string $others_cap, string $forbidden ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'mvs_unauthorized', __( 'You must be logged in.', 'wpmediaverse' ), array( 'status' => 401 ) );
		}

		$post      = get_post( $request->get_param( 'id' ) );
		$user_id   = get_current_user_id();
		$not_found = new WP_Error( 'mvs_not_found', __( 'Album not found.', 'wpmediaverse' ), array( 'status' => 404 ) );

		if ( ! $post || 'mvs_album' !== $post->post_type ) {
			return $not_found;
		}

		if ( (int) $post->post_author === $user_id || current_user_can( $others_cap ) ) {
			return true;
		}

		return $this->privacy->can_view( $post->ID, $user_id, \WPMediaVerse\Services\PrivacyService::SPACE_CPT )
			? new WP_Error( 'mvs_forbidden', $forbidden, array( 'status' => 403 ) )
			: $not_found;
	}

	/**
	 * Prepare album data for response.
	 *
	 * @param \WP_Post $post          Post object.
	 * @param bool     $include_items Whether to include album items.
	 * @param bool     $with_counts   Single-album view: add own_privacy_counts for editors.
	 * @return array
	 */
	private function prepare_album_response( $post, bool $include_items = false, bool $with_counts = false ): array {
		$album_id      = $post->ID;
		$privacy_value = $this->albums->get_privacy( $album_id );
		$album_type    = $this->albums->get_album_type( $album_id );

		$viewer   = get_current_user_id();
		$is_owner = $viewer > 0 && (int) $post->post_author === $viewer;
		// Mirrors update_item_permissions_check: owner or a site manager.
		$can_edit = $is_owner || ( $viewer > 0 && current_user_can( 'manage_mvs_settings' ) );

		$data = array(
			'id'               => $album_id,
			'title'            => $post->post_title,
			'description'      => $post->post_content,
			'author'           => (int) $post->post_author,
			'date'             => $post->post_date_gmt,
			'link'             => get_permalink( $album_id ),
			'privacy'          => $privacy_value ? $privacy_value : 'public',
			'album_type'       => $album_type ? $album_type : 'default',
			'media_count'      => $this->albums->viewable_item_count( $album_id ),
			// False when the photos keep their own privacy (a host's space album); the album screens then skip their privacy prompts.
			'inherits_privacy' => $this->albums->inherits_privacy( $album_id ),
			'cover_url'        => $this->albums->get_cover_url( $album_id ),
			'cover_media_id'   => $this->visible_cover_media_id( $album_id, $can_edit ),
			'is_owner'         => $is_owner,
			'can_edit'         => $can_edit,
			'can_delete'       => PrivacyService::may_remove_space( $album_id, $viewer ),
		);

		if ( $include_items ) {
			$data['items'] = $this->albums->viewable_item_ids( $album_id );

			// Photos by the privacy their member chose, so the album screen can
			// warn before making the album more public than some of them
			// Editors only; a single query.
			if ( $with_counts && $can_edit ) {
				$data['own_privacy_counts'] = $this->albums->own_privacy_counts( $album_id );
			}
		}

		/**
		 * Filters the album REST response data.
		 *
		 * @since 1.0.0
		 *
		 * @param array $data     Album response data.
		 * @param int   $album_id Album post ID.
		 */
		return apply_filters( 'mvs_album_response', $data, $album_id );
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return array(
			'with_items' => array(
				'description' => __( 'Include each album\'s viewable media ids (costly on large albums; the list carries media_count either way).', 'wpmediaverse' ),
				'type'        => 'boolean',
				'default'     => false,
			),
			'per_page'   => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
			),
			'page'       => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
			),
			'author'     => array(
				'type'              => 'integer',
				'sanitize_callback' => 'absint',
			),
			'album_type' => array(
				'type'              => 'string',
				'enum'              => array( 'default', 'playlist' ),
				'sanitize_callback' => 'sanitize_text_field',
			),
			// The dashboard toolbar's vocabulary, identical across every panel:
			// `s`, `orderby`, `order`. Named `s` rather than core's `search` so
			// one client helper can drive media, albums, collections and
			// favourites without a per-panel translation table.
			's'          => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'orderby'    => array(
				'type'    => 'string',
				'default' => 'date',
				'enum'    => array( 'date', 'title' ),
			),
			'order'      => array(
				'type'    => 'string',
				'default' => 'desc',
				'enum'    => array( 'asc', 'desc' ),
			),
		);
	}

	/**
	 * The pinned cover's media id, for the people who may see it.
	 *
	 * The editors of the album get their pin back (the edit dialog highlights it). Everyone else gets it only when
	 * that photo is public: the id of a private photo pinned in a public album is not theirs to learn.
	 *
	 * @param int  $album_id Album id.
	 * @param bool $can_edit Whether the viewer may edit the album.
	 * @return int Media id, or 0.
	 */
	private function visible_cover_media_id( int $album_id, bool $can_edit ): int {
		$pinned = $this->albums->get_cover_media_id( $album_id );
		if ( $pinned > 0 && ! $can_edit && ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->is_open_to_all( $pinned ) ) {
			return 0;
		}
		return $pinned;
	}
}
