<?php
/**
 * Activity service.
 *
 * Native activity feed — works standalone, uses BuddyPress activity when available.
 *
 * @package    WPMediaVerse
 * @subpackage Social
 * @since      1.1.0
 */

namespace WPMediaVerse\Social;

defined( 'ABSPATH' ) || exit;


/**
 * Records and queries activity feed items.
 */
class ActivityService {

	/**
	 * Activity types.
	 *
	 * @var string[]
	 */
	const TYPES = array(
		'media_upload',
		'media_reaction',
		'media_comment',
		'user_follow',
	);

	/**
	 * Register hooks to auto-record activities.
	 *
	 * @since 1.1.0
	 */
	public function init(): void {
		add_action( 'mvs_media_uploaded', array( $this, 'on_upload' ), 10, 2 );
		add_action( 'mvs_reaction_added', array( $this, 'on_reaction' ), 10, 3 );
		add_action( 'mvs_comment_created', array( $this, 'on_comment' ), 10, 3 );
		add_action( 'mvs_user_followed', array( $this, 'on_follow' ), 10, 2 );
	}

	/**
	 * Record an activity.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $user_id  User who performed the action.
	 * @param string $type     Activity type.
	 * @param int    $media_id Related media ID (0 if none).
	 * @param int    $album_id Related album ID (0 if none).
	 * @param string $content  Optional text content.
	 * @param string $created_at Optional past UTC date; now when empty or in the future.
	 * @return int|false Activity ID or false.
	 */
	public function record( int $user_id, string $type, int $media_id = 0, int $album_id = 0, string $content = '', string $created_at = '' ) {
		/**
		 * Filters the activity types MediaVerse records.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $types Default ActivityService::TYPES.
		 */
		$allowed_types = apply_filters( 'mvs_activity_types', self::TYPES );
		if ( ! in_array( $type, $allowed_types, true ) ) {
			return false;
		}

		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_activity',
			array(
				'user_id'    => $user_id,
				'type'       => $type,
				'media_id'   => $media_id,
				'album_id'   => $album_id,
				'content'    => sanitize_text_field( $content ),
				'created_at' => \WPMediaVerse\Core\Dates::resolve_backdate( $created_at ) ?? current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s' )
		);

		return $wpdb->insert_id ? $wpdb->insert_id : false;
	}

