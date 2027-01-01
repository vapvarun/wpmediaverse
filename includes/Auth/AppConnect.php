<?php
/**
 * App-connect wiring — which door the MediaVerse mobile app walks through to
 * acquire its credential, per the Wbcom App Auth standard.
 *
 * The credential is always a WordPress core Application Password. This class
 * answers the SITE-level questions around acquiring one:
 *
 *   WHICH DOOR OWNS THIS SITE? One connect bridge per site. Many customer
 *   sites run BuddyNext alongside MediaVerse, and BuddyNext owns site auth
 *   there — its connect bridge carries the site's social providers and
 *   two-factor. So when BuddyNext is active, `bridge_info()` points the app
 *   at BN's bridge and MediaVerse registers its deep-link scheme into BN's
 *   allowlist, so a MediaVerse-app connection through BN's door may deliver
 *   the credential to `mediaverseapp://`. Standalone, MediaVerse deliberately
 *   has NO bridge of its own: core's authorize screen (repaired by
 *   `AppAuthorizeAccess`) runs the site's real login — including any second
 *   factor — which is the very thing a bridge exists to provide. The app
 *   never contains any of this logic; it reads the `auth` block on
 *   `/app/config` and goes where it is pointed.
 *
 *   WHICH SCHEMES? The custom URL schemes this site may hand a credential
 *   to. MediaVerse's own comes from `AppAuthorizeAccess::app_scheme()` (one
 *   white-label seam, not a second constant); sibling Wbcom apps join
 *   through the `mvs_app_connect_schemes` filter, mirroring the seam
 *   BuddyNext exposes for us.
 *
 *   RECONNECT REPLACES, ON OUR DOORS ONLY. Core's authorize screen mints a
 *   fresh row per approval and cannot be pre-empted, so a listener on
 *   `wp_create_application_password` prunes older rows carrying the same
 *   `app_id`. Core treats `app_id` as the APPLICATION's id, and a third-party
 *   app may send one fixed id from every device, so the listener acts only
 *   after a mint one of our doors marked (note_own_connect()): the
 *   credentials exchange, or core's authorize screen opened with a
 *   `success_url` on one of schemes(). Every other mint is left alone, and
 *   rows without an `app_id` (hand-created in the profile) are never touched.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Cross-plugin app-connect seams + the /app/config auth block.
 *
 * @since 2.3.0
 */
class AppConnect {

	/**
	 * Hook the seams. Registered unconditionally at boot — the BuddyNext
	 * filter is harmless when BN is absent, and unconditional registration
	 * is what makes plugin activation ORDER irrelevant.
	 */
	public static function init(): void {
		add_filter( 'buddynext_app_connect_schemes', array( self::class, 'join_buddynext_allowlist' ) );
		add_action( 'wp_authorize_application_password_request_errors', array( self::class, 'note_core_connect' ), 10, 3 );
		add_action( 'wp_create_application_password', array( self::class, 'forget_older_installs' ), 10, 2 );
	}

	/**
	 * Register the MediaVerse app's scheme with BuddyNext's connect bridge.
	 *
	 * @param mixed $schemes Schemes BN will hand credentials to — a filter
	 *                       value, so guarded rather than trusted.
	 * @return array
	 */
	public static function join_buddynext_allowlist( $schemes ): array {
		$schemes = is_array( $schemes ) ? $schemes : array();
		if ( ! AppCredentials::app_enabled() ) {
			return array_values( $schemes );
		}
		$schemes[] = AppAuthorizeAccess::app_scheme();

		return array_values( array_unique( array_filter( $schemes ) ) );
	}

	/**
	 * The schemes THIS site's MediaVerse flows may hand a credential to.
	 *
	 * @return string[]
	 */
	public static function schemes(): array {
		/**
		 * Filter the custom URL schemes the MediaVerse app-connect flow may
		 * deliver a credential to. Every scheme here can RECEIVE an
		 * Application Password — add a scheme only for an app you ship,
		 * never a wildcard.
		 *
		 * @since 2.3.0
		 *
		 * @param string[] $schemes Allowed schemes.
		 */
		$schemes = (array) apply_filters(
			'mvs_app_connect_schemes',
			array( AppAuthorizeAccess::app_scheme() )
		);

		return array_values( array_filter( array_map( 'strval', $schemes ) ) );
	}

	/**
	 * Which bridge serves this site, per the one-door rule.
	 *
	 * Keys: owner, connect_url, connect_schemes. Typed loosely because the
	 * value passes through a filter and callers must not trust its shape.
	 *
	 * @return array<string, mixed>
	 */
	public static function bridge_info(): array {
		// BuddyNext running (the family rule) with the app-connect service.
		if ( defined( 'BUDDYNEXT_VERSION' ) && method_exists( '\BuddyNext\App\AppConnectService', 'connect_url' ) && method_exists( '\BuddyNext\App\AppConnectService', 'schemes' ) ) {
			$info = array(
				'owner'           => 'buddynext',
				'connect_url'     => (string) \BuddyNext\App\AppConnectService::connect_url(),
				'connect_schemes' => (array) \BuddyNext\App\AppConnectService::schemes(),
			);
		} else {
			// No MediaVerse bridge, by decision: standalone sites use core's
			// repaired authorize screen or the credentials exchange. An empty
			// connect_url is how the app learns to route through those.
			$info = array(
				'owner'           => 'wpmediaverse',
				'connect_url'     => '',
				'connect_schemes' => self::schemes(),
			);
		}

		/**
		 * Filter the resolved app-connect bridge for this site.
		 *
		 * Tests use it to simulate the BuddyNext-active path; a site with an
		 * unusual auth topology can point the app at its own door.
		 *
		 * @since 2.3.0
		 *
		 * @param array $info { owner, connect_url, connect_schemes }.
		 */
		return (array) apply_filters( 'mvs_app_connect_bridge', $info );
	}

