<?php
/**
 * Keep other plugins' admin notices off MediaVerse's own admin pages.
 *
 * @package WPMediaVerse
 * @since   2.8.0 Moved from Pro (1.1.3) so a Free-only site gets clean MediaVerse pages too.
 */

namespace WPMediaVerse\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Other plugins print notices on every admin page through `admin_notices` and its siblings. On
 * MediaVerse's own pages this class removes every callback that is not MediaVerse's (Free or Pro)
 * or WordPress core's own, so settings errors and core messages still show.
 *
 * On by default. A site that wants every plugin's notices everywhere returns false from
 * `mvs_suppress_foreign_admin_notices`.
 */
class NoticeSuppressor {

	/**
	 * Hook the pruning step. `in_admin_header` runs after the screen is known and before notices print.
	 */
	public function init(): void {
		add_action( 'in_admin_header', array( $this, 'maybe_suppress' ), 1 );
	}

	/**
	 * Remove foreign notice callbacks, on MediaVerse pages and the album and collection screens only.
	 */
	public function maybe_suppress(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_own = OverviewPage::is_mvs_page()
			|| ( $screen instanceof \WP_Screen && in_array( (string) $screen->post_type, array( 'mvs_album', 'mvs_collection' ), true ) );
		if ( ! $is_own ) {
			return;
		}

		/**
		 * Whether to hide other plugins' admin notices on MediaVerse's own admin pages.
		 *
		 * @since 2.8.0
		 *
		 * @param bool $suppress True (default) hides them.
		 */
		if ( ! apply_filters( 'mvs_suppress_foreign_admin_notices', true ) ) {
			return;
		}

		foreach ( array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) {
			$this->prune_hook( $hook );
		}
	}

	/**
	 * Drop the callbacks on one hook that are not ours or core's.
	 *
	 * Uses remove_filter() so WP_Hook keeps its priorities in step; unsetting callbacks directly
	 * leaves stale priorities and "Undefined array key" warnings.
	 *
	 * @param string $hook Hook name.
	 */
	private function prune_hook( string $hook ): void {
		global $wp_filter;
		if ( empty( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks ) || ! is_array( $wp_filter[ $hook ]->callbacks ) ) {
			return;
		}

		// Snapshot first: remove_filter() changes the array being walked.
		$to_remove = array();
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				if ( ! self::is_own_callback( $entry['function'] ?? null ) ) {
					$to_remove[] = array( (int) $priority, $entry['function'] );
				}
			}
		}

		foreach ( $to_remove as $pair ) {
			remove_filter( $hook, $pair[1], $pair[0] );
		}
	}

	/**
	 * Whether a callback belongs to MediaVerse (Free or Pro) or to WordPress core.
	 *
	 * @param mixed $callback Callable.
	 * @return bool
	 */
	public static function is_own_callback( $callback ): bool {
		if ( empty( $callback ) ) {
			return false;
		}

		if ( is_string( $callback ) ) {
			return str_starts_with( $callback, 'WPMediaVerse' )
				|| str_starts_with( $callback, 'wp_admin_notice' )
				|| false !== strpos( $callback, 'settings_errors' );
		}

		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			return str_starts_with( $class, 'WPMediaVerse' );
		}

		if ( $callback instanceof \Closure ) {
			try {
				$ref   = new \ReflectionFunction( $callback );
				$scope = $ref->getClosureScopeClass();
				if ( $scope && str_starts_with( $scope->getName(), 'WPMediaVerse' ) ) {
					return true;
				}
				$file = wp_normalize_path( (string) $ref->getFileName() );
				return false !== strpos( $file, '/wp-includes/' )
					|| false !== strpos( $file, '/wp-admin/' )
					|| false !== strpos( $file, '/wpmediaverse' );
			} catch ( \ReflectionException $e ) {
				return false;
			}
		}

		return false;
	}
}
