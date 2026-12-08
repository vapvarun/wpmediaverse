<?php
/**
 * Plugin Name: MediaVerse
 * Plugin URI:  https://wbcomdesigns.com/downloads/mediaverse/
 * Description: Complete media platform for WordPress with albums, social features, AI moderation, and BuddyPress integration.
 * Version:     2.8.0
 * Author:      vapvarun, wbcomdesigns
 * Author URI:  https://wbcomdesigns.com/
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wpmediaverse
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 8.1
 *
 * @package WPMediaVerse
 */

defined( 'ABSPATH' ) || exit;

define( 'MVS_VERSION', '2.8.0' );
// Kept in step with the `Requires PHP` header above by `BootGuardTest`. WordPress
// enforces that header at activation and update time; this constant is what the
// runtime guard below uses, for the case the header cannot cover — a host moving
// an already-active site to an older PHP.
define( 'MVS_MIN_PHP', '8.1' );
// Minimum Pro version compatible with this free build. Free and Pro release in
// lockstep; bump this together with MVS_VERSION. Free works standalone, so an
// older Pro is only warned (not gated) — Pro carries its own hard requirement
// on the free plugin in the other direction.
define( 'MVS_MIN_PRO', '2.8.0' );
define( 'MVS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'MVS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'MVS_PLUGIN_FILE', __FILE__ );
define( 'MVS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
// Licence and update host for MediaVerse and MediaVerse Pro; the SDK falls back to https://wbcomdesigns.com.
define( 'MVS_LICENCE_HOST', 'https://updates.wbcomdesigns.com' );

/**
 * Explain why the plugin did not boot, once, on the admin screens.
 *
 * Everything in here runs BEFORE the autoloader, so it may not touch a single
 * line of this plugin's own code: nothing namespaced, nothing from includes/.
 * That constraint is the reason this is a plain function in the entry file
 * rather than a class, and the reason it is duplicated in Pro rather than
 * shared — the shared copy would live behind the autoloader that is missing.
 *
 * @since 2.4.0
 *
 * @param string $reason Which failure to describe: 'php' or 'incomplete'.
 * @return void
 */
function mvs_boot_failure( $reason ) {
	add_action(
		'admin_notices',
		function () use ( $reason ) {
			// Only the person who can act on it. A subscriber cannot re-upload
			// the plugin or change the site's PHP version.
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			if ( 'php' === $reason ) {
				$message = sprintf(
					/* translators: 1: required PHP version, 2: PHP version this site runs. */
					esc_html__( 'MediaVerse needs PHP %1$s or later, and this site is running PHP %2$s. The plugin has stopped itself rather than take the site down. Ask your host to update PHP. Your media and settings are untouched.', 'wpmediaverse' ),
					esc_html( MVS_MIN_PHP ),
					esc_html( PHP_VERSION )
				);
			} else {
				$message = esc_html__( 'MediaVerse could not load: part of the plugin is missing, which usually means an upload or update did not finish. Re-install the plugin from a complete copy. Nothing has been deleted. Your media, settings and members are untouched.', 'wpmediaverse' );
			}

			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				$message // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped at assignment above; sprintf() of escaped parts.
			);
		}
	);
}

// THE TWO WAYS THIS PLUGIN CAN FAIL TO BOOT AT ALL. Both stop the file with
// `return` instead of carrying on, because every line below this point names a
// class that has to be loadable.
//
// The autoloader check used to be soft — `file_exists()` skipped the require and
// execution continued — which meant `plugins_loaded` called
// `WPMediaVerse\Core\Plugin::init` when that class did not exist. Replicated
// 2026-08-13: HTTP 500 on the front page, HTTP 500 on wp-admin/plugins.php (the
// screen an owner would use to switch it off), and WP-CLI refusing to run at all
// ("Callable WPMediaVerse\CLI\Commands does not exist"). Every recovery route
// through WordPress was closed; the only way back was FTP.
//
// A plugin that cannot run must not stop the site from running.
if ( version_compare( PHP_VERSION, MVS_MIN_PHP, '<' ) ) {
	mvs_boot_failure( 'php' );
	return;
}

