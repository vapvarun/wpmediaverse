<?php
/**
 * MySQL named locks.
 *
 * A named lock is a database call like any other, so it lives in the repository layer (coding Rule 11)
 * rather than in the code that needs the lock.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * GET_LOCK / RELEASE_LOCK.
 */
class LockRepository {

	/**
	 * Try to take a named lock.
	 *
	 * @param string $name    Lock name.
	 * @param int    $timeout Seconds to wait; 0 = do not wait.
	 * @return string|null '1' taken, '0' held by another session, null when the server refused named locks.
	 */
	public function acquire( string $name, int $timeout = 0 ): ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Release a named lock this session holds.
	 *
	 * @param string $name Lock name.
	 */
	public function release( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
