<?php
/**
 * Native push notifications — the plugin's half.
 *
 * MediaVerse owns the device tokens and fires ONE dispatch signal when a member
 * gets a notification. It does NOT talk to FCM or APNs itself: the credentials
 * and platform SDKs belong to a delivery integration (the app's backend), which
 * hooks `mvs_push_send` and does the actual sending. So this class is the seam —
 * store tokens, and hand a delivery layer the "who + what" on every notification.
 *
 * @package WPMediaVerse
 * @since   2.4.0
 */

namespace WPMediaVerse\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Device-token store + notification->push dispatch.
 *
 * @since 2.4.0
 */
class PushService {

	/**
	 * Platforms a token may register for.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	private const PLATFORMS = array( 'ios', 'android', 'web' );

	/**
	 * The `app_id` the MediaVerse app registers with (owner decisions 1 and 8, 2026-12-20). A device row names
	 * the app it belongs to, so a member with two of our apps is never pushed the same event twice.
	 *
	 * @since 2.8.2
	 */
	public const APP_ID = 'mediaverse';

	/**
	 * Hook the dispatch onto notification creation.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function register(): void {
		add_action( 'mvs_notification_created', array( $this, 'dispatch' ), 10, 8 );
		// Decision 8: the host (BuddyNext names this source `mediaverse`) asks whether our app reaches the member.
		add_filter( 'mediaverse_app_reaches_user', fn( $reaches, $user_id ) => (bool) $reaches || $this->member_has_app( (int) $user_id ), 10, 2 );
	}

	/**
	 * The device-tokens table name.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'mvs_device_tokens';
	}

	/**
	 * The longest device token the store will accept (matches the column).
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const MAX_TOKEN = 255;

	/**
	 * Register (or refresh) a device token for a member.
	 *
	 * A token already registered to a DIFFERENT member is REFUSED, not moved:
	 * re-pointing it would redirect that member's device to someone else's
	 * notifications and silence their own — a hijack, given the token can leak
	 * through logs, crash reports or a shared device. A device that genuinely
	 * changes hands is issued a fresh OS token, so this never blocks a real
	 * re-registration. The same member re-registering just refreshes the row.
	 *
	 * `$app_id` names the app the device belongs to (`mediaverse` for ours); a member keeps one row per device,
	 * so registering a second phone never removes the first.
	 *
	 * @since 2.4.0
	 * @since 2.8.2 Added $app_id.
	 *
	 * @param int    $user_id  Owner.
	 * @param string $platform ios|android|web.
	 * @param string $token    Opaque device token.
	 * @param string $app_id   The app's name, a slug of at most 36 characters; anything else is stored as unknown.
	 * @return bool True on success.
	 */
	public function register_token( int $user_id, string $platform, string $token, string $app_id = '' ): bool {
		global $wpdb;

		$platform = in_array( $platform, self::PLATFORMS, true ) ? $platform : '';
		$token    = trim( $token );

		// Reject rather than silently truncate to the column width — a truncated
		// token stores fine, returns success, and then never receives a push.
		if ( $user_id <= 0 || '' === $platform || '' === $token || strlen( $token ) > self::MAX_TOKEN ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- table name is code-controlled; value is prepared.
		$owner = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT user_id FROM ' . $this->table() . ' WHERE token = %s', $token )
		);

		if ( $owner > 0 && $owner !== $user_id ) {
			return false;
		}

		$app_id = sanitize_key( $app_id );
		$app_id = strlen( $app_id ) <= 36 ? $app_id : '';

		$now = current_time( 'mysql', true );
		// A register without an app id keeps the row's existing one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- table name is code-controlled; values are prepared.
		$ok = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO ' . $this->table() . ' (user_id, platform, token, app_id, created_at, updated_at)
				 VALUES (%d, %s, %s, NULLIF(%s, \'\'), %s, %s)
				 ON DUPLICATE KEY UPDATE platform = VALUES(platform), app_id = COALESCE(VALUES(app_id), app_id), updated_at = VALUES(updated_at)',
				$user_id,
				$platform,
				$token,
				(string) $app_id,
				$now,
				$now
			)
		);

		return false !== $ok;
	}