// Runtime never depends on Composer. `vendor/` is dev and build tooling only
// (phpcs, phpstan, phpunit), it is gitignored, and it is NOT in the release zip
// — so a hand-written autoloader is what actually loads this plugin on a
// customer site. Bundled runtime libraries ship committed under `libs/` and are
// required directly below.
//
// This replaced a Composer autoloader that the two build paths disagreed about:
// `grunt dist` copied `vendor/` minus its dev packages, while `.distignore` —
// which wp-plugin-qa, WordPress.org SVN tagging and third-party packagers read,
// and whose own header claims to mirror the Gruntfile — excluded `/vendor`
// wholesale. A zip built the second way had no autoloader, which is the 500
// above. Moving the runtime dependencies to `libs/` removes the disagreement
// rather than picking a winner (Basecamp 10194740942 / 10194741794).
spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'WPMediaVerse\\';
		$len    = strlen( $prefix );

		if ( strncmp( $prefix, $class_name, $len ) !== 0 ) {
			return;
		}

		$file = MVS_PLUGIN_DIR . 'includes/' . str_replace( '\\', '/', substr( $class_name, $len ) ) . '.php';

		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

// The plugin's own code is what the autoloader above resolves against, so a
// partial extract that keeps this file and drops includes/ still fatals. One
// cheap probe on the class every path needs turns that into a notice.
if ( ! is_readable( MVS_PLUGIN_DIR . 'includes/Core/Plugin.php' ) ) {
	mvs_boot_failure( 'incomplete' );
	return;
}

// Action Scheduler — bundled so async background work runs on a standalone
// install with nothing else active. THIS WAS THE BUG: the package was declared
// in composer.json and shipped in vendor/, but never loaded, so the three
// services that call it (WebhookService, StorageCleanupService,
// StorageRepairService) sat behind `function_exists( 'as_*' )` guards that were
// always false on a Free-only site. Webhooks fell back to sending synchronously
// inside the member's request — a slow endpoint blocked their upload — and a
// storage repair sweep stopped mid-run until someone ran WP-CLI by hand. It only
// ever worked when Pro or WooCommerce happened to be active and loaded Action
// Scheduler for us (Basecamp 10194740839).
//
// Bundled UNSCOPED on purpose: the global `as_*()` API and cross-plugin version
// negotiation are the point. If another active plugin ships a newer copy,
// `ActionScheduler_Versions` picks the highest one. Must load no later than
// plugins_loaded, so it is required here at plugin-load time.
if ( file_exists( MVS_PLUGIN_DIR . 'libs/action-scheduler/action-scheduler.php' ) ) {
	require_once MVS_PLUGIN_DIR . 'libs/action-scheduler/action-scheduler.php';
}

// EDD SL SDK — free plugin auto-updates with preset key.
//
// Loaded only when the package is COMPLETE. A partial build that keeps the entry
// file but drops `libs/edd-sl-sdk/src` fatals inside the SDK the moment it
// instantiates a src class. Licensing only gates updates and never features, so
// an incomplete SDK degrades to "updates off" rather than taking the site down —
// the community keeps working.
if ( file_exists( MVS_PLUGIN_DIR . 'libs/edd-sl-sdk/edd-sl-sdk.php' )
	&& file_exists( MVS_PLUGIN_DIR . 'libs/edd-sl-sdk/src/Versions.php' ) ) {
	require_once MVS_PLUGIN_DIR . 'libs/edd-sl-sdk/edd-sl-sdk.php';
} elseif ( is_admin() ) {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'update_plugins' ) || ! \WPMediaVerse\Admin\OverviewPage::is_housekeeping_screen() ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>'
				. esc_html__( 'MediaVerse: the bundled licensing and update SDK is incomplete, so automatic updates are turned off. Reinstall the plugin from a complete package to restore them. Every other feature works normally.', 'wpmediaverse' )
				. '</p></div>';
		}
	);
}

