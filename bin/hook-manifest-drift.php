<?php
/**
 * Hook-manifest drift gate.
 *
 * Stage 3.1 only checks that the manifest is valid JSON and not too old. Age is
 * not correctness: a `touch` satisfies it, and a manifest can be freshly dated
 * and still describe hooks that no longer exist. That is not hypothetical - on
 * 2026-09-01 this plugin's manifest was missing 20 hooks that ship and fire
 * (including `mvs_document_drive_access` and `mvs_user_can_use_documents`,
 * which readme.txt already advertises to developers), and it was still
 * advertising `mvs_ffmpeg_binary`, removed with video transcoding in 2.4.0.
 *
 * So this compares each plugin's manifest against the hooks that plugin fires
 * (audit/manifests/ for Free, audit/pro/manifests/ for Pro), in BOTH directions,
 * and checks each entry's type and args_count against the call:
 *   - fired in code, absent from that plugin's manifest -> undocumented
 *   - in a manifest, not fired by that plugin            -> we are advertising a lie
 *   - type or args_count differs from the call           -> the entry misdescribes it
 * The scan is the hook contract gate's (bin/lib/hook-contract-check.php), so
 * hook names held in class constants and dynamic names ({placeholder}) count.
 *
 * Usage: php bin/hook-manifest-drift.php [--json]
 * Exit:  0 clean, 1 drift.
 *
 * @package WPMediaVerse
 */

declare( strict_types = 1 );

$free_dir = dirname( __DIR__ );
$pro_dir  = dirname( $free_dir ) . '/wpmediaverse-pro';

require __DIR__ . '/lib/hook-contract-check.php';

/**
 * Hooks that legitimately have no literal do_action()/apply_filters() call site.
 * Each needs a reason: an unexplained entry here is how a gate stops gating.
 */
const EXEMPT = array(
	// Scheduled in Pro Core/Plugin.php; Action Scheduler fires them, so the
	// call site lives in the library, not in our source.
	'mvs_activate_scheduled_challenges' => 'Action Scheduler action',
	'mvs_close_challenge_entries'       => 'Action Scheduler action',
	'mvs_finalize_expired_challenges'   => 'Action Scheduler action',
	'mvs_resolve_expired_matches'       => 'Action Scheduler action',
	'mvs_start_registered_tournaments'  => 'Action Scheduler action',
	// Answered in Social/PushService.php, applied by the host app (BuddyNext).
	'mediaverse_app_reaches_user'       => 'host filter MediaVerse answers',
);

$plugins = array(
	'wpmediaverse'     => $free_dir . '/audit/manifests/manifest.hooks.json',
	'wpmediaverse-pro' => $free_dir . '/audit/pro/manifests/manifest.hooks.json',
);

// name => [ kind, argc, first site ] per plugin, from the shared scan.
$code = array_fill_keys( array_keys( $plugins ), array() );
foreach ( \Wbcom\HookContract\scan( array( $free_dir, $pro_dir ) ) as $site ) {
	$plugin = strtok( $site['file'], '/' );
	if ( isset( $code[ $plugin ] ) && ! isset( $code[ $plugin ][ $site['name'] ] ) ) {
		$code[ $plugin ][ $site['name'] ] = array( $site['kind'], $site['argc'], "{$site['file']}:{$site['line']}" );
	}
}

$problems = array();
$totals   = array();
foreach ( $plugins as $plugin => $path ) {
	$data    = is_file( $path ) ? json_decode( (string) file_get_contents( $path ), true ) : null;
	$entries = array();
	foreach ( (array) ( $data['hooks_fired'] ?? array() ) as $h ) {
		if ( is_array( $h ) && ! empty( $h['name'] ) ) {
			$entries[ $h['name'] ] = $h;
		}
	}
	$fired             = $code[ $plugin ];
	$totals[ $plugin ] = array(
		'code'     => count( $fired ),
		'manifest' => count( $entries ),
	);
	$manifest_name     = basename( dirname( $path, 2 ) ) . '/' . basename( dirname( $path ) ) . '/' . basename( $path );
	foreach ( array_diff_key( $fired, $entries, EXEMPT ) as $name => list( , , $where ) ) {
		$problems[] = sprintf( '  UNDOCUMENTED  %-42s fired at %s, missing from %s', $name, $where, $manifest_name );
	}
	foreach ( array_diff_key( $entries, $fired, EXEMPT ) as $name => $h ) {
		$problems[] = sprintf( '  PHANTOM       %-42s in %s, not fired by %s', $name, $manifest_name, $plugin );
	}
	foreach ( array_intersect_key( $entries, $fired ) as $name => $h ) {
		list( $kind, $argc, $where ) = $fired[ $name ];
		if ( ( $h['type'] ?? '' ) !== $kind ) {
			$problems[] = sprintf( '  WRONG TYPE    %-42s %s says %s, %s fires an %s', $name, $manifest_name, $h['type'] ?? '(none)', $where, $kind );
		}
		if ( null !== $argc && ( $h['args_count'] ?? null ) !== $argc ) {
			$problems[] = sprintf( '  WRONG ARGS    %-42s %s says args_count %s, %s passes %d', $name, $manifest_name, json_encode( $h['args_count'] ?? null ), $where, $argc );
		}
	}
}

if ( in_array( '--json', $argv, true ) ) {
	echo (string) json_encode(
		array(
			'problems' => $problems,
			'totals'   => $totals,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	), "\n";
} else {
	foreach ( $totals as $plugin => $t ) {
		printf( "%s: hooks fired in code %d, in its manifest %d\n", $plugin, $t['code'], $t['manifest'] );
	}
	echo $problems ? implode( "\n", $problems ) . "\n" : "hook manifests match the code in both directions\n";
}

exit( $problems ? 1 : 0 );