	/**
	 * Remove one of a member's OWN device tokens (logout / uninstall).
	 *
	 * Scoped to the owner: deleting by token alone let any member delete another
	 * member's token (silencing their pushes) and turned the return value into a
	 * token-existence oracle. A caller may only remove a token registered to
	 * themselves.
	 *
	 * @since 2.4.0
	 *
	 * @param int    $user_id Owner making the request.
	 * @param string $token   Device token.
	 * @return bool True when a row was removed.
	 */
	public function unregister_token( int $user_id, string $token ): bool {
		global $wpdb;

		$token = trim( $token );
		if ( $user_id <= 0 || '' === $token ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->delete(
			$this->table(),
			array(
				'token'   => $token,
				'user_id' => $user_id,
			),
			array( '%s', '%d' )
		);
	}

	/**
	 * Whether MediaVerse pushes to the member's MediaVerse app: the app is on, something delivers, and a device is
	 * registered (decision 8, 2026-12-20).
	 *
	 * When true, MediaVerse pushes the event to that app and a host (BuddyNext) must not push it to its own app as
	 * well; when false the host's app is the one to reach. The contract payload carries the same answer as
	 * `product_app`.
	 *
	 * @since 2.8.2
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public function member_has_app( int $user_id ): bool {
		// Off, or with nothing delivering (Pro gone, old device rows left), the app reaches nobody: the host must push.
		return \WPMediaVerse\Auth\AppCredentials::app_enabled() && has_action( 'mvs_push_send' ) && array() !== $this->tokens_for( $user_id );
	}

	/**
	 * The member's MediaVerse app devices (platform + token).
	 *
	 * @since 2.4.0
	 * @since 2.8.2 Only devices of the MediaVerse app itself.
	 *
	 * @param int $user_id Member.
	 * @return array<int,array{platform:string,token:string}>
	 */
	public function tokens_for( int $user_id ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- table name is code-controlled; value is prepared.
		$rows = $wpdb->get_results(
			// Only this product's own app: a row without an app id predates 2.8.2, when only our app registered here.
			$wpdb->prepare( 'SELECT platform, token FROM ' . $this->table() . ' WHERE user_id = %d AND ( app_id IS NULL OR app_id = %s )', $user_id, self::APP_ID ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Hand the delivery layer a push to send when a member is notified.
	 *
	 * Fires `mvs_push_send( int $user_id, array $tokens, array $payload )`. No
	 * listener, no tokens, or a muted type → a clean no-op. The message/link come
	 * pre-rendered from `NotificationService::build_message_and_link()`, so a push
	 * and the in-app notification always say the same thing.
	 *
	 * @since 2.4.0
	 *
	 * @param int    $notification_id Notification row id.
	 * @param int    $user_id         Recipient.
	 * @param string $type            Notification type (new_follower, reaction, …).
	 * @param int    $actor_id        Who triggered it.
	 * @param int    $media_id        Related media, if any.
	 * @param string $message         Rendered message.
	 * @param string $link            Deep link.
	 * @param int    $object_id       The row's object slot: the conversation for new_message (2.8.2).
	 * @return void
	 */
	public function dispatch( $notification_id, $user_id, $type, $actor_id, $media_id, $message, $link, $object_id = 0 ): void {
		if ( ! \WPMediaVerse\Auth\AppCredentials::app_enabled() ) {
			return;
		}

		$user_id = (int) $user_id;
		$type    = (string) $type;

		/**
		 * Whether a push should be sent for this notification type to this user.
		 *
		 * The seam for per-type mute preferences (a client toggling off 'reaction'
		 * pushes). Default true — every notification pushes unless something opts
		 * it out.
		 *
		 * @since 2.4.0
		 *
		 * @param bool   $send    Whether to send.
		 * @param int    $user_id Recipient.
		 * @param string $type    Notification type.
		 */
		if ( ! (bool) apply_filters( 'mvs_push_should_send', true, $user_id, $type ) ) {
			return;
		}

		$tokens = $this->tokens_for( $user_id );
		if ( empty( $tokens ) ) {
			return;
		}

		$payload = array(
			'notification_id' => (int) $notification_id,
			'type'            => $type,
			'message'         => (string) $message,
			'link'            => (string) $link,
			'media_id'        => (int) $media_id,
			'actor_id'        => (int) $actor_id,
			// 2.8.2: where the push leads on the website, and which community sent it (a member can be signed in
			// to several), so the app opens the right site and screen.
			'url'             => (string) $link,
			'site'            => home_url(),
		);
		if ( 'new_message' === $type && (int) $object_id > 0 ) {
			$payload['conversation_id'] = (int) $object_id;
		}

		/**
		 * Deliver a push to a member's devices.
		 *
		 * A delivery integration (the app backend, holding the FCM/APNs
		 * credentials) hooks this and sends. MediaVerse never sends itself.
		 *
		 * @since 2.4.0
		 *
		 * @param int   $user_id Recipient.
		 * @param array $tokens  [ [ platform, token ], … ] for this user.
		 * @param array $payload Notification payload (type/message/link/…).
		 */
		do_action( 'mvs_push_send', $user_id, $tokens, $payload );
	}
}
