<?php
/**
 * One-time admin messages that survive a redirect, kept per user.
 *
 * @package WPMediaVerse
 * @since   2.8.0
 */

namespace WPMediaVerse\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * A result an admin action reports after its redirect ("Thumbnail repaired", "Orphans removed"). Stored per user,
 * so a second admin loading the screen in that minute neither sees nor uses up someone else's result. Printed
 * through core's wp_admin_notice().
 */
final class Notices {

	private const TYPES = array( 'success', 'warning', 'error', 'info' );

	/**
	 * Store a message for the current user's next page load.
	 *
	 * @param string              $key    Message name, e.g. 'mvs_optimize_notice'.
	 * @param array<string,mixed> $notice `type` (success|warning|error|info) and `message`; other keys are kept for the reader.
	 * @param int                 $ttl    Seconds to keep it.
	 */
	public static function flash( string $key, array $notice, int $ttl = 60 ): void {
		set_transient( self::storage_key( $key ), $notice, $ttl );
	}

	/**
	 * Take the current user's message, removing it.
	 *
	 * @param string $key Message name.
	 * @return array<string,mixed>|null The stored notice, or null when there is none.
	 */
	public static function take( string $key ): ?array {
		$notice = get_transient( self::storage_key( $key ) );
		if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
			return null;
		}
		delete_transient( self::storage_key( $key ) );
		return $notice;
	}

	/**
	 * Print and remove the current user's message, if any.
	 *
	 * @param string $key Message name.
	 */
	public static function print_flash( string $key ): void {
		$notice = self::take( $key );
		if ( null === $notice ) {
			return;
		}
		$type = in_array( $notice['type'] ?? '', self::TYPES, true ) ? $notice['type'] : 'info';
		wp_admin_notice(
			esc_html( (string) $notice['message'] ),
			array(
				'type'        => $type,
				'dismissible' => true,
			)
		);
	}

	/**
	 * Transient name for one user's copy of a message.
	 *
	 * @param string $key Message name.
	 * @return string
	 */
	private static function storage_key( string $key ): string {
		return $key . '_' . get_current_user_id();
	}
}