// Package Signatures (libs/package-signatures, vapvarun/package-signatures 1.0.1): checks that each MediaVerse
// and MediaVerse Pro update package carries the release signature before WordPress installs it. Warn mode: the
// result is logged (option package_signatures_log) and the update installs either way. Free registers Pro as
// well, because WordPress loads wpmediaverse-pro/ before wpmediaverse/ and Pro could not call this itself.
if ( file_exists( MVS_PLUGIN_DIR . 'libs/package-signatures/package-signatures.php' ) ) {
	require_once MVS_PLUGIN_DIR . 'libs/package-signatures/package-signatures.php';
	// The signature product name is the STORE slug (mediaverse, mediaverse-pro), not the plugin folder: the
	// signing step and the licence edge both use it, and 2.6.3 was refused as "wpmediaverse".
	$mvs_signed_products = array(
		'mediaverse'     => MVS_PLUGIN_BASENAME,
		'mediaverse-pro' => 'wpmediaverse-pro/wpmediaverse-pro.php',
	);
	foreach ( $mvs_signed_products as $mvs_signed_product => $mvs_signed_plugin ) {
		package_signatures_register(
			array(
				'product'  => $mvs_signed_product,
				'plugin'   => $mvs_signed_plugin,
				'hosts'    => array( 'wbcomdesigns.com', 'updates.wbcomdesigns.com' ),
				'keys'     => array( 'wbcom-2026-1' => 'kr+2P1WqRbENpZw0BXZmwFnA2tMLi6MlHbBa6jB13U4=' ),
				'mode'     => 'warn',
				'fallback' => 'https://wbcomdesigns.com/package-signatures/{product}/{version}/',
			)
		);
	}
	unset( $mvs_signed_products, $mvs_signed_product, $mvs_signed_plugin );
}
add_action(
	'edd_sl_sdk_registry',
	function ( $registry ) {
		$registry->register(
			array(
				'id'           => 'wpmediaverse',
				'url'          => MVS_LICENCE_HOST,
				'fallback_url' => 'https://wbcomdesigns.com',
				'item_id'      => 1660826,
				'version'      => MVS_VERSION,
				'file'         => MVS_PLUGIN_FILE,
				'license'      => 'wbcomfree7a9c2e5d1f8b4c6a3e0d9b2f7c1a8e44',
			)
		);
	}
);

// Free's key is preset and buys updates only, so there is nothing for an owner to manage: drop the SDK's
// "Manage License" row link (added at priority 100). The key and the update channel are untouched.
add_filter(
	'plugin_action_links_' . plugin_basename( MVS_PLUGIN_FILE ),
	static function ( $actions ) {
		unset( $actions['edd_sdk_manage'] );
		return $actions;
	},
	101
);

/**
 * One licence-server request (activate, deactivate, check or get_version) for MediaVerse and MediaVerse Pro.
 *
 * Goes through the bundled SDK, so it uses the same host as update checks and falls back to the old host when
 * the new one cannot be reached. A licence "no" is a normal reply; false means no host answered (or the SDK
 * is not loaded).
 *
 * @since 2.6.3
 *
 * @param array<string, mixed> $params EDD Software Licensing parameters (edd_action, license, item_id). The SDK adds url and environment.
 * @return object|false
 */
function mvs_licence_request( array $params ) {
	if ( ! class_exists( '\\EasyDigitalDownloads\\Updater\\Requests\\API' ) ) {
		return false;
	}
	// Name the fallback here as well: on an early request (plugin activation) the SDK registry has not run yet.
	if ( method_exists( '\\EasyDigitalDownloads\\Updater\\Requests\\API', 'set_fallback' ) ) {
		\EasyDigitalDownloads\Updater\Requests\API::set_fallback( MVS_LICENCE_HOST, 'https://wbcomdesigns.com' );
	}
	$reply = ( new \EasyDigitalDownloads\Updater\Requests\API( MVS_LICENCE_HOST ) )->make_request( $params );
	return is_object( $reply ) ? $reply : false;
}