	/**
	 * The `auth` block published on `GET /app/config` — the standard shape
	 * every Wbcom product advertises, so ONE app-side reader serves the
	 * whole fleet.
	 *
	 * `social_providers` is always empty: MediaVerse has no social login
	 * system of its own; on combined sites the bridge (BuddyNext's) carries
	 * the site's providers behind its own login page. `twofactor` is false
	 * because the credentials exchange cannot complete an inline second
	 * factor — a 2FA site answers 409 there and the app falls back to the
	 * interactive flow.
	 *
	 * @return array
	 */
	public static function auth_block(): array {
		$bridge = self::bridge_info();

		return array(
			'social_providers'        => array(),
			'twofactor'               => false,
			// MediaVerse has no REST registration route of its own; the
			// site-level toggle is the truth the app can act on (it opens
			// the site's own registration page in the browser).
			'register'                => (bool) get_option( 'users_can_register' ),
			// Whether the password form will be answered: the same reader the route uses (owner switch and the app
			// switch) and the secure connection it needs. Off closes only the form; the approval screen still works.
			'password'                => AppCredentials::is_enabled() && wp_is_application_passwords_available(),
			'app_passwords_available' => wp_is_application_passwords_available(),
			'connect_url'             => (string) ( $bridge['connect_url'] ?? '' ),
			'connect_schemes'         => array_values( (array) ( $bridge['connect_schemes'] ?? array() ) ),
		);
	}

	/**
	 * Mark that one of our doors is about to mint a credential for this install.
	 *
	 * Only our apps send a per-install `app_id`, so only a marked mint replaces older rows. Lives 15 minutes, long
	 * enough for a member to finish the authorize screen.
	 *
	 * @since 2.8.2
	 *
	 * @param int    $user_id Member.
	 * @param string $app_id  The install's app_id; ignored unless it is a UUID.
	 */
	public static function note_own_connect( int $user_id, string $app_id ): void {
		if ( $user_id > 0 && wp_is_uuid( $app_id ) ) {
			set_transient( self::connect_key( $user_id, $app_id ), 1, 15 * MINUTE_IN_SECONDS );
		}
	}

	/**
	 * Core's authorize screen: mark the mint when it will hand the credential to one of our app schemes, or refuse it
	 * while the app is off.
	 *
	 * @since 2.8.2
	 *
	 * @param \WP_Error           $error   Errors core found in the request.
	 * @param array<string,mixed> $request The authorize request (app_name, app_id, success_url, reject_url).
	 * @param \WP_User            $user    The member authorizing the app.
	 */
	public static function note_core_connect( $error, $request, $user ): void {
		if ( ! $user instanceof \WP_User || ( $error instanceof \WP_Error && $error->has_errors() ) || ! is_array( $request ) ) {
			return;
		}
		$scheme = (string) wp_parse_url( (string) ( $request['success_url'] ?? '' ), PHP_URL_SCHEME );
		if ( '' !== $scheme && in_array( strtolower( $scheme ), array_map( 'strtolower', self::schemes() ), true ) ) {
			if ( ! AppCredentials::app_enabled() ) {
				if ( $error instanceof \WP_Error ) {
					$error->add( 'mvs_app_not_enabled', AppCredentials::not_enabled_message() );
				}
				return;
			}
			self::note_own_connect( (int) $user->ID, (string) ( $request['app_id'] ?? '' ) );
		}
	}

	/**
	 * Transient key marking an expected mint from one of our doors.
	 *
	 * @param int    $user_id Member.
	 * @param string $app_id  The install's app_id.
	 * @return string
	 */
	private static function connect_key( int $user_id, string $app_id ): string {
		return 'mvs_app_connect_' . md5( $user_id . '|' . strtolower( $app_id ) );
	}

	/**
	 * After a mint one of our doors marked, drop OLDER credential rows carrying the same app_id.
	 *
	 * Keyed on `app_id` so this only ever forgets the same install
	 * reconnecting, never another device. An unmarked mint (another app's)
	 * is left alone, and the mark is consumed.
	 *
	 * @param int                  $user_id  Member the credential was minted for.
	 * @param array<string, mixed> $new_item The row core just created (uuid, app_id, ...).
	 */
	public static function forget_older_installs( $user_id, $new_item ): void {
		$app_id   = isset( $new_item['app_id'] ) ? (string) $new_item['app_id'] : '';
		$new_uuid = isset( $new_item['uuid'] ) ? (string) $new_item['uuid'] : '';

		if ( '' === $app_id || '' === $new_uuid ) {
			return;
		}

		$key = self::connect_key( (int) $user_id, $app_id );
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );

		foreach ( \WP_Application_Passwords::get_user_application_passwords( (int) $user_id ) as $existing ) {
			if ( $app_id === $existing['app_id'] && $new_uuid !== $existing['uuid'] ) {
				\WP_Application_Passwords::delete_application_password( (int) $user_id, $existing['uuid'] );
			}
		}
	}
}
