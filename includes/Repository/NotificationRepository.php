<?php
/**
 * Queries against `mvs_notifications` that live outside NotificationService.
 *
 * NotificationService already holds the notification queries it grew with (coding Rule 11 caps how
 * many raw queries a service may carry), so new notification reads go here, in the repository layer.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Notification reads.
 */
class NotificationRepository {

	/**
	 * When a member's notification was created, for an `after` cursor.
	 *
	 * @param int $notification_id Notification id.
	 * @param int $user_id         Recipient: another member's row reads as missing.
	 * @return string Stored created_at, '' when the row is not this member's or is gone.
	 */
	public function created_at_of( int $notification_id, int $user_id ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT created_at FROM {$wpdb->prefix}mvs_notifications WHERE id = %d AND user_id = %d", $notification_id, $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