	/**
	 * Get activity feed.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args {
	 *     Query arguments.
	 *     @type string $scope    'public' (all), 'following' (followed users), 'user' (single user).
	 *     @type string $type     Only this type (one of TYPES). Default: every type.
	 *     @type int    $user_id  For 'user' scope or 'following' scope base.
	 *     @type int    $per_page Results per page.
	 *     @type int    $page     Page number.
	 * }
	 * @return array { activities: array, total: int }
	 */
	public function get_feed( array $args = array() ): array {
		global $wpdb;

		$scope    = isset( $args['scope'] ) ? $args['scope'] : 'public';
		$user_id  = isset( $args['user_id'] ) ? (int) $args['user_id'] : 0;
		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 20;
		$page     = isset( $args['page'] ) ? (int) $args['page'] : 1;
		$offset   = ( $page - 1 ) * $per_page;

		$where  = '1=1';
		$params = array();

		if ( 'user' === $scope && $user_id ) {
			$where   .= ' AND a.user_id = %d';
			$params[] = $user_id;
		} elseif ( 'following' === $scope && $user_id ) {
			$follows = \WPMediaVerse\Core\Plugin::container()->get( 'follows' );
			$ids     = $follows->get_following_ids( $user_id );

			if ( empty( $ids ) ) {
				return array(
					'activities' => array(),
					'total'      => 0,
				);
			}

			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$where       .= " AND a.user_id IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$params       = array_merge( $params, $ids );
		}

		if ( ! empty( $args['type'] ) ) {
			$where   .= ' AND a.type = %s';
			$params[] = (string) $args['type'];
		}

		// Exclude blocked users if viewer is logged in.
		$viewer_id = get_current_user_id();
		$blocked   = array();
		if ( $viewer_id ) {
			$reports = \WPMediaVerse\Core\Plugin::container()->get( 'reports' );
			$blocked = $reports->get_blocked_either_way_ids( $viewer_id );
			if ( ! empty( $blocked ) ) {
				$block_placeholders = implode( ',', array_fill( 0, count( $blocked ), '%d' ) );
				$where             .= " AND a.user_id NOT IN ({$block_placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params             = array_merge( $params, $blocked );
			}
		}

		// `since` / `after` (2.8.2): newer items only, or the page after a cursor row.
		$after     = isset( $args['after'] ) ? (int) $args['after'] : 0;
		$cursor_at = '';
		if ( $after > 0 ) {
			$cursor = ( new \WPMediaVerse\Repository\ActivityRepository() )->cursor_row( $after );
			// Only a row this viewer may see lends its time; any other cursor falls back to id order, so it reveals nothing.
			$visible   = $cursor && ! in_array( (int) $cursor->user_id, array_map( 'intval', $blocked ), true )
				&& ( ! $cursor->media_id || \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( (int) $cursor->media_id, $viewer_id ) );
			$cursor_at = $visible ? (string) $cursor->created_at : '';
		}
		list( $delta_sql, $delta_params ) = \WPMediaVerse\REST\Delta::where( 'a.created_at', 'a.id', isset( $args['since'] ) ? (string) $args['since'] : '', $after, $cursor_at );
		foreach ( $delta_sql as $fragment ) {
			$where .= ' AND ' . $fragment;
		}
		$params = array_merge( $params, $delta_params );
		if ( $after > 0 ) {
			$offset = 0;
		}

		// Privacy gate: a media-referencing activity must not surface a private
		// or members-only item (title, thumbnail, permalink) to a viewer who
		// can't see that media (audit 2026-06-04). Non-media activities
		// (media_id = 0, e.g. follows) always pass. LEFT JOIN so a since-deleted
		// media's orphan activity is hidden rather than erroring.
		// Driving table is activity; the index is joined only for the privacy
		// gate below, whose clause this same repository already supplies.
		$index_table                                    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->index_table();
		list( $mvs_act_priv_sql, $mvs_act_priv_params ) = \WPMediaVerse\Core\Plugin::container()
			->get( 'media_repository' )->explore_privacy_clause( 'mi', $viewer_id, 'user' === $scope ? $user_id : 0 );
		$privacy_join                                   = " LEFT JOIN {$index_table} mi ON mi.media_id = a.media_id";
		$privacy_where                                  = " AND ( a.media_id = 0 OR a.media_id IS NULL OR {$mvs_act_priv_sql} )";

		// Same lifecycle rule as Explore: a trashed, scheduled, rejected or held
		// item is not listed, except a member's own pending upload to them
		// A deleted item (no index row) fails it too.
		$privacy_where      .= " AND ( a.media_id = 0 OR a.media_id IS NULL OR ( mi.status = 'publish' AND ( mi.moderation_status = 'approved' OR mi.post_author = %d ) ) )";
		$mvs_act_priv_params = array_merge( $mvs_act_priv_params, array( (int) $viewer_id ) );

		// A third party's comment or reaction on a blocked member's item still
		// carries that item (title, link, author), so the item's AUTHOR must be
		// outside the block too, not only the actor.
		if ( ! empty( $blocked ) ) {
			$privacy_where      .= ' AND ( a.media_id = 0 OR a.media_id IS NULL OR mi.post_author NOT IN (' . implode( ',', array_fill( 0, count( $blocked ), '%d' ) ) . ') )';
			$mvs_act_priv_params = array_merge( $mvs_act_priv_params, array_map( 'intval', $blocked ) );
		}

		// The lifecycle clause always binds the viewer, so the COUNT always has a
		// placeholder. Every fragment interpolated here is placeholder-built or
		// table-prefix derived, never user input.
		$count_sql = "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_activity a{$privacy_join} WHERE {$where}{$privacy_where}";
		$total     = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( $count_sql, ...array_merge( $params, $mvs_act_priv_params ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$params   = array_merge( $params, $mvs_act_priv_params );
		$params[] = $per_page;
		$params[] = $offset;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT a.* FROM {$wpdb->prefix}mvs_activity a{$privacy_join} WHERE {$where}{$privacy_where} ORDER BY a.created_at DESC, a.id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$params
			)
		);

		// Prime caches in bulk before formatting — format_activity() calls
		// get_userdata() and MediaRepository::get_all() per row, which without
		// this is N+1 (a fresh query per row per lookup at 50k+ media / 10k
		// members). cache_users() primes core's user cache; prefetch() primes
		// the repository's request-scope row+meta cache (mvs_media_index is not
		// a CPT, so core's own post-cache priming would prime nothing useful).
		$actor_ids = array();
		$media_ids = array();
		foreach ( $rows as $row ) {
			$actor_ids[] = (int) $row->user_id;
			if ( $row->media_id ) {
				$media_ids[] = (int) $row->media_id;
			}
		}
		if ( $actor_ids ) {
			$mvs_primed_ids = array_unique( $actor_ids );
			cache_users( $mvs_primed_ids );
			/** This action is documented in includes/Messaging/MessagingService.php */
			do_action( 'mvs_users_primed', $mvs_primed_ids );
		}
		if ( $media_ids ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( array_unique( $media_ids ) );
		}

		$activities = array();
		foreach ( $rows as $row ) {
			$activities[] = $this->format_activity( $row );
		}

		return array(
			'activities' => $activities,
			'total'      => $total,
			// The `after` cursor for the next page: the last row read, in the query's own order. 0 at the end.
			'next'       => $rows && $offset + count( $rows ) < $total ? (int) end( $rows )->id : 0,
		);
	}

