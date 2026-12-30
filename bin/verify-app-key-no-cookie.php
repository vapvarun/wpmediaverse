<?php
/**
 * Verify: a request signed in with an application password never gets website login cookies.
 *
 * Core's own POST /wp/v2/users/me re-issues the login cookie when the password changes (wp_update_user()), so
 * without the guard an app key became a browser session that skips the website's second step. Real HTTP
 * (loopback), because Basic auth only exists over a real request.
 *
 * Usage: wp eval-file bin/verify-app-key-no-cookie.php
 *
 * @package WPMediaVerse
 */

defined( 'ABSPATH' ) || exit( 1 );

$mvs_login = 'mvs_ak_' . wp_generate_password( 6, false, false );
$mvs_id    = wp_insert_user(
	array(
		'user_login' => $mvs_login,
		'user_pass'  => 'Ak!' . wp_generate_password( 16, false, false ),
		'user_email' => $mvs_login . '@example.test',
		'role'       => 'subscriber',
	)
);
$mvs_key   = WP_Application_Passwords::create_new_application_password( $mvs_id, array( 'name' => 'verify device' ) );
$mvs_r     = wp_remote_post(
	rest_url( 'wp/v2/users/me' ),
	array(
		'timeout'   => 30,
		'sslverify' => false,
		'headers'   => array( 'Authorization' => 'Basic ' . base64_encode( $mvs_login . ':' . $mvs_key[0] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the Basic auth header.
		'body'      => array( 'password' => 'Ak!' . wp_generate_password( 16, false, false ) ),
	)
);
$mvs_code  = (int) wp_remote_retrieve_response_code( $mvs_r );
$mvs_auth  = array_filter(
	array_map( static fn( $c ) => $c->name, (array) wp_remote_retrieve_cookies( $mvs_r ) ),
	static fn( $n ) => str_starts_with( $n, 'wordpress_' ) && ! str_starts_with( $n, 'wordpress_test_cookie' )
);
$mvs_fail  = 0;

$mvs_ok    = 200 === $mvs_code;
$mvs_fail += $mvs_ok ? 0 : 1;
echo ( $mvs_ok ? '  PASS' : '  FAIL' ) . "  the app-key request changed the password ({$mvs_code})\n";
$mvs_ok    = array() === $mvs_auth;
$mvs_fail += $mvs_ok ? 0 : 1;
echo ( $mvs_ok ? '  PASS' : '  FAIL' ) . '  no website login cookie came back' . ( $mvs_ok ? '' : ': ' . implode( ', ', $mvs_auth ) ) . "\n";

require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $mvs_id );
exit( $mvs_fail ? 1 : 0 );
