<?php
/**
 * Queries against `mvs_activity` that live outside ActivityService.
 *
 * ActivityService already holds the activity queries it grew with (coding Rule 11 caps how many raw
 * queries a service may carry), so new activity reads go here, in the repository layer.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Activity reads.
 */
class ActivityRepository {

	/**
	 * The row an `after` cursor points at: its time, actor and media.
	 *
	 * @param int $activity_id Activity row id.
	 * @return object|null Row with created_at, user_id and media_id; null when it is gone.
	 */
	public function cursor_row( int $activity_id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT created_at, user_id, media_id FROM {$wpdb->prefix}mvs_activity WHERE id = %d", $activity_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $row ? $row : null;
	}
}
