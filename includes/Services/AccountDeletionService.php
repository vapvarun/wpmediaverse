<?php
/**
 * "Delete my account" (Account Deletion Standard).
 *
 * @package WPMediaVerse
 * @since   2.1.0
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_User;

/**
 * A member deletes their own account: a warning, then the account password (or, for a member without one, core's
 * privacy confirmation link from their email) starts a 7-day wait.
 *
 * The plugin files the core erasure request (`remove_personal_data`, flagged as the member's own) and marks it
 * confirmed itself, so Tools > Erase Personal Data
 * shows it. The account is then paused: every write is refused (RestGuards), and the member, their media and profile
 * are hidden from everyone else (ReportService::get_blocked_either_way_ids(), which every list, count and feed
 * reads). An email gives the date and a Cancel link, so a stolen session can still be undone.
 *
 * After the wait one Action Scheduler job deletes everything the member posted, a page per run, each run queuing
 * the next, then deletes the account (site content outside MediaVerse goes to the first administrator) and
 * completes the request. The same job clears MediaVerse's data when anything else deletes a user
 * (UserDeletionService queues it on `deleted_user`).
 */
class AccountDeletionService {

	/** Job that deletes one member's MediaVerse data, a page per run. Args: user id, blog id. */
	public const ERASE_HOOK = 'mvs_erase_user';

	/** Marks an erasure request the member filed with "Delete my account". */
	public const REQUEST_FLAG = 'mvs_delete_account';

	/** Request data key holding the member's user id: requests are matched by id, never by an email that can change. */
	public const REQUEST_USER_KEY = 'mvs_user_id';

	/** Per-site user option: UTC time the paused account starts being deleted. */
	public const PAUSE_OPTION = 'mvs_delete_after';

	/** Option prefix of one member's job state. */
	private const JOB_PREFIX = 'mvs_erase_';

	/** A departing member's albums and collections, recorded on `delete_user` for the delete job (record_albums()). */
	private const ALBUMS_PREFIX = 'mvs_erase_albums_';

	/** Tries per page before the job stops and logs; a failed page runs again after 5, 10, then 20 minutes. */
	private const STEP_TRIES = 3;

	/** Seconds before the first retry of a page; doubles per try. */
	private const RETRY_AFTER = 300;

	/** Pages before a job that keeps finding work stops and logs. */
	private const MAX_PAGES = 100000;

	/** Mapped tables erase_pass() clears itself, with their side effects (files, view counts, emptied threads). */
	private const ERASED_HERE = array( 'mvs_media_index', 'mvs_media_views', 'mvs_conversation_participants' );

	/** Requests per member per hour. */
	private const REQUESTS_PER_HOUR = 5;

	/**
	 * Before 2.8.3: user meta holding the scheduled deletion time. Read only to move such members to the new wait.
	 */
	const META_SCHEDULED = 'mvs_deletion_scheduled_at';

	/** Before 2.8.3: '1' when the old request suspended the member. Read only by the move above. */
	const META_SUSPENDED_BY_DELETION = 'mvs_suspended_by_deletion';

	/** Before 2.8.0: the cron sweep. Kept so migration 48, deactivation and uninstall can clear old events. */
	const CRON_HOOK = 'mvs_process_account_deletions';

	/**
	 * Paused member ids on this site, memoised per request.
	 *
	 * @var int[]|null
	 */
	private static ?array $paused_memo = null;

	/**
	 * Members deleting their account through another plugin, memoised per posts last_changed: [ stamp, ids ].
	 *
	 * @var array{0:string,1:int[]}|null
	 */
	private static ?array $elsewhere_memo = null;

	/**
	 * Register hooks.
	 */
	public function init(): void {
		add_action( self::ERASE_HOOK, array( $this, 'run_job' ), 10, 2 );
		add_action( \WPMediaVerse\Core\Maintenance::HOOK, array( $this, 'move_legacy' ), 10, 0 );
		add_action( 'admin_post_mvs_request_account_deletion', array( $this, 'handle_request_post' ) );
		// "I don't know my password": core's confirmation link starts the wait (after core marks it confirmed, at 10).
		add_action( 'user_request_action_confirmed', array( $this, 'confirm_needs_member' ), 5 );
		add_action( 'user_request_action_confirmed', array( $this, 'on_request_confirmed' ), 20 );
		add_action( 'profile_update', array( $this, 'drop_links_on_email_change' ), 10, 3 );
		// The email's Cancel link works signed out: it carries its own key.
		add_action( 'admin_post_mvs_cancel_account_deletion', array( $this, 'handle_cancel_post' ) );
		add_action( 'admin_post_nopriv_mvs_cancel_account_deletion', array( $this, 'handle_cancel_post' ) );
	}

	/**
	 * Whether members may delete their own account here. The delete request and /app/config both ask this.
	 *
	 * @since 2.8.3
	 *
	 * @return bool
	 */
	public static function allowed(): bool {
		/**
		 * Filter whether members may delete their own account.
		 *
		 * A community plugin with its own switch answers it, so the two never disagree.
		 * An app that offers sign-up must also offer deletion (App Store guideline 5.1.1).
		 *
		 * @since 2.8.3
		 *
		 * @param bool $allowed Default true.
		 */
		return (bool) apply_filters( 'mvs_account_deletion_allowed', true );
	}

	/**
	 * Seconds between the member's confirmation and the start of the deleting.
	 *
	 * @param int $user_id The member, 0 for the wording.
	 * @return int
	 */
	public static function wait_seconds( int $user_id = 0 ): int {
		$wait = WEEK_IN_SECONDS;
		if ( has_filter( 'mvs_account_deletion_grace_days' ) ) {
			$wait = DAY_IN_SECONDS * (int) apply_filters_deprecated( 'mvs_account_deletion_grace_days', array( 7 ), '2.8.3', 'mvs_account_delete_wait' );
		}
		/**
		 * Seconds between the member confirming "Delete my account" and the start of the deleting. The account is
		 * paused, and Cancel deletion restores it, during this time.
		 *
		 * @since 2.8.3
		 *
		 * @param int $wait    Seconds. Default one week.
		 * @param int $user_id The member, 0 for the wording.
		 */
		return max( 0, (int) apply_filters( 'mvs_account_delete_wait', $wait, $user_id ) );
	}

