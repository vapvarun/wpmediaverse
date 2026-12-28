<?php
/**
 * BuddyNext / community notification contract.
 *
 * A host community plugin (BuddyNext) is a display + push layer, never a
 * second copy of this plugin's own rules: the payload is built ONCE, from the
 * SAME message/link NotificationService already renders for its own bell and
 * for `mvs_notification_created`'s existing 6th/7th arguments, and visibility
 * answers through the SAME `PrivacyService::can_view()` every other privacy
 * decision in this plugin goes through — never a second access rule.
 *
 * Four of this plugin's own types are a HOST's screen, not this plugin's:
 * follows, media comments, favorites and direct messages already have their
 * own first-class surface in a community plugin, so the host tells this
 * plugin to skip creating its own copy (`mvs_should_send_notification`) and
 * sends its own bell row + email + push. Only DECLARED types carry a
 * payload, and those four are not declared, so a host that forgets the skip
 * filter still cannot get a double notification from the contract side.
 *
 * @package    WPMediaVerse
 * @subpackage Social
 * @since      2.6.0
 */

namespace WPMediaVerse\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the shared community-notification payload and registers the three
 * remaining contract seams (types, visibility, removal).
 */
final class CommunityNotificationContract {

	/**
	 * Bell object type for a WPMediaVerse media item.
	 */
	private const OBJECT_TYPE = 'media';

