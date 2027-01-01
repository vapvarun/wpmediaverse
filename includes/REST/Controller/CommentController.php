<?php
/**
 * Comment REST controller.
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
use WPMediaVerse\REST\Idempotency;
use WPMediaVerse\REST\RateLimiter;
use WPMediaVerse\Social\CommentService;

/**
 * REST controller for media comments.
 */
class CommentController extends WP_REST_Controller {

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
	protected $rest_base = 'media/(?P<media_id>[\d]+)/comments';

	/**
	 * Comment service instance.
	 *
	 * @var CommentService
	 */
	private $comments;

	/**
	 * Constructor.
	 *
	 * @param CommentService $comments Comment service instance.
	 */
	public function __construct( CommentService $comments ) {
		$this->comments = $comments;
	}

	/**
	 * Register routes.
	 */
	public function register_routes(): void {
		// PUBLIC_OK on the GET /comments __return_true below: comments inherit
		// the parent media's visibility. If the media is private the comments
		// query returns empty (the underlying repo joins on
		// mvs_media_index.privacy). Same model as WP core comments REST.
		// POST /comments + edit/delete below carry proper permission_callbacks.
		// Triaged 2026-05-01 (Item 5).
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => '__return_true',
					'args'                => array(
						'media_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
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
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'media_id'      => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'content'       => array(
							'type'     => 'string',
							'required' => true,
						),
						'parent'        => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
						'from_activity' => array(
							'type'              => 'integer',
							'default'           => 0,
							'sanitize_callback' => 'absint',
						),
					) + Idempotency::args(),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<comment_id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'own_item_permissions_check' ),
					'args'                => array(
						'media_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'comment_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'content'    => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'own_item_permissions_check' ),
					'args'                => array(
						'media_id'   => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'comment_id' => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
					),
				),
			)
		);
	}

	/**
	 * Get comments for a media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$media_id = $request->get_param( 'media_id' );

		if ( ! $this->media_exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Privacy gate. The route is public (comments inherit the media's
		// visibility), but get_for_media() is a plain get_comments() with NO
		// privacy join — so without this an anonymous caller could read every
		// comment on a members-only/private item (audit 2026-06-04). Mirror the
		// single-media page: a viewer who can't see the media gets a 404.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $media_id, get_current_user_id() ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		$per_page = \WPMediaVerse\REST\Pagination::resolve_per_page( $request );
		$page     = (int) $request->get_param( 'page' );

		$result = $this->comments->get_for_media( $media_id, $per_page, $page, get_current_user_id() );

		$response = rest_ensure_response( $result['comments'] );
		$response->header( 'X-WP-Total', $result['total'] );
		$response->header( 'X-WP-TotalPages', (int) ceil( $result['total'] / $per_page ) );

		return $response;
	}

	/**
	 * Create a comment on a media item.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$media_id = (int) $request->get_param( 'media_id' );
		return Idempotency::run(
			'comment:' . $media_id,
			$request,
			fn() => $this->create_item_once( $request ),
			function ( int $comment_id ) use ( $media_id ) {
				$comment = get_comment( $comment_id );
				return $comment && get_current_user_id() === (int) $comment->user_id && CommentService::comment_media_id( (int) $comment->comment_ID ) === $media_id
					? $this->created_comment_data( $comment )
					: null;
			}
		);
	}

	/**
	 * The comment as the create route returns it.
	 *
	 * @since 2.8.2 Split out of create_item() for the idempotent replay.
	 *
	 * @param \WP_Comment $comment Comment.
	 * @return array<string, mixed>
	 */
	private function created_comment_data( \WP_Comment $comment ): array {
		$cmt_author_id = (int) $comment->user_id;
		$comment_ts    = strtotime( $comment->comment_date_gmt );
		return CommentService::filter_response(
			array(
				'id'            => (int) $comment->comment_ID,
				'author'        => $cmt_author_id,
				'author_name'   => $comment->comment_author,
				'author_avatar' => $cmt_author_id ? (string) get_avatar_url( $cmt_author_id, array( 'size' => 96 ) ) : '',
				'author_url'    => $cmt_author_id ? \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( $cmt_author_id ) : '',
				'content'       => $comment->comment_content,
				'parent'        => (int) $comment->comment_parent,
				'date'          => $comment->comment_date_gmt,
				/* translators: %s: human-readable time difference, e.g. "2 days" */
				'date_human'    => $comment_ts ? sprintf( __( '%s ago', 'wpmediaverse' ), human_time_diff( $comment_ts, time() ) ) : '',
			),
			(int) $comment->comment_ID
		);
	}

	/**
	 * Create one comment (create_item() runs it once per idempotency key).
	 *
	 * @since 2.8.2 Split out of create_item().
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function create_item_once( $request ) {
		$rate_check = RateLimiter::check( 'comment_create', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$media_id = $request->get_param( 'media_id' );

		if ( ! $this->media_exists( $media_id ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// You can only comment on media you can view — the permission check is
		// login-only, so without this a logged-in user could comment on a
		// private/members item they can't see (audit 2026-06-04).
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $media_id, get_current_user_id() ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Media item not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// The comment-permission gate now lives in CommentService::add() (the
		// single write path) so every client is covered, not just this route.

		$content = \WPMediaVerse\Core\TemplateHelpers::plain_text_to_save( (string) $request->get_param( 'content' ) );
		if ( empty( $content ) ) {
			return new WP_Error( 'mvs_empty_comment', __( 'Comment content is required.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$parent        = (int) $request->get_param( 'parent' );
		$from_activity = (int) $request->get_param( 'from_activity' );

		// When comment originates from a BP activity lightbox, the JS already
		// posts a BP activity reply. Set a flag so ActivitySyncIntegration skips
		// creating a duplicate standalone activity.
		if ( $from_activity > 0 ) {
			if ( ! defined( 'MVS_COMMENT_FROM_ACTIVITY' ) ) {
				define( 'MVS_COMMENT_FROM_ACTIVITY', $from_activity );
			}
		}

		$comment_id = $this->comments->add( $media_id, get_current_user_id(), $content, $parent );

		if ( is_wp_error( $comment_id ) ) {
			return $comment_id;
		}

		$response = rest_ensure_response( $this->created_comment_data( get_comment( $comment_id ) ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Edit a comment (own comments only, within 15-minute window).
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$rate_check = RateLimiter::check( 'comment_write', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$comment_id = $request->get_param( 'comment_id' );
		$media_id   = $request->get_param( 'media_id' );
		$user_id    = get_current_user_id();

		// Editing publishes new words onto the other member's item, so a block
		// refuses it, and says so (owner decision).
		// Asked only for the caller's own comment on this item, so it cannot be
		// used to probe other items.
		$own = $this->visible_comment( (int) $comment_id, (int) $media_id, true );
		if ( ! is_wp_error( $own ) && (int) $own->user_id === $user_id ) {
			$blocked = \WPMediaVerse\REST\RestGuards::deny_if_blocked(
				$user_id,
				(int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( (int) $media_id )
			);
			if ( $blocked instanceof WP_Error ) {
				return $blocked;
			}
		}

		$comment = $this->visible_comment( (int) $comment_id, (int) $media_id );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}

		// Verify ownership.
		if ( (int) $comment->user_id !== $user_id ) {
			return new WP_Error( 'mvs_forbidden', __( 'You can only edit your own comments.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}

		/**
		 * Filters how long, in seconds, a member can still edit a comment.
		 *
		 * Wins over the comment edit window setting.
		 *
		 * @since 1.0.0
		 *
		 * @param int $seconds Default: the setting, 15 minutes.
		 */
		$edit_window = (int) apply_filters(
			'mvs_comment_edit_window',
			(int) get_option( 'mvs_comment_edit_window', 15 * MINUTE_IN_SECONDS )
		);
		$comment_age = time() - strtotime( $comment->comment_date_gmt );
		if ( $comment_age > $edit_window ) {
			$window_minutes = max( 1, (int) round( $edit_window / MINUTE_IN_SECONDS ) );
			return new WP_Error(
				'mvs_edit_expired',
				sprintf(
					/* translators: %d: number of minutes in the edit window. */
					_n(
						'Comments can only be edited within %d minute of posting.',
						'Comments can only be edited within %d minutes of posting.',
						$window_minutes,
						'wpmediaverse'
					),
					$window_minutes
				),
				array( 'status' => 403 )
			);
		}

		$content = \WPMediaVerse\Core\TemplateHelpers::plain_text_to_save( (string) $request->get_param( 'content' ) );
		if ( empty( $content ) ) {
			return new WP_Error( 'mvs_empty_comment', __( 'Comment content is required.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		$text_refusal = \WPMediaVerse\Services\MemberText::refusal( 'comment', (int) $comment_id, get_current_user_id(), array( 'content' => $content ), array( 'media_id' => CommentService::comment_media_id( (int) $comment_id ) ), array( 'content' => $comment->comment_content ) );
		if ( $text_refusal ) {
			return $text_refusal;
		}

		$result = wp_update_comment(
			array(
				'comment_ID'      => $comment_id,
				'comment_content' => wp_slash( wp_kses_post( $content ) ), // Unslashed when saved: a typed backslash stays.
			)
		);

		// 0 means nothing changed (Save with the same text); only false is a failure.
		if ( false === $result ) {
			return new WP_Error( 'mvs_update_failed', __( 'Failed to update comment.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}

		if ( $result > 0 ) {
			update_comment_meta( $comment_id, CommentService::EDITED_META, gmdate( 'Y-m-d H:i:s' ) );
			\WPMediaVerse\Services\MemberText::saved( 'comment', (int) $comment_id, get_current_user_id() );
		}

		$updated = get_comment( $comment_id );

		return rest_ensure_response(
			CommentService::filter_response(
				array(
					'id'          => (int) $updated->comment_ID,
					'author'      => (int) $updated->user_id,
					'author_name' => $updated->comment_author,
					'content'     => $updated->comment_content,
					'parent'      => (int) $updated->comment_parent,
					'date'        => $updated->comment_date_gmt,
				),
				(int) $updated->comment_ID
			)
		);
	}

	/**
	 * Delete a comment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$rate_check = RateLimiter::check( 'comment_write', 30, 60 );
		if ( is_wp_error( $rate_check ) ) {
			return $rate_check;
		}

		$comment_id = $request->get_param( 'comment_id' );
		$media_id   = $request->get_param( 'media_id' );

		$comment = $this->visible_comment( (int) $comment_id, (int) $media_id, true );
		if ( is_wp_error( $comment ) ) {
			return $comment;
		}

		$result = $this->comments->delete( $comment_id, get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( null, 204 );
	}

	/**
	 * A MediaVerse comment on this media item that the caller can see.
	 *
	 * Missing, on another media item, or on media the caller cannot view all
	 * answer the same 404, so the route cannot confirm a hidden comment exists
	 * (same shape as ReportController::report_comment). Media comments are
	 * detached from the post-ID space; the owning media id is in comment meta.
	 *
	 * @since 2.6.0
	 *
	 * @param int $comment_id Comment id.
	 * @param int $media_id   Media id from the route.
	 * @return \WP_Comment|WP_Error
	 */
	private function visible_comment( int $comment_id, int $media_id, bool $own_ok = false ) {
		$comment = get_comment( $comment_id );

		// Deleting your OWN comment needs no view access:
		// a blocked member can retract what they wrote.
		$own = $own_ok && $comment && (int) $comment->user_id === get_current_user_id();

		if ( ! $comment || \WPMediaVerse\Social\CommentService::COMMENT_TYPE !== $comment->comment_type
			|| \WPMediaVerse\Social\CommentService::comment_media_id( $comment_id ) !== $media_id
			|| ( ! $own && ! \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $media_id, get_current_user_id() ) ) ) {
			return new WP_Error( 'mvs_not_found', __( 'Comment not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		return $comment;
	}

	/**
	 * Permissions: authenticated users can comment.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'mvs_unauthorized', __( 'You must be logged in to comment.', 'wpmediaverse' ), array( 'status' => 401 ) );
		}

		// Block gate — App Passwords bypass login, so enforce here, not only at
		// the data layer. A blocked relationship cannot comment on the other's media.
		$author  = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( (int) $request->get_param( 'media_id' ) );
		$blocked = \WPMediaVerse\REST\RestGuards::deny_if_blocked( get_current_user_id(), $author );
		if ( $blocked instanceof WP_Error ) {
			return $blocked;
		}

		return true;
	}

	/**
	 * Permission check for editing or deleting your OWN existing comment.
	 *
	 * Deliberately NOT `create_item_permissions_check()` — the same "gate pointed the wrong way" class that
	 * `RestGate` already declares exempt for this route: PUT/PATCH/DELETE on
	 * `/media/\d+/comments/\d+` (`RestGate.php` line ~158), because sharing
	 * the create callback meant a blocked member could never edit or retract
	 * their own earlier comment. Login is still required; ownership is
	 * enforced separately in `update_item()`/`delete_item()`, so skipping the
	 * block gate here cannot let a blocked member touch someone else's
	 * comment — only their own.
	 *
	 * @since 2.6.0
	 *
	 * @return bool|WP_Error
	 */
	public function own_item_permissions_check() {
		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'mvs_unauthorized', __( 'You must be logged in to comment.', 'wpmediaverse' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Check if a media item exists.
	 *
	 * @param int $media_id Media post ID.
	 * @return bool
	 */
	private function media_exists( int $media_id ): bool {
		return \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id );
	}
}
