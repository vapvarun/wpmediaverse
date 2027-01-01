<?php
/**
 * Follow service.
 *
 * Manages user follow/unfollow relationships via custom mvs_follows table.
 *
 * @package    WPMediaVerse
 * @subpackage Social
 * @since      1.1.0
 */

namespace WPMediaVerse\Social;

use WPMediaVerse\Repository\FollowRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Handles follow/unfollow, follower/following queries, and counts.
 */
class FollowService {

	/**
	 * Follow a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $follower_id  The user doing the following.
	 * @param int $following_id The user being followed.
	 * @return bool|int|string Follow row ID on success, 'pending' when a community plugin recorded a request, false on failure.
	 */
	public function follow( int $follower_id, int $following_id ) {
		if ( $follower_id === $following_id || ! $follower_id || ! $following_id ) {
			return false;
		}

		if ( ! get_userdata( $following_id ) ) {
			return false;
		}

		if ( \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->is_blocked_either_way( $follower_id, $following_id ) ) {
			return false;
		}

		$this->primed = array();

		/**
		 * Filters whether a follow may be recorded.
		 *
		 * A community plugin that owns who may follow whom (a private account
		 * turns a follow into a request, a limit refuses it) answers here, so
		 * no follow is written that it would take back a moment later.
		 *
		 * Answer 'pending' when the community plugin recorded a follow REQUEST (a private account):
		 * no follow row is written here, and the caller is told the request is waiting instead of
		 * being refused.
		 *
		 * @since 2.7.0
		 *
		 * @param bool|string $can          True to record the follow, false to refuse it, 'pending' for a request.
		 * @param int         $follower_id  The user doing the following.
		 * @param int         $following_id The user being followed.
		 */
		$can = apply_filters( 'mvs_can_follow', true, $follower_id, $following_id );
		if ( 'pending' === $can ) {
			return 'pending';
		}
		if ( ! $can ) {
			return false;
		}

		// Use INSERT IGNORE to handle race conditions — if two concurrent requests
		// both pass the check, only one will succeed; the other silently no-ops.
		global $wpdb;
		$table  = $wpdb->prefix . 'mvs_follows';
		$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT IGNORE INTO {$table} (follower_id, following_id, status, created_at) VALUES (%d, %d, %s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$follower_id,
				$following_id,
				'active',
				current_time( 'mysql', true )
			)
		);

		if ( $result && $wpdb->insert_id ) {
			/**
			 * Fires after a user follows another user.
			 *
			 * @since 1.0.0
			 *
			 * @param int $follower_id  The user doing the following.
			 * @param int $following_id The user being followed.
			 */
			do_action( 'mvs_user_followed', $follower_id, $following_id );

			return $wpdb->insert_id;
		}

