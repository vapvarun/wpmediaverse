<?php
/**
 * Trade a member's ordinary WordPress login for an Application Password.
 *
 * WordPress core will not do this exchange: its Basic auth handler validates
 * against stored application passwords ONLY, so the core route that mints one
 * already requires one, and every core path to a member's FIRST credential
 * runs through a wp-admin screen under cookie auth. Members have a WordPress
 * password and expect to type it — this route is what lets them.
 *
 * NOT a second authentication system. `wp_authenticate()` does the actual
 * authentication, exactly as wp-login.php does, so every `authenticate`
 * filter on the site still runs. This class only decides what to hand back
 * once core has said yes — and it refuses to hand anything to a suspended
 * member (`RestGuards::deny_if_suspended`), because a login gate cannot
 * revoke a credential the member would then hold.
 *
 * THE RISK, STATED PLAINLY: this route accepts a real account password,
 * which makes it a brute-force oracle in a way wp-login.php is not (that
 * page inherits whatever protection the site has installed). It is
 * therefore TLS-gated, rate-limited per IP AND per username before any
 * credential is read (failures only — an honest member's typo is cleared on
 * success), uniform in its failure message so it cannot enumerate accounts,
 * off when the owner turns it off, and silent about the password in every
 * log and error path.
 *
 * Ported from the Learnomy implementation of the Wbcom App Auth standard.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Auth;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_User;
use WPMediaVerse\REST\RestGuards;

/**
 * The credentials-for-app-password exchange.
 *
 * @since 2.3.0
 */
class AppCredentials {

	/**
	 * Failed attempts allowed for one typed login before lockout.
	 */
	private const MAX_FAILURES = 5;

	/**
	 * Failed attempts allowed for one address before lockout: more, because members share addresses.
	 */
	private const MAX_IP_FAILURES = 30;

	/**
	 * Failure-count window (and lockout length) in seconds.
	 */
	private const FAILURE_WINDOW = 15 * MINUTE_IN_SECONDS;

	/**
	 * Error codes that mean "those credentials were wrong".
	 *
	 * Anything else from `wp_authenticate()` means the site rejected the
	 * sign-in for its OWN reason — a second factor, a security plugin — which
	 * is a different answer and gets a different status. Collapsed so the
	 * response cannot answer "does this account exist?".
	 */
	private const CREDENTIAL_FAILURE_CODES = array(
		'invalid_username',
		'invalid_email',
		'incorrect_password',
		'authentication_failed',
	);

	/**
	 * May the MediaVerse app connect to this site at all?
	 *
	 * Every app is Pro-only (owner rule, 2026-12-20). This fails closed: Free alone answers false, and Pro answers
	 * true while Pro is active and its licence is valid. A licence past its saved date stays on for 7 days while
	 * the store has not answered; expired, disabled or invalid turns it off at once. `/app/config` reports it as
	 * `app_enabled`, and exchange() refuses sign-in when it is false.
	 *
	 * @since 2.8.2
	 */
	public static function app_enabled(): bool {
		/**
		 * May the MediaVerse app connect to this site?
		 *
		 * Fails closed: the app opens only on `=== true`.
		 *
		 * @since 2.8.2
		 *
		 * @param bool $enabled Whether the app may connect.
		 */
		return true === apply_filters( 'mvs_app_enabled', false );
	}

	/**
	 * What every sign-in door says while the app is off.
	 *
	 * @since 2.8.2
	 */
	public static function not_enabled_message(): string {
		return __( 'The app is not turned on for this community. Ask the site owner.', 'wpmediaverse' );
	}

	/**
	 * Stop auth cookies for the rest of a request an application password signed in, so an app key (through
	 * core's own /wp/v2/users/me password change, say) never becomes a website session. Named, at the last
	 * priority, so no other filter or temporary stop takes it off.
	 *
	 * @return bool Always false.
	 */
	public static function block_auth_cookies(): bool {
		return false;
	}

	/**
	 * Is the credentials exchange available on this site?
	 *
	 * Owner switch, default ON. An owner running 2FA will want every member
	 * on the interactive flow, and turning this off is how they say so.
	 */
	public static function is_enabled(): bool {
		// The app itself must be on (Pro, valid licence): the same rule `/app/config` advertises as `app_enabled`.
		$on = self::app_enabled() && (bool) get_option( 'mvs_app_password_login', true );

		/**
		 * Filter whether members may exchange a WordPress password for an
		 * Application Password.
		 *
		 * @since 2.3.0
		 *
		 * @param bool $on Whether the exchange is available.
		 */
		return (bool) apply_filters( 'mvs_app_password_login_enabled', $on );
	}

