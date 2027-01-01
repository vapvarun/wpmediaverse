<?php
/**
 * Collection REST controller.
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
use WPMediaVerse\Services\CollectionService;
use WPMediaVerse\Repository\MediaRepository;

/**
 * REST controller for collections.
 */
class CollectionController extends WP_REST_Controller {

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
	protected $rest_base = 'collections';

	/**
	 * Collection service instance.
	 *
	 * @var CollectionService
	 */
	private $collections;

	/**
	 * Constructor.
	 *
	 * @param CollectionService $collections Collection service.
	 */
	public function __construct( CollectionService $collections ) {
		$this->collections = $collections;
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => function () {
						return is_user_logged_in();
					},
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					// Collections are open to any signed-in member on purpose (owner decision, 2.7.0): they curate
					// other people's public media and hold no uploads, unlike an album, which needs upload rights.
					'permission_callback' => function () {
						return is_user_logged_in();
					},
					'args'                => array(
						'privacy' => array(
							'type'    => 'string',
							'enum'    => CollectionService::PRIVACY_LEVELS,
							'default' => 'public',
						),
					),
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
					'permission_callback' => array( $this, 'owner_permissions_check' ),
					'args'                => array(
						// No default: an edit that does not mention privacy must
						// leave it alone, which a default would silently undo.
						'privacy' => array(
							'type' => 'string',
							'enum' => CollectionService::PRIVACY_LEVELS,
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

		// GET /collections/{id}/items — hydrated, paginated media items.
		// Mirrors AlbumController::get_album_items(): a collection is unbounded
		// (manual collections especially can grow past thousands of favorites),
		// and the collection detail route above only ever carried a raw `total`
		// plus a same-shape-as-before item list capped by whatever the caller
		// asked for — this is the entry point the Load More button and the app
		// use to page through the rest.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/items',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_collection_items' ),
				'permission_callback' => array( $this, 'get_item_permissions_check' ),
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
			)
		);

		// PUT /collections/{id}/rules — set smart collection rules.
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>[\d]+)/rules',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'set_rules' ),
				'permission_callback' => array( $this, 'owner_permissions_check' ),
				'args'                => array(
					'id'    => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'rules' => array(
						'type'     => 'array',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * List current user's collections.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_items( $request ) {
		$per_page = \WPMediaVerse\REST\Pagination::resolve_per_page( $request );
		$per_page = $per_page ? (int) $per_page : 20;
		$page     = $request->get_param( 'page' );
		$page     = $page ? (int) $page : 1;

		// Allowlisted before it reaches WP_Query — see AlbumController.
		$orderby = (string) $request->get_param( 'orderby' );
		$orderby = in_array( $orderby, array( 'date', 'title' ), true ) ? $orderby : 'date';
		$order   = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'ASC' : 'DESC';
		$search  = (string) $request->get_param( 's' );

		// Every member has a Favorites collection (2.6.0): Save replaced the
		// lightbox Favorite button. Private, so it is listed only here, where
		// the author is the caller.
		$favorites = \WPMediaVerse\Core\Plugin::container()->get( 'favorites' );
		$favorites->favorites_collection_id( get_current_user_id(), true );

		$query_args = array(
			'post_type'      => 'mvs_collection',
			'post_status'    => array( 'publish', 'private' ),
			'author'         => get_current_user_id(),
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => $orderby,
			'order'          => $order,
		);

		if ( '' !== $search ) {
			$query_args['s'] = $search;
		}

		$query = new \WP_Query( $query_args );

		$items = array();
		foreach ( $query->posts as $post ) {
			$items[] = $this->prepare_collection_response( $post );
		}

		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', $query->found_posts );
		$response->header( 'X-WP-TotalPages', $query->max_num_pages );

		return $response;
	}

	/**
	 * Get a single collection with its items.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$post = get_post( $request->get_param( 'id' ) );
		if ( ! $post || 'mvs_collection' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Privacy gate — mirror AlbumController::get_item(). A members/private
		// collection's title, structure and item list must not be readable by
		// non-owners.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $post->ID, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			// Hidden looks exactly like missing: a 403 here told the caller a private item exists.
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$per_page = \WPMediaVerse\REST\Pagination::resolve_per_page( $request );
		$per_page = $per_page ? (int) $per_page : 20;
		$page     = $request->get_param( 'page' );
		$page     = $page ? (int) $page : 1;

		return rest_ensure_response( $this->prepare_collection_response( $post, true, $per_page, $page ) );
	}

	/**
	 * Get a collection's media items, hydrated and paginated.
	 *
	 * `GET /collections/{id}/items`. Smart collections page through
	 * `CollectionService::resolve()`, which is already a bounded, indexed
	 * MediaRepository query. Manual collections page by slicing the
	 * viewer-gated favourite ID list (same approach — and the same documented
	 * ceiling — as `AlbumController::get_album_items()`).
	 *
	 * @since 2.6.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_collection_items( $request ) {
		$post = get_post( $request->get_param( 'id' ) );
		if ( ! $post || 'mvs_collection' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $post->ID, get_current_user_id(), \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$per_page = \WPMediaVerse\REST\Pagination::resolve_per_page( $request );
		$per_page = $per_page ? (int) $per_page : 20;
		$page     = max( 1, (int) $request->get_param( 'page' ) );
		$viewer   = get_current_user_id();

		if ( 'smart' === $this->collections->get_type( $post->ID ) ) {
			$resolved = $this->collections->resolve( $post->ID, $per_page, $page, $viewer );
			$page_ids = array_column( $resolved['items'], 'media_id' );
			$total    = (int) $resolved['total'];
		} else {
			// Counted after the viewer gate: an honest total over a filtered page
			// is its own disclosure — it tells a stranger how much is withheld.
			$all_ids  = $this->manual_visible_ids( $post->ID );
			$total    = count( $all_ids );
			$page_ids = array_slice( $all_ids, ( $page - 1 ) * $per_page, $per_page );
		}

		$items = array();
		if ( ! empty( $page_ids ) ) {
			// One batched read for the page, then the shared media formatter —
			// mirrors AlbumController::get_album_items().
			$media_controller = new MediaController( \WPMediaVerse\Core\Plugin::container()->get( 'privacy' ) );
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( array_map( 'intval', $page_ids ) );
			MediaController::prime_viewer_state( array_map( 'intval', $page_ids ), get_current_user_id() );
			foreach ( $page_ids as $media_id ) {
				$prepared = $media_controller->prepare_item_for_response( (int) $media_id, $request );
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
	 * Create a collection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$rate_check = RateLimiter::check( 'collection_create', 20, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$title = \WPMediaVerse\Core\TemplateHelpers::title_to_save( $request->get_param( 'title' ) );
		if ( empty( $title ) ) {
			return new WP_Error( 'mvs_missing_title', __( 'Collection title is required.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$description  = \WPMediaVerse\Core\TemplateHelpers::description_to_save( $request->get_param( 'description' ) );
		$text_refusal = \WPMediaVerse\Services\MemberText::refusal( 'collection', 0, get_current_user_id(), compact( 'title', 'description' ) );
		if ( $text_refusal ) {
			return $text_refusal;
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => 'mvs_collection',
				'post_title'   => $title,
				'post_content' => $description,
				'post_status'  => 'publish',
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}
		\WPMediaVerse\Services\MemberText::saved( 'collection', (int) $post_id, get_current_user_id() );

		// Visibility. Two levels only - see CollectionService::PRIVACY_LEVELS.
		$this->collections->set_privacy( $post_id, (string) ( $request->get_param( 'privacy' ) ?? 'public' ) );

		// Set smart collection rules if provided.
		$rules = $request->get_param( 'rules' );
		if ( is_array( $rules ) && ! empty( $rules ) ) {
			$this->collections->save_rules( $post_id, $rules );
		}

		$response = rest_ensure_response( $this->prepare_collection_response( get_post( $post_id ) ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Update a collection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$rate_check = RateLimiter::check( 'collection_update', 60, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$collection_id = $request->get_param( 'id' );
		$update_data   = array( 'ID' => $collection_id );

		// The built-in Favorites collection keeps its name and stays private; only
		// its description is editable. Say so instead of a bare parameter error.
		if ( \WPMediaVerse\Social\FavoriteService::favorites_owner( (int) $collection_id ) ) {
			$sent_title = $request->get_param( 'title' );
			if ( null !== $request->get_param( 'privacy' ) || ( null !== $sent_title && sanitize_text_field( $sent_title ) !== get_the_title( (int) $collection_id ) ) ) {
				return new WP_Error( 'mvs_favorites_collection_locked', __( 'Your Saved collection keeps its name and stays private. You can change its description.', 'wpmediaverse' ), array( 'status' => 400 ) );
			}
		}

		$title = $request->get_param( 'title' );
		if ( null !== $title ) {
			$update_data['post_title'] = \WPMediaVerse\Core\TemplateHelpers::title_to_save( $title );
			// Same rule as create: an edit may not blank the title.
			if ( '' === $update_data['post_title'] ) {
				return new WP_Error( 'mvs_missing_title', __( 'Collection title is required.', 'wpmediaverse' ), array( 'status' => 400 ) );
			}
		}

		$description = $request->get_param( 'description' );
		if ( null !== $description ) {
			$update_data['post_content'] = \WPMediaVerse\Core\TemplateHelpers::description_to_save( $description );
		}

		$post         = get_post( (int) $collection_id );
		$text_refusal = \WPMediaVerse\Services\MemberText::refusal(
			'collection',
			(int) $collection_id,
			get_current_user_id(),
			array(
				'title'       => $update_data['post_title'] ?? '',
				'description' => $update_data['post_content'] ?? '',
			),
			array(),
			array(
				'title'       => (string) ( $post->post_title ?? '' ),
				'description' => (string) ( $post->post_content ?? '' ),
			)
		);
		if ( $text_refusal ) {
			return $text_refusal;
		}

		// Only when the caller actually sent it, so an edit of the title alone
		// does not reset visibility to the default.
		$privacy = $request->get_param( 'privacy' );
		if ( null !== $privacy ) {
			$this->collections->set_privacy( (int) $collection_id, (string) $privacy );
		}

		if ( count( $update_data ) > 1 ) {
			$result = wp_update_post( $update_data, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			\WPMediaVerse\Services\MemberText::saved( 'collection', (int) $collection_id, get_current_user_id() );
		}

		return rest_ensure_response( $this->prepare_collection_response( get_post( $collection_id ) ) );
	}

	/**
	 * Delete a collection.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$collection_id = $request->get_param( 'id' );

		if ( \WPMediaVerse\Social\FavoriteService::favorites_owner( (int) $collection_id ) ) {
			return new WP_Error( 'mvs_favorites_collection_locked', __( 'Your Saved collection cannot be deleted. Remove items from it instead.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		// Nullify collection_id in favorites referencing this collection.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_favorites',
			array( 'collection_id' => null ),
			array( 'collection_id' => $collection_id ),
			array( '%s' ),
			array( '%d' )
		);

		$deleted = wp_delete_post( $collection_id, true );

		if ( ! $deleted ) {
			return new WP_Error( 'mvs_delete_failed', __( 'Failed to delete collection.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * Set smart collection rules.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_rules( $request ) {
		$collection_id = $request->get_param( 'id' );
		$rules         = $request->get_param( 'rules' );

		if ( ! is_array( $rules ) ) {
			return new WP_Error( 'mvs_invalid_rules', __( 'Rules must be an array.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$this->collections->save_rules( $collection_id, $rules );

		return rest_ensure_response(
			array(
				'collection_id' => $collection_id,
				'type'          => 'smart',
				'rules'         => $this->collections->get_rules( $collection_id ),
			)
		);
	}

	/**
	 * Permissions: view collection (owner or admin).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		$post = get_post( $request->get_param( 'id' ) );

		if ( ! $post || 'mvs_collection' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Published collections are viewable by anyone (shareable live views).
		if ( 'publish' === $post->post_status ) {
			return true;
		}

		$user_id = get_current_user_id();
		if ( ( $user_id > 0 && (int) $post->post_author === $user_id ) || \WPMediaVerse\Services\PrivacyService::staff_sees( $user_id ) ) {
			return true;
		}

		// An unpublished collection is the owner's own: to anyone else it does not exist.
		return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
	}

	/**
	 * Permissions: owner only.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function owner_permissions_check( $request ) {
		return $this->owner_or_refuse( $request, 'manage_mvs_settings' );
	}

	/**
	 * Permissions: delete. The owner, or a moderator taking the collection down.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return \WPMediaVerse\Services\PrivacyService::may_remove_space( (int) $request->get_param( 'id' ), get_current_user_id() ) && 'mvs_collection' === get_post_type( (int) $request->get_param( 'id' ) )
			? true
			: $this->owner_or_refuse( $request, 'manage_mvs_settings' );
	}

	/**
	 * The owner, or anyone holding $others_cap, may act; anyone else is refused.
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param string          $others_cap Capability for anyone's collection.
	 * @return bool|WP_Error
	 */
	private function owner_or_refuse( $request, string $others_cap ) {
		$post    = get_post( $request->get_param( 'id' ) );
		$user_id = get_current_user_id();

		if ( ! $post || 'mvs_collection' !== $post->post_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		if ( ( $user_id > 0 && (int) $post->post_author === $user_id ) || current_user_can( $others_cap ) ) {
			return true;
		}

		// A member who cannot even see the collection gets the missing answer.
		if ( 'publish' !== $post->post_status || ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $post->ID, $user_id, \WPMediaVerse\Services\PrivacyService::SPACE_CPT ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Collection not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		return new WP_Error( 'mvs_forbidden', __( 'You do not have permission to edit this collection.', 'wpmediaverse' ), array( 'status' => 403 ) );
	}

	/**
	 * Prepare collection data for response.
	 *
	 * @param \WP_Post $post          Post object.
	 * @param bool     $include_items Whether to include items.
	 * @param int      $per_page      Items per page.
	 * @param int      $page          Page number.
	 * @return array
	 */
	private function prepare_collection_response( $post, bool $include_items = false, int $per_page = 20, int $page = 1 ): array {
		$collection_type = $this->collections->get_type( $post->ID );

		$viewer   = get_current_user_id();
		$is_owner = $viewer > 0 && (int) $post->post_author === $viewer;
		// The owner or a site manager (manage_mvs_settings) may edit. Moderators may view a collection
		// (see get_item_permissions_check) but not edit it.
		$can_edit = $is_owner || ( $viewer > 0 && current_user_can( 'manage_mvs_settings' ) );

		// Resolve a smart collection's matches ONCE — they drive both the cover
		// and the item count. Manual membership lives in the favorites table.
		// Every response (list AND detail) now carries a real `total`: before,
		// the count was only computed for smart collections in the detail view,
		// so the list endpoint the app + dashboard consume reported "0 items"
		// beside a populated cover.
		$smart_items = array();
		$manual_ids  = array();
		if ( 'smart' === $collection_type ) {
			$resolved    = $this->collections->resolve( $post->ID, $include_items ? $per_page : 5, $page, $viewer );
			$smart_items = $resolved['items'];
			$total       = (int) $resolved['total'];
			$cover_ids   = wp_list_pluck( $smart_items, 'media_id' );
		} else {
			// One gated pass feeds the cover, the count AND the item list, so
			// all three agree. This ran three separate queries - two of them
			// raw SQL that skipped both the viewer gate and the
			// mvs_collection_media_ids filter - so a collection could report
			// more items than it would show, and draw its cover from media the
			// viewer cannot open.
			// ponytail: linear scan, one privacy check per row — but batch-prefetched
			// (FavoriteService::get_collection_media_ids() primes MediaRepository
			// before the can_view() loop, 2.6.0), so it is one query pair for the
			// whole collection, not one per row. Still an unbounded read at
			// $limit = 0; needs a real DB-level cap if manual collections ever run
			// past the tens of thousands.
			$manual_ids = $this->manual_visible_ids( $post->ID );
			$cover_ids  = array_slice( $manual_ids, 0, 5 );
			$total      = count( $manual_ids );
		}

		$data = array(
			'id'          => $post->ID,
			'title'       => \WPMediaVerse\Social\FavoriteService::favorites_owner( $post->ID ) ? __( 'Saved', 'wpmediaverse' ) : $post->post_title,
			'description' => $post->post_content,
			'author'      => (int) $post->post_author,
			'date'        => $post->post_date_gmt,
			'type'        => $collection_type,
			// Favorites opens its manage view (search, sort, remove) on the web.
			'link'        => \WPMediaVerse\Social\FavoriteService::favorites_owner( $post->ID ) ? \WPMediaVerse\Core\DashboardSections::url( 'favorites' ) : get_permalink( $post->ID ),
			'cover_url'   => $this->cover_from_media_ids( $cover_ids ),
			'is_owner'    => $is_owner,
			'can_edit'    => $can_edit,
			'can_delete'   => \WPMediaVerse\Services\PrivacyService::may_remove_space( (int) $post->ID, $viewer ),
			'privacy'     => $this->collections->get_privacy( $post->ID ),
			'total'       => $total,
			'is_favorites' => (bool) \WPMediaVerse\Social\FavoriteService::favorites_owner( $post->ID ),
		);

		if ( 'smart' === $collection_type ) {
			$raw_rules     = $this->collections->get_rules( $post->ID );
			$data['rules'] = array_map( array( $this, 'enrich_rule' ), $raw_rules );
		}

		if ( $include_items ) {
			if ( 'smart' === $collection_type ) {
				$data['items'] = $smart_items;
			} else {
				// Paginated by the same $per_page/$page the caller already sent
				// (and the smart branch above already honours via resolve()) —
				// ignoring them would make a manual collection's detail
				// response return EVERY favourite row regardless of
				// per_page, unbounded at any collection size.
				global $wpdb;
				$mvs_page_ids = array_slice( $manual_ids, ( $page - 1 ) * $per_page, $per_page );

				$data['favorites'] = array();
				if ( ! empty( $mvs_page_ids ) ) {
					$mvs_placeholders   = implode( ',', array_fill( 0, count( $mvs_page_ids ), '%d' ) );
					// A member's Favorites collection is their favorites rows.
					$mvs_owner          = \WPMediaVerse\Social\FavoriteService::favorites_owner( $post->ID );
					$mvs_col            = $mvs_owner ? 'user_id' : 'collection_id';
					$data['favorites']  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
						$wpdb->prepare(
							"SELECT media_id, created_at FROM {$wpdb->prefix}mvs_favorites WHERE {$mvs_col} = %d AND media_id IN ({$mvs_placeholders}) ORDER BY created_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $mvs_col is one of two literals.
							array_merge( array( $mvs_owner ? $mvs_owner : $post->ID ), $mvs_page_ids )
						),
						ARRAY_A
					);
				}
			}
		}

		/**
		 * Filters the collection REST response data.
		 *
		 * @since 1.0.0
		 *
		 * @param array $data          Collection response data.
		 * @param int   $collection_id Collection post ID.
		 */
		return apply_filters( 'mvs_collection_response', $data, $post->ID );
	}

	/**
	 * The readable name of a smart-collection rule field, matching the edit modal.
	 *
	 * @param string $key Rule key.
	 * @return string Readable name; the key itself for an unknown one.
	 */
	private static function rule_key_label( string $key ): string {
		return array(
			'media_type'  => __( 'Media Type', 'wpmediaverse' ),
			'tag'         => __( 'Tag', 'wpmediaverse' ),
			'category'    => __( 'Category', 'wpmediaverse' ),
			'author'      => __( 'Author', 'wpmediaverse' ),
			'privacy'     => __( 'Privacy', 'wpmediaverse' ),
			'date_after'  => __( 'After', 'wpmediaverse' ),
			'date_before' => __( 'Before', 'wpmediaverse' ),
		)[ $key ] ?? $key;
	}

	/**
	 * Enrich a rule with a human-readable label.
	 *
	 * The stored 'value' (term/user ID) is preserved so clients can round-trip
	 * rules through the edit modal without corrupting them; the readable name
	 * is exposed separately as 'label'. Overwriting
	 * 'value' with the name would have the dashboard edit modal save it back —
	 * permanently breaking the collection's rules.
	 *
	 * @param array $rule Rule array with 'key' and 'value'.
	 * @return array Rule with original 'value' plus readable 'label'.
	 */
	private function enrich_rule( array $rule ): array {
		$key               = $rule['key'] ?? '';
		$value             = $rule['value'] ?? '';
		$rule['label']     = (string) $value;
		$rule['key_label'] = self::rule_key_label( (string) $key );

		switch ( $key ) {
			case 'media_type':
				$rule['label'] = array(
					'image'    => __( 'Image', 'wpmediaverse' ),
					'video'    => __( 'Video', 'wpmediaverse' ),
					'audio'    => __( 'Audio', 'wpmediaverse' ),
					'document' => __( 'Document', 'wpmediaverse' ),
				)[ $value ] ?? (string) $value;
				break;
			case 'privacy':
				$rule['label'] = array(
					'public'  => __( 'Public', 'wpmediaverse' ),
					'members' => __( 'Members', 'wpmediaverse' ),
					'private' => __( 'Private', 'wpmediaverse' ),
				)[ $value ] ?? (string) $value;
				break;
			case 'date_after':
			case 'date_before':
				// A calendar date the owner typed, not a stored instant: format it as that date in any timezone.
				$when = strtotime( $value . ' 12:00:00 UTC' );
				if ( $when ) {
					$rule['label'] = wp_date( (string) get_option( 'date_format' ), $when, new \DateTimeZone( 'UTC' ) ); // time-ok: a calendar date typed by the owner, formatted in UTC so it never shifts.
				}
				break;
			case 'tag':
				$term = get_term( (int) $value, 'mvs_tag' );
				if ( $term && ! is_wp_error( $term ) ) {
					$rule['label'] = $term->name;
				}
				break;
			case 'category':
				$term = get_term( (int) $value, 'mvs_category' );
				if ( $term && ! is_wp_error( $term ) ) {
					$rule['label'] = $term->name;
				}
				break;
			case 'author':
				$user = get_userdata( (int) $value );
				if ( $user ) {
					$rule['label'] = $user->display_name;
				}
				break;
		}

		return $rule;
	}

	/**
	 * Manual-collection member media IDs this viewer may see, newest first.
	 *
	 * @param int $collection_id Collection post ID.
	 * @return int[] Visible media IDs, most recent first.
	 */
	private function manual_visible_ids( int $collection_id ): array {
		// has() before get(): the container throws on an unregistered key and
		// never returns null, so a null check here would be dead code.
		$mvs_container = \WPMediaVerse\Core\Plugin::container();

		if ( ! $mvs_container->has( 'favorites' ) ) {
			return array();
		}

		return $mvs_container->get( 'favorites' )->get_collection_media_ids( $collection_id, 0 );
	}

	/**
	 * First renderable thumbnail across a list of media IDs.
	 *
	 * An item can legitimately lack a thumb (audio without cover art
	 * mid-processing, import shells), so picking item #1 blindly produced empty
	 * covers when the newest item had no file.
	 *
	 * @param int[] $media_ids Candidate media IDs, most relevant first.
	 * @return string|null Thumbnail URL, or null when none is renderable.
	 */
	private function cover_from_media_ids( array $media_ids ): ?string {
		foreach ( $media_ids as $media_id ) {
			$thumb = \WPMediaVerse\Core\MediaUrl::thumb( (int) $media_id );
			if ( '' !== $thumb ) {
				return $thumb;
			}
		}

		return null;
	}

	/**
	 * Get collection parameters.
	 *
	 * @return array
	 */
	public function get_collection_params() {
		return array(
			'per_page' => array(
				'type'              => 'integer',
				'default'           => 20,
				'minimum'           => 1,
				'maximum'           => 100,
			),
			'page'     => array(
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
			),
			// Same toolbar vocabulary as media, albums and favourites.
			's'        => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'orderby'  => array(
				'type'    => 'string',
				'default' => 'date',
				'enum'    => array( 'date', 'title' ),
			),
			'order'    => array(
				'type'    => 'string',
				'default' => 'desc',
				'enum'    => array( 'asc', 'desc' ),
			),
		);
	}
}
