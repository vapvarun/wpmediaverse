<?php
/**
 * Comment service.
 *
 * Handles threaded comments with @mention support.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Social;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Handles threaded comments on media items using WordPress comments.
 */
class CommentService {

	/**
	 * Custom comment type for media comments.
	 *
	 * @var string
	 */
	const COMMENT_TYPE = 'mvs_comment';

	/**
	 * Comment-meta key that records which media item a comment belongs to.
	 *
	 * Media comments are stored with `comment_post_ID = 0` (they are NOT tied to
	 * a WordPress post) and the real media id lives here instead. Storing the
	 * media id in `comment_post_ID` — as earlier versions did — collided with the
	 * shared wp_posts auto-increment space, so a media comment surfaced on the
	 * post/page that happened to share that id and inflated its comment count.
	 *
	 * @var string
	 */
	const MEDIA_META_KEY = 'mvs_media_id';

	/**
	 * Keep media comments (`mvs_comment`) out of every comment query that is not
	 * explicitly scoped to them — theme comment loops, feeds, wp-admin, the core
	 * `/wp/v2/comments` REST route, comment-count recalcs. Belt-and-suspenders
	 * alongside the `comment_post_ID = 0` storage: even a stray legacy row can
	 * never leak into a real post's thread. Registered once from Plugin::init().
	 *
	 * MVS's own reads always pass `type => mvs_comment`, so they are left intact.
	 *
	 * @return void
	 */
	public static function register_query_guard(): void {
		add_action( 'pre_get_comments', array( __CLASS__, 'exclude_media_comments_from_foreign_queries' ) );
		add_action( 'delete_comment', array( __CLASS__, 'delete_replies_with_comment' ), 10, 2 );
		// Keep the card's comment count right however a comment leaves or returns:
		// wp-admin, moderation, trash, spam, GDPR erase, user deletion.
		add_action( 'transition_comment_status', array( __CLASS__, 'resync_on_status_change' ), 10, 3 );
		add_action( 'delete_comment', array( __CLASS__, 'remember_media_before_delete' ), 5, 2 );
		add_action( 'deleted_comment', array( __CLASS__, 'resync_after_delete' ), 10, 1 );
	}

	/**
	 * Media of comments being deleted, read while their meta still exists.
	 *
	 * @var array<int, int>
	 */
	private static $deleting = array();

	/**
	 * Recount a media item's comments when one of them changes status.
	 *
	 * @since 2.8.1
	 *
	 * @param string      $new_status New status.
	 * @param string      $old_status Old status.
	 * @param \WP_Comment $comment    The comment.
	 * @return void
	 */
	public static function resync_on_status_change( $new_status, $old_status, $comment ): void {
		if ( $comment instanceof \WP_Comment && self::COMMENT_TYPE === $comment->comment_type ) {
			$media_id = self::comment_media_id( (int) $comment->comment_ID );
			if ( $media_id ) {
				self::sync_stats( $media_id );
			}
		}
	}

	/**
	 * Note which media a comment belongs to before WordPress deletes its meta.
	 *
	 * @since 2.8.1
	 *
	 * @param int         $comment_id Comment being deleted.
	 * @param \WP_Comment $comment    The comment.
	 * @return void
	 */
	public static function remember_media_before_delete( $comment_id, $comment ): void {
		if ( $comment instanceof \WP_Comment && self::COMMENT_TYPE === $comment->comment_type ) {
			self::$deleting[ (int) $comment_id ] = self::comment_media_id( (int) $comment_id );
		}
	}

	/**
	 * Recount a media item's comments once one of them is gone.
	 *
	 * @since 2.8.1
	 *
	 * @param int $comment_id Deleted comment.
	 * @return void
	 */
	public static function resync_after_delete( $comment_id ): void {
		$media_id = self::$deleting[ (int) $comment_id ] ?? 0;
		unset( self::$deleting[ (int) $comment_id ] );
		if ( $media_id && $media_id !== self::$media_being_deleted ) {
			self::sync_stats( $media_id );
		}
	}

	/**
	 * The media item being deleted, whose comments need no recount.
	 *
	 * @var int
	 */
	private static $media_being_deleted = 0;