	/**
	 * Handle upload activity.
	 *
	 * @param int   $media_id Media ID.
	 * @param array $file_data File data.
	 */
	public function on_upload( int $media_id, array $file_data ): void {
		// Private and conversation-scoped ('dm') media never generate an activity
		// record. 'dm' attachments are DM uploads and must stay entirely out of
		// the activity stream / wall. Resolve the privacy from the upload args,
		// falling back to the stored value so the gate holds even when callers
		// omit it from $file_data.
		$privacy = isset( $file_data['privacy'] )
			? (string) $file_data['privacy']
			: (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'privacy' );
		if ( in_array( $privacy, array( 'private', 'dm' ), true ) ) {
			return;
		}

		// A story lives in the stories bar only, never in the activity feed.
		if ( 'story' === (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'status' ) ) {
			return;
		}

		$author = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_author( $media_id );
		if ( $author ) {
			// An imported or backdated item is listed under its own date, not as new today.
			$created_at = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'created_at' );
			$this->record( $author, 'media_upload', $media_id, 0, '', $created_at );
		}
	}

	/**
	 * Handle reaction activity.
	 *
	 * @param int    $media_id Media ID.
	 * @param int    $user_id  Reactor.
	 * @param string $type     Reaction type.
	 */
	public function on_reaction( int $media_id, int $user_id, string $type ): void {
		$this->record( $user_id, 'media_reaction', $media_id, 0, $type );
	}

	/**
	 * Handle comment activity.
	 *
	 * @param int $media_id   Media ID.
	 * @param int $user_id    Commenter.
	 * @param int $comment_id Comment ID.
	 */
	public function on_comment( int $media_id, int $user_id, int $comment_id ): void {
		$this->record( $user_id, 'media_comment', $media_id );
	}

	/**
	 * Handle follow activity.
	 *
	 * @param int $follower_id Follower.
	 * @param int $following_id Followed.
	 */
	public function on_follow( int $follower_id, int $following_id ): void {
		$this->record( $follower_id, 'user_follow', 0, 0, (string) $following_id );
	}

	/**
	 * Format an activity row for REST output.
	 *
	 * @param object $row Database row.
	 * @return array
	 */
	private function format_activity( object $row ): array {
		$user = get_userdata( (int) $row->user_id );

		$activity = array(
			'id'         => (int) $row->id,
			'type'       => $row->type,
			'user'       => array(
				'id'          => (int) $row->user_id,
				'name'        => $user ? $user->display_name : '',
				'avatar'      => get_avatar_url( (int) $row->user_id, array( 'size' => 48 ) ),
				'profile_url' => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $row->user_id ),
			),
			'media_id'   => (int) $row->media_id,
			'album_id'   => (int) $row->album_id,
			'content'    => $row->content,
			'created_at' => $row->created_at,
		);

		// Attach media summary if present.
		if ( $row->media_id ) {
			$media_row = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_all( (int) $row->media_id );
			if ( ! empty( $media_row ) && ! empty( $media_row['media_id'] ) ) {
				$mid       = (int) $media_row['media_id'];
				$thumb_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_thumb_url( $mid, 'thumbnail' );

				$activity['media'] = array(
					'title'     => $media_row['title'] ?? '',
					'type'      => $media_row['media_type'] ?? '',
					'thumbnail' => $thumb_url,
					'link'      => \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $mid ),
				);
			}
		}

		return $activity;
	}
}