	/**
	 * Register the three contract seams a host needs beyond the payload
	 * itself (which NotificationService builds inline via self::payload()).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'mvs_community_notification_types', array( __CLASS__, 'declare_types' ) );
		add_filter( 'mvs_community_notification_types', array( __CLASS__, 'email_flags' ), 99 );
		add_filter( 'mvs_community_notification_visible', array( __CLASS__, 'filter_visible' ), 10, 3 );
		add_action(
			'mvs_media_deleted',
			static function ( $media_id ): void {
				$media_id = (int) $media_id;
				if ( $media_id > 0 ) {
					/**
					 * Fires when a notification object is gone for good, so a host can drop its copies.
					 *
					 * Fired on mvs_media_deleted (permanent delete only).
					 *
					 * @since 2.6.0
					 *
					 * @param string $object_type Object type ('media').
					 * @param int    $object_id   Media ID.
					 */
					do_action( 'mvs_community_notification_removed', self::OBJECT_TYPE, $media_id );
				}
			},
			10,
			1
		);
	}

	/**
	 * Build the contract payload for one notification, or `array()` when it
	 * is not community-notification material: no real recipient, the
	 * recipient acting on themselves, a type a host already owns, or one
	 * with no message/destination to show (`report_resolved` has neither —
	 * it names no media and links nowhere a host's bell could deep-link to,
	 * so it is a plugin-native-only notification and never declared below).
	 *
	 * @since 2.6.0
	 *
	 * @param int    $notification_id This plugin's own notification row id.
	 * @param int    $user_id         Recipient user id.
	 * @param string $type            Notification type.
	 * @param int    $actor_id        User who triggered it, 0 for the site itself (a moderator's decision names nobody).
	 * @param int    $media_id        Related media id (0 if none).
	 * @param string $message         Rendered message (NotificationService::build_message_and_link()).
	 * @param string $link            Rendered deep link (same builder).
	 * @param string $message_grouped The same message with the actor as "{actor} and {others}".
	 * @param int    $comment_id      The comment this event is (a reply, a mention), 0 for none.
	 * @param string $message_single  The same message with the actor as "{actor}".
	 * @return array<string,mixed>
	 */
	public static function payload( int $notification_id, int $user_id, string $type, int $actor_id, int $media_id, string $message, string $link, string $message_grouped = '', int $comment_id = 0, string $message_single = '' ): array {
		if ( $user_id <= 0 || $actor_id === $user_id ) {
			return array();
		}

		// Only a declared type is sent: the declaration is the host's settings
		// switch, so an undeclared type (Pro competitions, documents) would
		// otherwise reach the bell with no switch and, for competitions, with a
		// competition id in the media slot. The host-owned types are simply not
		// declared.
		$type = sanitize_key( $type );
		/**
		 * Filters the notification types MediaVerse declares to a community host.
		 *
		 * Each entry is slug => { label, description, default_on }, so the host can list one switch per type.
		 *
		 * @since 2.6.0
		 *
		 * @param array $types Default empty; MediaVerse adds its own.
		 */
		$declared = (array) apply_filters( 'mvs_community_notification_types', array() );
		if ( '' === $type || ! isset( $declared[ $type ] ) ) {
			return array();
		}

		$message = trim( wp_strip_all_tags( $message ) );
		$link    = trim( $link );
		if ( '' === $message || '' === $link ) {
			return array();
		}

		$payload = array(
			'recipient_id'    => $user_id,
			'type'            => $type,
			'actor_id'        => $actor_id,
			'object_type'     => $media_id > 0 ? self::OBJECT_TYPE : '',
			'object_id'       => $media_id,
			'message'         => $message,
			'url'             => $link,
			'context'         => $media_id > 0 ? array(
				'type' => self::OBJECT_TYPE,
				'id'   => $media_id,
			) : array(),
			'notification_id' => $notification_id,
			// Decision 8 (2.8.2): true when the member has the MediaVerse app, which MediaVerse pushes this event to
			// itself; the host then sends no push of its own, so the member never gets it twice.
			'product_app'     => \WPMediaVerse\Core\Plugin::container()->get( 'push' )->member_has_app( $user_id ),
		);

		// The event is a comment inside the media row: the host asks about it per
		// event (filter_visible), so a deleted reply leaves the bell. Since 2.8.1.
		$comment = $comment_id > 0 ? get_comment( $comment_id ) : null;
		if ( $comment && CommentService::COMMENT_TYPE === $comment->comment_type ) {
			$payload['item_type'] = 'comment';
			$payload['item_id']   = $comment_id;
		}

		// Fifty reactions on one photo are one row ("Aisha and 49 others reacted
		// to Sunset"), not fifty: one group per media item and type.
		if ( $media_id > 0 && $actor_id > 0 && '' !== trim( $message_grouped ) ) {
			$payload['group_key']       = $type . '_' . $media_id;
			$payload['message_grouped'] = trim( wp_strip_all_tags( $message_grouped ) );
			$payload['message_single']  = trim( wp_strip_all_tags( $message_single ) );
		}

		return $payload;
	}

	/**
	 * Declare the types this plugin sends through the contract. Only types
	 * that actually reach payload() with a real message + link — see the
	 * docblock on payload() for why `report_resolved` is not here.
	 *
	 * @param array<string,array<string,mixed>> $types Existing declared types.
	 * @return array<string,array<string,mixed>>
	 */
	public static function declare_types( array $types ): array {
		$types['media_reaction'] = array(
			'label'       => __( 'Reactions to your media', 'wpmediaverse' ),
			'description' => __( 'Someone reacted to a photo, video or audio clip you shared.', 'wpmediaverse' ),
			'default_on'  => true,
		);
		$types['comment_reply']  = array(
			'label'       => __( 'Replies to your comments', 'wpmediaverse' ),
			'description' => __( 'Someone replied to a comment you left on a media item.', 'wpmediaverse' ),
			'default_on'  => true,
		);
		$types['media_mention']  = array(
			'label'       => __( 'Mentions', 'wpmediaverse' ),
			'description' => __( 'Someone mentioned you in a comment on a media item.', 'wpmediaverse' ),
			'default_on'  => true,
		);
		return $types;
	}

	/**
	 * Tell the host which declared types to email. A type the owner can email
	 * about (Settings > Emails) and that the host owns is never emailed by this
	 * plugin on a host's site, so the host has to send it, and only while the
	 * owner's switch is on. A type this plugin emails itself (`host_owned`
	 * false) stays off here, or the member would get two. A declaration that
	 * already says `email` keeps its own answer.
	 *
	 * @since 2.8.1
	 *
	 * @param array<string,array<string,mixed>> $types Declared types.
	 * @return array<string,array<string,mixed>>
	 */
	public static function email_flags( array $types ): array {
		$emails = \WPMediaVerse\Services\EmailService::types();
		foreach ( $types as $slug => $type ) {
			if ( is_array( $type ) && ! isset( $type['email'] ) && isset( $emails[ $slug ] ) ) {
				$types[ $slug ]['email'] = \WPMediaVerse\Services\EmailService::host_owns( (string) $slug )
					&& \WPMediaVerse\Services\EmailService::is_type_on( (string) $slug );
			}
		}
		return $types;
	}

	/**
	 * Answer visibility per bell page: the SAME `PrivacyService::can_view()`
	 * check every other privacy decision in this plugin goes through — never
	 * a second rule for the community bell. Bounded to a bell page (~20
	 * rows, per the contract), matching the one-call-per-row shape
	 * `PrivacyService` already caches internally per request.
	 *
	 * @param array<int|string,bool>                $visible Answer so far (every key true).
	 * @param int                                   $viewer_id Viewer reading their bell.
	 * @param array<int|string,array<string,mixed>> $targets Rows to answer for.
	 * @return array<int|string,bool>
	 */
	public static function filter_visible( array $visible, int $viewer_id, array $targets ): array {
		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		if ( ! is_object( $privacy ) || ! method_exists( $privacy, 'can_view' ) ) {
			return $visible;
		}

		foreach ( $targets as $key => $target ) {
			$type = (string) ( $target['object_type'] ?? '' );
			$id   = (int) ( $target['object_id'] ?? 0 );
			if ( 'comment' === $type ) {
				// One event in a row: gone once the comment is deleted, unapproved or its media hidden.
				$comment         = $id > 0 ? get_comment( $id ) : null;
				$media_id        = $comment && CommentService::COMMENT_TYPE === $comment->comment_type && '1' === (string) $comment->comment_approved
					? CommentService::comment_media_id( $id )
					: 0;
				$visible[ $key ] = $media_id > 0 && $privacy->can_view( $media_id, $viewer_id );
			} elseif ( self::OBJECT_TYPE === $type ) {
				$visible[ $key ] = $id > 0 && $privacy->can_view( $id, $viewer_id );
			}
		}

		return $visible;
	}
}