	/**
	 * The wait in days.
	 *
	 * @deprecated 2.8.3 Use wait_seconds().
	 * @return int
	 */
	public function grace_days(): int {
		_deprecated_function( __METHOD__, '2.8.3', __CLASS__ . '::wait_seconds()' );
		return (int) round( self::wait_seconds() / DAY_IN_SECONDS );
	}

	/**
	 * Daily sweep of the pre-2.8.3 scheduled deletions.
	 *
	 * @deprecated 2.8.3 The delete job runs itself; move_legacy() moves old requests onto it.
	 */
	public function process_due(): void {
		_deprecated_function( __METHOD__, '2.8.3', __CLASS__ . '::move_legacy()' );
		$this->move_legacy();
	}

	/**
	 * The member confirms "Delete my account" with their password: the 7-day wait starts at once.
	 *
	 * Tries are rate-limited per member before the password is checked. A member without a password they know
	 * (social sign-in, forgotten) uses send_link() instead.
	 *
	 * @param int    $user_id  The signed-in member.
	 * @param string $password Their account password.
	 * @return array|WP_Error The status (see status()), or an error.
	 */
	public function request( int $user_id, string $password = '' ) {
		$user = $this->may_request( $user_id );
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		if ( self::delete_after( $user_id ) ) {
			return $this->status( $user_id ); // Already waiting: a second tap changes nothing.
		}
		$limited = \WPMediaVerse\REST\RateLimiter::check( 'account_delete', self::REQUESTS_PER_HOUR, HOUR_IN_SECONDS );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		/**
		 * Filter whether "Delete my account" asks for the account password.
		 *
		 * The password stops someone holding an unlocked phone or a copied app session. A member without one uses
		 * the email link ("I don't know my password").
		 *
		 * @since 2.1.0
		 *
		 * @param bool $required Whether a password is required. Default true.
		 * @param int  $user_id  Member.
		 */
		$required = (bool) apply_filters( 'mvs_account_deletion_password_required', true, $user_id );
		if ( $required && ! wp_check_password( $password, $user->user_pass, $user_id ) ) {
			return new WP_Error( 'mvs_bad_password', __( 'That password is not right. Try again, or choose "I don\'t know my password" to confirm by email.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}

		$request_id = self::file_request( $user );
		if ( is_wp_error( $request_id ) ) {
			return $request_id;
		}
		_wp_privacy_account_request_confirmed( $request_id );
		if ( 'request-confirmed' !== get_post_status( $request_id ) ) {
			return new WP_Error( 'mvs_request_failed', __( 'The deletion request could not be saved. Please try again.', 'wpmediaverse' ), array( 'status' => 500 ) );
		}
		$this->start_wait( $request_id, $user, time() + self::wait_seconds( $user_id ) );
		return $this->status( $user_id );
	}

	/**
	 * "I don't know my password": core emails its privacy confirmation link; opening it starts the wait.
	 *
	 * @param int $user_id The signed-in member.
	 * @return array<string, mixed>|WP_Error The status plus `link_sent`, or an error.
	 */
	public function send_link( int $user_id ) {
		$user = $this->may_request( $user_id );
		if ( ! $user instanceof WP_User ) {
			return $user;
		}
		if ( self::delete_after( $user_id ) ) {
			return $this->status( $user_id );
		}
		$limited = \WPMediaVerse\REST\RateLimiter::check( 'account_delete_link', 3, HOUR_IN_SECONDS );
		if ( is_wp_error( $limited ) ) {
			return $limited;
		}
		$request_id = self::file_request( $user );
		if ( is_wp_error( $request_id ) ) {
			return $request_id;
		}
		// The member's own request, already confirmed (only ever by them): the wait starts now.
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			$this->start_wait( $request_id, $user, time() + self::wait_seconds( $user_id ) );
			return $this->status( $user_id );
		}
		// Core's own confirmation email: opening its link confirms the request, and on_request_confirmed() starts the wait.
		$sent = wp_send_user_request( $request_id );
		if ( is_wp_error( $sent ) ) {
			return $sent;
		}

		return array_merge(
			$this->status( $user_id ),
			array(
				'status'    => 'pending',
				'link_sent' => true,
				'message'   => __( 'Check your email and open the confirmation link. Nothing changes until you do.', 'wpmediaverse' ),
			)
		);
	}

	/**
	 * Core confirmed a request from its email link: when it is a member's own "Delete my account" request, the wait
	 * starts. Runs after core marked it confirmed.
	 *
	 * @param int $request_id The user_request post.
	 */
	public function on_request_confirmed( $request_id ): void {
		$request_id = (int) $request_id;
		$request    = wp_get_user_request( $request_id );
		if ( ! $request || 'request-confirmed' !== $request->status || empty( $request->request_data[ self::REQUEST_FLAG ] ) ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		$user    = $this->may_request( $user_id );
		// The link went to the request's address: it counts only while that is still the account's address.
		if ( $user instanceof WP_User && 0 === strcasecmp( (string) $request->email, (string) $user->user_email ) && self::member_request( $request_id, $user_id ) && ! self::delete_after( $user_id ) ) {
			$this->start_wait( $request_id, $user, time() + self::wait_seconds( $user_id ) );
		}
	}

	/**
	 * The emailed link of a member's own request counts only when the member opens it signed in: a forwarded email
	 * or a link scanner must not start the wait. Anyone else is asked to sign in and open it again, and the request
	 * stays pending (this runs before core marks it confirmed).
	 *
	 * @param int $request_id The user_request post.
	 */
	public function confirm_needs_member( $request_id ): void {
		$request = wp_get_user_request( (int) $request_id );
		if ( ! $request || 'request-pending' !== $request->status || empty( $request->request_data[ self::REQUEST_FLAG ] ) ) {
			return;
		}
		$user_id = (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 );
		if ( $user_id > 0 && get_current_user_id() === $user_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core checked the key before this action fired.
		$key  = isset( $_GET['confirm_key'] ) ? sanitize_text_field( wp_unslash( $_GET['confirm_key'] ) ) : '';
		$back = add_query_arg(
			array(
				'action'      => 'confirmaction',
				'request_id'  => (int) $request_id,
				'confirm_key' => $key,
			),
			wp_login_url()
		);
		wp_die(
			'<p>' . esc_html__( 'Sign in to confirm. Sign in to the account that asked to be deleted, and this link opens again. Nothing changes until then.', 'wpmediaverse' ) . '</p>'
			. '<p><a class="button button-primary button-large" href="' . esc_url( wp_login_url( $back ) ) . '">' . esc_html__( 'Sign in', 'wpmediaverse' ) . '</a></p>',
			esc_html__( 'Sign in to confirm', 'wpmediaverse' ),
			array( 'response' => 403 )
		);
	}

	/**
	 * A member who changes their email address drops their own unconfirmed deletion link: it went to the old
	 * address, which may no longer be theirs.
	 *
	 * @param int                  $user_id  The member.
	 * @param WP_User              $old_user The account before the change.
	 * @param array<string, mixed> $userdata The saved fields.
	 */
	public function drop_links_on_email_change( $user_id, $old_user, $userdata = array() ): void {
		unset( $userdata );
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! $old_user instanceof WP_User || 0 === strcasecmp( (string) $user->user_email, (string) $old_user->user_email ) ) {
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $old_user->user_email,
				'post_status'    => 'request-pending',
				'fields'         => 'ids',
				'posts_per_page' => 5,
				'no_found_rows'  => true,
			)
		);
		foreach ( $ids as $request_id ) {
			if ( self::member_request( (int) $request_id, (int) $user_id ) ) {
				wp_delete_post( (int) $request_id, true );
			}
		}
	}

	/**
	 * The member, when they may delete their own account here.
	 *
	 * @param int $user_id The member.
	 * @return WP_User|WP_Error
	 */
	private function may_request( int $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof WP_User ) {
			return new WP_Error( 'mvs_user_not_found', __( 'Account not found.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}
		if ( ! self::allowed() ) {
			return new WP_Error( 'mvs_account_deletion_disabled', __( 'Account deletion is not available on this site.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}
		// The site owner's own account is managed in wp-admin, never from a phone.
		if ( user_can( $user, 'manage_options' ) ) {
			return new WP_Error( 'mvs_delete_forbidden', __( 'Administrators cannot delete their own account here. Ask another administrator, or remove your admin role first.', 'wpmediaverse' ), array( 'status' => 403 ) );
		}
		return $user;
	}

	/**
	 * The member's own core erasure request, flagged as theirs: their open one is reused, a new one filed otherwise.
	 * An erasure request the site owner filed for the address is never adopted: core allows one open request per
	 * address, so the member is told the owner's one is in progress.
	 *
	 * @param WP_User $user The member.
	 * @return int|WP_Error Request id (pending or confirmed).
	 */
	private static function file_request( WP_User $user ) {
		$found = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_name__in'  => array( 'remove_personal_data' ),
				'title'          => (string) $user->user_email,
				'post_status'    => array( 'request-pending', 'request-confirmed' ),
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);
		if ( $found ) {
			return self::member_request( (int) $found[0], (int) $user->ID )
				? (int) $found[0]
				: new WP_Error( 'mvs_request_open', __( 'The site owner is already handling a request to erase this account\'s data.', 'wpmediaverse' ), array( 'status' => 409 ) );
		}
		return wp_create_user_request(
			(string) $user->user_email,
			'remove_personal_data',
			array(
				self::REQUEST_FLAG     => true,
				self::REQUEST_USER_KEY => (int) $user->ID,
			)
		);
	}

	/**
	 * Whether a request is the member's own "Delete my account" request.
	 *
	 * @param int $request_id Request.
	 * @param int $user_id    Member.
	 * @return bool
	 */
	private static function member_request( int $request_id, int $user_id ): bool {
		$request = wp_get_user_request( $request_id );
		return $request && 'remove_personal_data' === $request->action_name && ! empty( $request->request_data[ self::REQUEST_FLAG ] ) && (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 ) === $user_id;
	}

	/**
	 * Pause the account until $after and queue the job for then. Nothing heavy runs in this request.
	 *
	 * @param int     $request_id The confirmed request.
	 * @param WP_User $user       The member.
	 * @param int     $after      UTC time the deleting starts.
	 * @param bool    $notify     Email the member the date and the Cancel link.
	 */
	private function start_wait( int $request_id, WP_User $user, int $after, bool $notify = true ): void {
		$user_id = (int) $user->ID;
		update_option(
			self::erase_key( $user_id ),
			array(
				'request' => $request_id,
				'page'    => 1,
				'tries'   => 0,
			),
			false
		);
		update_user_option( $user_id, self::PAUSE_OPTION, $after );
		self::$paused_memo = null;
		self::flush_cache();
		if ( ! self::queue_at( $after, $user_id ) ) {
			self::log_unfinished( $user_id, 'the delete job could not be queued' );
		}

		if ( $notify ) {
			/**
			 * Fires when a member's account is paused for deletion. MediaVerse emails the date and the Cancel link.
			 *
			 * @since 2.1.0
			 * @since 2.8.3 Fires after the two confirmations; the deleting starts at `$scheduled_at`.
			 *
			 * @param int $user_id      Member.
			 * @param int $scheduled_at UTC time the deleting starts.
			 */
			do_action( 'mvs_account_deletion_requested', $user_id, $after );
		}
	}

	/**
	 * Where a member's own deletion stands.
	 *
	 * @param int $user_id The member.
	 * @return array{status:string,delete_after:int,scheduled_for:string,can_cancel:bool,message:string} status: active
	 *     (nothing asked), scheduled (paused until delete_after, UTC) or deleting (started; no way back).
	 */
	public function status( int $user_id ): array {
		$after  = self::delete_after( $user_id );
		$status = 'active';
		if ( $after ) {
			$status = time() < $after ? 'scheduled' : 'deleting';
		}
		return array(
			'status'        => $status,
			'delete_after'  => $after,
			'scheduled_for' => $after ? gmdate( 'c', $after ) : '',
			'can_cancel'    => 'scheduled' === $status,
			'message'       => $after ? self::notice( $after ) : '',
		);
	}

	/**
	 * Cancel a member's own deletion before it starts: unpause, drop the job, withdraw the request.
	 *
	 * @param int $user_id The member.
	 * @return array|WP_Error The new status; 409 once deleting has started, 404 when nothing is waiting.
	 */
	public function cancel( int $user_id ) {
		$state = $this->status( $user_id );
		if ( ! $state['can_cancel'] ) {
			return 'deleting' === $state['status']
				? new WP_Error( 'mvs_delete_not_cancellable', __( 'Your account is already being deleted, so it can no longer be cancelled.', 'wpmediaverse' ), array( 'status' => 409 ) )
				: new WP_Error( 'mvs_no_pending_deletion', __( 'No deletion is scheduled for this account.', 'wpmediaverse' ), array( 'status' => 404 ) );
		}
		self::cancel_job( $user_id );
		$job = get_option( self::erase_key( $user_id ) );
		delete_option( self::erase_key( $user_id ) );
		delete_user_option( $user_id, self::PAUSE_OPTION );
		self::$paused_memo = null;
		self::flush_cache();
		$request_id = is_array( $job ) ? (int) ( $job['request'] ?? 0 ) : 0;
		if ( $request_id && self::member_to_delete( $request_id, $user_id ) ) {
			wp_delete_post( $request_id, true );
		}

		/**
		 * Fires when a member's pending account deletion is cancelled; the account is no longer paused.
		 *
		 * @since 2.1.0
		 *
		 * @param int $user_id Member.
		 */
		do_action( 'mvs_account_deletion_cancelled', $user_id );

		return array_merge( $this->status( $user_id ), array( 'message' => __( 'Your account is no longer scheduled for deletion.', 'wpmediaverse' ) ) );
	}

	/**
	 * UTC time a member's paused account starts being deleted; 0 when it is not paused.
	 *
	 * @param int $user_id The member.
	 * @return int
	 */
	public static function delete_after( int $user_id ): int {
		return $user_id > 0 ? (int) get_user_option( self::PAUSE_OPTION, $user_id ) : 0;
	}

	/**
	 * What a privacy eraser answers while a member's own deletion waits (the owner pressed Erase in Tools > Erase
	 * Personal Data): nothing is erased early, so Cancel still restores everything, and the job deletes it all on the
	 * date. Null when no deletion is waiting.
	 *
	 * @param string $email The request's email address.
	 * @param bool   $say   Add the message naming the date (one eraser says it, the others stay quiet).
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}|null
	 */
	public static function eraser_hold( string $email, bool $say = true ): ?array {
		$user  = get_user_by( 'email', $email );
		$after = $user ? self::delete_after( (int) $user->ID ) : 0;
		if ( $after <= time() ) {
			return null;
		}
		return array(
			'items_removed'  => false,
			'items_retained' => false,
			/* translators: %s: date the deletion starts. */
			'messages'       => $say ? array( sprintf( __( 'MediaVerse: this member asked to delete their own account. Nothing is erased before %s; then the account and everything they posted are deleted.', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $after ) ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * When the member's own account deletion starts, or 0. Kept for the moderation screens.
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	public function scheduled_at( int $user_id ): int {
		return self::delete_after( $user_id );
	}

	/**
	 * Whether a member's account is paused for deletion.
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	public static function is_paused( int $user_id ): bool {
		return in_array( $user_id, self::paused_ids(), true );
	}

	/**
	 * Whether a paused member is hidden from the current viewer: from everyone but themselves and the site's moderators.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id The member.
	 * @return bool
	 */
	public static function hidden_from_viewer( int $user_id ): bool {
		return in_array( $user_id, self::hidden_from_viewer_ids(), true );
	}

	/**
	 * The paused members the current viewer may not see, for a list to leave out.
	 *
	 * @since 2.8.3
	 *
	 * @return int[]
	 */
	public static function hidden_from_viewer_ids(): array {
		$paused = array_values( array_unique( array_merge( self::paused_ids(), self::deleting_elsewhere_ids() ) ) );
		if ( ! $paused || current_user_can( 'moderate_mvs_media' ) ) {
			return array();
		}
		return array_values( array_diff( $paused, array( get_current_user_id() ) ) );
	}

	/**
	 * Members waiting on their own deletion through another plugin (BuddyNext, Jetonomy, ...): each pauses with its own
	 * marker, and the confirmed core erasure request for their current address is the one signal every plugin shares.
	 * Hidden from others like our own paused members; writes stay that plugin's gate. Never an administrator. The
	 * other plugin's Cancel deletes the request, which shows them again.
	 *
	 * @return int[]
	 */
	private static function deleting_elsewhere_ids(): array {
		$changed = wp_cache_get_last_changed( 'posts' ); // Bumped when a request is confirmed, completed or deleted.
		if ( null === self::$elsewhere_memo || self::$elsewhere_memo[0] !== $changed ) {
			global $wpdb;
			// ponytail: confirmed requests are few and short-lived; LIMIT 200 caps a site that never completes them.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- memoised per posts last_changed.
			$ids                  = $wpdb->get_col( "SELECT u.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->users} u ON u.user_email = p.post_title WHERE p.post_type = 'user_request' AND p.post_name = 'remove_personal_data' AND p.post_status = 'request-confirmed' LIMIT 200" );
			$ids                  = array_filter( array_map( 'intval', (array) $ids ), static fn( int $id ): bool => ! user_can( $id, 'manage_options' ) );
			self::$elsewhere_memo = array( $changed, array_values( $ids ) );
		}
		return self::$elsewhere_memo[1];
	}

	/**
	 * Paused member ids on this site: one indexed meta_key read per request.
	 *
	 * @return int[]
	 */
	public static function paused_ids(): array {
		if ( null === self::$paused_memo ) {
			global $wpdb;
			self::$paused_memo = ( new \WPMediaVerse\Repository\MemberEraseRepository() )->users_with_meta( $wpdb->get_blog_prefix() . self::PAUSE_OPTION );
		}
		return self::$paused_memo;
	}

	/**
	 * Before 2.8.3 a deletion suspended the member. Such a member may still sign in to cancel; RestGuards asks this.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public function suspended_only_by_request( int $user_id ): bool {
		return (int) get_user_meta( $user_id, self::META_SCHEDULED, true ) > 0 && '1' === (string) get_user_meta( $user_id, self::META_SUSPENDED_BY_DELETION, true );
	}

	/**
	 * What a paused member is told when they try to change anything.
	 *
	 * @return string
	 */
	public static function paused_message(): string {
		return __( 'Your account is waiting to be deleted, so it can\'t post or change anything. Choose Cancel deletion to use it again.', 'wpmediaverse' );
	}

	/**
	 * The words for the wait, shared by the email, the website, the app and /app/config.
	 *
	 * @param int $after UTC time the deleting starts; 0 before the member confirmed.
	 * @return string
	 */
	public static function notice( int $after ): string {
		$what = __( 'with everything you posted: your photos, videos, documents, albums, comments, reactions, follows and saved items.', 'wpmediaverse' )
			. ' ' . __( 'Messages you sent stay in the other person\'s conversation, from a deleted account, without the photos and files you sent in them. Usage records are kept for accounting, without your name.', 'wpmediaverse' );
		if ( $after ) {
			/* translators: 1: date, 2: what is deleted and what is kept. */
			return sprintf( __( 'Your account will be deleted on %1$s, %2$s', 'wpmediaverse' ), \WPMediaVerse\Core\TemplateHelpers::date_label( $after ), $what )
				. ' ' . __( 'Until then it is paused: you can\'t post, and others can\'t see you or your media. Changed your mind? Choose Cancel deletion before that date.', 'wpmediaverse' );
		}
		$days = max( 1, (int) round( self::wait_seconds() / DAY_IN_SECONDS ) );
		/* translators: 1: number of days, 2: what is deleted and what is kept. */
		return sprintf( _n( 'Your account is paused at once and deleted %1$d day later, %2$s', 'Your account is paused at once and deleted %1$d days later, %2$s', $days, 'wpmediaverse' ), $days, $what )
			. ' ' . __( 'You can cancel any time before then.', 'wpmediaverse' );
	}

	/**
	 * The link that cancels a member's deletion: works signed out (it carries a key bound to this wait) and dies
	 * with the wait.
	 *
	 * @param int $user_id The member.
	 * @return string
	 */
	public static function cancel_url( int $user_id ): string {
		return add_query_arg(
			array(
				'action'  => 'mvs_cancel_account_deletion',
				'user_id' => $user_id,
				'key'     => self::cancel_key( $user_id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The key of the email's Cancel link.
	 *
	 * @param int $user_id The member.
	 * @return string
	 */
	private static function cancel_key( int $user_id ): string {
		return wp_hash( 'mvs-cancel-deletion|' . $user_id . '|' . self::delete_after( $user_id ) );
	}

	/**
	 * The website's Delete account form (profile edit page): a warning, then "Delete my account".
	 */
	public function handle_request_post(): void {
		check_admin_referer( 'mvs_request_account_deletion' );
		$user_id = get_current_user_id();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a password is compared, never stored or shown.
		$password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		$result   = isset( $_POST['send_link'] ) ? $this->send_link( $user_id ) : $this->request( $user_id, $password );
		$code     = is_wp_error( $result ) ? $result->get_error_code() : ( empty( $result['link_sent'] ) ? 'scheduled' : 'link_sent' );
		$back     = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'mvs_deletion', $code, remove_query_arg( 'mvs_deletion', $back ) ) . '#mvs-account-deletion' );
		exit;
	}

	/**
	 * Cancel from the email link (its key) or the member's own Cancel button on their profile page (a nonce), then
	 * back where it came from. Only a POST cancels: opening the email link shows a one-button form, so a link
	 * scanner that follows it cancels nothing.
	 */
	public function handle_cancel_post(): void {
		$post = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		// phpcs:disable WordPress.Security.NonceVerification -- the key or the nonce is checked below.
		$in  = $post ? $_POST : $_GET;
		$key = isset( $in['key'] ) ? sanitize_text_field( wp_unslash( $in['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification
		if ( '' === $key ) {
			if ( ! $post ) {
				wp_die( esc_html__( 'Use the Cancel deletion button on your profile page.', 'wpmediaverse' ), '', array( 'response' => 405 ) );
			}
			check_admin_referer( 'mvs_cancel_account_deletion' );
			$user_id = get_current_user_id();
		} else {
			$user_id = isset( $in['user_id'] ) ? absint( $in['user_id'] ) : 0;
			if ( ! self::delete_after( $user_id ) || ! hash_equals( self::cancel_key( $user_id ), $key ) ) {
				wp_die( esc_html__( 'This link no longer cancels anything: the deletion was already cancelled or has started.', 'wpmediaverse' ), '', array( 'response' => 410 ) );
			}
			if ( ! $post ) {
				// This page loads no plugin stylesheet; the one rule lifts the button to the 44px tap target.
				wp_die(
					'<p>' . esc_html__( 'Cancel the deletion of your account? It works again at once, with everything you posted.', 'wpmediaverse' ) . '</p>'
					. '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
					. '<input type="hidden" name="action" value="mvs_cancel_account_deletion" />'
					. '<input type="hidden" name="user_id" value="' . (int) $user_id . '" />'
					. '<input type="hidden" name="key" value="' . esc_attr( $key ) . '" />'
					. '<style>.button.button-large.mvs-cancel-deletion{min-height:44px;padding:10px 20px;line-height:1.4}</style>'
					. '<button type="submit" class="button button-primary button-large mvs-cancel-deletion">' . esc_html__( 'Cancel deletion', 'wpmediaverse' ) . '</button></form>',
					esc_html__( 'Cancel account deletion', 'wpmediaverse' ),
					array( 'response' => 200 )
				);
			}
		}
		$result = $this->cancel( $user_id );
		if ( '' !== $key ) {
			wp_die( esc_html__( 'Your account deletion is cancelled. Your account works again.', 'wpmediaverse' ), esc_html__( 'Deletion cancelled', 'wpmediaverse' ), array( 'response' => 200 ) );
		}
		$back = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'mvs_deletion', is_wp_error( $result ) ? 'not_cancelled' : 'cancelled', remove_query_arg( 'mvs_deletion', $back ) ) );
		exit;
	}

	/**
	 * Daily: members who asked before 2.8.3 (suspended, old meta) move to the new wait, keeping their date.
	 */
	public function move_legacy(): void {
		$ids = get_users(
			array(
				'meta_key' => self::META_SCHEDULED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- indexed meta_key, 100 at most.
				'number'   => 100,
				'fields'   => 'ID',
			)
		);
		foreach ( $ids as $user_id ) {
			$user_id = (int) $user_id;
			$user    = get_userdata( $user_id );
			$when    = (int) get_user_meta( $user_id, self::META_SCHEDULED, true );
			if ( '1' === (string) get_user_meta( $user_id, self::META_SUSPENDED_BY_DELETION, true ) ) {
				delete_user_meta( $user_id, 'mvs_suspended' );
			}
			delete_user_meta( $user_id, self::META_SCHEDULED );
			delete_user_meta( $user_id, self::META_SUSPENDED_BY_DELETION );
			if ( ! $user || user_can( $user, 'manage_options' ) || self::delete_after( $user_id ) ) {
				continue;
			}
			$request_id = self::file_request( $user );
			if ( is_wp_error( $request_id ) ) {
				continue;
			}
			_wp_privacy_account_request_confirmed( $request_id );
			if ( 'request-confirmed' === get_post_status( $request_id ) ) {
				$this->start_wait( $request_id, $user, max( time(), $when ), false );
			}
		}
	}

	/**
	 * Whoever removes an account (the member's own job, wp-admin, WP-CLI, another plugin): queue the job that clears
	 * what MediaVerse stored for that user id. A member whose own deletion is waiting keeps that one job, brought
	 * forward to now. Nothing is queued when nothing is stored; with no scheduler the erase runs here.
	 *
	 * @param int $user_id The departing user.
	 */
	public function queue_erase( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$key   = self::erase_key( $user_id );
		$state = get_option( $key );
		$state = array_merge(
			array( 'request' => 0 ),
			is_array( $state ) ? $state : array(),
			array(
				'page'  => 1,
				'tries' => 0,
			)
		);
		if ( empty( $state['request'] ) && ! self::holds( $user_id ) ) {
			return;
		}
		update_option( $key, $state, false );
		if ( self::queue_at( time(), $user_id ) ) {
			return;
		}
		$batch = self::batch();
		for ( $page = 1; $page <= self::MAX_PAGES && $this->erase_pass( $user_id, $page, $batch, false ) > 0; $page++ ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
		}
		delete_option( $key );
	}

	/**
	 * One page of a member's job, on the right site.
	 *
	 * @param int $user_id The member (the account may already be gone).
	 * @param int $blog_id Site the data is on.
	 */
	public function run_job( $user_id, $blog_id = 0 ): void {
		$blog_id  = (int) $blog_id;
		$switched = is_multisite() && $blog_id > 0 && get_current_blog_id() !== $blog_id;
		if ( $switched ) {
			switch_to_blog( $blog_id );
		}
		try {
			$this->run_step( (int) $user_id );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * One page; queues the next when it ends, so a member never has more than one job waiting. Before the page it
	 * queues a retry of itself (5, 10, then 20 minutes out) that a finished page cancels; after three tries, or
	 * MAX_PAGES pages, the job stops and logs. The last page of a member's own deletion deletes the account and
	 * completes the request, and only then forgets the job: an account WordPress did not delete stays paused with its
	 * retry queued.
	 *
	 * @param int $user_id The member.
	 * @throws \RuntimeException When the job gives up (Action Scheduler marks it failed with the message).
	 */
	private function run_step( int $user_id ): void {
		$key   = self::erase_key( $user_id );
		$state = get_option( $key );
		if ( ! is_array( $state ) || ! isset( $state['page'] ) ) {
			return; // Cancelled or finished.
		}
		$request_id = (int) ( $state['request'] ?? 0 );
		$own        = $request_id > 0;

		if ( $own && get_userdata( $user_id ) ) {
			$after = self::delete_after( $user_id );
			if ( ! $after ) {
				delete_option( $key ); // Cancelled.
				return;
			}
			if ( ! self::member_to_delete( $request_id, $user_id ) ) {
				// Withdrawn, completed elsewhere, or no longer their own request: nothing is deleted, and the
				// account must not stay paused with no job to end it.
				delete_option( $key );
				delete_user_option( $user_id, self::PAUSE_OPTION );
				self::$paused_memo = null;
				self::flush_cache();
				LoggerService::warning( 'account-deletion', "The account deletion of user {$user_id} was dropped: request {$request_id} is no longer their confirmed Delete my account request. The account is unpaused and nothing was deleted." );
				return;
			}
			if ( time() < $after ) {
				self::queue_at( $after, $user_id );
				return;
			}
		}

		if ( (int) $state['tries'] >= self::STEP_TRIES ) {
			self::give_up( $user_id, sprintf( 'page %d failed %d times', (int) $state['page'], (int) $state['tries'] ) );
		}
		if ( (int) $state['page'] > self::MAX_PAGES ) {
			self::give_up( $user_id, sprintf( 'still finding rows after %d pages', self::MAX_PAGES ) );
		}
		++$state['tries'];
		update_option( $key, $state, false );
		self::queue_at( time() + self::RETRY_AFTER * ( 2 ** ( (int) $state['tries'] - 1 ) ), $user_id );

		$work = $this->erase_pass( $user_id, (int) $state['page'], self::batch(), $own );
		if ( $work < 0 ) {
			return; // A page that changed nothing failed: its retry runs it again, then the job stops and logs.
		}
		if ( 0 === $work && $own && ! $this->finish_own_delete( $request_id, $user_id ) ) {
			return; // The retry queued above runs it again; the job and the pause stay.
		}

		self::cancel_job( $user_id ); // This page finished: drop its retry.
		if ( $work > 0 ) {
			$state          = (array) get_option( $key, array() ) + $state;
			$state['page']  = (int) $state['page'] + 1;
			$state['tries'] = 0;
			update_option( $key, $state, false );
			self::queue_at( time() + self::gap(), $user_id );
			return;
		}
		delete_option( $key );
		self::flush_cache();
	}

	/**
	 * One bounded page of a member's erase.
	 *
	 * @param int  $uid   The member.
	 * @param int  $page  1-based page.
	 * @param int  $batch Row cap per kind.
	 * @param bool $own   The member's own deletion: their team files go to the team first. Their avatar goes on
	 *                    `delete_user` (UserDeletionService).
	 * @return int Rows touched; 0 means drained; -1 when a page was found and none of it could be removed.
	 */
	private function erase_pass( int $uid, int $page, int $batch, bool $own ): int {
		$container = \WPMediaVerse\Core\Plugin::container();
		$repo      = $container->get( 'media_repository' );

		if ( $own && 1 === $page ) {
			// What others depend on goes to them first: team-drive documents to the team (or the first admin), and
			// each group chat the member ran to a new admin. A wp-admin deletion did this before queuing the job.
			$deletion = $container->get( 'user_deletion' );
			$deletion->reassign_team_drive_media( $uid );
			$messaging = \WPMediaVerse\Core\Plugin::messaging_service();
			foreach ( $messaging->admin_group_ids( $uid ) as $group_id ) {
				$messaging->leave_conversation( (int) $group_id, $uid );
			}
		}

		// Media: each item takes its files, variants, comments, reactions and activity with it.
		$ids     = $repo->author_media_ids( $uid, $batch );
		$deleted = 0;
		foreach ( $ids as $media_id ) {
			$deleted += $repo->delete_cascade( (int) $media_id ) ? 1 : 0;
		}
		if ( $ids && ! $deleted ) {
			return -1;
		}
		$work = $deleted;

		// Albums and collections (their item rows go with them), views on other members' media (recounted), and the
		// member's conversations (a thread left with nobody goes with its messages).
		$rows  = new \WPMediaVerse\Repository\MemberEraseRepository();
		$work += self::delete_recorded_albums( $uid, $batch );
		foreach ( $rows->album_ids( $uid, $batch ) as $album_id ) {
			$work += wp_delete_post( $album_id, true ) ? 1 : 0;
		}
		$work += $rows->delete_views( $uid, $batch );
		$work += $rows->leave_conversations( $uid, $batch );

		// Every other mapped table, a page each (Pro's tables too), and media comments. Messages the member sent stay
		// in the other person's conversation, from a deleted account, whoever deletes the account (owner rule): only
		// their files went above, with their media.
		$counts = ( new \WPMediaVerse\Privacy\MemberPurger() )->purge( $uid, true, $batch, self::ERASED_HERE );
		$work  += $counts['removed'] + $counts['retained'];

		/**
		 * Filter the rows an extension erased for a departing member in this page (at most `$batch` per table).
		 *
		 * @since 2.8.3
		 *
		 * @param int  $work  Rows touched so far.
		 * @param int  $uid   The member.
		 * @param int  $batch Row cap per table.
		 * @param int  $page  1-based page.
		 * @param bool $own   The member's own deletion.
		 */
		return (int) apply_filters( 'mvs_erase_user_pass', $work, $uid, $batch, $page, $own );
	}

	/**
	 * The last step of a member's own deletion: their data is gone, so delete the account on this site (never an
	 * administrator), handing any other site content to the first administrator, and complete the request.
	 *
	 * @param int $request_id The user_request post.
	 * @param int $user_id    The member.
	 * @return bool False when the account is still there: the caller keeps the job, its retry and the pause.
	 */
	private function finish_own_delete( int $request_id, int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( $user ) {
			if ( user_can( $user, 'manage_options' ) ) {
				self::log_unfinished( $user_id, 'an administrator is never deleted this way' );
				return false;
			}
			$admin = self::first_admin_id( $user_id );
			if ( ! $admin ) {
				self::log_unfinished( $user_id, 'no administrator to hand the site content to' );
				return false;
			}

			/**
			 * Fires immediately before a member's account is deleted, after MediaVerse removed their data.
			 *
			 * @since 2.1.0
			 *
			 * @param int $user_id Member.
			 */
			do_action( 'mvs_account_deletion_executing', $user_id );

			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			// Single site: the account goes. Multisite: the member leaves this site only.
			if ( ! wp_delete_user( $user_id, $admin ) ) {
				self::log_unfinished( $user_id, 'WordPress did not delete the account' );
				return false;
			}
			delete_user_option( $user_id, self::PAUSE_OPTION ); // Multisite: the account lives on elsewhere, unpaused.
			self::$paused_memo = null;
		}
		if ( 'request-confirmed' === get_post_status( $request_id ) ) {
			if ( ! function_exists( '_wp_privacy_completed_request' ) ) {
				require_once ABSPATH . 'wp-admin/includes/privacy-tools.php';
			}
			_wp_privacy_completed_request( $request_id );
		}
		return true;
	}

	/**
	 * The member a confirmed (or completed) "Delete my account" request is about, or null when it must not finish on
	 * its own (pending or withdrawn, not flagged, another member, or an administrator).
	 *
	 * @param int $request_id  The user_request post.
	 * @param int $expect_user The member it must name.
	 * @return WP_User|null
	 */
	private static function member_to_delete( int $request_id, int $expect_user ): ?WP_User {
		$request = wp_get_user_request( $request_id );
		// Completed counts too: the owner pressed Erase in Tools during the wait. The erasers held off (eraser_hold()),
		// so the job still deletes everything and the account on the date, never unpauses the member.
		if ( ! $request || 'remove_personal_data' !== $request->action_name || ! in_array( $request->status, array( 'request-confirmed', 'request-completed' ), true ) || empty( $request->request_data[ self::REQUEST_FLAG ] ) ) {
			return null;
		}
		if ( (int) ( $request->request_data[ self::REQUEST_USER_KEY ] ?? 0 ) !== $expect_user ) {
			return null;
		}
		$user = get_userdata( $expect_user );
		return $user && ! user_can( $user, 'manage_options' ) ? $user : null;
	}

	/**
	 * Whether MediaVerse holds anything for this user id, so a member with nothing to clear queues no job.
	 *
	 * @param int $uid The member.
	 * @return bool
	 */
	private static function holds( int $uid ): bool {
		if ( ( new \WPMediaVerse\Privacy\MemberPurger() )->holds( $uid ) || ( new \WPMediaVerse\Repository\MemberEraseRepository() )->album_ids( $uid, 1 ) || get_option( self::ALBUMS_PREFIX . $uid ) ) {
			return true;
		}
		/**
		 * Whether an extension holds data for this user id, so the delete job is queued for it. Return true when the
		 * `mvs_erase_user_pass` filter would clear something.
		 *
		 * @since 2.8.3
		 *
		 * @param bool $has Default false.
		 * @param int  $uid The member.
		 */
		return (bool) apply_filters( 'mvs_member_has_data', false, $uid );
	}

	/**
	 * Rows per kind one page clears.
	 *
	 * @return int
	 */
	private static function batch(): int {
		/**
		 * Rows per kind one page of the delete job clears.
		 *
		 * @since 2.8.3
		 *
		 * @param int $batch Rows. Default 100.
		 */
		return max( 1, (int) apply_filters( 'mvs_account_delete_batch', 100 ) );
	}

	/**
	 * Seconds between two pages of the job.
	 *
	 * @return int
	 */
	private static function gap(): int {
		/**
		 * Seconds between two pages of the delete job, so it shares the scheduler with the rest of the site.
		 *
		 * @since 2.8.3
		 *
		 * @param int $gap Seconds. Default 5.
		 */
		return max( 0, (int) apply_filters( 'mvs_account_delete_gap', 5 ) );
	}

	/**
	 * The first administrator (lowest id) other than the member, who receives site content they leave behind.
	 *
	 * @param int $exclude The member.
	 * @return int 0 when none.
	 */
	private static function first_admin_id( int $exclude ): int {
		$ids = get_users(
			array(
				'role'    => 'administrator',
				'exclude' => array( $exclude ),
				'number'  => 1,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'fields'  => 'ID',
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Option holding one member's job.
	 *
	 * @param int $uid The member.
	 * @return string
	 */
	/**
	 * A departing member's albums and collections are always deleted (owner, 2026-12-29), even when core is about to
	 * hand their posts to the "Attribute all content to" user. Runs on `delete_user` and `remove_user_from_blog`, before
	 * core reassigns: records their ids in an option of their own that only the delete job clears (a deleted account
	 * cannot be cancelled), and makes them private at once so nothing stays public until the job deletes them.
	 *
	 * @param int $uid The departing member.
	 * @return void
	 */
	public static function record_albums( int $uid ): void {
		global $wpdb;
		$repo = new \WPMediaVerse\Repository\MemberEraseRepository();
		$ids  = array();
		do {
			$page = $repo->album_ids( $uid, 500, $ids ? (int) end( $ids ) : 0 );
			$full = 500 === count( $page );
			if ( $page ) {
				$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'private' WHERE post_status <> 'trash' AND ID IN ( " . implode( ',', $page ) . ' )' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- a list of ints.
				array_map( 'clean_post_cache', $page );
				$ids = array_merge( $ids, $page );
			}
		} while ( $full );
		if ( $ids ) {
			$key = self::ALBUMS_PREFIX . $uid;
			update_option( $key, array_values( array_unique( array_merge( array_map( 'intval', (array) get_option( $key, array() ) ), $ids ) ) ), false );
		}
	}

	/**
	 * Delete a page of the albums and collections record_albums() kept for the member, whatever their status and author
	 * now, taking each id off the list; the option goes when the list is empty.
	 *
	 * @param int $uid   The member.
	 * @param int $batch Page size.
	 * @return int Posts deleted.
	 */
	private static function delete_recorded_albums( int $uid, int $batch ): int {
		$key = self::ALBUMS_PREFIX . $uid;
		$ids = array_map( 'intval', (array) get_option( $key, array() ) );
		if ( ! $ids ) {
			return 0;
		}
		$deleted = 0;
		$page    = array_slice( $ids, 0, $batch );
		foreach ( $page as $id ) {
			$post = get_post( $id );
			if ( $post && in_array( $post->post_type, array( 'mvs_album', 'mvs_collection' ), true ) ) {
				$deleted += wp_delete_post( $id, true ) ? 1 : 0;
			}
		}
		$left = array_slice( $ids, $batch );
		if ( $left ) {
			update_option( $key, $left, false );
		} else {
			delete_option( $key );
		}
		return max( 1, $deleted );
	}

	private static function erase_key( int $uid ): string {
		return self::JOB_PREFIX . $uid;
	}

	/**
	 * Queue (or move) the member's one job. One pending copy only: a double click or a retry can't start a second.
	 *
	 * @param int $timestamp When.
	 * @param int $user_id   The member.
	 * @return bool
	 */
	private static function queue_at( int $timestamp, int $user_id ): bool {
		self::cancel_job( $user_id );
		// at_once(): the copy running now does not count, so a page can queue the next one from its own run.
		return \WPMediaVerse\Core\Jobs::at_once( max( time(), $timestamp ), self::ERASE_HOOK, self::job_args( $user_id ) );
	}

	/**
	 * Drop the member's pending job in either scheduler.
	 *
	 * @param int $user_id The member.
	 */
	private static function cancel_job( int $user_id ): void {
		\WPMediaVerse\Core\Jobs::cancel( self::ERASE_HOOK, self::job_args( $user_id ) );
	}

	/**
	 * Arguments of a member's job.
	 *
	 * @param int $user_id The member.
	 * @return list<int>
	 */
	private static function job_args( int $user_id ): array {
		return array( $user_id, get_current_blog_id() );
	}

	/**
	 * Lists and counts are cached: a pause or a cancel must show at once, not when the cache expires.
	 */
	private static function flush_cache(): void {
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( $container->has( 'cache' ) ) {
			$container->get( 'cache' )->flush_all();
		}
	}

	/**
	 * Say in the log that a member's deletion stopped, and where the owner finishes it.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 */
	private static function log_unfinished( int $user_id, string $why ): void {
		LoggerService::error( 'account-deletion', self::unfinished_message( $user_id, $why ), array( 'user_id' => $user_id ) );
	}

	/**
	 * The job gives up: log it and fail the run, so Action Scheduler marks the action failed with this message. The
	 * state and the pause stay for the owner to finish.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function give_up( int $user_id, string $why ): never {
		self::log_unfinished( $user_id, $why );
		throw new \RuntimeException( esc_html( self::unfinished_message( $user_id, $why ) ) );
	}

	/**
	 * The words of a stopped job.
	 *
	 * @param int    $user_id The member.
	 * @param string $why     What stopped it.
	 * @return string
	 */
	private static function unfinished_message( int $user_id, string $why ): string {
		return "Deleting the MediaVerse data of user {$user_id} stopped: {$why}. Finish it in Tools > Erase Personal Data, then delete the user in Users.";
	}
}
