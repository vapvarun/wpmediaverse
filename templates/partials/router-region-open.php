<?php
/**
 * Router region open — wraps the entire MVS app surface.
 *
 * Seeds the `mvs` Interactivity store with server-controlled values so the
 * JS navigate action can read them synchronously without a REST round-trip.
 *
 * @package WPMediaVerse
 * @version 2.8.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether links inside MediaVerse pages load through client-side navigation.
 *
 * Return false to make every link a full page load.
 *
 * @since 2.8.0 Replaces `wpmediaverse_client_nav_enabled` (1.8.0), which still runs but is deprecated.
 *
 * @param bool $enabled Default true.
 */
$mvs_client_nav = (bool) apply_filters( 'mvs_client_nav_enabled', true );
if ( has_filter( 'wpmediaverse_client_nav_enabled' ) ) {
	$mvs_client_nav = (bool) apply_filters_deprecated( 'wpmediaverse_client_nav_enabled', array( $mvs_client_nav ), '2.8.0', 'mvs_client_nav_enabled' );
}

/**
 * URL path prefixes that client-side navigation must load as full page requests.
 *
 * Free and Pro add their routes that need a full load (Pro at priority 20).
 *
 * @since 2.8.0 Replaces `wpmediaverse_client_nav_deny_paths` (1.8.0), which still runs but is deprecated.
 *
 * @param string[] $paths Path prefixes. Default empty.
 */
$mvs_deny_paths = (array) apply_filters( 'mvs_client_nav_deny_paths', array() );
if ( has_filter( 'wpmediaverse_client_nav_deny_paths' ) ) {
	$mvs_deny_paths = (array) apply_filters_deprecated( 'wpmediaverse_client_nav_deny_paths', array( $mvs_deny_paths ), '2.8.0', 'mvs_client_nav_deny_paths' );
}

wp_interactivity_state(
	'mvs',
	array(
		'clientNav' => $mvs_client_nav,
		'denyPaths' => $mvs_deny_paths,
	)
);
?>
<div id="mvs-app" data-wp-interactive="mvs" data-wp-router-region="mvs/main" data-wp-on--click="actions.navigate">