// MediaVerse is not on wordpress.org, so WordPress's just-in-time loader (which reads only wp-content/languages/plugins)
// never finds the bundled languages/ folder. Load it on init, as Pro does; earlier raises the WP 6.7+ notice.
add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'wpmediaverse', false, dirname( plugin_basename( MVS_PLUGIN_FILE ) ) . '/languages' );
	}
);

// Lockstep compatibility check: warn when an OLDER WPMediaVerse Pro is active
// next to this newer free build. Free keeps working; the notice nudges the admin
// to update Pro so the cross-plugin APIs line up. Pro carries the reciprocal
// hard requirement on the free plugin (it gates instead of warns).
add_action(
	'admin_notices',
	function () {
		if ( ! defined( 'MVS_PRO_VERSION' ) ) {
			return;
		}
		// Strip any pre-release suffix (e.g. "1.4.0-dev") so dev builds and patch
		// releases on the same minor line are treated as compatible.
		if ( ! version_compare( strtok( MVS_PRO_VERSION, '-' ), MVS_MIN_PRO, '<' ) ) {
			return;
		}
		if ( ! current_user_can( 'update_plugins' ) || ! \WPMediaVerse\Admin\OverviewPage::is_housekeeping_screen() ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			sprintf(
				/* translators: 1: free version, 2: Pro version present, 3: required Pro version. */
				esc_html__( 'MediaVerse %1$s works best with MediaVerse Pro %3$s or later (you have Pro %2$s). Please update MediaVerse Pro for full compatibility.', 'wpmediaverse' ),
				esc_html( MVS_VERSION ),
				esc_html( MVS_PRO_VERSION ),
				esc_html( MVS_MIN_PRO )
			)
		);
	}
);

// Activate the preset licence key once, with backoff (see PresetActivation).
// Hooked, not called here: this file must stay loadable on its own (static
// analysis and other tools include it without WordPress's class loading).
add_action( 'plugins_loaded', array( 'WPMediaVerse\\Core\\PresetActivation', 'register' ), 1 );

// Activation.
register_activation_hook( __FILE__, array( 'WPMediaVerse\\Core\\Activator', 'activate' ) );

// Deactivation.
register_deactivation_hook( __FILE__, array( 'WPMediaVerse\\Core\\Deactivator', 'deactivate' ) );

// Bootstrap the plugin.
add_action( 'plugins_loaded', array( 'WPMediaVerse\\Core\\Plugin', 'init' ) );

// Daily: delete our own finished Action Scheduler rows past their retention.
add_action(
	'mvs_prune_logs',
	static function (): void {
		\WPMediaVerse\Core\Jobs::prune_history();
	}
);

// After an activation: queue again the state jobs a runner failed while MediaVerse was off.
add_action(
	'init',
	static function (): void {
		\WPMediaVerse\Core\Jobs::requeue_after_activation( \WPMediaVerse\Core\Activator::REQUEUE_TRANSIENT, \WPMediaVerse\Core\Deactivator::STATE_JOB_HOOKS );
	},
	20
);

// The follow-up run Core\Jobs::adopt_pending() queues when one run reaches its cap.
add_action(
	'mvs_adopt_pending_jobs',
	static function ( $hooks ): void {
		\WPMediaVerse\Core\Jobs::adopt_pending( (array) $hooks );
	}
);

// WP-CLI commands.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'mvs', 'WPMediaVerse\\CLI\\Commands' );
	WP_CLI::add_command( 'mvs cert', new \WPMediaVerse\Cert\CertCommand() );
}
