<?php
/**
 * Member emails: a minimal set.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Emails a member about the few things they would otherwise miss while they
 * are away from the site: a photo battle invite, a document shared with them,
 * the outcome of their report, and (always) a confirmation that their account
 * is scheduled for deletion.
 *
 * One channel: it listens to the notifications MediaVerse already creates
 * (mvs_notification_created) and sends only the types the owner switched on
 * in Settings > General > Emails. A member turns all of it off with one "Email
 * me about activity" switch, or with the unsubscribe link in any email. From
 * is the site name and the admin email. Plain, translatable text; developers
 * change it with the mvs_email_subject / mvs_email_body filters.
 *
 * @since 2.6.0
 */
class EmailService {

	/** Notification type => the option that switches its email on ('1'). */
	public const TYPES = array(
		'battle_invite'   => 'mvs_email_battle_invite',
		'document_shared' => 'mvs_email_document_shared',
		'report_resolved' => 'mvs_email_report_outcome',
		'new_follower'    => 'mvs_email_new_follower',
		'media_comment'   => 'mvs_email_media_comment',
	);

	/**
	 * Emails a new site starts with switched on: the ones a member cannot learn about any other way, or that close
	 * a loop they opened. New follower stays bell-only. Written once by the fresh-install migration (Migrator v39),
	 * never read as a default, so an existing site keeps its own choices.
	 */
	public const NEW_SITE_ON = array( 'battle_invite', 'document_shared', 'report_resolved', 'media_comment' );

	/** User meta: 'off' when the member does not want activity emails. */
	public const MEMBER_META = 'mvs_email_activity';

	/**
	 * Hook the channel.
	 */
	public function init(): void {
		add_action( 'mvs_notification_created', array( $this, 'on_notification' ), 20, 8 );
		add_action( 'mvs_account_deletion_requested', array( $this, 'on_deletion_requested' ), 10, 2 );
		add_action( 'mvs_account_deletion_cancelled', array( $this, 'on_deletion_cancelled' ), 10, 1 );
		add_action( 'template_redirect', array( $this, 'maybe_unsubscribe' ), 1 );
	}

	/**
	 * Whether the owner switched on any member email type. When none is on,
	 * a member's activity-email switch would do nothing, so it is hidden.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function any_type_enabled(): bool {
		foreach ( array_keys( self::types() ) as $type ) {
			if ( ! self::host_owns( $type ) && self::is_type_on( $type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every member email the owner can switch, with its setting and default.
	 *
	 * The one list the Emails settings section renders and every send checks.
	 * Pro and other plugins add their emails through the filter; they then send
	 * with send_member_email() and get the owner switch, the member's
	 * unsubscribe and the From header for free.
	 *
	 * 'host_owned' (default true): a community host such as BuddyNext sends
	 * this email itself. Set it false for an email the host has no equivalent
	 * for, so it is still sent (and still switchable) on the host's sites.
	 *
	 * @since 2.6.2
	 *
	 * @return array<string, array{option:string, label:string, description:string, default:bool, host_owned?:bool}>
	 */
	public static function types(): array {
		$types = array(
			'battle_invite'   => array(
				'option'      => self::TYPES['battle_invite'],
				'label'       => __( 'Photo battle invites', 'wpmediaverse' ),
				'description' => __( 'Someone challenged the member to a battle (MediaVerse Pro).', 'wpmediaverse' ),
				'default'     => false,
			),
			'document_shared' => array(
				'option'      => self::TYPES['document_shared'],
				'label'       => __( 'Documents shared with a member', 'wpmediaverse' ),
				'description' => __( 'Someone shared a document with the member (MediaVerse Pro).', 'wpmediaverse' ),
				'default'     => false,
			),
			'report_resolved' => array(
				'option'      => self::TYPES['report_resolved'],
				'label'       => __( 'Report reviewed', 'wpmediaverse' ),
				'description' => __( 'A moderator resolved or dismissed a report the member filed. The email does not say what was decided.', 'wpmediaverse' ),
				'default'     => false,
			),
			'new_follower'    => array(
				'option'      => self::TYPES['new_follower'],
				'label'       => __( 'New follower', 'wpmediaverse' ),
				'description' => __( 'Someone started following the member.', 'wpmediaverse' ),
				'default'     => false,
			),
			'media_comment'   => array(
				'option'      => self::TYPES['media_comment'],
				'label'       => __( 'Comment on their media', 'wpmediaverse' ),
				'description' => __( 'Someone commented on a photo, video or file the member posted.', 'wpmediaverse' ),
				'default'     => false,
			),
		);

		/**
		 * Filters the member emails the owner can switch on or off.
		 *
		 * Each entry: `option` (the setting name), `label`, `description`, and
		 * `default` (true when the email is on until the owner turns it off).
		 *
		 * @since 2.6.2
		 *
		 * @param array<string, array> $types Type => definition.
		 */
		return (array) apply_filters( 'mvs_email_types', $types );
	}