	/**
	 * Delete every comment of a media item that is itself being deleted, trashed and spam ones included.
	 *
	 * Media comments are detached from the post-ID space (comment_post_ID = 0) and linked to the media by comment meta.
	 *
	 * @since 2.8.2
	 *
	 * @param int $media_id Media ID.
	 */
	public static function delete_all_of_media( int $media_id ): void {
		$previous                  = self::$media_being_deleted;
		self::$media_being_deleted = $media_id;
		try {
			$comment_ids = get_comments(
				array_merge(
					self::media_scope_args( $media_id ),
					array(
						'status' => 'any',
						'fields' => 'ids',
						'number' => 0,
					)
				)
			);
			foreach ( $comment_ids as $comment_id ) {
				wp_delete_comment( (int) $comment_id, true );
			}
		} finally {
			self::$media_being_deleted = $previous;
		}
	}

	/**
	 * A deleted media comment takes its replies with it, as on social networks.
	 *
	 * Hooked on core's delete_comment, which fires before WordPress moves the
	 * replies up a level, so the rule holds however the comment is deleted (the
	 * REST route, moderation, the wp-admin comments screen). Each reply's own
	 * delete runs this again, so a whole thread goes. Reply authors are not told.
	 *
	 * @since 2.6.2
	 *
	 * @param int         $comment_id Comment being deleted.
	 * @param \WP_Comment $comment    The comment.
	 * @return void
	 */
	public static function delete_replies_with_comment( $comment_id, $comment ): void {
		if ( ! $comment instanceof \WP_Comment || self::COMMENT_TYPE !== $comment->comment_type ) {
			return;
		}

		/**
		 * Filters whether deleting a media comment also deletes its replies.
		 *
		 * Return false to keep replies, moved up a level (the behaviour before 2.6.2).
		 *
		 * @since 2.6.2
		 *
		 * @param bool        $delete  Default true.
		 * @param \WP_Comment $comment The comment being deleted.
		 */
		if ( ! apply_filters( 'mvs_comment_delete_replies', true, $comment ) ) {
			return;
		}

		$replies = get_comments(
			array(
				'parent'  => (int) $comment_id,
				'type'    => self::COMMENT_TYPE,
				'status'  => 'all',
				'fields'  => 'ids',
				'number'  => 0,
				'orderby' => 'comment_ID',
			)
		);
		foreach ( (array) $replies as $reply_id ) {
			wp_delete_comment( (int) $reply_id, true );
		}
	}

	/**
	 * pre_get_comments handler — exclude `mvs_comment` unless the query asked for it.
	 *
	 * @param \WP_Comment_Query $query The comment query, mutated in place.
	 * @return void
	 */
	public static function exclude_media_comments_from_foreign_queries( $query ): void {
		$vars    = $query->query_vars;
		$type    = isset( $vars['type'] ) ? $vars['type'] : '';
		$type_in = isset( $vars['type__in'] ) ? (array) $vars['type__in'] : array();

		// Our own reads scope to mvs_comment explicitly — leave them alone.
		if ( self::COMMENT_TYPE === $type || in_array( self::COMMENT_TYPE, $type_in, true ) ) {
			return;
		}

		$not_in   = isset( $vars['type__not_in'] ) ? (array) $vars['type__not_in'] : array();
		$not_in[] = self::COMMENT_TYPE;

		$query->query_vars['type__not_in'] = array_values( array_unique( $not_in ) );
	}

	/**
	 * Resolve the media id a comment belongs to from its meta.
	 *
	 * @param int $comment_id Comment id.
	 * @return int Media id, or 0 when not an MVS media comment.
	 */
	public static function comment_media_id( int $comment_id ): int {
		return (int) get_comment_meta( $comment_id, self::MEDIA_META_KEY, true );
	}