	/**
	 * Exchange credentials for an Application Password.
	 *
	 * @param string $username Username or email.
	 * @param string $password The member's account password.
	 * @param string $app_name Label shown in the member's profile.
	 * @param string $app_id   Stable per-install id; `AppConnect`'s pruner
	 *                         keys reconnect-replacement on it.
	 * @return array{user_login:string,password:string,app_id:string,app_password:array{password:string,uuid:string,name:string,username:string}}|WP_Error
	 */
	public static function exchange( string $username, string $password, string $app_name, string $app_id ) {
		if ( ! self::app_enabled() ) {
			return new WP_Error(
				'mvs_app_not_enabled',
				self::not_enabled_message(),
				array( 'status' => 403 )
			);
		}

		if ( ! self::is_enabled() ) {
			return new WP_Error(
				'mvs_app_passwords_off',
				__( 'This site has turned off app login. Ask the site owner to enable it.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		// Core refuses to issue Application Passwords without TLS, and so
		// must we: this request carries the real account password. A local
		// dev environment is the documented exception, and it is core's own.
		if ( ! wp_is_application_passwords_available() ) {
			return new WP_Error(
				'mvs_app_passwords_off',
				__( 'This site cannot issue app passwords. It needs a secure (https) connection.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		// The field takes the account password only, as on wp-login.php. Inside a REST request core
		// would also accept an application password here, so a leaked key could mint a new one that
		// outlives its own revoke.
		add_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
		// Only the typed password may pass here: a browser's login cookie never mints an app password.
		$cookie = remove_filter( 'authenticate', 'wp_authenticate_cookie', 30 );
		try {
			$user = wp_authenticate( $username, $password );
		} finally {
			remove_filter( 'application_password_is_api_request', '__return_false', PHP_INT_MAX );
			if ( $cookie ) {
				add_filter( 'authenticate', 'wp_authenticate_cookie', 30, 3 );
			}
		}

		if ( is_wp_error( $user ) ) {
			return self::translate_auth_error( $user );
		}

		if ( ! $user instanceof WP_User ) {
			return self::login_failed();
		}

		// `wp_authenticate()` does not log anyone in, but a site's own
		// filters may have primed a session. The app is a stateless client;
		// the credential it gets back IS the session.
		wp_clear_auth_cookie();

		// A suspended member must not mint. The REST write guards would stop
		// their writes anyway, but handing a suspended member a fresh live
		// credential is the wrong answer on its face. A member whose account is
		// only waiting to be deleted signs in: that is how they cancel it.
		$suspended = RestGuards::deny_if_suspended( (int) $user->ID, true );
		if ( $suspended instanceof WP_Error ) {
			return $suspended;
		}

		// A password is one factor. A member who set up a second one goes through core's authorize screen, where
		// their two-factor plugin runs; minting here would walk them past it. Not a failed attempt: the password
		// was right.
		if ( self::requires_interactive( $user ) ) {
			return self::second_factor_error();
		}

		if ( ! wp_is_application_passwords_available_for_user( $user ) ) {
			return new WP_Error(
				'mvs_app_passwords_off',
				__( 'App login is not available for this account.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		// This door is ours, so the mint replaces the install's older rows:
		// AppConnect::forget_older_installs() acts only on a marked mint.
		AppConnect::note_own_connect( (int) $user->ID, $app_id );
		$created = \WP_Application_Passwords::create_new_application_password(
			$user->ID,
			array(
				'name'   => $app_name,
				'app_id' => $app_id,
			)
		);

		if ( is_wp_error( $created ) ) {
			return new WP_Error(
				'mvs_app_passwords_off',
				__( 'This site could not issue an app password. Ask the site owner to check their settings.', 'wpmediaverse' ),
				array( 'status' => 403 )
			);
		}

		/**
		 * Fires after a member exchanges their password for an app
		 * credential. The credential itself is deliberately NOT passed.
		 *
		 * @since 2.3.0
		 *
		 * @param int    $user_id  Member who signed in.
		 * @param string $app_id   Stable per-install id.
		 * @param string $app_name Label stored on the credential.
		 */
		do_action( 'mvs_app_credential_issued', $user->ID, $app_id, $app_name );

		return array(
			'user_login'   => $user->user_login,
			'password'     => $created[0],
			'app_id'       => $app_id,
			// The standard shape (wp-app-auth §2), which the shared kit login reads; the flat keys above stay for
			// apps built before it.
			'app_password' => array(
				'password' => $created[0],
				'uuid'     => (string) $created[1]['uuid'],
				'name'     => $app_name,
				'username' => $user->user_login,
			),
		);
	}

	/**
	 * Seconds this bucket (ip:… or user:…) stays locked out; 0 when it is not locked out.
	 *
	 * @since 2.8.0 Replaces is_locked_out(), so the 429 can say when to try again.
	 *
	 * @param string $bucket Bucket key.
	 */
	public static function lockout_seconds( string $bucket ): int {
		$data = get_transient( self::failure_key( $bucket ) );
		$max = str_starts_with( $bucket, 'ip:' ) ? self::MAX_IP_FAILURES : self::MAX_FAILURES;
		if ( ! is_array( $data ) || ( $data['count'] ?? 0 ) < $max ) {
			return 0;
		}
		return max( 0, self::FAILURE_WINDOW - ( time() - (int) ( $data['start'] ?? 0 ) ) );
	}

	/**
	 * Count a rejected CREDENTIAL against a bucket.
	 *
	 * Only wrong passwords count — a 2FA hand-off, a suspension or a
	 * disabled switch are all "your password was fine", and counting those
	 * would lock out members who did nothing wrong.
	 *
	 * @param string $bucket Bucket key.
	 */
	public static function record_failure( string $bucket ): void {
		$key  = self::failure_key( $bucket );
		$data = get_transient( $key );

		if ( ! is_array( $data ) || ( time() - (int) ( $data['start'] ?? 0 ) ) >= self::FAILURE_WINDOW ) {
			$data = array(
				'count' => 0,
				'start' => time(),
			);
		}

		++$data['count'];
		// ponytail: read-then-write, so a concurrent burst can pass the limit unless the site has a persistent object cache;
		// upgrade to an atomic counter (wp_cache_incr / one SQL increment) if that ever matters.
		set_transient( $key, $data, self::FAILURE_WINDOW );
	}

	/**
	 * An honest member who mistyped twice should not carry those failures.
	 *
	 * @param string $bucket Bucket key.
	 */
	public static function clear_failures( string $bucket ): void {
		delete_transient( self::failure_key( $bucket ) );
	}

	/**
	 * Transient key for a bucket's failure counter.
	 *
	 * @param string $bucket Bucket key.
	 */
	private static function failure_key( string $bucket ): string {
		return 'mvs_apw_fail_' . md5( $bucket );
	}

	/**
	 * Decide what a failed `wp_authenticate()` actually means.
	 *
	 * A wrong password and "this site wants a second factor" are different
	 * answers and must not collapse into one: reporting a 2FA block as a bad
	 * password sends the member round a failing loop; reporting it as
	 * success walks them past a factor the owner configured. Known
	 * credential codes become a uniform 401; everything else becomes a 409
	 * telling the app to hand off to the interactive flow, which CAN
	 * complete a second step.
	 *
	 * @param WP_Error $error The error `wp_authenticate()` returned.
	 * @return WP_Error
	 */
	private static function translate_auth_error( WP_Error $error ): WP_Error {
		foreach ( $error->get_error_codes() as $code ) {
			if ( in_array( $code, self::CREDENTIAL_FAILURE_CODES, true ) ) {
				// Uniform on purpose: `invalid_username` vs
				// `incorrect_password` is exactly the oracle that answers
				// "does this account exist?".
				return self::login_failed();
			}
		}

		return self::second_factor_error();
	}

	/**
	 * The one answer for a wrong login or password: telling them apart says whether an account exists.
	 *
	 * @since 2.8.3
	 */
	public static function login_failed(): WP_Error {
		return new WP_Error(
			'mvs_login_failed',
			__( 'The username or password you entered is incorrect.', 'wpmediaverse' ),
			array( 'status' => 401 )
		);
	}

	/**
	 * The 409 that sends the member to the website sign-in, which can complete a second step.
	 */
	private static function second_factor_error(): WP_Error {
		return new WP_Error(
			'mvs_second_factor',
			__( 'This site needs another step to sign you in. Use the WordPress approval screen instead.', 'wpmediaverse' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * Does this member sign in with a second factor? Administrators and editors always do (the website is where
	 * their second factor runs), as does anyone whose site hands sign-in to another plugin we cannot ask.
	 * BuddyNext, Two Factor, Wordfence Login Security and WP 2FA are read through their own APIs; any other plugin
	 * answers through the filter.
	 *
	 * @since 2.8.3
	 *
	 * @param WP_User $user The member whose password was right.
	 */
	private static function requires_interactive( WP_User $user ): bool {
		$owner  = (string) ( AppConnect::bridge_info()['owner'] ?? '' );
		$wanted = self::second_factor_wanted( $user );
		// BuddyNext answered, for this member, that they have no second factor.
		$bn_confirmed_none = is_callable( array( '\BuddyNext\Auth\TwoFactorService', 'is_enabled' ) ) && ! $wanted;
		// Fails closed: staff accounts, and a site where another plugin owns sign-in and cannot be asked.
		$needs = user_can( $user, 'manage_options' ) || user_can( $user, 'edit_others_posts' )
			|| ( 'wpmediaverse' !== $owner && ! ( 'buddynext' === $owner && $bn_confirmed_none ) )
			|| $wanted;

		/**
		 * Filter whether a member must sign in through the website (core's authorize screen) instead of the
		 * app's password form, e.g. because another plugin gives them a second factor.
		 *
		 * @since 2.8.3
		 *
		 * @param bool    $needs Whether the member has a second factor.
		 * @param WP_User $user  The member.
		 */
		return (bool) apply_filters( 'mvs_app_password_requires_interactive', $needs, $user );
	}

	/**
	 * Does a two-factor plugin on this site want a second step from this member, set up or required by role?
	 *
	 * Asked of every member, whoever owns the app bridge. Known: BuddyNext, Two Factor, Wordfence Login Security,
	 * WP 2FA, Solid Security, All-In-One Security, Shield, miniOrange and Loginizer (the last two site-wide). For any
	 * other plugin the owner uses the `mvs_app_password_requires_interactive` filter or turns password sign-in off. A plugin that
	 * throws when asked counts as yes.
	 *
	 * @since 2.8.3
	 *
	 * @param WP_User $user The member.
	 * @return bool
	 */
	private static function second_factor_wanted( WP_User $user ): bool {
		$id     = (int) $user->ID;
		// A plugin whose class is here but whose method is not (a version we do not know) is asked in vain: yes.
		$call   = static fn( array $cb, ...$args ): bool => class_exists( ltrim( $cb[0], '\\' ) ) && ( ! is_callable( $cb ) || (bool) call_user_func( $cb, ...$args ) );
		$checks = array(
			static fn(): bool => $call( array( '\BuddyNext\Auth\TwoFactorService', 'is_enabled' ), $id )
				|| $call( array( '\BuddyNext\Auth\TwoFactorService', 'is_required_for' ), $user ),
			static fn(): bool => $call( array( 'Two_Factor_Core', 'is_user_using_two_factor' ), $id ),
			static function () use ( $user ): bool {
				if ( ! class_exists( '\WordfenceLS\Controller_Users' ) ) {
					return false;
				}
				if ( ! is_callable( array( '\WordfenceLS\Controller_Users', 'shared' ) ) ) {
					return true;
				}
				$wf = call_user_func( array( '\WordfenceLS\Controller_Users', 'shared' ) );
				// Set up, or required for one of the member's roles and not set up yet; a version that cannot say counts as yes.
				return ! is_callable( array( $wf, 'has_2fa_active' ) ) || $wf->has_2fa_active( $user )
					|| ! is_callable( array( $wf, 'requires_2fa' ) ) || $wf->requires_2fa( $user );
			},
			static fn(): bool => $call( array( '\WP2FA\Admin\Helpers\User_Helper', 'is_user_using_two_factor' ), $id )
				|| $call( array( '\WP2FA\Admin\Helpers\User_Helper', 'is_enforced' ), $id, true ),
			static function () use ( $id ): bool {
				if ( ! is_callable( array( 'ITSEC_Two_Factor', 'get_instance' ) ) ) {
					return false;
				}
				$solid = call_user_func( array( 'ITSEC_Two_Factor', 'get_instance' ) );
				return (bool) $solid->is_user_using_two_factor( $id ) || (bool) $solid->user_requires_two_factor( $id );
			},
			static function () use ( $id ): bool {
				$tfa = $GLOBALS['simba_two_factor_authentication'] ?? null; // All-In-One Security and Simba's own plugin.
				return is_object( $tfa ) && $tfa->is_activated_for_user( $id )
					&& ( $tfa->is_activated_by_user( $id ) || $tfa->is_required_for_user( $id ) );
			},
			static function () use ( $user ): bool {
				if ( ! function_exists( 'shield_security_get_plugin' ) ) {
					return false;
				}
				// @phpstan-ignore-next-line Shield is optional; its function is unknown to the analyser.
				return (bool) shield_security_get_plugin()->getController()->comps->mfa->isSubjectToLoginIntent( $user );
			},
			// No per-member answer from these two: two-factor switched on for the site counts.
			static fn(): bool => defined( 'MO2F_VERSION' )
				&& ( 1 === (int) get_site_option( 'mo2f_activate_plugin', 1 ) || 1 === (int) get_site_option( 'mo2f_allow_user_optin' ) ),
			static fn(): bool => defined( 'LOGINIZER_VERSION' )
				&& array() !== array_filter( array_intersect_key( (array) get_option( 'loginizer_2fa', array() ), array_flip( array( '2fa_app', '2fa_email', '2fa_email_force', '2fa_passkey', 'question' ) ) ) ),
		);
		foreach ( $checks as $check ) {
			try {
				if ( $check() ) {
					return true;
				}
			} catch ( \Throwable $e ) {
				return true;
			}
		}
		return false;
	}
}
