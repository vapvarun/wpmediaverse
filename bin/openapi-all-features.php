<?php
/**
 * WP-CLI --require preload for Gate E: switch every route-gating feature on for
 * ONE command, so bin/gen-openapi.php and tests/audit/rest-reachability.php see
 * the whole REST surface, not the subset this install happens to have enabled.
 *
 * MediaVerse decides feature-gated routes while the plugins boot (before
 * rest_api_init), so forcing them from inside eval-file is too late. --require
 * runs before WordPress loads; WP_CLI::add_wp_hook() queues the filters for
 * when it does. Only filters: no option is written, nothing outlives the process.
 *
 * Keep the option list in step with the gates that wrap rest_api_init in
 * includes/Core/Plugin.php (Free and Pro). gen-openapi.php re-checks the
 * competition options against Pro's Plugin::COMPETITION_FEATURES constant and
 * fails if one is missing here.
 *
 * @package WPMediaVerse
 */

if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

define( 'MVS_OPENAPI_ALL_FEATURES', true );

// Filter-backed switches: Free Messages, Pro competitions master switch.
foreach ( array( 'mvs_messaging_enabled', 'mvs_pro_competitions_enabled' ) as $mvs_hook ) {
	WP_CLI::add_wp_hook( $mvs_hook, '__return_true', PHP_INT_MAX );
}

// Option-backed switches (Pro): each competition type, connectors, stories, streaks.
$mvs_feature_options = array(
	'mvs_battles_enabled',
	'mvs_challenges_enabled',
	'mvs_tournaments_enabled',
	'mvs_boosts_enabled',
	'mvs_connectors_enabled',
	'mvs_stories_enabled',
	'mvs_streaks_enabled',
);
foreach ( $mvs_feature_options as $mvs_option ) {
	WP_CLI::add_wp_hook(
		"pre_option_{$mvs_option}",
		static function () {
			return '1';
		},
		PHP_INT_MAX
	);
}