	/**
	 * Whether an email type is switched on (its setting, else its default).
	 *
	 * @param string $type Email type.
	 * @return bool
	 */
	public static function is_type_on( string $type ): bool {
		$types = self::types();
		if ( empty( $types[ $type ]['option'] ) ) {
			return false;
		}
		return (bool) get_option( $types[ $type ]['option'], ! empty( $types[ $type ]['default'] ) );
	}

	/**
	 * Whether the community host sends this email type itself.
	 *
	 * @since 2.6.2
	 *
	 * @param string $type Email type.
	 * @return bool
	 */
	public static function host_owns( string $type ): bool {
		return self::host_sends() && false !== ( self::types()[ $type ]['host_owned'] ?? true );
	}

	/**
	 * Whether BuddyNext sends member emails for MediaVerse activity. MediaVerse
	 * is a core feature of BuddyNext, so on a BuddyNext site BuddyNext owns
	 * these emails and MediaVerse sends only when it runs on its own (owner
	 * decision 2026-10-02; one email per event, not two). Account deletion
	 * confirmations are not activity and are always sent.
	 *
	 * @since 2.6.1
	 * @return bool
	 */
	public static function host_sends(): bool {
		/** This filter is documented in includes/Core/Plugin.php */
		return (bool) apply_filters( 'mvs_buddynext_active', false );
	}

	/**
	 * Whether the owner switched a type's email on.
	 *
	 * @param string $type Notification type.
	 * @return bool
	 */
	public function type_enabled( string $type ): bool {
		return self::is_type_on( $type );
	}

	/**
	 * Send a member email by every rule: the owner's switch for its type, the
	 * member's unsubscribe, BuddyNext sending its own mail, the unsubscribe link
	 * and the site's From header.
	 *
	 * The door for plugins that email members (register the type through
	 * mvs_email_types first).
	 *
	 * @since 2.6.2
	 *
	 * @param int    $user_id Recipient.
	 * @param string $type    Registered email type.
	 * @param string $subject Subject.
	 * @param string $body    Plain-text body.
	 * @return bool Whether the email was sent.
	 */
	public function send_member_email( int $user_id, string $type, string $subject, string $body ): bool {
		if ( self::host_owns( $type ) || ! $this->type_enabled( $type ) || ! $this->member_wants( $user_id ) ) {
			return false;
		}
		return $this->send( $user_id, $type, $subject, $body, true );
	}

