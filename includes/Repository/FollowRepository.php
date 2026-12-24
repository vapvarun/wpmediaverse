<?php
/**
 * Queries against `mvs_follows` that live outside FollowService.
 *
 * FollowService already holds the follow queries it grew with (coding Rule 11 caps how many raw
 * queries a service may carry), so new follow reads go here, in the repository layer.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Follow reads.
 */
class FollowRepository {

	/**
	 * The active follows between one member and others, both ways.
	 *
	 * @param int   $user_id   Member.
	 * @param int[] $other_ids The others, not empty.
	 * @return object[] Rows with follower_id and following_id.
	 */
	public function between( int $user_id, array $other_ids ): array {
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $other_ids ), '%d' ) );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT follower_id, following_id FROM {$wpdb->prefix}mvs_follows WHERE status = 'active' AND ( ( follower_id = %d AND following_id IN ({$in}) ) OR ( following_id = %d AND follower_id IN ({$in}) ) )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				...array_merge( array( $user_id ), $other_ids, array( $user_id ), $other_ids )
			)
		);
	}
}