		// Already following (INSERT IGNORE no-op) — return true.
		return $this->is_following( $follower_id, $following_id );
	}

	/**
	 * Unfollow a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $follower_id  The user unfollowing.
	 * @param int $following_id The user being unfollowed.
	 * @return bool True on success.
	 */
	public function unfollow( int $follower_id, int $following_id ): bool {
		global $wpdb;
		$this->primed = array();

		$deleted = $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_follows',
			array(
				'follower_id'  => $follower_id,
				'following_id' => $following_id,
			),
			array( '%d', '%d' )
		);

		if ( $deleted ) {
			/**
			 * Fires after a user unfollows another user.
			 *
			 * @since 1.0.0
			 *
			 * @param int $follower_id  The user unfollowing.
			 * @param int $following_id The user being unfollowed.
			 */
			do_action( 'mvs_user_unfollowed', $follower_id, $following_id );
		} else {
			/**
			 * Fires when an unfollow found no follow of its own to remove.
			 *
			 * A community plugin that turned the follow into a request (see mvs_can_follow) holds
			 * that request, not MediaVerse; it withdraws it here so cancelling works from every client.
			 *
			 * @since 2.7.0
			 *
			 * @param int $follower_id  The user unfollowing.
			 * @param int $following_id The user being unfollowed.
			 */
			do_action( 'mvs_follow_request_withdrawn', $follower_id, $following_id );
		}

		return (bool) $deleted;
	}

	/**
	 * Check if a user is following another.
	 *
	 * @since 1.1.0
	 *
	 * @param int $follower_id  Follower user ID.
	 * @param int $following_id Following user ID.
	 * @return bool
	 */
	public function is_following( int $follower_id, int $following_id ): bool {
		if ( isset( $this->primed[ $follower_id ][ $following_id ] ) ) {
			return $this->primed[ $follower_id ][ $following_id ];
		}

		global $wpdb;

		$row = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND following_id = %d AND status = 'active'",
				$follower_id,
				$following_id
			)
		);

		return (bool) $row;
	}

	/**
	 * Answers loaded by prime_follows(): follower id => followed id => whether. Emptied by any follow or unfollow.
	 *
	 * @var array<int, array<int, bool>>
	 */
	private array $primed = array();

	/**
	 * Load the follows between one member and a page of others, both ways, in one query, for is_following().
	 *
	 * @since 2.8.2
	 *
	 * @param int   $user_id   Member.
	 * @param int[] $other_ids The others.
	 */
	public function prime_follows( int $user_id, array $other_ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $other_ids ) ) ) );
		if ( $user_id <= 0 || ! $ids ) {
			return;
		}
		foreach ( $ids as $id ) {
			$this->primed[ $user_id ][ $id ] = false;
			$this->primed[ $id ][ $user_id ] = false;
		}

		foreach ( ( new FollowRepository() )->between( $user_id, $ids ) as $row ) {
			$this->primed[ (int) $row->follower_id ][ (int) $row->following_id ] = true;
		}
	}

	/**
	 * Get followers of a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id  User ID.
	 * @param int $per_page Results per page.
	 * @param int $page     Page number.
	 * @return array { followers: array, total: int }
	 */
	public function get_followers( int $user_id, int $per_page = 20, int $page = 1 ): array {
		global $wpdb;

		$offset = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_follows WHERE following_id = %d AND status = 'active'" . self::not_hidden( 'follower_id' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
				$user_id
			)
		);

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT follower_id FROM {$wpdb->prefix}mvs_follows WHERE following_id = %d AND status = 'active'" . self::not_hidden( 'follower_id' ) . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
				$user_id,
				$per_page,
				$offset
			)
		);

		return array(
			'users' => array_map( 'intval', $ids ),
			'total' => $total,
		);
	}

	/**
	 * Get users that a user is following.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id  User ID.
	 * @param int $per_page Results per page.
	 * @param int $page     Page number.
	 * @return array { users: array, total: int }
	 */
	public function get_following( int $user_id, int $per_page = 20, int $page = 1 ): array {
		global $wpdb;

		$offset = ( $page - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND status = 'active'" . self::not_hidden( 'following_id' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
				$user_id
			)
		);

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT following_id FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND status = 'active'" . self::not_hidden( 'following_id' ) . ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
				$user_id,
				$per_page,
				$offset
			)
		);

		return array(
			'users' => array_map( 'intval', $ids ),
			'total' => $total,
		);
	}

	/**
	 * SQL leaving out the members paused for deletion that this viewer may not see ('' when none).
	 *
	 * @param string $column follower_id or following_id.
	 * @return string
	 */
	private static function not_hidden( string $column ): string {
		$hidden = \WPMediaVerse\Services\AccountDeletionService::hidden_from_viewer_ids();
		return $hidden ? " AND {$column} NOT IN (" . implode( ',', array_map( 'intval', $hidden ) ) . ')' : '';
	}

	/**
	 * Get follower and following counts for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return array { followers: int, following: int }
	 */
	public function get_counts( int $user_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$followers = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_follows WHERE following_id = %d AND status = 'active'" . self::not_hidden( 'follower_id' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
				$user_id
			)
		);

		$following = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND status = 'active'" . self::not_hidden( 'following_id' ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- list of ints.
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return array(
			'followers' => $followers,
			'following' => $following,
		);
	}

	/**
	 * Get IDs of users that a given user follows (for feed filtering).
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return int[] Array of followed user IDs.
	 */
	public function get_following_ids( int $user_id ): array {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT following_id FROM {$wpdb->prefix}mvs_follows WHERE follower_id = %d AND status = 'active'",
				$user_id
			)
		);

		return array_map( 'intval', $ids );
	}
}