	/**
	 * Whether the member wants activity emails (default: yes).
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public function member_wants( int $user_id ): bool {
		return 'off' !== get_user_meta( $user_id, self::MEMBER_META, true );
	}

	/**
	 * Email a notification the owner switched on (mvs_notification_created).
	 *
	 * @param int    $notification_id Notification id.
	 * @param int    $user_id         Recipient.
	 * @param string $type            Type.
	 * @param int    $actor_id        Who caused it.
	 * @param int    $media_id        Related item.
	 * @param string $message         Rendered notification text (in the actor's language; re-rendered for the recipient).
	 * @param string $link            Where it points.
	 * @param int    $object_id       The row's comment_id slot.
	 */
	public function on_notification( $notification_id, $user_id, $type, $actor_id = 0, $media_id = 0, $message = '', $link = '', $object_id = 0 ): void {
		unset( $notification_id );
		$user_id = (int) $user_id;
		$type    = (string) $type;

		if ( self::host_owns( $type ) || ! $this->type_enabled( $type ) || ! $this->member_wants( $user_id ) ) {
			return;
		}

		// The text arrived in the language of whoever caused it; the recipient reads theirs.
		$switched = switch_to_user_locale( $user_id );
		try {
			$notifications = \WPMediaVerse\Core\Plugin::container()->get( 'notifications' );
			if ( is_object( $notifications ) && method_exists( $notifications, 'build_message_and_link' ) ) {
				$rendered = $notifications->build_message_and_link( $type, (int) $actor_id, (int) $media_id, (int) $object_id, $user_id );
				$message  = '' !== $rendered['message'] ? $rendered['message'] : $message;
			}
			$this->notification_email( $user_id, $type, (string) $message, (string) $link );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Build and send one notification email (runs in the recipient's locale).
	 *
	 * @param int    $user_id Recipient.
	 * @param string $type    Type.
	 * @param string $message Notification text.
	 * @param string $link    Where it points.
	 */
	private function notification_email( int $user_id, string $type, string $message, string $link ): void {

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ); // decode-ok: site name for a plain-text email subject.
		switch ( $type ) {
			case 'battle_invite':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'You have a photo battle invite on %s', 'wpmediaverse' ), $site );
				break;
			case 'document_shared':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'A document was shared with you on %s', 'wpmediaverse' ), $site );
				break;
			case 'new_follower':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'You have a new follower on %s', 'wpmediaverse' ), $site );
				break;
			case 'media_comment':
				/* translators: %s: site name. */
				$subject = sprintf( __( 'New comment on your media on %s', 'wpmediaverse' ), $site );
				break;
			default:
				/* translators: %s: site name. */
				$subject = sprintf( __( 'Your report on %s was reviewed', 'wpmediaverse' ), $site );
		}

		$body = wp_strip_all_tags( $message );
		if ( '' !== $link ) {
			$body .= "\n\n" . esc_url_raw( $link );
		}

		$this->send( $user_id, $type, $subject, $body, true );
	}

	/**
	 * Always tell the member the deletion date, with a Cancel link: it is how they learn that someone signed in
	 * as them asked for it.
	 *
	 * @param int $user_id      Member.
	 * @param int $scheduled_at When deletion runs (Unix time).
	 */
	public function on_deletion_requested( $user_id, $scheduled_at ): void {
		$user_id  = (int) $user_id;
		$switched = switch_to_user_locale( $user_id );
		try {
			$this->deletion_email( $user_id, (int) $scheduled_at );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Tell the member their deletion was cancelled, from whichever door (app, website, email link, wp-admin).
	 * The paused account keeps its sign-ins so the member can cancel, so a cancel by someone holding a stolen
	 * session must not pass unnoticed.
	 *
	 * @param int|string $user_id Member.
	 */
	public function on_deletion_cancelled( $user_id ): void {
		$user_id  = (int) $user_id;
		$switched = switch_to_user_locale( $user_id );
		try {
			$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ); // decode-ok: site name for a plain-text email subject.
			/* translators: %s: site name. */
			$subject = sprintf( __( 'Your %s account deletion was cancelled', 'wpmediaverse' ), $site );
			$body    = __( 'Your account deletion was cancelled. Your account and everything you posted stay as they were.', 'wpmediaverse' ) . "\n\n" . sprintf(
				/* translators: %s: link to reset the password. */
				__( "If this wasn't you, change your password now:\n%s", 'wpmediaverse' ),
				wp_lostpassword_url()
			);
			$this->send( $user_id, 'account_deletion', $subject, $body, false );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Build and send the deletion confirmation (runs in the recipient's locale).
	 *
	 * @param int $user_id      Member.
	 * @param int $scheduled_at When deletion runs (Unix time).
	 */
	private function deletion_email( int $user_id, int $scheduled_at ): void {
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ); // decode-ok: site name for a plain-text email subject.

		/* translators: %s: site name. */
		$subject = sprintf( __( 'Your %s account will be deleted', 'wpmediaverse' ), $site );
		$body    = \WPMediaVerse\Services\AccountDeletionService::notice( (int) $scheduled_at ) . "\n\n" . sprintf(
			/* translators: %s: link that cancels the deletion. */
			__( "If you did not ask for this, or you changed your mind, cancel it here:\n%s", 'wpmediaverse' ),
			\WPMediaVerse\Services\AccountDeletionService::cancel_url( $user_id )
		);

		$this->send( $user_id, 'account_deletion', $subject, $body, false );
	}

	/**
	 * Send one email.
	 *
	 * @param int    $user_id     Recipient.
	 * @param string $type        Type (for the filters).
	 * @param string $subject     Subject.
	 * @param string $body        Plain-text body.
	 * @param bool   $unsubscribe Whether to add the unsubscribe link.
	 * @return bool
	 */
	private function send( int $user_id, string $type, string $subject, string $body, bool $unsubscribe ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user || ! is_email( $user->user_email ) ) {
			return false;
		}
		// A member paused for deletion is told only about the deletion.
		if ( 'account_deletion' !== $type && \WPMediaVerse\Services\AccountDeletionService::is_paused( $user_id ) ) {
			return false;
		}

		/**
		 * Filters whether a member email is sent.
		 *
		 * Return false to skip this one email, for example only the
		 * document_shared email, without replacing wp_mail for the whole site.
		 *
		 * @since 2.8.0
		 *
		 * @param bool   $send    Whether to send.
		 * @param int    $user_id Recipient.
		 * @param string $type    battle_invite | document_shared | report_resolved | account_deletion.
		 */
		if ( ! (bool) apply_filters( 'mvs_should_send_email', true, $user_id, $type ) ) {
			return false;
		}

		$from    = sprintf( 'From: %s <%s>', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), get_option( 'admin_email' ) ); // decode-ok: site name in the From header, plain text.
		$headers = array( $from );

		if ( $unsubscribe ) {
			$url   = $this->unsubscribe_url( $user_id );
			$body .= "\n\n--\n" . sprintf(
				/* translators: %s: unsubscribe URL. */
				__( 'To stop these emails: %s', 'wpmediaverse' ),
				$url
			);
			// RFC 8058: mail clients show their own unsubscribe button and POST here.
			// shortcut: over PHP mail() PHPMailer encodes a header longer than 48
			// characters and clients ignore it; the body link still works. SMTP
			// transports send it as is.
			$headers[] = 'List-Unsubscribe: <' . $url . '>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}

		/**
		 * Filters a member email's subject.
		 *
		 * @since 2.6.0
		 *
		 * @param string $subject Subject.
		 * @param string $type    battle_invite | document_shared | report_resolved | account_deletion.
		 * @param int    $user_id Recipient.
		 */
		$subject = (string) apply_filters( 'mvs_email_subject', $subject, $type, $user_id );

		/**
		 * Filters a member email's plain-text body.
		 *
		 * @since 2.6.0
		 *
		 * @param string $body    Body.
		 * @param string $type    battle_invite | document_shared | report_resolved | account_deletion.
		 * @param int    $user_id Recipient.
		 */
		$body = (string) apply_filters( 'mvs_email_body', $body, $type, $user_id );

		/**
		 * Filters a member email's headers, such as to add Reply-To.
		 *
		 * @since 2.8.0
		 *
		 * @param string[] $headers From, and List-Unsubscribe for activity emails.
		 * @param string   $type    battle_invite | document_shared | report_resolved | account_deletion.
		 * @param int      $user_id Recipient.
		 */
		$headers = (array) apply_filters( 'mvs_email_headers', $headers, $type, $user_id );

		return (bool) wp_mail( $user->user_email, $subject, $body, $headers );
	}

	/**
	 * A link that turns activity emails off without signing in.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	public function unsubscribe_url( int $user_id ): string {
		return add_query_arg(
			array(
				'mvs_unsubscribe' => $user_id,
				'mvs_sig'         => $this->signature( $user_id ),
			),
			home_url( '/' )
		);
	}

	/**
	 * Handle an unsubscribe link: a signed GET asks, a signed POST unsubscribes.
	 */
	public function maybe_unsubscribe(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a signed link from an email; the HMAC is the check.
		if ( ! isset( $_GET['mvs_unsubscribe'], $_GET['mvs_sig'] ) ) {
			return;
		}
		$user_id = absint( $_GET['mvs_unsubscribe'] );
		$sig     = sanitize_text_field( wp_unslash( $_GET['mvs_sig'] ) );
		// phpcs:enable

		if ( ! $user_id || ! hash_equals( $this->signature( $user_id ), $sig ) ) {
			wp_die( esc_html__( 'This unsubscribe link is not valid.', 'wpmediaverse' ), '', $this->unsubscribe_page_args( 400 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the args are a status code and a link, escaped in unsubscribe_page_args().
		}

		// Opening the link only asks. Mail scanners and link previews fetch every
		// link in a message, so a GET that unsubscribed would turn emails off for
		// members who never clicked. The HMAC is the check on the POST too: a mail
		// client's one-click request carries no cookie or nonce.
		if ( 'POST' !== strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
			wp_die(
				sprintf(
					'<p>%1$s</p><form method="post" action="%2$s"><button type="submit" class="button">%3$s</button></form>',
					/* translators: %s: site name. */
					esc_html( sprintf( __( 'Stop getting activity emails from %s?', 'wpmediaverse' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ), // decode-ok: escaped by the esc_html around it.
					esc_url( $this->unsubscribe_url( $user_id ) ),
					esc_html__( 'Unsubscribe', 'wpmediaverse' )
				),
				esc_html__( 'Unsubscribe', 'wpmediaverse' ),
				$this->unsubscribe_page_args( 200 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a status code and a link, escaped in unsubscribe_page_args().
			);
		}

		update_user_meta( $user_id, self::MEMBER_META, 'off' );
		wp_die(
			esc_html__( 'You will not get activity emails from this site any more. You can turn them back on in your profile settings.', 'wpmediaverse' ),
			esc_html__( 'Unsubscribed', 'wpmediaverse' ),
			$this->unsubscribe_page_args( 200 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a status code and a link, escaped in unsubscribe_page_args().
		);
	}

	/**
	 * The unsubscribe pages are bare wp_die() screens: give each a way back to the site.
	 *
	 * @param int $status HTTP status.
	 * @return array<string,mixed> wp_die() arguments.
	 */
	private function unsubscribe_page_args( int $status ): array {
		return array(
			'response'  => $status,
			'link_url'  => home_url( '/' ),
			// wp_die() prints link_text as given, so it is escaped here.
			/* translators: %s: site name. */
			'link_text' => esc_html( sprintf( __( 'Go to %s', 'wpmediaverse' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) ), // decode-ok: escaped by the esc_html around it.
		);
	}

	/**
	 * HMAC for a member's unsubscribe link.
	 *
	 * @param int $user_id Member.
	 * @return string
	 */
	private function signature( int $user_id ): string {
		return hash_hmac( 'sha256', 'mvs-unsubscribe|' . $user_id, wp_salt( 'auth' ) );
	}
}