	/**
	 * Shared query args scoping a comment query to one media item's comments.
	 *
	 * @param int $media_id Media id.
	 * @return array<string,mixed>
	 */
	private static function media_scope_args( int $media_id ): array {
		return array(
			'type'       => self::COMMENT_TYPE,
			'status'     => 'approve',
			'meta_key'   => self::MEDIA_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value' => (string) $media_id,   // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);
	}

	/**
	 * Find an identical comment by the same author on the same media, posted
	 * within the dedupe window.
	 *
	 * Matches on (media, author, parent, exact content) rather than content
	 * alone: replying "thanks" to two different people, or on two different
	 * media items, is legitimate and must still work.
	 *
	 * @since 2.3.0
	 *
	 * @param int    $media_id  Media ID.
	 * @param int    $user_id   Author.
	 * @param string $content   Raw comment content.
	 * @param int    $parent_id Parent comment, 0 for a top-level comment.
	 * @return int Comment ID of the duplicate, or 0 if there is none.
	 */
	private function find_recent_duplicate( int $media_id, int $user_id, string $content, int $parent_id ): int {
		/**
		 * Filters the duplicate-comment window, in seconds.
		 *
		 * Wide enough to absorb a double-click or a retry on a slow connection,
		 * short enough that deliberately repeating yourself later still works.
		 * Return 0 to disable the server-side guard entirely.
		 *
		 * @since 2.3.0
		 *
		 * @param int $seconds  Window length. Default 60.
		 * @param int $media_id Media ID.
		 * @param int $user_id  Author.
		 */
		$window = (int) apply_filters( 'mvs_comment_duplicate_window', 60, $media_id, $user_id );
		if ( $window <= 0 ) {
			return 0;
		}

		$normalised = trim( wp_kses_post( $content ) ); // As add() stores it.
		if ( '' === $normalised ) {
			return 0;
		}

		$recent = get_comments(
			array(
				'type'       => self::COMMENT_TYPE,
				'user_id'    => $user_id,
				'parent'     => $parent_id,
				'number'     => 5,
				'orderby'    => 'comment_date_gmt',
				'order'      => 'DESC',
				'status'     => 'all',
				'date_query' => array(
					array(
						'after'     => gmdate( 'Y-m-d H:i:s', time() - $window ),
						'column'    => 'comment_date_gmt',
						'inclusive' => true,
					),
				),
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded to 5 rows in a 60s window, on the write path only.
					array(
						'key'   => self::MEDIA_META_KEY,
						'value' => (string) $media_id,
					),
				),
			)
		);

		foreach ( (array) $recent as $comment ) {
			if ( trim( (string) $comment->comment_content ) === $normalised ) {
				return (int) $comment->comment_ID;
			}
		}

		return 0;
	}

	/**
	 * May this member comment on this item? The one answer the write path and
	 * every comment form ask, so a form is never offered for a refused write.
	 *
	 * @since 2.8.1
	 *
	 * @param int $media_id Media ID.
	 * @param int $user_id  Commenter.
	 * @return bool
	 */
	public static function can_comment( int $media_id, int $user_id ): bool {
		/**
		 * Whether a member may comment on a media item.
		 *
		 * Checked at the single write, so every client is covered, and by the comment
		 * forms. The default is false when the owner turned comments off for the item.
		 * Pro narrows it for documents reached through a view-only share.
		 *
		 * @since 2.4.0
		 * @since 2.8.1 The default follows the item's allow_comments switch.
		 *
		 * @param bool $can      Default: the item's comments switch, and whether the member may take part at all.
		 * @param int  $media_id Media ID.
		 * @param int  $user_id  Commenter.
		 */
		return (bool) apply_filters(
			'mvs_can_comment',
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->comments_allowed( $media_id )
				&& \WPMediaVerse\Services\PrivacyService::can_take_part( $media_id, $user_id ),
			$media_id,
			$user_id
		);
	}

