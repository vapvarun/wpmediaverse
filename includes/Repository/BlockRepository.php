<?php
/**
 * Queries against `mvs_blocks` that live outside ReportService.
 *
 * ReportService already holds the block queries it grew with (coding Rule 11 caps how many raw
 * queries a service may carry), so new block reads go here, in the repository layer.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Block reads.
 */
class BlockRepository {

	/**
	 * One page of the members this user blocked, newest block first, and how many there are.
	 *
	 * @param int $user_id  User ID.
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page.
	 * @return array{ids: int[], total: int}
	 */
	public function blocked_page( int $user_id, int $page, int $per_page ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_blocks';
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE blocker_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids   = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT blocked_id FROM {$table} WHERE blocker_id = %d ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$per_page,
				( max( 1, $page ) - 1 ) * $per_page
			)
		);

		return array(
			'ids'   => array_map( 'intval', $ids ),
			'total' => $total,
		);
	}
}