	/**
	 * Add a comment to a media item.
	 *
	 * @param int    $media_id  Media post ID.
	 * @param int    $user_id   Commenter user ID.
	 * @param string $content   Comment content.
	 * @param int    $parent_id Parent comment ID for threading (0 for top-level).
	 * @param string $source    Optional source identifier (e.g. 'bp_activity') to prevent sync loops.
	 * @return int|WP_Error Comment ID on success.
	 */
	public function add( int $media_id, int $user_id, string $content, int $parent_id = 0, string $source = '' ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return new WP_Error( 'mvs_invalid_user', __( 'Invalid user.', 'wpmediaverse' ), array( 'status' => 400 ) );
		}

		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->comments_allowed( $media_id ) ) {
			return new WP_Error(
				'mvs_comments_off',
				__( 'Comments are turned off for this item.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		if ( ! self::can_comment( $media_id, $user_id ) ) {
			return new WP_Error(
				'mvs_comment_forbidden',
				__( 'You do not have permission to comment on this item.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		// Validate parent comment belongs to same media.
		if ( $parent_id ) {
			$parent = get_comment( $parent_id );
			if ( ! $parent || self::COMMENT_TYPE !== $parent->comment_type || self::comment_media_id( $parent_id ) !== $media_id ) {
				return new WP_Error( 'mvs_invalid_parent', __( 'Invalid parent comment.', 'wpmediaverse' ), array( 'status' => 400 ) );
			}

			// Threads show two levels (get_for_media()), so a reply to a reply
			// joins its thread's top comment instead of disappearing below it.
			for ( $hops = 0; (int) $parent->comment_parent > 0 && $hops < 50; $hops++ ) {
				$grandparent = get_comment( (int) $parent->comment_parent );
				if ( ! $grandparent ) {
					break;
				}
				$parent = $grandparent;
			}
			$parent_id = (int) $parent->comment_ID;
		}

		// Duplicate guard. wp_insert_comment() below is a raw DB insert that
		// bypasses wp_allow_comment(), so WordPress core's own
		// "Duplicate comment detected" check never runs for media comments. The
		// only other throttle is a 30-per-minute rate limit, which happily
		// allows 30 copies of the same comment.
		//
		// This is the ONLY layer that covers every client: the lightbox had no
		// in-flight guard at all, the BP activity composer disabled the input
		// but not the button, and the planned mobile app is a third client we
		// cannot guard from the browser.
		$duplicate = $this->find_recent_duplicate( $media_id, $user_id, $content, $parent_id );
		if ( $duplicate ) {
			return new WP_Error(
				'mvs_duplicate_comment',
				__( 'You have already posted that comment.', 'wpmediaverse' ),
				array(
					'status'     => 409,
					'comment_id' => $duplicate,
				)
			);
		}

		$text_refusal = \WPMediaVerse\Services\MemberText::refusal( 'comment', 0, $user_id, array( 'content' => $content ), array( 'media_id' => $media_id ) );
		if ( $text_refusal ) {
			return $text_refusal;
		}

		// comment_post_ID is deliberately 0: a media comment is NOT tied to a WP
		// post. The media id lives in the MEDIA_META_KEY meta. See the constant's
		// docblock for why storing it in comment_post_ID leaked onto real posts.
		$comment_id = wp_insert_comment(
			array(
				'comment_post_ID'  => 0,
				'user_id'          => $user_id,
				'comment_author'   => wp_slash( $user->display_name ), // Both are unslashed when saved.
				'comment_content'  => wp_slash( wp_kses_post( $content ) ),
				'comment_type'     => self::COMMENT_TYPE,
				'comment_parent'   => $parent_id,
				'comment_approved' => 1,
			)
		);

		if ( ! $comment_id ) {
			return new WP_Error( 'mvs_comment_failed', __( 'Failed to create comment.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}

		add_comment_meta( (int) $comment_id, self::MEDIA_META_KEY, $media_id );

		self::sync_stats( $media_id );

		/**
		 * Fires after a media comment is created.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $media_id   Media post ID.
		 * @param int    $user_id    Commenter user ID.
		 * @param int    $comment_id Comment ID.
		 * @param string $content    Comment content.
		 * @param string $source     Source of the comment (e.g. 'bp_activity').
		 */
		do_action( 'mvs_comment_created', $media_id, $user_id, $comment_id, $content, $source );
		\WPMediaVerse\Services\MemberText::saved( 'comment', (int) $comment_id, $user_id );

		// Parse @mentions in the comment so mentioned users get notified. The
		// whole mention pipeline (MentionService -> mvs_mentions_created ->
		// NotificationService) was wired but parse_and_store had no caller, so
		// @mentions never fired (audit 2026-06-04, #19). Skip BP-sourced
		// comments — BuddyPress runs its own @mention handling on the activity
		// comment, so parsing here too would double-notify.
		if ( 'bp_activity' !== $source ) {
			$mvs_container = \WPMediaVerse\Core\Plugin::container();
			if ( $mvs_container->has( 'mentions' ) ) {
				$mvs_container->get( 'mentions' )->parse_and_store( $content, $media_id, 'comment', (int) $comment_id );
			}
		}

		return $comment_id;
	}

	/**
	 * Get comments for a media item (threaded).
	 *
	 * @param int      $media_id  Media post ID.
	 * @param int      $per_page  Comments per page.
	 * @param int      $page      Page number.
	 * @param int|null $viewer_id Leave out members hidden from this viewer (since 2.8.3). Null for every comment.
	 * @return array{comments: array, total: int}
	 */
	public function get_for_media( int $media_id, int $per_page = 20, int $page = 1, ?int $viewer_id = null ): array {
		$scope = self::media_scope_args( $media_id );
		if ( null !== $viewer_id && ! \WPMediaVerse\Services\PrivacyService::staff_sees( $viewer_id, $media_id ) ) {
			$scope['author__not_in'] = \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer_id );
		}

		// Count total top-level comments.
		$total = (int) get_comments(
			array_merge(
				$scope,
				array(
					'parent' => 0,
					'count'  => true,
				)
			)
		);

		// Fetch top-level comments for the current page.
		$top_level = get_comments(
			array_merge(
				$scope,
				array(
					'parent'  => 0,
					'number'  => $per_page,
					'offset'  => ( $page - 1 ) * $per_page,
					'orderby' => 'comment_date_gmt',
					'order'   => 'DESC',
				)
			)
		);

		// Replies of THIS page's threads only (the one level the formatter shows).
		// Loading every reply on the item for every page would fetch thousands of
		// rows for a popular photo to show twenty threads.
		$all_replies = array();
		if ( $top_level ) {
			$replies_raw = get_comments(
				array_merge(
					$scope,
					array(
						'parent__in' => array_map( static fn( $c ) => (int) $c->comment_ID, $top_level ),
						'orderby'    => 'comment_date_gmt',
						'order'      => 'ASC',
						'number'     => 0, // All replies in these threads.
					)
				)
			);
			foreach ( $replies_raw as $reply ) {
				$all_replies[ (int) $reply->comment_parent ][] = $reply;
			}
		}

		$result = array();
		foreach ( $top_level as $comment ) {
			$result[] = $this->format_comment_with_replies( $comment, $all_replies );
		}

		return array(
			'comments' => $result,
			'total'    => $total,
		);
	}

	/**
	 * The newest top-level comments of many media, for card previews.
	 *
	 * What get_for_media( $id, $per_media, 1 )['comments'] returns for each
	 * media, without its replies, for a whole page of cards in a fixed handful
	 * of queries instead of two to four per card. Media with no comment are
	 * absent from the result.
	 *
	 * @since 2.7.1
	 *
	 * @since 2.8.3 Takes the viewer.
	 *
	 * @param int[]    $media_ids Media ids (a page of cards).
	 * @param int      $per_media Comments per media, newest first.
	 * @param int|null $viewer_id Viewer (0 for a visitor): leaves out members hidden from them, as get_for_media() does.
	 * @return array<int, array<int, array<string, mixed>>> media_id => formatted comments.
	 */
	public function get_previews_for_media( array $media_ids, int $per_media = 2, ?int $viewer_id = null ): array {
		$ids       = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) );
		$per_media = max( 1, $per_media );
		if ( ! $ids ) {
			return array();
		}

		$hidden = null === $viewer_id || \WPMediaVerse\Services\PrivacyService::staff_sees( $viewer_id )
			? array()
			: array_flip( \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer_id ) );
		// Two spare per media, so a preview survives the newest one or two being from someone hidden.
		$media_of = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->newest_comment_ids_per_media( $ids, $per_media + ( $hidden ? 2 : 0 ), self::MEDIA_META_KEY, self::COMMENT_TYPE );
		if ( ! $media_of ) {
			return array();
		}

		// Through WP_Comment_Query, so comment filters still apply; one batch for the objects.
		$comments = get_comments(
			array(
				'comment__in'               => array_keys( $media_of ),
				'type'                      => self::COMMENT_TYPE,
				'status'                    => 'approve',
				'orderby'                   => 'comment__in',
				'number'                    => 0,
				'update_comment_meta_cache' => true, // One batched query: filter_response() reads the edited mark.
			)
		);

		$authors = array_values( array_unique( array_filter( array_map( static fn( $c ) => (int) $c->user_id, $comments ) ) ) );
		if ( $authors ) {
			cache_users( $authors );
			/** This action is documented in includes/Messaging/MessagingService.php */
			do_action( 'mvs_users_primed', $authors ); // Same batch-priming action every listing fires.
		}

		$out = array();
		foreach ( $comments as $comment ) {
			$media_id = $media_of[ (int) $comment->comment_ID ];
			if ( ! isset( $hidden[ (int) $comment->user_id ] ) && count( $out[ $media_id ] ?? array() ) < $per_media ) {
				$out[ $media_id ][] = $this->format_comment_with_replies( $comment, array() );
			}
		}

		return $out;
	}

	/**
	 * Delete a comment.
	 *
	 * @param int $comment_id Comment ID.
	 * @param int $user_id    User requesting deletion.
	 * @return true|WP_Error
	 */
	public function delete( int $comment_id, int $user_id ) {
		$comment = get_comment( $comment_id );

		if ( ! $comment || self::COMMENT_TYPE !== $comment->comment_type ) {
			return new WP_Error( 'mvs_not_found', __( 'Comment not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}

		// Only the comment author or a moderator can delete.
		if ( (int) $comment->user_id !== $user_id && ! user_can( $user_id, 'moderate_mvs_media' ) ) {
			return new WP_Error( 'mvs_forbidden', __( 'You cannot delete this comment.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}

		wp_delete_comment( $comment_id, true ); // deleted_comment recounts the media.

		return true;
	}

	/**
	 * Viewer-relative permission flags for a comment.
	 *
	 * Mirrors the real enforcement so the REST contract does not lie (Rule 13):
	 * `can_edit` matches CommentController::update_item() — author-only, within
	 * the `mvs_comment_edit_window` (default 15 min); `can_delete` matches
	 * delete() — author OR a moderator. All false for anonymous viewers.
	 *
	 * @since 1.9.0
	 *
	 * @param int    $author_id        Comment author user ID.
	 * @param string $comment_date_gmt Comment GMT timestamp.
	 * @return array{is_author: bool, can_edit: bool, can_delete: bool}
	 */
	private function viewer_comment_flags( int $author_id, string $comment_date_gmt ): array {
		$viewer_id = get_current_user_id();
		$is_author = $viewer_id > 0 && $viewer_id === $author_id;

		/** This filter is documented in includes/REST/Controller/CommentController.php */
		$edit_window = (int) apply_filters(
			'mvs_comment_edit_window',
			(int) get_option( 'mvs_comment_edit_window', 15 * MINUTE_IN_SECONDS )
		);
		$ts          = strtotime( $comment_date_gmt );
		$within      = $ts && ( time() - $ts ) <= $edit_window;

		return array(
			'is_author'  => $is_author,
			'can_edit'   => $is_author && $within,
			'can_delete' => $is_author || ( $viewer_id > 0 && user_can( $viewer_id, 'moderate_mvs_media' ) ),
		);
	}

	/**
	 * Format a comment for API response.
	 *
	 * @param \WP_Comment $comment         Comment object.
	 * @param bool        $include_replies Whether to include replies.
	 * @return array
	 */
	private function format_comment( $comment, bool $include_replies = false ): array {
		$cmt_author_id = (int) $comment->user_id;
		$comment_ts    = strtotime( $comment->comment_date_gmt );
		$data          = array(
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
		);

		$data += $this->viewer_comment_flags( $cmt_author_id, (string) $comment->comment_date_gmt );
		$data  = self::filter_response( $data, (int) $comment->comment_ID );

		if ( $include_replies ) {
			$replies = get_comments(
				array(
					'parent'  => $comment->comment_ID,
					'type'    => self::COMMENT_TYPE,
					'status'  => 'approve',
					'orderby' => 'comment_date_gmt',
					'order'   => 'ASC',
				)
			);

			$data['replies'] = array();
			foreach ( $replies as $reply ) {
				$data['replies'][] = $this->format_comment( $reply, false );
			}
		}

		return $data;
	}

	/**
	 * Pass one comment's API shape through mvs_comment_response.
	 *
	 * Every comment the REST API answers with goes through here: lists, replies,
	 * a new comment and an edited one.
	 *
	 * @since 2.8.0
	 *
	 * @param array<string, mixed> $data       Comment data.
	 * @param int                  $comment_id Comment ID.
	 * @return array<string, mixed>
	 */
	public static function filter_response( array $data, int $comment_id ): array {
		// Every comment shape says whether its text was changed after posting, and when (UTC).
		$edited_gmt = (string) get_comment_meta( $comment_id, self::EDITED_META, true );
		$data      += array(
			'edited'     => '' !== $edited_gmt,
			'edited_gmt' => $edited_gmt,
		);

		/**
		 * Filter a comment's REST response data, such as to add an author badge.
		 *
		 * Replies are passed one by one, before they are nested under their parent.
		 *
		 * @since 2.8.0
		 *
		 * @param array $data       Response data.
		 * @param int   $comment_id Comment ID.
		 */
		return (array) apply_filters( 'mvs_comment_response', $data, $comment_id );
	}

	/**
	 * Format a comment with replies from pre-loaded reply map (no N+1).
	 *
	 * @param \WP_Comment $comment     Comment object.
	 * @param array       $replies_map Map of parent_id => WP_Comment[].
	 * @return array
	 */
	private function format_comment_with_replies( $comment, array $replies_map ): array {
		$comment_id = (int) $comment->comment_ID;
		$author_id  = (int) $comment->user_id;
		$comment_ts = strtotime( $comment->comment_date_gmt );
		$data       = array(
			'id'            => $comment_id,
			'author'        => $author_id,
			'author_name'   => $comment->comment_author,
			'author_avatar' => $author_id ? (string) get_avatar_url( $author_id, array( 'size' => 96 ) ) : '',
			'author_url'    => $author_id ? \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( $author_id ) : '',
			'content'       => $comment->comment_content,
			'parent'        => (int) $comment->comment_parent,
			'date'          => $comment->comment_date_gmt,
			/* translators: %s: human-readable time difference, e.g. "2 days" */
			'date_human'    => $comment_ts ? sprintf( __( '%s ago', 'wpmediaverse' ), human_time_diff( $comment_ts, time() ) ) : '',
			'replies'       => array(),
		);

		$data += $this->viewer_comment_flags( $author_id, (string) $comment->comment_date_gmt );
		$data  = self::filter_response( $data, $comment_id );

		if ( isset( $replies_map[ $comment_id ] ) ) {
			foreach ( $replies_map[ $comment_id ] as $reply ) {
				$data['replies'][] = $this->format_comment( $reply, false );
			}
		}

		return $data;
	}

	/**
	 * Comment meta holding the UTC time a member last changed a comment's text.
	 *
	 * @since 2.8.2
	 */
	public const EDITED_META = '_mvs_edited_gmt';

	/**
	 * Background job that repairs stored comment counts, one batch per run.
	 *
	 * @since 2.8.2
	 */
	public const RECOUNT_HOOK = 'mvs_recount_media_comments';

	/**
	 * Media rows checked per batch. One grouped count query per batch.
	 *
	 * @since 2.8.2
	 */
	public const RECOUNT_BATCH = 500;

	/**
	 * Start the comment-count repair: one queued job, or inline batches when no scheduler takes it.
	 *
	 * Before 2.8.2 only a REST delete recounted, so sites carry counts that a wp-admin delete, trash, spam or
	 * unapprove left behind (the app showed "1 comment" over an empty list). Migration v50 calls this once;
	 * `wp mvs recount-comments` runs the same batches by hand.
	 *
	 * @since 2.8.2
	 */
	public static function queue_recount(): void {
		if ( \WPMediaVerse\Core\Jobs::is_queued( self::RECOUNT_HOOK ) ) {
			return;
		}
		if ( ! \WPMediaVerse\Core\Jobs::async_once( self::RECOUNT_HOOK, array( 0 ) ) ) {
			self::recount_job( 0 );
		}
	}

	/**
	 * Job: repair one batch, then queue the next while batches come back full. Without a scheduler the rest runs
	 * inline, which is bounded: one count query and at most RECOUNT_BATCH updates per batch.
	 *
	 * @since 2.8.2
	 *
	 * @param int $after_media_id Media id to continue after.
	 */
	public static function recount_job( $after_media_id = 0 ): void {
		$batch = self::recount_batch( (int) $after_media_id );
		while ( self::RECOUNT_BATCH === $batch['scanned'] ) {
			if ( \WPMediaVerse\Core\Jobs::async( self::RECOUNT_HOOK, array( $batch['last_id'] ) ) ) {
				return;
			}
			$batch = self::recount_batch( $batch['last_id'] );
		}
	}

	/**
	 * Recount the stored comment count of the next batch of media, writing only counts that are wrong.
	 *
	 * Counts what the thread shows: approved media comments, replies included (the same scope as sync_stats()).
	 *
	 * @since 2.8.2
	 *
	 * @param int $after_media_id Media id to continue after.
	 * @param int $limit          Batch size.
	 * @return array{scanned:int, fixed:int, last_id:int, error?:string} `error` when a query failed; nothing was written.
	 */
	public static function recount_batch( int $after_media_id, int $limit = self::RECOUNT_BATCH ): array {
		$queries = new \WPMediaVerse\Repository\MediaIntegrityRepository();

		// Every media item, not only those with a stats row: a never-viewed item with comments has none.
		$rows    = $queries->stored_comment_counts( $after_media_id, $limit );
		$stopped = array(
			'scanned' => 0,
			'fixed'   => 0,
			'last_id' => $after_media_id,
		);
		if ( self::query_failed() ) {
			return self::recount_stopped( $stopped );
		}
		if ( ! $rows ) {
			return $stopped;
		}

		$ids    = array_map( static fn( $r ) => (int) $r->media_id, $rows );
		$actual = $queries->approved_comment_totals( $ids, self::MEDIA_META_KEY, self::COMMENT_TYPE );
		// A failed count is not "no comments": writing it would set the whole batch to 0.
		if ( self::query_failed() ) {
			return self::recount_stopped( $stopped );
		}

		$fixed = 0;
		foreach ( $rows as $row ) {
			$total = isset( $actual[ (string) $row->media_id ] ) ? (int) $actual[ (string) $row->media_id ]->total : 0;
			// A missing row reads as 0, so it needs writing only when the item has comments. Only wrong rows are
			// written; on a healthy site this loop writes nothing.
			if ( (int) $row->comments !== $total ) {
				self::store_count( (int) $row->media_id, $total );
				++$fixed;
			}
		}

		return array(
			'scanned' => count( $rows ),
			'fixed'   => $fixed,
			'last_id' => (int) end( $rows )->media_id,
		);
	}

	/**
	 * Whether the last database query failed. Read fresh each time: a failed count is not "no comments".
	 *
	 * @phpstan-impure
	 */
	private static function query_failed(): bool {
		global $wpdb;
		return '' !== (string) $wpdb->last_error;
	}

	/**
	 * Log that a database error ended the recount, so the owner can finish it by hand.
	 *
	 * @param array{scanned:int, fixed:int, last_id:int} $stopped The batch result.
	 * @return array{scanned:int, fixed:int, last_id:int, error:string}
	 */
	private static function recount_stopped( array $stopped ): array {
		global $wpdb;
		$stopped['error'] = (string) $wpdb->last_error;
		\WPMediaVerse\Services\LoggerService::error(
			'social',
			'Comment count repair stopped on a database error. Run "wp mvs recount-comments" to finish it.',
			array(
				'after_media_id' => $stopped['last_id'],
				'error'          => $stopped['error'],
			)
		);
		return $stopped;
	}

	/**
	 * Sync the comment count in the stats table.
	 *
	 * @param int $media_id Media post ID.
	 */
	private static function sync_stats( int $media_id ): void {
		// Before 2.8.2 a deleted item left its trashed comments behind: removing one must not bring its row back.
		if ( ! \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->exists( $media_id ) ) {
			return;
		}

		$total = (int) get_comments(
			array_merge(
				self::media_scope_args( $media_id ),
				array( 'count' => true )
			)
		);

		self::store_count( $media_id, $total );
	}

	/**
	 * Write a media item's comment count, creating its stats row when the item was never viewed, downloaded or
	 * shared (only those created one, so a never-viewed item with comments read 0).
	 *
	 * @since 2.8.2
	 *
	 * @param int $media_id Media id.
	 * @param int $total    Approved comment count.
	 */
	private static function store_count( int $media_id, int $total ): void {
		global $wpdb;
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}mvs_media_stats (media_id, comments, updated_at) VALUES (%d, %d, %s)
				ON DUPLICATE KEY UPDATE comments = VALUES(comments), updated_at = VALUES(updated_at)",
				$media_id,
				$total,
				current_time( 'mysql', true )
			)
		);
	}
}
