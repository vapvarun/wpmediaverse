<?php
/**
 * Messaging service — conversations and messages CRUD, privacy, follow-gate.
 *
 * @package WPMediaVerse
 * @since   1.1.0
 */

namespace WPMediaVerse\Messaging;

defined( 'ABSPATH' ) || exit;


class MessagingService {

	/**
	 * Rate limit constants.
	 */
	const RATE_MESSAGES_PER_MIN  = 30;
	const RATE_CONVOS_PER_HOUR   = 10;
	const MAX_MESSAGE_LENGTH     = 2000;
	const UNSEND_WINDOW_SECONDS  = 900; // 15 min.
	const MAX_PINNED             = 3;
	const ONLINE_THRESHOLD       = 120; // 2 min.
	const MAX_GROUP_PARTICIPANTS = 50; // Group conversation hard cap (incl. creator).
	const POLL_OVERLAP           = 2; // Seconds BOTH poll cursors look back (see poll()).
	const COALESCE_SECONDS       = 30;
	const REMOVED_META           = '_mvs_removed_message'; // User meta, one row per message removed for that member.

	// -------------------------------------------------------------------------
	// Privacy & Access
	// -------------------------------------------------------------------------

	/**
	 * Check if a user can message another user.
	 *
	 * @param int $sender_id   Sender user ID.
	 * @param int $recipient_id Recipient user ID.
	 * @return array{allowed: bool, reason: string, is_request: bool}
	 */
	public function can_message( int $sender_id, int $recipient_id ): array {
		if ( $sender_id === $recipient_id ) {
			return array(
				'allowed'    => false,
				'reason'     => 'cannot_message_self',
				'is_request' => false,
			);
		}

		// Block check via ReportService.
		$report_service = \WPMediaVerse\Core\Plugin::container()->get( 'reports' );
		if ( $report_service && $report_service->is_blocked_either_way( $sender_id, $recipient_id ) ) {
			return array(
				'allowed'    => false,
				'reason'     => 'blocked',
				'is_request' => false,
			);
		}

		/**
		 * Whether a member may message another member.
		 *
		 * Lets a community plugin apply its own block list. Return false to refuse.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $allowed      Default true.
		 * @param int  $sender_id    Sender user ID.
		 * @param int  $recipient_id Recipient user ID.
		 */
		$allowed = apply_filters( 'mvs_can_send_message', true, $sender_id, $recipient_id );
		if ( ! $allowed ) {
			/**
			 * Filters the denial reason when the mvs_can_send_message gate blocks a send.
			 *
			 * The gate itself is boolean, so an integrator that denies for more than
			 * one cause (e.g. a hard block vs a "who can DM me" privacy preference) can
			 * report the specific reason here, letting clients show an accurate notice
			 * instead of a generic "blocked". Defaults to 'blocked'. The value should be
			 * one of the codes denial_message() understands.
			 *
			 * @since 1.8.0
			 *
			 * @param string $reason       Default 'blocked'.
			 * @param int    $sender_id    Sender user ID.
			 * @param int    $recipient_id Recipient user ID.
			 */
			$reason = (string) apply_filters( 'mvs_dm_denial_reason', 'blocked', $sender_id, $recipient_id );
			return array(
				'allowed'    => false,
				'reason'     => $reason,
				'is_request' => false,
			);
		}

		// Min account age check.
		$min_age = (int) get_option( 'mvs_dm_min_age', 0 );
		if ( $min_age > 0 ) {
			$sender = get_userdata( $sender_id );
			if ( $sender ) {
				$reg_time = strtotime( $sender->user_registered );
				$age_days = ( time() - $reg_time ) / DAY_IN_SECONDS;
				if ( $age_days < $min_age ) {
					return array(
						'allowed'    => false,
						'reason'     => 'account_too_new',
						'is_request' => false,
					);
				}
			}
		}

		// DM access level. The site-wide `mvs_dm_access` option is a CEILING:
		// the recipient's own per-user meta may only narrow it (e.g. global
		// "everyone" + user "mutual" -> "mutual"), never widen past it (e.g.
		// global "nobody" + user "everyone" must stay "nobody"). Without this,
		// a recipient's per-user meta could silently re-open DMs an admin
		// disabled site-wide.
		$global_access = get_option( 'mvs_dm_access', 'everyone' );
		$user_access   = get_user_meta( $recipient_id, '_mvs_dm_access', true );
		$access        = \WPMediaVerse\Core\Plugin::resolve_privacy_ceiling(
			$global_access,
			$user_access,
			array( 'everyone', 'followers', 'mutual', 'nobody' )
		);

		/**
		 * Filters who may message the recipient.
		 *
		 * @since 1.0.0
		 *
		 * @param string $access       'everyone', 'followers', 'mutual' or 'nobody'.
		 * @param int    $sender_id    Sender user ID.
		 * @param int    $recipient_id Recipient user ID.
		 */
		$access = apply_filters( 'mvs_dm_access_level', $access, $sender_id, $recipient_id );

		if ( 'nobody' === $access ) {
			return array(
				'allowed'    => false,
				'reason'     => 'dms_disabled',
				'is_request' => false,
			);
		}

		// For followers/mutual checks, use free plugin's FollowService.
		$follow_service = \WPMediaVerse\Core\Plugin::container()->get( 'follows' );

		switch ( $access ) {
			case 'followers':
				if ( $follow_service && ! $follow_service->is_following( $sender_id, $recipient_id ) ) {
					return array(
						'allowed'    => true,
						'reason'     => 'request',
						'is_request' => true,
					);
				}
				break;

			case 'mutual':
				if ( $follow_service ) {
					$a_follows_b = $follow_service->is_following( $sender_id, $recipient_id );
					$b_follows_a = $follow_service->is_following( $recipient_id, $sender_id );
					if ( ! $a_follows_b || ! $b_follows_a ) {
						if ( $a_follows_b ) {
							return array(
								'allowed'    => true,
								'reason'     => 'request',
								'is_request' => true,
							);
						}
						return array(
							'allowed'    => false,
							'reason'     => 'mutual_follow_required',
							'is_request' => false,
						);
					}
				}
				break;
		}

		return array(
			'allowed'    => true,
			'reason'     => '',
			'is_request' => false,
		);
	}

	/**
	 * Human-readable message for a DM denial reason code.
	 *
	 * Maps the stable reason codes returned by can_message(), find_or_create_conversation(),
	 * and send_message() (blocked, dms_disabled, mutual_follow_required, account_too_new,
	 * rate_limited, not_participant, content_too_long, …) to a default sentence, so REST
	 * responses are self-describing for native-app clients that consume mvs/v1 directly.
	 * Apps may localize from the code instead; the string is filterable via
	 * `mvs_dm_denial_message` for per-site / per-locale overrides.
	 *
	 * @param string $reason   Reason code.
	 * @param string $fallback Sentence a host gave with its own code (a WP_Error message from
	 *                         mvs_message_content_check). Used only for a code this plugin does not know,
	 *                         so a host's "Your account is suspended" is not replaced by a generic line.
	 * @return string Default human-readable message.
	 */
	public function denial_message( string $reason, string $fallback = '' ): string {
		$messages = array(
			'blocked'                => __( 'You can no longer message this member.', 'wpmediaverse' ),
			'dms_disabled'           => __( 'This member isn’t accepting messages right now.', 'wpmediaverse' ),
			'mutual_follow_required' => __( 'This member only accepts messages from people they follow back.', 'wpmediaverse' ),
			'connections_only'       => __( 'This member only accepts messages from their connections.', 'wpmediaverse' ),
			'account_too_new'        => __( 'Your account is too new to message this member yet.', 'wpmediaverse' ),
			'cannot_message_self'    => __( 'You can’t send a message to yourself.', 'wpmediaverse' ),
			'rate_limited'           => __( 'You’re sending messages too quickly. Please wait a moment and try again.', 'wpmediaverse' ),
			'not_participant'        => __( 'You can no longer post to this conversation.', 'wpmediaverse' ),
			'channel_read_only'      => __( 'You can read this chat but not write in it.', 'wpmediaverse' ),
			'request_declined'       => __( 'This member isn’t accepting messages from you.', 'wpmediaverse' ),
			'content_too_long'       => __( 'That message is too long to send.', 'wpmediaverse' ),
			'empty_content'          => __( 'Your message is empty.', 'wpmediaverse' ),
			'not_found'              => __( 'That message is no longer here.', 'wpmediaverse' ),
			'not_sender'             => __( 'You can only edit your own messages.', 'wpmediaverse' ),
			'window_expired'         => __( 'The time to edit this message has passed.', 'wpmediaverse' ),
			'edit_unavailable'       => __( 'This message cannot be edited.', 'wpmediaverse' ),
			'remove_unavailable'     => __( 'Removing a message for yourself is turned off here.', 'wpmediaverse' ),
			'db_error'               => __( 'That could not be saved. Try again.', 'wpmediaverse' ),
			'invalid_recipient'      => __( 'That member could not be found.', 'wpmediaverse' ),
			'attachment_unavailable' => __( 'That file can’t be sent. It may have been removed or made private.', 'wpmediaverse' ),
		);

		$message = $messages[ $reason ] ?? ( '' !== $fallback ? $fallback : __( 'This message could not be delivered.', 'wpmediaverse' ) );

		/**
		 * Filters the human-readable message for a DM denial reason code.
		 *
		 * @since 1.8.0
		 *
		 * @param string $message Default message.
		 * @param string $reason  Reason code.
		 */
		return (string) apply_filters( 'mvs_dm_denial_message', $message, $reason );
	}

	// -------------------------------------------------------------------------
	// Rate Limiting
	// -------------------------------------------------------------------------

	/**
	 * Check message rate limit.
	 *
	 * @param int $user_id User ID.
	 * @return bool True if within limit.
	 */
	public function check_message_rate( int $user_id ): bool {
		/**
		 * Filters how many messages a member may send per minute.
		 *
		 * @since 1.0.0
		 *
		 * @param int $limit Default 30.
		 */
		$limit = (int) apply_filters( 'mvs_dm_message_rate_limit', self::RATE_MESSAGES_PER_MIN );
		$key   = 'mvs_dm_msg_rate_' . $user_id;
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Check conversation creation rate limit.
	 *
	 * @param int $user_id User ID.
	 * @return bool True if within limit.
	 */
	public function check_convo_rate( int $user_id ): bool {
		/**
		 * Filters how many conversations a member may start per hour.
		 *
		 * @since 1.0.0
		 *
		 * @param int $limit Default 10.
		 */
		$limit = (int) apply_filters( 'mvs_dm_convo_rate_limit', self::RATE_CONVOS_PER_HOUR );
		$key   = 'mvs_dm_convo_rate_' . $user_id;
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return true;
	}

	/**
	 * Check for duplicate message (anti-spam).
	 *
	 * @param int    $user_id User ID.
	 * @param string $content Message content.
	 * @return bool True if duplicate detected.
	 */
	public function is_duplicate( int $user_id, string $content ): bool {
		$key  = 'mvs_dm_dup_' . $user_id;
		$hash = md5( $content );
		$last = get_transient( $key );

		if ( $last === $hash ) {
			return true;
		}

		set_transient( $key, $hash, 5 );
		return false;
	}

	// -------------------------------------------------------------------------
	// Conversations
	// -------------------------------------------------------------------------

	/**
	 * The refusal for a blocked pair, or null when neither has blocked the other.
	 *
	 * Checked before the lookup, in either direction, so a blocked member cannot
	 * reopen an existing thread. Only a block refuses here; a privacy setting
	 * ("who can message me") never closes a thread two people already have.
	 *
	 * @param int $user_a Caller.
	 * @param int $user_b Other member.
	 * @return array{conversation_id:int,created:bool,status:string}|null
	 */
	private function blocked_pair_refusal( int $user_a, int $user_b ): ?array {
		$access = $this->can_message( $user_a, $user_b );
		if ( $access['allowed'] || 'blocked' !== $access['reason'] ) {
			return null;
		}
		return array(
			'conversation_id' => 0,
			'created'         => false,
			'status'          => 'blocked',
		);
	}

	/**
	 * Find or create a 1:1 conversation.
	 *
	 * @param int   $user_a First user (the initiator).
	 * @param int   $user_b Second user (the recipient).
	 * @param array $args   Optional. When $args['force_request'] is true, a newly
	 *                      created conversation marks the recipient as a pending
	 *                      request even when their DM access would otherwise allow
	 *                      an active thread, for first-contact flows such as a
	 *                      connection request that carries a note (the recipient
	 *                      accepts or declines before the thread opens). Every
	 *                      denial — hard block, DMs-disabled, self, too-new,
	 *                      mutual-follow-required, rate limit — is still enforced
	 *                      first; the flag applies only once the send is already
	 *                      permitted. `created_at` (optional): backdated UTC
	 *                      timestamp for the whole thread (importer seam, see
	 *                      Core\Dates::resolve_backdate()). Default empty array.
	 * @return array{conversation_id: int, created: bool, status: string}
	 */
	public function find_or_create_conversation( int $user_a, int $user_b, array $args = array() ): array {
		global $wpdb;

		// Before the lookup: with one user on both sides of the self-join below,
		// any of their direct conversations matched, so "message myself" opened
		// a conversation with somebody else.
		if ( $user_a === $user_b ) {
			return array(
				'conversation_id' => 0,
				'created'         => false,
				'status'          => 'cannot_message_self',
			);
		}

		$blocked = $this->blocked_pair_refusal( $user_a, $user_b );
		if ( $blocked ) {
			return $blocked;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		// The pair's direct conversation, including one this user deleted: a pair
		// keeps one thread and "Delete" only sets a clear watermark (see
		// leave_conversation()). Newest first keeps older duplicates deterministic.
		$existing_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p1.conversation_id
				FROM {$part_table} p1
				INNER JOIN {$part_table} p2 ON p1.conversation_id = p2.conversation_id
				INNER JOIN {$conv_table} c ON c.id = p1.conversation_id
				WHERE p1.user_id = %d AND p2.user_id = %d AND c.type = 'direct'
				ORDER BY p1.conversation_id DESC
				LIMIT 1",
				$user_a,
				$user_b
			)
		);

		if ( $existing_id ) {
			// Reactivate if the current user had left.
			$wpdb->update(
				$part_table,
				array(
					'status'      => 'active',
					'is_archived' => 0,
				),
				array(
					'conversation_id' => $existing_id,
					'user_id'         => $user_a,
				),
				array( '%s', '%d' ),
				array( '%d', '%d' )
			);

			$participant = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT status FROM {$part_table} WHERE conversation_id = %d AND user_id = %d",
					$existing_id,
					$user_a
				)
			);

			return array(
				'conversation_id' => (int) $existing_id,
				'created'         => false,
				'status'          => $participant ? $participant->status : 'active',
			);
		}

		// Check access.
		$access = $this->can_message( $user_a, $user_b );
		if ( ! $access['allowed'] ) {
			return array(
				'conversation_id' => 0,
				'created'         => false,
				'status'          => $access['reason'],
			);
		}

		// Rate limit.
		if ( ! $this->check_convo_rate( $user_a ) ) {
			return array(
				'conversation_id' => 0,
				'created'         => false,
				'status'          => 'rate_limited',
			);
		}

		// Importer seam: $args['created_at'] backdates the conversation (and the
		// participants' joined_at below) so a migrated DM history keeps its
		// original dates. resolve_backdate() returns null for live callers.
		$now = \WPMediaVerse\Core\Dates::resolve_backdate( isset( $args['created_at'] ) ? (string) $args['created_at'] : null ) ?? current_time( 'mysql', true );

		$wpdb->insert(
			$conv_table,
			array(
				'type'             => 'direct',
				'created_by'       => $user_a,
				'last_activity_at' => $now,
				'created_at'       => $now,
			),
			array( '%s', '%d', '%s', '%s' )
		);
		$conv_id = (int) $wpdb->insert_id;

		if ( ! $conv_id ) {
			return array(
				'conversation_id' => 0,
				'created'         => false,
				'status'          => 'db_error',
			);
		}

		// Add creator as active participant.
		$wpdb->insert(
			$part_table,
			array(
				'conversation_id' => $conv_id,
				'user_id'         => $user_a,
				'status'          => 'active',
				'joined_at'       => $now,
			),
			array( '%d', '%d', '%s', '%s' )
		);

		// Add recipient — pending request when the DM access requires one, or when
		// the caller explicitly forces a request (first-contact flows). Reached
		// only after can_message() allowed the send and the rate limit passed, so
		// forcing a request can never bypass a block, a disabled inbox, or a limit.
		$force_request    = ! empty( $args['force_request'] );
		$recipient_status = ( $access['is_request'] || $force_request ) ? 'request_pending' : 'active';

		$wpdb->insert(
			$part_table,
			array(
				'conversation_id' => $conv_id,
				'user_id'         => $user_b,
				'status'          => $recipient_status,
				'joined_at'       => $now,
			),
			array( '%d', '%d', '%s', '%s' )
		);

		// phpcs:enable

		/**
		 * Fires when a new conversation is created.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $conv_id         Conversation ID.
		 * @param int   $user_a          Creator user ID.
		 * @param int[] $participant_ids All participant user IDs.
		 */
		do_action( 'mvs_conversation_created', $conv_id, $user_a, array( $user_a, $user_b ) );

		// Deliberately NOT firing mvs_message_sent here.
		//
		// Firing it with message_id 0 "so DM notifications reach the
		// recipient even when the conversation is created without an initial
		// send_message() call" would be wrong - creating a conversation is not
		// sending a message, and every listener takes it at its word: our own
		// NotificationListener and BuddyNext's bridge would both tell the recipient
		// "X sent you a message" while mvs_messages holds nothing. Opening a
		// compose window and picking a recipient would be enough to notify them.
		//
		// Anyone who wants the create signal has mvs_conversation_created
		// above; the real send fires mvs_message_sent with a real id.

		return array(
			'conversation_id' => $conv_id,
			'created'         => true,
			'status'          => $recipient_status,
		);
	}

	/**
	 * Get conversations for a user.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $tab      Tab: all, unread, requests.
	 * @param int    $per_page Items per page.
	 * @param int    $page     Page number.
	 * @return array
	 */
	public function get_conversations( int $user_id, string $tab = 'all', int $per_page = 20, int $page = 1 ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$msg_table  = $wpdb->prefix . 'mvs_messages';

		$offset = ( $page - 1 ) * $per_page;

		list( $where_sql, $params ) = $this->conversation_tab_where( $user_id, $tab );

		$conversations = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.*, p.last_read_at, p.is_muted, p.muted_until, p.is_pinned, p.is_archived, p.status AS participant_status, p.cleared_up_to
				FROM {$conv_table} c
				INNER JOIN {$part_table} p ON p.conversation_id = c.id
				WHERE {$where_sql}
				ORDER BY p.is_pinned DESC, c.last_activity_at DESC
				LIMIT %d OFFSET %d",
				array_merge( $params, array( $per_page, $offset ) )
			)
		);

		// phpcs:enable

		return $this->enrich_conversations( $conversations, $user_id );
	}

	/**
	 * Total conversations for a tab, for honest pagination.
	 *
	 * Shares conversation_tab_where() with get_conversations() so the count can
	 * never drift from the list it counts. A page with no total leaves a
	 * client unable to tell a short page from the
	 * last page (big-site checklist items 1 and 4).
	 *
	 * @param int    $user_id User ID.
	 * @param string $tab     Tab: all, unread, requests, archived.
	 * @return int
	 */
	public function count_conversations( int $user_id, string $tab = 'all' ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		list( $where_sql, $params ) = $this->conversation_tab_where( $user_id, $tab );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM {$conv_table} c
				INNER JOIN {$part_table} p ON p.conversation_id = c.id
				WHERE {$where_sql}",
				$params
			)
		);

		// phpcs:enable

		return $total;
	}

	/**
	 * Build the participant WHERE clause for a conversation-list tab.
	 *
	 * Single source of truth for tab semantics — get_conversations() and
	 * count_conversations() both consume it.
	 *
	 * @param int    $user_id User ID.
	 * @param string $tab     Tab slug.
	 * @return array{0:string,1:array} WHERE SQL and its prepare() params.
	 */
	private function conversation_tab_where( int $user_id, string $tab ): array {
		// A direct conversation nobody has written in yet is listed only for the
		// member who opened it: picking a recipient must not put an empty thread
		// in the other member's inbox before anything is sent.
		$where_parts = array( 'p.user_id = %d', "( c.type <> 'direct' OR c.last_message_id IS NOT NULL OR c.created_by = %d )" );
		$params      = array( $user_id, $user_id );

		// A place's channel has its own tab, so a busy one never buries personal conversations.
		if ( 'channels' === $tab ) {
			$ids           = Channels::readable_ids( $user_id );
			$where_parts[] = "p.status = 'active'";
			$where_parts[] = $ids ? 'c.id IN (' . implode( ',', $ids ) . ')' : '1 = 0';
			return array( implode( ' AND ', $where_parts ), $params );
		}
		$where_parts[] = "c.type <> 'channel'";

		switch ( $tab ) {
			case 'unread':
				$where_parts[] = "p.status = 'active'";
				$where_parts[] = 'p.is_archived = 0';
				$where_parts[] = '(p.last_read_at IS NULL OR c.last_activity_at > p.last_read_at)';
				$where_parts[] = 'c.last_message_id IS NOT NULL';
				break;

			case 'requests':
				$where_parts[] = "p.status = 'request_pending'";
				break;

			case 'archived':
				// Archived is the ONLY tab that shows archived rows, and it
				// ignores is_archived in the other direction. Without it a
				// member who archived a conversation would have no way back to it:
				// PATCH /conversations/{id} accepts is_archived and the row
				// would then vanish from every available tab.
				$where_parts[] = "p.status = 'active'";
				$where_parts[] = 'p.is_archived = 1';
				break;

			default: // all.
				// Requests are deliberately excluded here. They have their own
				// tab, and listing them in both meant a message from someone
				// you don't follow appeared twice — once as a pending request
				// and once as if it were already an accepted conversation
				$where_parts[] = "p.status = 'active'";
				$where_parts[] = 'p.is_archived = 0';
				break;
		}

		return array( implode( ' AND ', $where_parts ), $params );
	}

	/**
	 * Attach participants, unread counts and ISO timestamps to a conversation row set.
	 *
	 * @param array $conversations Raw rows.
	 * @param int   $user_id       Viewer.
	 * @return array
	 */
	private function enrich_conversations( array $conversations, int $user_id ): array {
		if ( empty( $conversations ) ) {
			return $conversations;
		}

		$conversation_ids = array_map(
			static function ( $conv ) {
				return (int) $conv->id;
			},
			$conversations
		);

		// Batched for the whole page — one IN() query for participants, one
		// UNION query for unread counts, instead of 3 queries PER conversation
		// (big-site checklist item 3: otherwise the inbox scales query count with
		// conversation count).
		$participants_by_conversation = $this->get_participants_for_conversations( $conversation_ids );
		$unread_by_conversation       = $this->batch_unread_counts( $conversations, $user_id );

		$removed = self::removed_ids( $user_id );
		$blocked = $user_id ? array_map( 'intval', \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $user_id ) ) : array();
		foreach ( $conversations as &$conv ) {
			$cid                        = (int) $conv->id;
			$conv->participants         = self::with_deleted_account( $conv, $this->mask_blocked_presence( $participants_by_conversation[ $cid ] ?? array(), $user_id, $blocked ) );
			$conv->unread_count         = $unread_by_conversation[ $cid ] ?? 0;
			$conv->created_at_gmt       = self::to_iso8601( (string) ( $conv->created_at ?? '' ) );
			$conv->last_activity_at_gmt = self::to_iso8601( (string) ( $conv->last_activity_at ?? '' ) );
			self::cast_member_flags( $conv );
			$this->suppress_cleared_preview( $conv );
			$this->preview_past_removed( $conv, $removed, $user_id );
			// The last line may be from someone this member does not see.
			if ( $blocked && Channels::TYPE === ( $conv->type ?? '' ) ) {
				$conv->last_message_preview = '';
			}
		}
		unset( $conv );

		return $conversations;
	}

	/**
	 * The sender has read their own message, and sending ends their typing marker.
	 *
	 * @param int    $conversation_id Conversation.
	 * @param int    $sender_id       Sender.
	 * @param string $now             Send time (UTC MySQL).
	 */
	private function mark_sent( int $conversation_id, int $sender_id, string $now ): void {
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_conversation_participants',
			array(
				'last_read_at' => $now,
				'typing_until' => null,
			),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $sender_id,
			),
			array( '%s', null ),
			array( '%d', '%d' )
		);
	}

	/**
	 * Hide presence across a block: a blocked pair never sees each other online,
	 * nor when the other last read the chat (a read time that moves says the
	 * other is active). Both directions of the block; every route that returns
	 * participants passes through here, so they cannot differ. The same goes for
	 * anyone whose online status this viewer may not see (mvs_show_online_status).
	 *
	 * @since 2.8.2 Also nulls last_read_at and last_read_at_gmt.
	 * @since 2.8.3 Also covers a member whose online status is hidden.
	 *
	 * @param array<int,array<string,mixed>> $participants Participant rows.
	 * @param int                            $viewer_id    Member reading them.
	 * @param int[]|null                     $blocked      The viewer's blocks, when a list already has them.
	 * @return array<int,array<string,mixed>>
	 */
	public function mask_blocked_presence( array $participants, int $viewer_id, ?array $blocked = null ): array {
		$blocked = $blocked ?? $this->blocked_ids( $viewer_id );
		foreach ( $participants as &$p ) {
			$id = (int) ( $p['id'] ?? 0 );
			if ( $this->presence_hidden( $viewer_id, $id, $blocked ) ) {
				$p['is_online']        = false;
				$p['last_active']      = null;
				$p['last_read_at']     = null;
				$p['last_read_at_gmt'] = null;
			}
		}
		unset( $p );
		return $participants;
	}

	/**
	 * Whether a viewer must not see a member's presence (online, last active, last read, typing): a block either
	 * way, or the member's online status hidden from this viewer. The one rule for every presence signal.
	 *
	 * @since 2.8.3
	 *
	 * @param int        $viewer_id Member looking.
	 * @param int        $member_id Member whose presence it is.
	 * @param int[]|null $blocked   The viewer's blocks, when a list already has them.
	 * @return bool
	 */
	public function presence_hidden( int $viewer_id, int $member_id, ?array $blocked = null ): bool {
		if ( $member_id <= 0 || $member_id === $viewer_id ) {
			return false;
		}
		$blocked = $blocked ?? $this->blocked_ids( $viewer_id );
		if ( in_array( $member_id, $blocked, true ) ) {
			return true;
		}
		/**
		 * Whether the viewer may see a member's online status.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $show      Default true.
		 * @param int  $viewer_id Current user ID.
		 * @param int  $user_id   Member whose status is asked.
		 */
		return ! apply_filters( 'mvs_show_online_status', true, $viewer_id, $member_id );
	}

	/**
	 * Members blocked either way by the viewer, as ints.
	 *
	 * @param int $viewer_id Member.
	 * @return int[]
	 */
	private function blocked_ids( int $viewer_id ): array {
		return $viewer_id ? array_map( 'intval', \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $viewer_id ) ) : array();
	}

	/**
	 * Who a deleted account is to the people left in its conversations: "Deleted account" with the default avatar.
	 *
	 * @since 2.8.3
	 *
	 * @return array{name:string,avatar:string}
	 */
	public static function deleted_account(): array {
		return array(
			'name'   => __( 'Deleted account', 'wpmediaverse' ),
			'avatar' => (string) get_avatar_url( 0, array( 'size' => 96 ) ),
		);
	}

	/**
	 * A one to one thread whose other member deleted their account has only the viewer left in it: name the other
	 * side "Deleted account", or every client names the thread after the viewer.
	 *
	 * @since 2.8.3
	 *
	 * @param object                         $conv         Conversation row.
	 * @param array<int,array<string,mixed>> $participants Its participants.
	 * @return array<int,array<string,mixed>>
	 */
	private static function with_deleted_account( object $conv, array $participants ): array {
		if ( 'direct' !== ( $conv->type ?? '' ) || count( $participants ) > 1 ) {
			return $participants;
		}
		$gone           = self::deleted_account();
		$participants[] = array(
			'id'               => 0,
			'role'             => 'member',
			'display_name'     => $gone['name'],
			'avatar_url'       => $gone['avatar'],
			'profile_url'      => '',
			'status'           => 'deleted',
			'last_read_at'     => null,
			'last_read_at_gmt' => null,
			'is_online'        => false,
			'last_active'      => null,
		);
		return $participants;
	}

	/**
	 * The member's pin, mute and archive flags as booleans.
	 *
	 * The database returns "0"/"1" strings, and "0" is true in JavaScript, so
	 * every conversation read as pinned.
	 *
	 * @param object $conv Conversation row.
	 */
	private static function cast_member_flags( object $conv ): void {
		foreach ( array( 'is_pinned', 'is_muted', 'is_archived' ) as $flag ) {
			if ( isset( $conv->$flag ) ) {
				$conv->$flag = (bool) (int) $conv->$flag;
			}
		}
	}

	/**
	 * Participants for every conversation on a page, in one query.
	 *
	 * Replaces `get_participants()` called once per conversation. Also primes
	 * the WP user + usermeta cache for every distinct participant in one pass
	 * (`cache_users()`) so the per-user enrichment below (online status,
	 * avatar, display name) hits cache instead of re-introducing the same N+1
	 * one level down — participant count scales with conversation count for
	 * 1:1 DMs just as directly as the conversation count itself.
	 *
	 * Same per-row shape as `get_participants()`; `get_participants()` itself
	 * is untouched and still returns every participant status for a single
	 * conversation.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $conversation_ids Conversation ids on the page.
	 * @return array<int,array> Participants keyed by conversation_id.
	 */
	private function get_participants_for_conversations( array $conversation_ids ): array {
		$conversation_ids = array_values( array_unique( array_map( 'intval', $conversation_ids ) ) );
		if ( empty( $conversation_ids ) ) {
			return array();
		}

		global $wpdb;
		$part_table   = $wpdb->prefix . 'mvs_conversation_participants';
		$placeholders = implode( ',', array_fill( 0, count( $conversation_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// A channel lists nobody: its members are the place's, and there can be thousands.
				"SELECT p.conversation_id, p.user_id, p.role, p.status, p.last_read_at FROM {$part_table} p
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id AND c.type <> 'channel'
				WHERE p.conversation_id IN ({$placeholders})",
				$conversation_ids
			)
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$user_ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $rows, 'user_id' ) ) ) );
		cache_users( $user_ids );
		/**
		 * Fires after a batch of users is loaded into the user cache, so an
		 * avatar or profile plugin can prime its own data for the same ids in
		 * one query instead of one per row.
		 *
		 * @since 2.6.3
		 *
		 * @param int[] $user_ids User ids just primed.
		 */
		do_action( 'mvs_users_primed', $user_ids );

		$by_conversation = array();
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row->user_id );
			if ( ! $user ) {
				continue;
			}
			$by_conversation[ (int) $row->conversation_id ][] = array(
				'id'           => (int) $row->user_id,
				'role'         => isset( $row->role ) ? (string) $row->role : 'member',
				'display_name' => $user->display_name,
				'avatar_url'   => get_avatar_url( $row->user_id, array( 'size' => 96 ) ),
				'profile_url'  => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $row->user_id ),
				'status'       => $row->status,
				'last_read_at' => $row->last_read_at,
				'is_online'    => $this->is_user_online( (int) $row->user_id ),
				'last_active'  => $this->get_last_active( (int) $row->user_id ),
			);
		}

		return $by_conversation;
	}

	/**
	 * Unread counts for every conversation on a page, in one query.
	 *
	 * Each conversation has its own `last_read_at` / `cleared_up_to`
	 * threshold (already present on the joined row from `get_conversations()`
	 * / `get_conversation()`), so this is a bounded UNION ALL of one
	 * per-conversation subquery rather than a single GROUP BY — still exactly
	 * ONE round trip regardless of page size, replacing the 2 queries
	 * `get_conversation_unread_count()` ran per conversation.
	 *
	 * @since 2.6.0
	 *
	 * @param object[] $conversations Conversation rows carrying last_read_at + cleared_up_to.
	 * @param int      $user_id       Viewer.
	 * @return array<int,int> Unread counts keyed by conversation_id.
	 */
	private function batch_unread_counts( array $conversations, int $user_id ): array {
		if ( empty( $conversations ) ) {
			return array();
		}

		global $wpdb;
		$msg_table = $wpdb->prefix . 'mvs_messages';

		$not_removed = self::not_removed_sql( $user_id, '' );
		$selects     = array();
		$params      = array();
		foreach ( $conversations as $conv ) {
			$conversation_id = (int) $conv->id;
			$cleared_up_to   = (int) ( $conv->cleared_up_to ?? 0 );
			$last_read       = (string) ( $conv->last_read_at ?? '' );

			if ( '' === $last_read ) {
				$selects[] = 'SELECT %d AS conversation_id, COUNT(*) AS cnt FROM ' . $msg_table
					. " WHERE conversation_id = %d AND sender_id != %d AND message_type != 'system' AND " . self::visible_sql() . $not_removed . ' AND id > %d';
				$params    = array_merge( $params, array( $conversation_id, $conversation_id, $user_id, $cleared_up_to ) );
			} else {
				$selects[] = 'SELECT %d AS conversation_id, COUNT(*) AS cnt FROM ' . $msg_table
					. " WHERE conversation_id = %d AND sender_id != %d AND message_type != 'system' AND created_at > %s AND " . self::visible_sql() . $not_removed . ' AND id > %d';
				$params    = array_merge( $params, array( $conversation_id, $conversation_id, $user_id, $last_read, $cleared_up_to ) );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( implode( ' UNION ALL ', $selects ), $params ), ARRAY_A );

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (int) $row['conversation_id'] ] = (int) $row['cnt'];
		}

		return $counts;
	}

	/**
	 * Get conversation by ID with access check.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User requesting access.
	 * @return object|null
	 */
	public function get_conversation( int $conversation_id, int $user_id ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		$conv = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT c.*, p.last_read_at, p.is_muted, p.muted_until, p.is_pinned, p.is_archived, p.status AS participant_status, p.cleared_up_to
				FROM {$conv_table} c
				INNER JOIN {$part_table} p ON p.conversation_id = c.id AND p.user_id = %d
				WHERE c.id = %d",
				$user_id,
				$conversation_id
			)
		);

		// phpcs:enable

		if ( ! $conv ) {
			return null;
		}

		// Leaving or being removed from a GROUP ends membership: unlike a direct thread (where 'left' is
		// "delete for me" and the next message brings it back), a group is never revived, so a former
		// member must not keep reading what is posted after they went. Every thread route gates here.
		if ( 'group' === ( $conv->type ?? '' ) && 'active' !== ( $conv->participant_status ?? 'active' ) ) {
			return null;
		}

		if ( Channels::TYPE === ( $conv->type ?? '' ) ) {
			$access = Channels::access( (string) $conv->container_type, (int) $conv->container_id, $user_id );
			if ( ! $access['read'] || 'active' !== $conv->participant_status ) {
				return null;
			}
			$conv->can = $access;
			if ( Channels::hidden_senders( $conversation_id, $user_id ) ) {
				$conv->last_message_preview = '';
			}
		}

		// A group left without an admin (before 2.8.2 nothing replaced one) gets one the first time it is opened.
		if ( 'group' === ( $conv->type ?? '' ) ) {
			$this->ensure_group_admin( $conversation_id );
		}

		$conv->participants         = self::with_deleted_account( $conv, $this->mask_blocked_presence( $this->get_participants( $conversation_id ), $user_id ) );
		$conv->unread_count         = $this->get_conversation_unread_count( $conversation_id, $user_id );
		$conv->created_at_gmt       = self::to_iso8601( (string) ( $conv->created_at ?? '' ) );
		$conv->last_activity_at_gmt = self::to_iso8601( (string) ( $conv->last_activity_at ?? '' ) );
		self::cast_member_flags( $conv );
		$this->suppress_cleared_preview( $conv );
		$this->preview_past_removed( $conv, self::removed_ids( $user_id ), $user_id );

		return $conv;
	}

	/**
	 * Blank the stored last-message preview when it predates the requesting
	 * user's clear point.
	 *
	 * `last_message_id` / `last_message_preview` live on the conversation row
	 * and are shared by both participants; a user who deleted the thread must
	 * not see the pre-delete preview when the thread reactivates before any
	 * new message arrives. Rows expose `cleared_up_to`
	 * via the participant JOIN in get_conversations()/get_conversation().
	 *
	 * @since 2.2.1
	 *
	 * @param object $conv Conversation row (mutated in place).
	 */
	private function suppress_cleared_preview( object $conv ): void {
		$cleared = (int) ( $conv->cleared_up_to ?? 0 );
		if ( $cleared <= 0 ) {
			return;
		}

		if ( (int) ( $conv->last_message_id ?? 0 ) <= $cleared ) {
			$conv->last_message_id      = null;
			$conv->last_message_preview = '';
		}
	}

	/**
	 * When this member removed the conversation's last message for themselves, their list shows the one before it.
	 *
	 * @param object $conv    Conversation row; changed in place.
	 * @param int[]  $removed Messages the member removed (removed_ids()).
	 * @param int    $user_id Member.
	 * @return void
	 */
	private function preview_past_removed( object $conv, array $removed, int $user_id ): void {
		// An empty preview was blanked on purpose and stays so.
		if ( '' === (string) ( $conv->last_message_preview ?? '' ) || ! in_array( (int) ( $conv->last_message_id ?? 0 ), $removed, true ) ) {
			return;
		}
		$last                       = \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->newest_visible( (int) $conv->id, (int) ( $conv->cleared_up_to ?? 0 ), self::not_removed_sql( $user_id ) );
		$conv->last_message_id      = $last ? (int) $last->id : null;
		$conv->last_message_preview = $last ? $this->build_message_preview( (string) $last->content, (string) $last->message_type, (int) $last->attachment_id, (int) $last->media_id ) : '';
	}

	/**
	 * Which conversation a message belongs to.
	 *
	 * Used by the REST write gate to resolve the other party behind a
	 * message-scoped route (reacting to a message) without the gate reaching
	 * into the messages table itself.
	 *
	 * @since 2.1.0
	 *
	 * @param int $message_id Message ID.
	 * @return int Conversation ID, or 0 when the message is gone.
	 */
	public function get_message_conversation_id( int $message_id ): int {
		return \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->conversation_of( $message_id );
	}

	/**
	 * Who sent each message, for a page of messages (moderation, reports).
	 *
	 * @since 2.6.2
	 *
	 * @param int[] $message_ids Message ids.
	 * @return array<int,int> message id => sender id.
	 */
	public function get_message_senders( array $message_ids ): array {
		return \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->senders_of( $message_ids );
	}

	/**
	 * Whether one of these messages carries a media item, so a moderator can open the photo of a reported message.
	 *
	 * @since 2.8.3
	 *
	 * @param int[] $message_ids Message ids.
	 * @param int   $media_id    Media id.
	 * @return bool
	 */
	public function messages_carry_media( array $message_ids, int $media_id ): bool {
		return \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->any_carries_media( $message_ids, $media_id );
	}

	/**
	 * Largest group conversation allowed, creator included.
	 *
	 * @since 2.6.2
	 *
	 * @param int                  $user_id Member creating the group or adding to it.
	 * @param array<string, mixed> $context `conversation_id` when adding to an existing group, plus create options.
	 * @return int
	 */
	public function max_group_participants( int $user_id, array $context = array() ): int {
		/**
		 * Filters the largest group conversation, creator included.
		 *
		 * Checked when a group is created and when a member is added, so a
		 * membership plan can size groups per member.
		 *
		 * @since 2.6.2
		 *
		 * @param int   $max     Default self::MAX_GROUP_PARTICIPANTS.
		 * @param int   $user_id Member creating or adding.
		 * @param array $context Conversation id and create options.
		 */
		return max( 2, (int) apply_filters( 'mvs_group_conversation_max_participants', self::MAX_GROUP_PARTICIPANTS, $user_id, $context ) );
	}

	/**
	 * Whether a member may create a group conversation right now.
	 *
	 * The one creation gate: create_group_conversation() calls it, and a caller
	 * that wants a precise refusal (a REST route returning 403 rather than a
	 * generic failure) calls it first. Covers the size cap and the
	 * mvs_can_create_conversation seam a host uses to refuse a member, for
	 * example a suspended one.
	 *
	 * @param int                  $creator_id Member creating the group.
	 * @param int[]                $members    Other members, creator excluded.
	 * @param array<string, mixed> $opts       Create options (container_type, container_id).
	 * @return bool
	 */
	public function may_create_group( int $creator_id, array $members, array $opts = array() ): bool {
		if ( count( $members ) + 1 > $this->max_group_participants( $creator_id, $opts ) ) {
			return false;
		}

		/**
		 * Filters whether a member may create a group conversation.
		 *
		 * Not asked for a place's channel (see Channels::access()).
		 *
		 * @since 2.7.1
		 *
		 * @param bool  $allowed    Default true.
		 * @param int   $creator_id Member creating the group.
		 * @param int[] $members    Other members, creator excluded.
		 * @param array $opts       Create options (container_type, container_id).
		 */
		return (bool) apply_filters( 'mvs_can_create_conversation', true, $creator_id, $members, $opts );
	}

	/**
	 * Get participants of a conversation. Empty for a channel, whose members are its place's.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @return array
	 */
	public function get_participants( int $conversation_id ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.user_id, p.role, p.status, p.last_read_at FROM {$part_table} p
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id AND c.type <> 'channel'
				WHERE p.conversation_id = %d",
				$conversation_id
			)
		);
		// phpcs:enable

		$participants = array();
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row->user_id );
			if ( ! $user ) {
				continue;
			}
			$participants[] = array(
				'id'           => (int) $row->user_id,
				'role'         => isset( $row->role ) ? (string) $row->role : 'member',
				'display_name' => $user->display_name,
				'avatar_url'   => get_avatar_url( $row->user_id, array( 'size' => 96 ) ),
				'profile_url'  => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $row->user_id ),
				'status'       => $row->status,
				'last_read_at' => $row->last_read_at,
				'is_online'    => $this->is_user_online( (int) $row->user_id ),
				'last_active'  => $this->get_last_active( (int) $row->user_id ),
			);
		}

		return $participants;
	}

	/**
	 * Get a participant's role in a conversation.
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $user_id         User id.
	 * @return string 'admin' | 'member', or '' if not an active participant.
	 */
	public function get_participant_role( int $conversation_id, int $user_id ): string {
		global $wpdb;
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$role = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT role FROM {$part_table} WHERE conversation_id = %d AND user_id = %d AND status = 'active'",
				$conversation_id,
				$user_id
			)
		);
		return null === $role || ! $this->place_allows( $conversation_id, $user_id, 'read' ) ? '' : (string) $role;
	}

	/**
	 * Whether the place a channel belongs to allows this. True for every other kind of conversation.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $conversation_id Conversation id.
	 * @param int    $user_id         User id.
	 * @param string $action          read, write, react or moderate.
	 * @return bool
	 */
	private function place_allows( int $conversation_id, int $user_id, string $action ): bool {
		$place = Channels::place_of( $conversation_id );
		return ! $place || Channels::access( $place['type'], $place['id'], $user_id )[ $action ];
	}

	/**
	 * Whether a member can read a conversation: in it, or holding its message request.
	 *
	 * @since 2.8.3
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $user_id         User id.
	 * @return bool
	 */
	public function can_read_conversation( int $conversation_id, int $user_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}mvs_conversation_participants WHERE conversation_id = %d AND user_id = %d AND status IN ( 'active', 'request_pending' )",
				$conversation_id,
				$user_id
			)
		) && $this->place_allows( $conversation_id, $user_id, 'read' );
	}

	/**
	 * Whether a user is an active participant of a conversation the media's
	 * OWNER shared it into.
	 *
	 * Lets the privacy layer grant DM recipients access to media shared with
	 * them — the conversation membership already gates who can read the message,
	 * so the attachment must be viewable to the same set. Owner/admin are
	 * handled earlier in the privacy check; this only covers the recipient side.
	 *
	 * Only the owner's own share counts: anyone else posting the id must not
	 * widen who can see it. attachment_id is not matched either - WordPress
	 * attachment ids are a different sequence, so a collision granted unrelated
	 * media.
	 *
	 * @param int $user_id  Viewer user id.
	 * @param int $media_id Media id shared in a message.
	 * @return bool
	 */
	public function user_received_media( int $user_id, int $media_id ): bool {
		return in_array( $media_id, $this->received_media_ids( $user_id, array( $media_id ) ), true );
	}

	/**
	 * Which of these media a user received from their owners in a conversation
	 * they still take part in. The batch form of user_received_media(): one
	 * query for a whole list instead of one per item.
	 *
	 * @since 2.8.0
	 *
	 * @param int   $user_id   Viewer user id.
	 * @param int[] $media_ids Media ids.
	 * @return int[] The ids the user received.
	 */
	public function received_media_ids( int $user_id, array $media_ids ): array {
		$media_ids = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ) ) ) );
		if ( $user_id <= 0 || ! $media_ids ) {
			return array();
		}

		global $wpdb;
		$msg_table    = $wpdb->prefix . 'mvs_messages';
		$part_table   = $wpdb->prefix . 'mvs_conversation_participants';
		$placeholders = implode( ',', array_fill( 0, count( $media_ids ), '%d' ) );

		// A message the sender deleted for everyone or unsent no longer shares the
		// item. Driven from the viewer's own conversations (participants user_status).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT m.media_id, m.sender_id, m.conversation_id
				   FROM {$part_table} p
				   INNER JOIN {$msg_table} m ON m.conversation_id = p.conversation_id
				  WHERE p.user_id = %d
				    AND p.status = 'active'
				    AND m.media_id IN ({$placeholders})
				    AND m.is_deleted = 0
				    AND m.deleted_for_all = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				...$media_ids
			)
		);

		// Only the owner's own share counts.
		$repo     = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$received = array();
		$readable = array();
		foreach ( (array) $rows as $row ) {
			$conv_id                = (int) $row->conversation_id;
			$readable[ $conv_id ] ??= $this->place_allows( $conv_id, $user_id, 'read' );
			if ( ! $readable[ $conv_id ] ) {
				continue;
			}
			$owner_id = (int) $repo->get( (int) $row->media_id, 'post_author' );
			if ( $owner_id > 0 && $owner_id === (int) $row->sender_id ) {
				$received[] = (int) $row->media_id;
			}
		}

		return array_values( array_unique( $received ) );
	}

	/**
	 * Whether a sender may put this message's file into a conversation.
	 *
	 * A media item must be one the sender can see (their own, or one its
	 * privacy shows them); a WordPress attachment must be the sender's own
	 * upload.
	 *
	 * @param int   $sender_id Sender user id.
	 * @param array $data      Message data (media_id, attachment_id).
	 * @return bool
	 */
	private function sender_may_attach( int $sender_id, array $data ): bool {
		$media_id = (int) ( $data['media_id'] ?? 0 );
		if ( $media_id > 0 ) {
			$container = \WPMediaVerse\Core\Plugin::container();
			if ( ! $container->get( 'media_repository' )->exists( $media_id ) || ! $container->get( 'privacy' )->can_view( $media_id, $sender_id ) ) {
				return false;
			}
		}

		$attachment_id = (int) ( $data['attachment_id'] ?? 0 );
		if ( $attachment_id > 0 ) {
			$attachment = get_post( $attachment_id );
			if ( ! $attachment || 'attachment' !== $attachment->post_type || (int) $attachment->post_author !== $sender_id ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Update conversation participant settings (mute, pin, archive).
	 *
	 * @param int   $conversation_id Conversation ID.
	 * @param int   $user_id         User ID.
	 * @param array $data            Fields to update.
	 * @return bool|\WP_Error False when nothing was saved; mvs_pin_limit when the member already has MAX_PINNED pinned.
	 */
	public function update_participant( int $conversation_id, int $user_id, array $data ) {
		global $wpdb;

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$allowed    = array( 'is_muted', 'muted_until', 'is_pinned', 'is_archived' );
		$update     = array();
		$formats    = array();

		foreach ( $data as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}

			if ( 'is_pinned' === $key && $value ) {
				// Check pin limit.
				$pinned_count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						// This conversation is left out: pinning one already pinned is not a new pin.
						"SELECT COUNT(*) FROM {$part_table} WHERE user_id = %d AND is_pinned = 1 AND conversation_id != %d",
						$user_id,
						$conversation_id
					)
				);
				if ( $pinned_count >= self::MAX_PINNED ) {
					return new \WP_Error(
						'mvs_pin_limit',
						/* translators: %d: how many conversations a member may pin */
						sprintf( _n( 'You can pin up to %d conversation. Unpin one first.', 'You can pin up to %d conversations. Unpin one first.', self::MAX_PINNED, 'wpmediaverse' ), self::MAX_PINNED ),
						array(
							'status'     => 400,
							'max_pinned' => self::MAX_PINNED,
						)
					);
				}
			}

			$update[ $key ] = $value;
			$formats[]      = is_int( $value ) ? '%d' : '%s';
		}

		if ( empty( $update ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$part_table,
			$update,
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
			),
			$formats,
			array( '%d', '%d' )
		);

		return false !== $result;
	}

	/**
	 * Whether a conversation is currently muted FOR a given recipient.
	 *
	 * The single source of truth for "should this member be notified about this
	 * thread". Any notification producer must ask this — MediaVerse's own
	 * listener does, and a host bridge (BuddyNext routes DM notifications through
	 * its own store) must too, or a muted thread still pings on that stack
	 * An EXPIRED timed mute auto-unmutes here and returns
	 * false, so the expiry rule lives in one place rather than being re-derived
	 * by every caller.
	 *
	 * @since 2.4.0
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         Recipient user ID.
	 * @return bool True when muted (and the mute has not expired).
	 */
	public function is_conversation_muted( int $conversation_id, int $user_id ): bool {
		$conv = $this->get_conversation( $conversation_id, $user_id );
		if ( ! $conv || empty( $conv->is_muted ) ) {
			return false;
		}

		// A timed mute that has run out no longer suppresses; clear it so the next
		// read is cheap and the state is honest.
		if ( ! empty( $conv->muted_until ) && strtotime( (string) $conv->muted_until ) < time() ) {
			$this->update_participant(
				$conversation_id,
				$user_id,
				array(
					'is_muted'    => 0,
					'muted_until' => null,
				)
			);
			return false;
		}

		return true;
	}

	/**
	 * Leave / delete a conversation (for the user).
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User ID.
	 * @return bool
	 */
	public function leave_conversation( int $conversation_id, int $user_id ): bool {
		global $wpdb;

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$msg_table  = $wpdb->prefix . 'mvs_messages';

		// `cleared_up_to` is this user's clear point: every message with an id
		// at or below it stays hidden from THEM even after the thread
		// reactivates (re-contact via find_or_create_conversation(), or an
		// inbound message via send_message()). The other participant keeps the
		// same single thread and their full history — no duplicate conversation
		// is ever created for the pair. An id watermark, not
		// a timestamp: ids are strictly monotonic, so a message sent in the
		// same second as the delete is still delivered.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// Leaving a channel only takes it off the member's list: its history belongs to the place.
		$watermark = Channels::place_of( $conversation_id ) ? 0 : (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COALESCE( MAX( id ), 0 ) FROM {$msg_table} WHERE conversation_id = %d",
				$conversation_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$part_table,
			array(
				'status'        => 'left',
				'cleared_up_to' => $watermark,
			),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
			),
			array( '%s', '%d' ),
			array( '%d', '%d' )
		);

		// After the save, so two admins leaving together cannot each count the other as still there.
		if ( false !== $result ) {
			$this->ensure_group_admin( $conversation_id );
		}
		return false !== $result;
	}

	/**
	 * Create a group conversation with an ordered participant roster.
	 *
	 * Engine-level primitive (the engine owns the tables). Feature gating —
	 * whether group DM is offered, the participant cap policy, who may create —
	 * is the caller's concern (e.g. WPMediaVerse Pro). The creator is added as
	 * `admin`; everyone else as `member`. Optionally scopes the conversation to a
	 * container (`bn_space`, `bp_group`, …) for space/group channels.
	 *
	 * @param int    $creator_id      Creator (becomes admin).
	 * @param int[]  $participant_ids Other members to add.
	 * @param string $title           Group title.
	 * @param array  $opts            Optional: container_type, container_id, created_at
	 *                                (backdated UTC timestamp - importer seam, see
	 *                                Core\Dates::resolve_backdate()).
	 * @return int New conversation id, or 0 on failure / cap exceeded.
	 */
	public function create_group_conversation( int $creator_id, array $participant_ids, string $title = '', array $opts = array() ): int {
		global $wpdb;

		if ( $creator_id <= 0 ) {
			return 0;
		}

		// Unique, valid members (excluding the creator), capped.
		$members = array();
		foreach ( $participant_ids as $pid ) {
			$pid = (int) $pid;
			if ( $pid > 0 && $pid !== $creator_id ) {
				$members[ $pid ] = true;
			}
		}
		$members = array_keys( $members );
		if ( ! $this->may_create_group( $creator_id, $members, $opts ) ) {
			return 0;
		}

		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		// Importer seam: $opts['created_at'] backdates a migrated group thread.
		$now = \WPMediaVerse\Core\Dates::resolve_backdate( isset( $opts['created_at'] ) ? (string) $opts['created_at'] : null ) ?? current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			$conv_table,
			array(
				'type'             => 'group',
				'container_type'   => isset( $opts['container_type'] ) ? sanitize_key( (string) $opts['container_type'] ) : '',
				'container_id'     => isset( $opts['container_id'] ) ? (int) $opts['container_id'] : 0,
				'title'            => sanitize_text_field( $title ),
				'created_by'       => $creator_id,
				'last_activity_at' => $now,
				'created_at'       => $now,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%s', '%s' )
		);
		$conv_id = (int) $wpdb->insert_id;
		if ( ! $conv_id ) {
			return 0;
		}

		$this->insert_participant( $conv_id, $creator_id, 'admin', $now );
		foreach ( $members as $pid ) {
			$this->insert_participant( $conv_id, $pid, 'member', $now );
		}

		$all_ids = array_merge( array( $creator_id ), $members );

		/** This action is documented in includes/Messaging/MessagingService.php */
		do_action( 'mvs_conversation_created', $conv_id, $creator_id, $all_ids );

		/**
		 * Fires when a group conversation is created.
		 *
		 * @since 1.6.0
		 *
		 * @param int    $conv_id    Conversation id.
		 * @param int    $creator_id Creator (admin).
		 * @param int[]  $all_ids    All participant ids incl. creator.
		 * @param array  $opts       Container opts (container_type, container_id).
		 */
		do_action( 'mvs_group_conversation_created', $conv_id, $creator_id, $all_ids, $opts );

		// A Space's own chat fills from its membership and an import replays
		// history: neither is someone adding people, so neither posts the line.
		if ( empty( $opts['container_type'] ) && empty( $opts['created_at'] ) ) {
			$this->announce_added( $conv_id, $creator_id, $members );
		}

		return $conv_id;
	}

	/**
	 * Post "Aisha added Ben and Carol" in a group thread.
	 *
	 * A system message through send_message(). It shows in the thread but is
	 * not unread and MediaVerse sends no notification for it; mvs_message_sent
	 * still fires with message_type 'system' so a host (BuddyNext) decides.
	 *
	 * @param int   $conversation_id Group conversation.
	 * @param int   $actor_id        Who added them.
	 * @param int[] $user_ids        Members added (the actor is ignored).
	 */
	private function announce_added( int $conversation_id, int $actor_id, array $user_ids ): void {
		$names = array();
		foreach ( $user_ids as $uid ) {
			$user = (int) $uid !== $actor_id ? get_userdata( (int) $uid ) : false;
			if ( $user ) {
				$names[] = $user->display_name;
			}
		}
		$actor = get_userdata( $actor_id );
		if ( ! $names || ! $actor ) {
			return;
		}
		if ( count( $names ) > 3 ) {
			$more  = count( $names ) - 3;
			$names = array_slice( $names, 0, 3 );
			/* translators: %d: number of other members added. */
			$names[] = sprintf( _n( '%d other', '%d others', $more, 'wpmediaverse' ), $more );
		}

		$this->send_message(
			$conversation_id,
			$actor_id,
			array(
				/* translators: 1: member who added people, 2: the people added, as a list ("Ben, Carol and Dan"). */
				'content'      => sprintf( __( '%1$s added %2$s', 'wpmediaverse' ), $actor->display_name, wp_sprintf( '%l', $names ) ),
				'message_type' => 'system',
			)
		);
	}

	/**
	 * Add (or reactivate) a participant in a conversation.
	 *
	 * @param int    $conversation_id Conversation id.
	 * @param int    $user_id         User to add.
	 * @param string $role            'admin' | 'member'. Default 'member'.
	 * @return bool True on success, false on cap exceeded / failure.
	 */
	public function add_participant( int $conversation_id, int $user_id, string $role = 'member' ): bool {
		global $wpdb;

		if ( $conversation_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$role       = ( 'admin' === $role ) ? 'admin' : 'member';

		// Already a participant? Reactivate.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status FROM {$part_table} WHERE conversation_id = %d AND user_id = %d", $conversation_id, $user_id )
		);

		// The group size applies to a returning member too, not only a new one.
		$joining = ! $existing || 'active' !== (string) $existing->status;
		if ( $joining && \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->active_participant_count( $conversation_id )
			>= $this->max_group_participants( get_current_user_id(), array( 'conversation_id' => $conversation_id ) ) ) {
			return false;
		}

		if ( $existing ) {
			// A member who comes back gets the role asked for, never the one they had before they left or were
			// removed. An active member added again keeps theirs: that is not a role change.
			$data = $joining ? array(
				'status' => 'active',
				'role'   => $role,
			) : array( 'status' => 'active' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ok = false !== $wpdb->update(
				$part_table,
				$data,
				array(
					'conversation_id' => $conversation_id,
					'user_id'         => $user_id,
				),
				array_fill( 0, count( $data ), '%s' ),
				array( '%d', '%d' )
			);
		} else {
			$ok = $this->insert_participant( $conversation_id, $user_id, $role, current_time( 'mysql', true ) );
		}
		// A member who left and comes back joins like a new one; re-adding an active member says nothing.
		if ( $ok && $joining ) {
			/**
			 * Fires when a member joins a conversation, new or returning after leaving.
			 *
			 * @since 1.6.0
			 * @since 2.8.0 Also fires when a member who left is added again.
			 *
			 * @param int    $conversation_id Conversation id.
			 * @param int    $user_id         Added user.
			 * @param string $role            Assigned role.
			 */
			do_action( 'mvs_participant_added', $conversation_id, $user_id, $role );
			$this->announce_added( $conversation_id, get_current_user_id(), array( $user_id ) );
		}
		return $ok;
	}

	/**
	 * Remove a participant from a conversation (admin action).
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $user_id         User to remove.
	 * @return bool
	 */
	public function remove_participant( int $conversation_id, int $user_id ): bool {
		global $wpdb;

		if ( $conversation_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$part_table,
			array( 'status' => 'removed' ),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
			),
			array( '%s' ),
			array( '%d', '%d' )
		);

		if ( false !== $result ) {
			/**
			 * Fires when a participant is removed from a conversation.
			 *
			 * @since 1.6.0
			 *
			 * @param int $conversation_id Conversation id.
			 * @param int $user_id         Removed user.
			 */
			do_action( 'mvs_participant_removed', $conversation_id, $user_id );
			$this->ensure_group_admin( $conversation_id );
		}
		return false !== $result;
	}

	/**
	 * Set a participant's role (admin | member).
	 *
	 * @param int    $conversation_id Conversation id.
	 * @param int    $user_id         User.
	 * @param string $role            'admin' | 'member'.
	 * @return bool
	 */
	public function set_participant_role( int $conversation_id, int $user_id, string $role ): bool {
		global $wpdb;

		$role       = ( 'admin' === $role ) ? 'admin' : 'member';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$part_table,
			array( 'role' => $role ),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
			),
			array( '%s' ),
			array( '%d', '%d' )
		);
		if ( false !== $result ) {
			$this->ensure_group_admin( $conversation_id );
		}
		return false !== $result;
	}

	/**
	 * Whether this member is the group's only active admin (the Pro role route refuses to demote them).
	 *
	 * @since 2.8.2
	 *
	 * @param int $conversation_id Conversation id.
	 * @param int $user_id         Member.
	 * @return bool
	 */
	public function is_last_group_admin( int $conversation_id, int $user_id ): bool {
		$admins = \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->active_admin_ids( $conversation_id );
		return array( (string) $user_id ) === array_map( 'strval', $admins );
	}

	/**
	 * Groups in which this member is an active admin. The deletion and erasure paths read it before the member's
	 * rows go, then hand each id to ensure_group_admin().
	 *
	 * @since 2.8.2
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	public function admin_group_ids( int $user_id ): array {
		return \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->admin_group_ids( $user_id );
	}

	/**
	 * A group with active members always has an admin: when none is left, the member who joined first (row id
	 * breaks a tie) becomes one. Direct chats are never touched, and a group that has an admin costs one indexed
	 * read and no write. Nothing is announced: the chat has no line for role changes.
	 *
	 * Concurrent leaves are safe: each caller runs this after its own write, the last one sees no admin, and the
	 * pick is deterministic, so two callers can only promote the same person.
	 *
	 * @since 2.8.2
	 *
	 * @param int $conversation_id Conversation id.
	 */
	public function ensure_group_admin( int $conversation_id ): void {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' );
		if ( ! $repo->is_headless_group( $conversation_id ) ) {
			return;
		}
		$pick = $repo->first_active_participant_row( $conversation_id );
		if ( $pick > 0 ) {
			$repo->make_admin( $pick );
		}
	}

	/**
	 * Rename a (group) conversation.
	 *
	 * @param int    $conversation_id Conversation id.
	 * @param string $title           New title.
	 * @return bool
	 */
	public function rename_conversation( int $conversation_id, string $title ): bool {
		global $wpdb;
		$conv_table = $wpdb->prefix . 'mvs_conversations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$result = $wpdb->update(
			$conv_table,
			array( 'title' => sanitize_text_field( $title ) ),
			array( 'id' => $conversation_id ),
			array( '%s' ),
			array( '%d' )
		);
		return false !== $result;
	}

	/**
	 * Insert one participant row (internal helper).
	 *
	 * @param int    $conversation_id Conversation id.
	 * @param int    $user_id         User id.
	 * @param string $role            Role.
	 * @param string $now             MySQL UTC datetime.
	 * @return bool
	 */
	private function insert_participant( int $conversation_id, int $user_id, string $role, string $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ok = $wpdb->insert(
			$wpdb->prefix . 'mvs_conversation_participants',
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
				'role'            => $role,
				'status'          => 'active',
				'joined_at'       => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s' )
		);
		return false !== $ok;
	}

	/**
	 * Accept a message request.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User accepting.
	 * @return bool
	 */
	public function accept_request( int $conversation_id, int $user_id ): bool {
		global $wpdb;

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$part_table,
			array( 'status' => 'active' ),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
				'status'          => 'request_pending',
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);

		if ( false !== $result && $result > 0 ) {
			/**
			 * Fires after a member accepts a message request.
			 *
			 * @since 1.0.0
			 *
			 * @param int $conversation_id Conversation ID.
			 * @param int $user_id         Member who accepted.
			 */
			do_action( 'mvs_message_request_accepted', $conversation_id, $user_id );
			return true;
		}

		return false;
	}

	/**
	 * Decline a message request.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User declining.
	 * @return bool
	 */
	public function decline_request( int $conversation_id, int $user_id ): bool {
		global $wpdb;

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$part_table,
			array( 'status' => 'request_declined' ),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
				'status'          => 'request_pending',
			),
			array( '%s' ),
			array( '%d', '%d', '%s' )
		);

		return false !== $result && $result > 0;
	}

	// -------------------------------------------------------------------------
	// Messages
	// -------------------------------------------------------------------------

	/**
	 * Why a send into a 1:1 conversation is refused now, or '' when it may go.
	 *
	 * Checked on every send, not only when the conversation was created: the recipient may
	 * have declined the request (it stays declined, owner decision 2026-12-09), blocked the
	 * sender, or narrowed who may message them since.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $sender_id       Sender.
	 * @return string Reason code, or ''.
	 */
	private function direct_send_refusal( int $conversation_id, int $sender_id ): string {
		foreach ( $this->get_participants( $conversation_id ) as $p ) {
			if ( (int) $p['id'] === $sender_id ) {
				continue;
			}
			// A follow-up after a decline would be stored where the recipient never sees it.
			if ( 'request_declined' === $p['status'] ) {
				return 'request_declined';
			}
			$access = $this->can_message( $sender_id, (int) $p['id'] );
			return $access['allowed'] ? '' : (string) $access['reason'];
		}
		// Nobody else is left: the other member deleted their account.
		return 'invalid_recipient';
	}

	/**
	 * Why this member may not write in a conversation now, '' when they may. Sending and editing both ask it.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $conversation_id Conversation.
	 * @param int    $user_id         Writer.
	 * @param string $type            Set to the conversation's type.
	 * @return string
	 */
	private function write_refusal( int $conversation_id, int $user_id, string &$type = '' ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$participant = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT p.status, c.type, c.container_type, c.container_id
				FROM {$wpdb->prefix}mvs_conversation_participants p
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id
				WHERE p.conversation_id = %d AND p.user_id = %d",
				$conversation_id,
				$user_id
			)
		);

		if ( ! $participant || ! in_array( $participant->status, array( 'active', 'request_pending' ), true ) ) {
			return 'not_participant';
		}
		$type = (string) $participant->type;

		if ( Channels::TYPE === $type ) {
			$access = Channels::access( (string) $participant->container_type, (int) $participant->container_id, $user_id );
			if ( ! $access['write'] || 'active' !== $participant->status ) {
				return $access['read'] ? 'channel_read_only' : 'not_participant';
			}
		}

		// Asked at every write, not only when the conversation starts: it can outlive a later
		// block or privacy change. One to one only; a group is not governed by one member's setting.
		return 'direct' === $type ? $this->direct_send_refusal( $conversation_id, $user_id ) : '';
	}

	/**
	 * What the site's content check says about a message's words. Sending and editing both ask it.
	 *
	 * @since 2.8.3
	 *
	 * @param string $content         Sanitized message HTML.
	 * @param int    $sender_id       Sender.
	 * @param int    $conversation_id Conversation.
	 * @return array{error:string,message:string}|null Null when allowed.
	 */
	private function content_refusal( string $content, int $sender_id, int $conversation_id ): ?array {
		/**
		 * Content moderation for a direct message before it is sent or an edit is saved.
		 *
		 * Return a WP_Error to refuse it.
		 *
		 * @since 1.9.0
		 *
		 * @param true|\WP_Error $result          Default true.
		 * @param string         $content         Message text as a reader sees it (tags removed, entities decoded), then each link's address and title.
		 * @param int            $sender_id       Sender user ID.
		 * @param int            $conversation_id Conversation ID.
		 */
		$moderation = apply_filters( 'mvs_message_content_check', true, self::moderation_text( $content ), $sender_id, $conversation_id );
		if ( ! is_wp_error( $moderation ) ) {
			return null;
		}
		return array(
			'error'   => $moderation->get_error_code() ? (string) $moderation->get_error_code() : 'content_blocked',
			'message' => $moderation->get_error_message(),
		);
	}

	/**
	 * Send a message in a conversation.
	 *
	 * @param int   $conversation_id Conversation ID.
	 * @param int   $sender_id       Sender user ID.
	 * @param array $data            Message data: content, message_type, attachment_id, media_id, parent_id, metadata,
	 *                               created_at (optional backdated UTC timestamp - importer seam, see Core\Dates::resolve_backdate()).
	 * @return array{success: bool, message_id: int, error: string, message?: string}
	 */
	public function send_message( int $conversation_id, int $sender_id, array $data ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$msg_table  = $wpdb->prefix . 'mvs_messages';

		$type    = '';
		$refusal = $this->write_refusal( $conversation_id, $sender_id, $type );
		if ( '' !== $refusal ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => $refusal,
			);
		}

		// Rate limit.
		if ( ! $this->check_message_rate( $sender_id ) ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => 'rate_limited',
			);
		}

		$content      = isset( $data['content'] ) ? $this->sanitize_message( $data['content'] ) : '';
		$message_type = sanitize_text_field( $data['message_type'] ?? 'text' );
		/**
		 * Filters the maximum length of a message, in characters.
		 *
		 * @since 1.0.0
		 *
		 * @param int $max_length Default 2000.
		 */
		$max_length = (int) apply_filters( 'mvs_message_max_length', self::MAX_MESSAGE_LENGTH );

		// Validate content: text-only messages require content, but attachment/media messages allow empty text.
		$has_attachment = ! empty( $data['attachment_id'] ) || ! empty( $data['media_id'] );
		if ( 'text' === $message_type && empty( $content ) && ! $has_attachment ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => 'empty_content',
			);
		}

		if ( mb_strlen( $content ) > $max_length ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => 'content_too_long',
			);
		}

		// A message may only carry a file its sender can already see. Storing any
		// id let a member post someone else's private media into their own DM and
		// read it through the DM grant.
		if ( ! $this->sender_may_attach( $sender_id, $data ) ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => 'attachment_unavailable',
			);
		}

		// Duplicate check.
		if ( $content && $this->is_duplicate( $sender_id, $content ) ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => 'duplicate_message',
			);
		}

		// Attachment-only sends are checked too (empty text), so a host that refuses
		// a sender, for example a suspended member, covers every send path.
		$refused = '' !== $content || $has_attachment ? $this->content_refusal( $content, $sender_id, $conversation_id ) : null;
		if ( $refused ) {
			return array(
				'success'    => false,
				'message_id' => 0,
			) + $refused;
		}

		/**
		 * Filters the allowed message types. Any other type is stored as text.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $types Default text, media_share, image, video, audio, voice, file, system.
		 */
		$allowed_types = apply_filters(
			'mvs_message_types',
			array( 'text', 'media_share', 'image', 'video', 'audio', 'voice', 'file', 'system' )
		);
		if ( ! in_array( $message_type, $allowed_types, true ) ) {
			$message_type = 'text';
		}

		// Importer seam: $data['created_at'] backdates the message and carries
		// into the conversation's last_activity_at below, so a migrated thread
		// sorts by its real history rather than the migration run time.
		$now = \WPMediaVerse\Core\Dates::resolve_backdate( isset( $data['created_at'] ) ? (string) $data['created_at'] : null ) ?? current_time( 'mysql', true );

		$insert_data    = array(
			'conversation_id' => $conversation_id,
			'sender_id'       => $sender_id,
			'content'         => $content,
			'message_type'    => $message_type,
			'created_at'      => $now,
			// Stamp updated_at from the SAME UTC clock as created_at. Left to the
			// column's DEFAULT CURRENT_TIMESTAMP it is filled in MySQL SERVER-LOCAL
			// time while every reader (poll_reaction_updates) and writer
			// (touch_message) uses PHP UTC — so on any host whose MySQL timezone
			// is ahead of UTC, every new message sat "in the future" of the poll
			// cursor and was re-shipped as an empty reaction update on every poll
			// for hours.
			'updated_at'      => $now,
		);
		$insert_formats = array( '%d', '%d', '%s', '%s', '%s', '%s' );

		if ( ! empty( $data['attachment_id'] ) ) {
			$insert_data['attachment_id'] = (int) $data['attachment_id'];
			$insert_formats[]             = '%d';
		}

		if ( ! empty( $data['media_id'] ) ) {
			$insert_data['media_id'] = (int) $data['media_id'];
			$insert_formats[]        = '%d';
		}

		// A reply may only point at a message in this conversation.
		if ( ! empty( $data['parent_id'] ) && $conversation_id === $this->get_message_conversation_id( (int) $data['parent_id'] ) ) {
			$insert_data['parent_id'] = (int) $data['parent_id'];
			$insert_formats[]         = '%d';
		}

		// Only an edit writes these two.
		if ( is_array( $data['metadata'] ?? null ) ) {
			unset( $data['metadata']['edited_at'], $data['metadata']['earlier'] );
		}
		if ( ! empty( $data['metadata'] ) ) {
			$insert_data['metadata'] = wp_json_encode( $data['metadata'] );
			$insert_formats[]        = '%s';
		}

		$wpdb->insert( $msg_table, $insert_data, $insert_formats );
		$message_id = (int) $wpdb->insert_id;

		if ( ! $message_id ) {
			return array(
				'success'    => false,
				'message_id' => 0,
				'error'      => 'db_error',
			);
		}

		// Update conversation last_message.
		$preview = $this->build_message_preview(
			$content,
			$message_type,
			(int) ( $data['attachment_id'] ?? 0 ),
			(int) ( $data['media_id'] ?? 0 )
		);

		$wpdb->update(
			$conv_table,
			array(
				'last_message_id'      => $message_id,
				'last_message_preview' => $preview,
				'last_activity_at'     => $now,
			),
			array( 'id' => $conversation_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		$this->mark_sent( $conversation_id, $sender_id, $now );

		// Delivery semantics: a new message resurrects the thread for any
		// participant who had deleted it (status 'left'). Without this the
		// recipient stays 'left', get_conversations()/poll() filter the
		// conversation out for them, and the message is stored but never seen.
		// 'request_pending' is intentionally left untouched so the message-request
		// gate still holds; the sender was already verified active/request_pending
		// above, so this only reactivates recipients.
		//
		// Group conversations are excluded: leaving a group is a deliberate
		// membership choice (MessagingService::leave_conversation()), and the
		// next message from any other member must not silently re-add someone
		// who left. 'removed' is untouched by this query already (only 'left'
		// rows match), so a removed member is never reactivated either way.
		if ( 'direct' === $type ) {
			$wpdb->update(
				$part_table,
				array(
					'status'      => 'active',
					'is_archived' => 0,
				),
				array(
					'conversation_id' => $conversation_id,
					'status'          => 'left',
				),
				array( '%s', '%d' ),
				array( '%d', '%s' )
			);
		}

		/**
		 * Whether a new message moves an archived conversation back to the inbox.
		 *
		 * Archiving means "done for now", so a new message resurfaces the thread, as in every
		 * mainstream chat app. Return false to keep archived threads archived.
		 *
		 * @since 2.3.0
		 *
		 * @param bool $unarchive       Default true.
		 * @param int  $conversation_id Conversation ID.
		 * @param int  $sender_id       Sender user ID.
		 */
		if ( apply_filters( 'mvs_dm_unarchive_on_activity', true, $conversation_id, $sender_id ) ) {
			$wpdb->update(
				$part_table,
				array( 'is_archived' => 0 ),
				array(
					'conversation_id' => $conversation_id,
					'is_archived'     => 1,
					'status'          => 'active',
				),
				array( '%d' ),
				array( '%d', '%d', '%s' )
			);
		}

		// phpcs:enable

		// Get recipient IDs.
		$recipient_ids = array();
		$participants  = $this->get_participants( $conversation_id );
		foreach ( $participants as $p ) {
			// Whoever left or was removed cannot read the thread, so is not told about it. A pending request is.
			if ( $p['id'] !== $sender_id && in_array( $p['status'], array( 'active', 'request_pending' ), true ) ) {
				$recipient_ids[] = $p['id'];
			}
		}

		/**
		 * Fires after a message is sent.
		 *
		 * @since 1.0.0
		 *
		 * Fires for every row, system lines included ("Aisha added Ben"), so a host
		 * can render them live; use $message_type to decide whether to notify,
		 * count or award anything. MediaVerse itself never notifies for 'system'.
		 *
		 * @param int    $message_id      Message ID.
		 * @param int    $conversation_id Conversation ID.
		 * @param int    $sender_id       Sender user ID.
		 * @param int[]  $recipient_ids   Recipient user IDs; since 2.8.2 never someone who left or was removed.
		 *                                Empty for a channel: its owner plugin decides who is told (Channels::place_of()).
		 * @param string $message_type    text, media_share, image, video, audio, voice, file or system (since 2.8.0).
		 * @param array  $message         Its `content` and `parent_id` (0 when not a reply), since 2.8.3.
		 */
		do_action(
			'mvs_message_sent',
			$message_id,
			$conversation_id,
			$sender_id,
			$recipient_ids,
			$message_type,
			array(
				'content'   => $content,
				'parent_id' => (int) ( $insert_data['parent_id'] ?? 0 ),
			)
		);

		if ( 'voice' === $message_type ) {
			$duration = 0;
			if ( ! empty( $data['metadata']['duration'] ) ) {
				$duration = (float) $data['metadata']['duration'];
			}
			/**
			 * Fires after a voice message is sent.
			 *
			 * @since 1.0.0
			 *
			 * @param int   $message_id      Message ID.
			 * @param int   $conversation_id Conversation ID.
			 * @param float $duration        Length in seconds, 0 when unknown.
			 */
			do_action( 'mvs_voice_message_sent', $message_id, $conversation_id, $duration );
		}

		return array(
			'success'    => true,
			'message_id' => $message_id,
			'error'      => '',
		);
	}

	/**
	 * Convert a stored UTC "Y-m-d H:i:s" timestamp to an ISO-8601 'Z' string.
	 *
	 * Messaging timestamps are written with current_time('mysql', true) (UTC)
	 * but shipped unmarked, which is timezone-ambiguous for the mobile app. This
	 * powers the additive `*_gmt` fields (e.g. 2026-07-18T19:44:27Z) the app uses
	 * to compute the absolute instant. Empty/zero/invalid input yields ''.
	 *
	 * @param string $mysql_utc UTC datetime as stored (no timezone marker).
	 * @return string ISO-8601 UTC ('...Z'), or '' when input is empty/invalid.
	 */
	public static function to_iso8601( string $mysql_utc ): string {
		// Single converter lives in Core\Dates (also the source for the REST-wide
		// rest_post_dispatch normalizer). Kept as a thin delegate so the hot
		// polling paths here stay explicit.
		return \WPMediaVerse\Core\Dates::iso8601( $mysql_utc );
	}

	/**
	 * Search messages within a single conversation by content.
	 *
	 * The caller (controller) must first confirm the user participates in the
	 * conversation. Deleted / unsent messages are excluded (except the requester's
	 * own soft-deleted rows are also hidden). Newest match first. Each hit is
	 * enriched with the sender's display name + avatar (and a UTC-ISO timestamp)
	 * so the result is usable in group threads and identical for web + app.
	 *
	 * @param int    $conversation_id Conversation ID.
	 * @param int    $user_id         User requesting.
	 * @param string $query           Search term.
	 * @param int    $limit           Max results (1-100).
	 * @param int    $before          Only messages older than this message id (the previous page's cursor); 0 = newest.
	 * @param int    $next_cursor     Set to the message id to pass as `before` for the next page, or 0 on the last page.
	 * @return array
	 */
	public function search_messages( int $conversation_id, int $user_id, string $query, int $limit = 50, int $before = 0, int &$next_cursor = 0 ): array {
		$next_cursor = 0;
		$query       = trim( $query );
		if ( '' === $query ) {
			return array();
		}

		global $wpdb;
		$msg_table = $wpdb->prefix . 'mvs_messages';
		$like      = '%' . $wpdb->esc_like( $query ) . '%'; // Matched against the text as read: "R&D" is stored as "R&amp;D".
		$limit     = max( 1, min( 100, $limit ) );

		// History this user deleted stays deleted (per-user clear watermark).
		$cleared_up_to = $this->get_cleared_up_to( $conversation_id, $user_id );
		$cleared_sql   = ( $cleared_up_to > 0 ? ' AND m.id > %d' : '' ) . self::not_from_sql( Channels::hidden_senders( $conversation_id, $user_id ) ) . self::not_removed_sql( $user_id );
		$params        = array( $conversation_id, $like );
		if ( $cleared_up_to > 0 ) {
			$params[] = $cleared_up_to;
		}
		if ( $before > 0 ) {
			$cleared_sql .= ' AND m.id < %d';
			$params[]     = $before;
		}
		$params[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.sender_id, m.content, m.created_at
				 FROM {$msg_table} m
				 WHERE m.conversation_id = %d
				   AND m.is_deleted = 0
				   AND m.deleted_for_all = 0
				   AND REPLACE( REPLACE( REPLACE( m.content, '&lt;', '<' ), '&gt;', '>' ), '&amp;', '&' ) LIKE %s{$cleared_sql}
				 ORDER BY m.id DESC
				 LIMIT %d",
				$params
			)
		);
		// phpcs:enable

		$rows = is_array( $rows ) ? $rows : array();
		if ( empty( $rows ) ) {
			return array();
		}
		if ( count( $rows ) === $limit ) {
			$next_cursor = (int) end( $rows )->id;
		}

		// Prime the user cache once for all distinct senders (results cap at 100),
		// then enrich each hit — a bare content snippet with no author is unusable
		// in group threads, and the app cannot resolve names client-side.
		$sender_ids = array();
		foreach ( $rows as $row ) {
			$sender_ids[] = (int) $row->sender_id;
		}
		// $rows is non-empty here (early return above), so there is always at
		// least one sender to prime.
		$mvs_primed_ids = array_unique( $sender_ids );
		cache_users( $mvs_primed_ids );
		/** This action is documented in includes/Messaging/MessagingService.php */
		do_action( 'mvs_users_primed', $mvs_primed_ids );

		foreach ( $rows as &$row ) {
			$sender              = get_userdata( (int) $row->sender_id );
			$row->sender_name    = $sender ? $sender->display_name : self::deleted_account()['name'];
			$row->sender_avatar  = get_avatar_url( (int) $row->sender_id, array( 'size' => 64 ) );
			$row->created_at_gmt = self::to_iso8601( (string) $row->created_at );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * List media shared in a conversation, newest first.
	 *
	 * Backs the "shared media" info panel and the mobile app's equivalent. Scraping
	 * the DOM of already-loaded bubbles would see only part of the thread
	 * and the app could not do it at all, so this walks the
	 * full message history for rows carrying an attachment or a shared media
	 * item and returns a resolved payload per item, so web + app share one
	 * source. The caller (controller) must confirm participation first.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         Requesting participant (for media-share access).
	 * @param int $limit           Max items (1-200).
	 * @param int $before          Only messages older than this message id (the previous page's cursor); 0 = newest.
	 * @param int $next_cursor     Set to the message id to pass as `before` for the next page, or 0 on the last page.
	 * @return array<int,array<string,mixed>> Newest-first shared-media items.
	 */
	public function get_conversation_media( int $conversation_id, int $user_id, int $limit = 60, int $before = 0, int &$next_cursor = 0 ): array {
		global $wpdb;
		$next_cursor = 0;
		$msg_table   = $wpdb->prefix . 'mvs_messages';
		$limit       = max( 1, min( 200, $limit ) );

		// History this user deleted stays deleted (per-user clear watermark).
		$cleared_up_to = $this->get_cleared_up_to( $conversation_id, $user_id );
		$cleared_sql   = ( $cleared_up_to > 0 ? ' AND m.id > %d' : '' ) . self::not_from_sql( Channels::hidden_senders( $conversation_id, $user_id ) ) . self::not_removed_sql( $user_id );
		$params        = array( $conversation_id );
		if ( $cleared_up_to > 0 ) {
			$params[] = $cleared_up_to;
		}
		if ( $before > 0 ) {
			$cleared_sql .= ' AND m.id < %d';
			$params[]     = $before;
		}
		$params[] = $limit;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.sender_id, m.attachment_id, m.media_id, m.created_at
				 FROM {$msg_table} m
				 WHERE m.conversation_id = %d
				   AND m.is_deleted = 0
				   AND m.deleted_for_all = 0
				   AND ( m.attachment_id > 0 OR m.media_id > 0 ){$cleared_sql}
				 ORDER BY m.id DESC
				 LIMIT %d",
				$params
			)
		);
		// phpcs:enable

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}
		// From the last row read, not the last item kept: a row whose file is gone is skipped below.
		if ( count( $rows ) === $limit ) {
			$next_cursor = (int) end( $rows )->id;
		}

		$items = array();
		foreach ( $rows as $row ) {
			$payload = null;
			if ( (int) $row->attachment_id > 0 ) {
				$payload = $this->get_attachment_data( (int) $row->attachment_id );
			} elseif ( (int) $row->media_id > 0 ) {
				$payload = $this->media_share_for( (int) $row->media_id, $user_id );
			}
			if ( ! $payload ) {
				continue;
			}
			$items[] = array(
				'message_id'     => (int) $row->id,
				'sender_id'      => (int) $row->sender_id,
				'created_at'     => (string) $row->created_at,
				'created_at_gmt' => self::to_iso8601( (string) $row->created_at ),
				'media'          => $payload,
			);
		}

		return $items;
	}

	/**
	 * The requesting user's clear-point watermark for a conversation.
	 *
	 * Set by leave_conversation() ("Delete" in the UI). Messages with an id at
	 * or below the watermark must never be served to this user again — the
	 * thread itself is reused on re-contact instead of duplicated
	 *
	 * @since 2.2.1
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User ID.
	 * @return int Highest cleared message id, or 0 when never cleared.
	 */
	private function get_cleared_up_to( int $conversation_id, int $user_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT cleared_up_to FROM {$wpdb->prefix}mvs_conversation_participants
				WHERE conversation_id = %d AND user_id = %d",
				$conversation_id,
				$user_id
			)
		);
	}

	/**
	 * Get messages for a conversation with cursor pagination.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User requesting.
	 * @param int $before          Message ID to get messages before (cursor).
	 * @param int $per_page        Items per page.
	 * @param int $after           Only messages newer than this id, the nearest first (served newest first).
	 * @return array
	 */
	public function get_messages( int $conversation_id, int $user_id, int $before = 0, int $per_page = 30, int $after = 0 ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$msg_table   = $wpdb->prefix . 'mvs_messages';
		$react_table = $wpdb->prefix . 'mvs_message_reactions';

		// Deleted rows are returned to BOTH participants and blanked to a
		// tombstone below. The old clause ("OR m.sender_id = %d") returned the
		// row to the SENDER and filtered it out for the recipient - so the
		// control labelled "Delete for me" removed the message from the other
		// person's thread without a trace, while the deleter kept a tombstone.
		// Exactly backwards from the label, with no time limit on it.
		// Members already have a real per-user hide: the cleared_up_to
		// watermark applied just below.
		$hidden = Channels::hidden_senders( $conversation_id, $user_id );
		$where  = 'm.conversation_id = %d' . self::not_from_sql( $hidden ) . self::not_removed_sql( $user_id );
		$params = array( $conversation_id );

		// History this user deleted stays deleted (per-user clear watermark).
		$cleared_up_to = $this->get_cleared_up_to( $conversation_id, $user_id );
		if ( $cleared_up_to > 0 ) {
			$where   .= ' AND m.id > %d';
			$params[] = $cleared_up_to;
		}

		if ( $before > 0 ) {
			$where   .= ' AND m.id < %d';
			$params[] = $before;
		}

		// Newer than a message: read the nearest ones, so a page after an old message has no gap.
		// Flipped back below, so every page comes out in the same chronological order.
		$order = 'DESC';
		if ( $after > 0 ) {
			$where   .= ' AND m.id > %d';
			$params[] = $after;
			$order    = 'ASC';
		}

		$messages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.* FROM {$msg_table} m WHERE {$where} ORDER BY m.id {$order} LIMIT %d",
				array_merge( $params, array( $per_page ) )
			)
		);
		if ( 'ASC' === $order && is_array( $messages ) ) {
			$messages = array_reverse( $messages );
		}

		// phpcs:enable

		// Batched for the whole page — one query for every message's
		// reactions, one user-cache prime for every distinct sender, instead
		// of a reactions query PER message and a fresh user lookup per sender
		// (big-site checklist item 3: threads scaled query count with
		// message count).
		$reactions_by_message = $this->get_reactions_for_messages( wp_list_pluck( $messages, 'id' ) );

		$mvs_primed_ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $messages, 'sender_id' ) ) ) );
		cache_users( $mvs_primed_ids );
		/** This action is documented in includes/Messaging/MessagingService.php */
		do_action( 'mvs_users_primed', $mvs_primed_ids );

		$removed  = self::removed_ids( $user_id );
		$refusals = array();

		// Enrich messages.
		foreach ( $messages as &$msg ) {
			// Hide content for deleted messages (unsent for everyone, or
			// soft-deleted rows still served to their sender).
			$is_hidden = self::is_hidden( $msg );

			if ( $is_hidden ) {
				$msg->content  = '';
				$msg->metadata = null;
			}

			$this->open_metadata( $msg, $user_id, $refusals );

			// Additive UTC-ISO timestamp for the app (stored value is UTC but
			// unmarked). Web ignores it; the app reads it for the absolute instant.
			$msg->created_at_gmt = self::to_iso8601( (string) $msg->created_at );

			// Get reactions.
			$msg->reactions = $is_hidden ? array() : ( $reactions_by_message[ (int) $msg->id ] ?? array() );

			// Get parent message preview for reply-to.
			if ( $msg->parent_id && ! $is_hidden && ! in_array( (int) $msg->parent_id, $removed, true ) ) {
				$msg->parent_preview = $this->get_message_preview( (int) $msg->parent_id, (int) $msg->conversation_id, $hidden );
			}

			// Add sender info.
			$sender = get_userdata( (int) $msg->sender_id );
			if ( $sender ) {
				$msg->sender_name        = $sender->display_name;
				$msg->sender_avatar      = get_avatar_url( $msg->sender_id, array( 'size' => 64 ) );
				$msg->sender_profile_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $msg->sender_id );
			} elseif ( 'system' !== ( $msg->message_type ?? '' ) ) {
				// A message from an account deleted since: it stays, from "Deleted account".
				$msg->sender_name   = self::deleted_account()['name'];
				$msg->sender_avatar = self::deleted_account()['avatar'];
			}

			// Attachment / media-share payloads are never shipped for deleted
			// messages — same contract as poll().
			if ( $msg->attachment_id && ! $is_hidden ) {
				$msg->attachment = $this->get_attachment_data( (int) $msg->attachment_id );
			}

			if ( $msg->media_id && ! $is_hidden ) {
				$msg->media_share = $this->media_share_for( (int) $msg->media_id, $user_id );
				$this->attach_from_media( $msg );
			}
		}

		return array_reverse( $messages ); // Return in chronological order.
	}

	/**
	 * Get a brief preview of a message (for reply-to).
	 *
	 * @param int   $message_id      Message ID.
	 * @param int   $conversation_id Conversation the preview is shown in; when set, a
	 *                               message from any other conversation yields null.
	 * @param int[] $hidden_senders Senders the viewer does not see (Channels::hidden_senders()); their message yields null.
	 * @return array|null
	 */
	public function get_message_preview( int $message_id, int $conversation_id = 0, array $hidden_senders = array() ) {
		global $wpdb;

		$msg_table = $wpdb->prefix . 'mvs_messages';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$msg = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, conversation_id, sender_id, content, message_type, is_deleted, deleted_for_all FROM {$msg_table} WHERE id = %d",
				$message_id
			)
		);

		// Also hides rows stored before send_message() checked the conversation.
		if ( ! $msg || ( $conversation_id > 0 && (int) $msg->conversation_id !== $conversation_id ) || in_array( (int) $msg->sender_id, $hidden_senders, true ) ) {
			return null;
		}

		if ( self::is_hidden( $msg ) ) {
			// Deleted or unsent: a quote of it must not carry its words. Same keys
			// as a live preview: the report route's own-message check reads sender_id.
			return array(
				'id'         => (int) $msg->id,
				'content'    => __( 'This message was deleted', 'wpmediaverse' ),
				'sender'     => '',
				'sender_id'  => (int) $msg->sender_id,
				'type'       => 'text',
				'is_deleted' => true,
			);
		}

		$sender = get_userdata( (int) $msg->sender_id );

		return array(
			'id'         => (int) $msg->id,
			'content'    => mb_substr( wp_strip_all_tags( $msg->content ), 0, 100 ),
			'sender'     => $sender ? $sender->display_name : '',
			'sender_id'  => (int) $msg->sender_id,
			'type'       => $msg->message_type,
			'is_deleted' => false,
		);
	}

	/**
	 * A reported message as moderators see it: its stored words even after the
	 * sender deleted or unsent it, so deleting cannot remove the evidence.
	 * Moderation surfaces only; members read get_message_preview().
	 *
	 * @since 2.8.2
	 *
	 * @param int $message_id Message ID.
	 * @return array{content:string,sender:string,deleted:bool,earlier:string[]}|null `earlier`: its wording before each edit, oldest first.
	 */
	public function get_message_for_moderation( int $message_id ): ?array {
		$msg = \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->moderation_row( $message_id );
		if ( ! $msg ) {
			return null;
		}
		$sender = get_userdata( (int) $msg->sender_id );

		return array(
			'content' => mb_substr( wp_strip_all_tags( (string) $msg->content ), 0, 500 ),
			'sender'  => $sender ? $sender->display_name : '',
			'deleted' => self::is_hidden( $msg ),
			'earlier' => array_map(
				static fn( $was ) => mb_substr( wp_strip_all_tags( (string) $was ), 0, 500 ),
				array_column( (array) ( json_decode( (string) $msg->metadata, true )['earlier'] ?? array() ), 'content' )
			),
		);
	}

	/**
	 * The one rule for a message nobody may read any more: deleted by its
	 * sender (is_deleted) or unsent for everyone (deleted_for_all). Columns
	 * may arrive as strings.
	 *
	 * @param object $msg Row with is_deleted and deleted_for_all.
	 */
	private static function is_hidden( object $msg ): bool {
		return 1 === (int) ( $msg->deleted_for_all ?? 0 ) || 1 === (int) ( $msg->is_deleted ?? 0 );
	}

	/**
	 * The same rule as is_hidden() for a query: messages a reader still sees.
	 *
	 * @since 2.8.3
	 *
	 * @param string $alias Table alias, '' for none.
	 * @return string SQL condition, no values to bind.
	 */
	private static function visible_sql( string $alias = '' ): string {
		$p = '' === $alias ? '' : $alias . '.';
		return "{$p}deleted_for_all = 0 AND {$p}is_deleted = 0";
	}

	/**
	 * SQL that leaves out messages from these senders.
	 *
	 * @since 2.8.3
	 *
	 * @param int[] $sender_ids Senders.
	 * @return string '' for none.
	 */
	private static function not_from_sql( array $sender_ids ): string {
		return $sender_ids ? ' AND m.sender_id NOT IN (' . implode( ',', array_map( 'intval', $sender_ids ) ) . ')' : '';
	}

	/**
	 * Delete a message (delete-for-everyone): the sender, or a moderator of the place a channel belongs to.
	 *
	 * @param int $message_id Message ID.
	 * @param int $user_id    User requesting deletion.
	 * @return array{success: bool, error?: string} Result with a status code the
	 *               controller maps to HTTP (not_found→404, not_sender→403).
	 */
	public function delete_message( int $message_id, int $user_id ): array {
		global $wpdb;

		$msg_table = $wpdb->prefix . 'mvs_messages';

		// Look the message up first so the controller can return precise status
		// codes (404 when it never existed, 403 when the caller isn't the
		// sender) instead of a blanket 400 Bad Request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT sender_id, is_deleted, conversation_id FROM {$msg_table} WHERE id = %d",
				$message_id
			)
		);

		if ( null === $row ) {
			return array(
				'success' => false,
				'error'   => 'not_found',
			);
		}

		$moderates = (int) $row->sender_id !== $user_id && Channels::place_of( (int) $row->conversation_id )
			&& $this->place_allows( (int) $row->conversation_id, $user_id, 'moderate' );

		// Delete-for-everyone is sender-only. Taking it out of your own view is remove_message_for().
		if ( (int) $row->sender_id !== $user_id && ! $moderates ) {
			// Outside the conversation the message does not exist, or ids are probeable.
			return array(
				'success' => false,
				'error'   => '' === $this->get_participant_role( (int) $row->conversation_id, $user_id ) ? 'not_found' : 'not_sender',
			);
		}

		// Already soft-deleted by the sender — idempotent no-op, report success.
		if ( 1 === (int) $row->is_deleted ) {
			return array( 'success' => true );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$msg_table,
			array( 'is_deleted' => 1 ),
			array( 'id' => $message_id ),
			array( '%d' ),
			array( '%d' )
		);

		if ( false === $result ) {
			return array(
				'success' => false,
				'error'   => 'db_error',
			);
		}

		if ( $result > 0 ) {
			// Keep the conversation's stored last-message preview honest: if the
			// just-deleted message was the conversation's last, recompute it from
			// the newest still-visible message (or clear it). Without this the
			// sidebar preview stays stale on reload / other devices after a
			// delete - the client only updates its own state optimistically.
			$this->refresh_conversation_last_message( (int) $row->conversation_id );

			// Open threads learn of a delete through the poll's changed rows (any age).
			$this->touch_message( $message_id );

			/**
			 * Fires after a message is deleted or unsent.
			 *
			 * @since 1.0.0
			 *
			 * @param int  $message_id Message ID.
			 * @param int  $user_id    Member who removed it.
			 * @param bool $is_unsend  True when unsent for everyone, false when deleted.
			 */
			do_action( 'mvs_message_deleted', $message_id, $user_id, false );
		}

		return array( 'success' => true );
	}

	/**
	 * How long after sending a member may edit a message, in seconds. 0 = editing is off.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id Member.
	 * @return int
	 */
	public static function edit_window( int $user_id ): int {
		/**
		 * Filters how long after sending a message can be edited, in seconds.
		 *
		 * @since 2.8.3
		 *
		 * @param int $seconds Default 0: no editing.
		 * @param int $user_id Member.
		 */
		return max( 0, (int) apply_filters( 'mvs_message_edit_window', 0, $user_id ) );
	}

	/**
	 * Whether a member may remove a message from their own view, leaving it for everyone else.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function can_remove_for_me( int $user_id ): bool {
		/**
		 * Filters whether members can remove a message for themselves only.
		 *
		 * @since 2.8.3
		 *
		 * @param bool $allowed Default false.
		 * @param int  $user_id Member.
		 */
		return $user_id > 0 && (bool) apply_filters( 'mvs_message_remove_for_me', false, $user_id );
	}

	/**
	 * Change the words of a message you sent. The earlier words are kept for moderators.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $message_id Message ID.
	 * @param int    $user_id    Member editing.
	 * @param string $content    New text.
	 * @return array{success: bool, error: string, message?: string}
	 */
	public function edit_message( int $message_id, int $user_id, string $content ): array {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' );
		$fail = static fn( string $error ) => array(
			'success' => false,
			'error'   => $error,
		);

		$msg = $repo->find( $message_id );
		if ( ! $msg || self::is_hidden( $msg ) ) {
			return $fail( 'not_found' );
		}
		$conversation_id = (int) $msg->conversation_id;
		if ( (int) $msg->sender_id !== $user_id ) {
			// Outside the conversation the message does not exist, or ids are probeable.
			return $fail( '' === $this->get_participant_role( $conversation_id, $user_id ) ? 'not_found' : 'not_sender' );
		}
		$until = self::editable_until( $msg, $user_id );
		if ( 0 === $until ) {
			return $fail( 'edit_unavailable' );
		}
		if ( time() > $until ) {
			return $fail( 'window_expired' );
		}
		$refusal = $this->write_refusal( $conversation_id, $user_id );
		if ( '' !== $refusal ) {
			return $fail( $refusal );
		}

		$content = $this->sanitize_message( $content );
		if ( '' === trim( $content ) ) {
			return $fail( 'empty_content' );
		}
		if ( $content === (string) $msg->content ) {
			return array(
				'success' => true,
				'error'   => '',
			);
		}
		/** This filter is documented in includes/Messaging/MessagingService.php */
		if ( mb_strlen( $content ) > (int) apply_filters( 'mvs_message_max_length', self::MAX_MESSAGE_LENGTH ) ) {
			return $fail( 'content_too_long' );
		}
		if ( ! $this->check_message_rate( $user_id ) ) {
			return $fail( 'rate_limited' );
		}
		$refused = $this->content_refusal( $content, $user_id, $conversation_id );
		if ( $refused ) {
			return array( 'success' => false ) + $refused;
		}

		$now                   = current_time( 'mysql', true );
		$metadata              = json_decode( (string) $msg->metadata, true );
		$metadata              = is_array( $metadata ) ? $metadata : array();
		$metadata['earlier'][] = array(
			'content' => (string) $msg->content,
			'until'   => $now,
		);
		$metadata['edited_at'] = $now;
		// The column holds 64 KB: keep the first wording and the newest ones.
		$json  = (string) wp_json_encode( $metadata, JSON_UNESCAPED_UNICODE );
		$bytes = strlen( $json );
		$spare = count( $metadata['earlier'] ) - 1;
		while ( $bytes > 60000 && $spare > 0 ) {
			array_splice( $metadata['earlier'], 1, 1 );
			$json  = (string) wp_json_encode( $metadata, JSON_UNESCAPED_UNICODE );
			$bytes = strlen( $json );
			--$spare;
		}

		// Open threads learn of it through the poll's changed rows (updated_at).
		if ( ! $repo->save_edit( $message_id, $content, $json, $now ) ) {
			return $fail( 'db_error' );
		}

		$this->refresh_conversation_last_message( $conversation_id );

		/**
		 * Fires after a member edits a message.
		 *
		 * @since 2.8.3
		 *
		 * @param int    $message_id      Message ID.
		 * @param int    $conversation_id Conversation ID.
		 * @param int    $user_id         Sender.
		 * @param string $content         The new text.
		 */
		do_action( 'mvs_message_edited', $message_id, $conversation_id, $user_id, $content );
		$this->announce_change( $message_id );

		return array(
			'success' => true,
			'error'   => '',
		);
	}

	/**
	 * Until when this member may edit a message (Unix time), 0 when never: not theirs, no words, or editing is off.
	 *
	 * @param object $msg     Message row.
	 * @param int    $user_id Member.
	 * @return int
	 */
	private static function editable_until( object $msg, int $user_id ): int {
		$window = (int) $msg->sender_id === $user_id ? self::edit_window( $user_id ) : 0;
		return $window > 0 && 'system' !== $msg->message_type && '' !== trim( (string) $msg->content ) ? (int) strtotime( $msg->created_at . ' UTC' ) + $window : 0;
	}

	/**
	 * Remove one message from this member's own view. Everyone else keeps it.
	 *
	 * @since 2.8.3
	 *
	 * @param int $message_id Message ID.
	 * @param int $user_id    Member.
	 * @return array{success: bool, error: string}
	 */
	public function remove_message_for( int $message_id, int $user_id ): array {
		$conversation_id = $this->get_message_conversation_id( $message_id );
		$error           = '';
		if ( ! $conversation_id || ! $this->can_read_conversation( $conversation_id, $user_id ) ) {
			$error = 'not_found';
		} elseif ( ! self::can_remove_for_me( $user_id ) ) {
			$error = 'remove_unavailable';
		}
		if ( '' === $error && ! in_array( $message_id, self::removed_ids( $user_id ), true ) ) {
			// One row per message, so two removals at once both stay.
			add_user_meta( $user_id, self::REMOVED_META, $message_id );
			delete_transient( 'mvs_dm_unread_' . $user_id );
		}
		return array(
			'success' => '' === $error,
			'error'   => $error,
		);
	}

	/**
	 * Messages this member removed for themselves. Every read of messages leaves them out.
	 * shortcut: one id list per member, hand-removed one by one; move to a table if members reach thousands.
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	private static function removed_ids( int $user_id ): array {
		return $user_id > 0 ? array_map( 'intval', (array) get_user_meta( $user_id, self::REMOVED_META, false ) ) : array();
	}

	/**
	 * SQL that leaves out the messages a member removed for themselves.
	 *
	 * @param int    $user_id Member.
	 * @param string $alias   Table alias, '' for none.
	 * @return string '' for none.
	 */
	private static function not_removed_sql( int $user_id, string $alias = 'm' ): string {
		$ids = self::removed_ids( $user_id );
		return $ids ? ' AND ' . ( '' === $alias ? '' : $alias . '.' ) . 'id NOT IN (' . implode( ',', $ids ) . ')' : '';
	}

	/**
	 * A message row's details as members may read them: when it was edited, and until when they may edit it.
	 * The earlier words never leave the server this way; moderators read get_message_for_moderation().
	 *
	 * @param object             $msg       Message row; changed in place.
	 * @param int                $user_id   Reader.
	 * @param array<int, string> $refusals  The reader's write refusal per conversation, filled as it goes, so a
	 *                                      page of messages asks once per conversation instead of once per message.
	 * @return void
	 */
	private function open_metadata( object $msg, int $user_id, array &$refusals = array() ): void {
		$until = self::is_hidden( $msg ) ? 0 : self::editable_until( $msg, $user_id );
		// Offered only where the edit would be taken.
		$msg->edit_until_gmt = '';
		if ( $until > time() ) {
			$conversation_id               = (int) $msg->conversation_id;
			$refusals[ $conversation_id ] ??= $this->write_refusal( $conversation_id, $user_id );
			if ( '' === $refusals[ $conversation_id ] ) {
				$msg->edit_until_gmt = gmdate( 'Y-m-d\TH:i:s\Z', $until );
			}
		}
		$msg->edited_at_gmt  = '';
		if ( ! $msg->metadata ) {
			return;
		}
		$metadata = json_decode( $msg->metadata, true );
		if ( is_array( $metadata ) ) {
			$msg->edited_at_gmt = isset( $metadata['edited_at'] ) ? self::to_iso8601( (string) $metadata['edited_at'] ) : '';
			unset( $metadata['edited_at'], $metadata['earlier'] );
		}
		$msg->metadata = $metadata ? $metadata : null;
	}

	/**
	 * Build the stored conversation preview string for a message. Shared by
	 * send_message() and refresh_conversation_last_message() so the preview
	 * format stays identical across the send and delete paths.
	 *
	 * @param string $content       Message content.
	 * @param string $message_type  Message type (text|voice|image|video|audio|file|media_share).
	 * @param int    $attachment_id Attachment post id, when the message carries
	 *                              one. Clients (the BuddyNext theme, mobile apps)
	 *                              may send an attachment under message_type
	 *                              'text' (or a raw MIME the allow-list resets to
	 *                              'text'), which would store an EMPTY
	 *                              preview and leave a blank line in the
	 *                              conversation list; the
	 *                              attachment's real MIME resolves the label.
	 * @param int    $media_id      Shared media item id, when present.
	 * @return string Preview (max 100 chars).
	 */
	private function build_message_preview( string $content, string $message_type, int $attachment_id = 0, int $media_id = 0 ): string {
		$preview = mb_substr( wp_strip_all_tags( $content ), 0, 100 );
		if ( '' !== $preview && 'voice' !== $message_type ) {
			return $preview;
		}

		// Attachment-only messages: a typed placeholder, the way every chat app
		// previews its media messages. 'audio' must be listed, or it
		// falls through to ''.
		$labels = array(
			'voice'       => __( 'Voice message', 'wpmediaverse' ),
			'image'       => __( 'Photo', 'wpmediaverse' ),
			'video'       => __( 'Video', 'wpmediaverse' ),
			'audio'       => __( 'Audio', 'wpmediaverse' ),
			'file'        => __( 'File', 'wpmediaverse' ),
			'document'    => __( 'File', 'wpmediaverse' ),
			'media_share' => __( 'Shared a media', 'wpmediaverse' ),
		);

		if ( isset( $labels[ $message_type ] ) ) {
			return $labels[ $message_type ];
		}

		if ( $attachment_id > 0 ) {
			$mime = (string) get_post_mime_type( $attachment_id );
			foreach ( array( 'image', 'video', 'audio' ) as $media_kind ) {
				if ( 0 === strpos( $mime, $media_kind . '/' ) ) {
					return $labels[ $media_kind ];
				}
			}
			return __( 'Attachment', 'wpmediaverse' );
		}

		if ( $media_id > 0 ) {
			// A shared MediaVerse item (how the BuddyNext theme sends DM photos):
			// label by the item's real type, falling back to the generic share.
			$media_type = (string) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'media_type' );
			if ( isset( $labels[ $media_type ] ) ) {
				return $labels[ $media_type ];
			}
			return $labels['media_share'];
		}

		return $preview;
	}

	/**
	 * Recompute a conversation's stored last_message_id / last_message_preview
	 * from the newest still-visible message (not is_deleted, not
	 * deleted_for_all), or clear them when nothing visible remains. Called after
	 * a message is deleted/unsent so the sidebar preview never shows a removed
	 * message.
	 *
	 * @param int $conversation_id Conversation ID.
	 */
	public function refresh_conversation_last_message( int $conversation_id ): void {
		if ( $conversation_id <= 0 ) {
			return;
		}

		global $wpdb;
		$conv_table = $wpdb->prefix . 'mvs_conversations';
		$msg_table  = $wpdb->prefix . 'mvs_messages';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$last = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, content, message_type, attachment_id, media_id, created_at
				FROM {$msg_table}
				WHERE conversation_id = %d AND is_deleted = 0 AND deleted_for_all = 0
				ORDER BY created_at DESC, id DESC
				LIMIT 1",
				$conversation_id
			)
		);

		if ( $last ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$conv_table,
				array(
					'last_message_id'      => (int) $last->id,
					'last_message_preview' => $this->build_message_preview(
						(string) $last->content,
						(string) $last->message_type,
						(int) $last->attachment_id,
						(int) $last->media_id
					),
					'last_activity_at'     => $last->created_at,
				),
				array( 'id' => $conversation_id ),
				array( '%d', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			// Nothing visible left - clear the stored preview so the sidebar
			// shows an empty conversation rather than a deleted message.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$conv_table,
				array(
					'last_message_id'      => null,
					'last_message_preview' => '',
				),
				array( 'id' => $conversation_id ),
				array( '%d', '%s' ),
				array( '%d' )
			);
		}
	}

	/**
	 * Unsend a message (delete for everyone, within 15 min).
	 *
	 * @param int $message_id Message ID.
	 * @param int $user_id    Sender user ID.
	 * @return array{success: bool, error: string}
	 */
	public function unsend_message( int $message_id, int $user_id ): array {
		global $wpdb;

		$msg_table = $wpdb->prefix . 'mvs_messages';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$msg = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT sender_id, created_at, conversation_id FROM {$msg_table} WHERE id = %d",
				$message_id
			)
		);

		if ( ! $msg ) {
			return array(
				'success' => false,
				'error'   => 'not_found',
			);
		}

		if ( (int) $msg->sender_id !== $user_id ) {
			// Outside the conversation the message does not exist, or ids are probeable.
			return array(
				'success' => false,
				'error'   => '' === $this->get_participant_role( (int) $msg->conversation_id, $user_id ) ? 'not_found' : 'not_sender',
			);
		}

		$created_time = strtotime( $msg->created_at );
		$now          = time();
		if ( ( $now - $created_time ) > self::UNSEND_WINDOW_SECONDS ) {
			return array(
				'success' => false,
				'error'   => 'window_expired',
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			$msg_table,
			array(
				'deleted_for_all' => 1,
				'content'         => '',
				'metadata'        => null, // An edited message keeps its earlier words here.
			),
			array( 'id' => $message_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		// Unsend (delete-for-everyone) also removes the message from every
		// surface, so refresh the conversation's stored preview the same way
		// delete_message does.
		$this->refresh_conversation_last_message( (int) $msg->conversation_id );

		/** This action is documented in includes/Messaging/MessagingService.php */
		do_action( 'mvs_message_deleted', $message_id, $user_id, true );
		$this->announce_change( $message_id );

		return array(
			'success' => true,
			'error'   => '',
		);
	}

	/**
	 * Mark a conversation as read.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User ID.
	 * @return bool
	 */
	public function mark_read( int $conversation_id, int $user_id ): bool {
		global $wpdb;

		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$now        = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->update(
			$part_table,
			array( 'last_read_at' => $now ),
			array(
				'conversation_id' => $conversation_id,
				'user_id'         => $user_id,
			),
			array( '%s' ),
			array( '%d', '%d' )
		);

		if ( false !== $result ) {
			$type = \WPMediaVerse\Core\Plugin::container()->get( 'message_repository' )->conversation_type( $conversation_id );

			/**
			 * Fires after a member marks a conversation as read.
			 *
			 * @since 1.0.0
			 * @since 2.8.3 Added $type.
			 *
			 * @param int    $conversation_id Conversation ID.
			 * @param int    $user_id         Member who read it.
			 * @param string $type            Conversation type: direct, group or channel.
			 */
			do_action( 'mvs_conversation_read', $conversation_id, $user_id, $type );
		}

		return false !== $result;
	}

	/**
	 * How long (seconds) a typing ping stays live before it is treated as stale.
	 * The client re-pings well inside this window while a user is actively typing.
	 *
	 * @since 2.1.0
	 */
	private const TYPING_TTL = 6;

	/**
	 * Mark a user as typing in a conversation.
	 *
	 * Persisted on the participant's own row (`mvs_conversation_participants.
	 * typing_until`) rather than `wp_cache`: request-scoped object cache meant the
	 * write in the typist's request was gone before the recipient's poll read it,
	 * so on any site without a persistent object cache the indicator never showed.
	 * The per-(conversation, user) row already exists, so this adds no cardinality
	 * and honours Coding Rule #16 (no wp_options / unguarded-transient bloat).
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User ID.
	 */
	public function set_typing( int $conversation_id, int $user_id ): void {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_conversation_participants';
		$until = gmdate( 'Y-m-d H:i:s', time() + self::TYPING_TTL );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET typing_until = %s WHERE conversation_id = %d AND user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$until,
				$conversation_id,
				$user_id
			)
		);
	}

	/**
	 * Get the users currently typing in a conversation.
	 *
	 * One indexed query against `mvs_conversation_participants` (KEY conv_typing),
	 * so it works identically with or without a persistent object cache. A row is
	 * "typing" while its `typing_until` is in the future; stale markers simply
	 * fall out of the window with no cleanup pass needed. Members blocked either way by the viewer are left out.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $exclude_user_id User to exclude (current user), the viewer.
	 * @return array<int, array{id: int, name: string}> Users currently typing.
	 */
	public function get_typing_users( int $conversation_id, int $exclude_user_id ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_conversation_participants';
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$typing_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT user_id FROM {$table}
				 WHERE conversation_id = %d
				   AND user_id <> %d
				   AND typing_until IS NOT NULL
				   AND typing_until > %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$conversation_id,
				$exclude_user_id,
				$now
			)
		);

		if ( empty( $typing_ids ) ) {
			return array();
		}

		// Typing is presence: the same rule as online status (presence_hidden()).
		$blocked = $this->blocked_ids( $exclude_user_id );
		$typing  = array();

		foreach ( array_map( 'intval', $typing_ids ) as $id ) {
			if ( $this->presence_hidden( $exclude_user_id, $id, $blocked ) ) {
				continue;
			}
			$user = get_userdata( $id );
			if ( $user ) {
				$typing[] = array(
					'id'   => $id,
					'name' => $user->display_name,
				);
			}
		}

		return $typing;
	}

	// -------------------------------------------------------------------------
	// Reactions
	// -------------------------------------------------------------------------

	/**
	 * Whether a user may react to a message.
	 *
	 * Resolves the message and requires the actor to be a participant of its
	 * conversation. Both reaction writers go through this, so the REST handlers
	 * inherit it and a third writer cannot be added that forgets it.
	 *
	 * A non-participant and a message that does not exist get the SAME answer.
	 * That is deliberate: the previous code accepted a reaction on message id
	 * 999999 and returned 200, so message ids could be probed, and reactions
	 * from strangers appeared inside private threads attributed to them.
	 *
	 * Participant status is not filtered. Someone who has left a conversation
	 * keeps their history, and narrowing this to `active` would silently break
	 * reacting in threads a member is still shown - the hole being closed is
	 * people who were NEVER in the conversation.
	 *
	 * A deleted or unsent message takes no reaction, the same as is_hidden().
	 *
	 * @since 2.4.2
	 *
	 * @param int $message_id Message ID.
	 * @param int $user_id    Acting user ID.
	 * @return bool
	 */
	private function can_react_to_message( int $message_id, int $user_id ): bool {
		global $wpdb;

		if ( $message_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$conversation_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.conversation_id
				   FROM {$wpdb->prefix}mvs_messages AS m
			 INNER JOIN {$wpdb->prefix}mvs_conversation_participants AS p
				     ON p.conversation_id = m.conversation_id
				  WHERE m.id = %d
				    AND p.user_id = %d
				    AND m.is_deleted = 0
				    AND m.deleted_for_all = 0
				  LIMIT 1",
				$message_id,
				$user_id
			)
		);
		return $conversation_id > 0 && $this->place_allows( $conversation_id, $user_id, 'react' );
	}

	/**
	 * The name a reaction is stored and returned under.
	 *
	 * Clients have sent both the emoji and its name for the same reaction. The name wins, because an
	 * add-on's own reaction has no emoji. Anything unknown is kept as it came.
	 *
	 * @since 2.8.2
	 *
	 * @param string $emoji Emoji character or reaction name.
	 * @return string Reaction name, or the value itself when it has none.
	 */
	private static function reaction_name( string $emoji ): string {
		$emoji = sanitize_text_field( $emoji );
		$names = array(
			"\u{1F44D}" => 'like',
			"\u{2764}"  => 'love',
			"\u{1F602}" => 'haha',
			"\u{1F62E}" => 'wow',
			"\u{1F622}" => 'sad',
			"\u{1F621}" => 'angry',
		);
		// The heart arrives with and without U+FE0F, the "draw it in colour" mark.
		return $names[ str_replace( "\u{FE0F}", '', $emoji ) ] ?? $emoji;
	}

	/**
	 * Grouped reaction rows as the API returns them, with old emoji rows added to their name's row.
	 *
	 * @since 2.8.2
	 *
	 * @param object[] $rows Rows with emoji, user_ids, count and reacted_at, all for one message.
	 * @return array<int,array{emoji:string,count:int,user_ids:int[],reacted_at:string}>
	 */
	private static function shape_reactions( array $rows ): array {
		$reactions = array();
		foreach ( $rows as $row ) {
			$name = self::reaction_name( (string) $row->emoji );
			$seen = $reactions[ $name ] ?? array(
				'emoji'      => $name,
				'count'      => 0,
				'user_ids'   => array(),
				'reacted_at' => '',
			);

			$seen['count']   += (int) $row->count;
			$seen['user_ids'] = array_merge( $seen['user_ids'], array_map( 'intval', explode( ',', (string) $row->user_ids ) ) );
			// Latest reaction of this kind (UTC); normalizer adds reacted_at_gmt.
			$seen['reacted_at'] = max( $seen['reacted_at'], (string) $row->reacted_at );

			$reactions[ $name ] = $seen;
		}

		return array_values( $reactions );
	}

	/**
	 * Add or replace a reaction on a message.
	 *
	 * @param int    $message_id Message ID.
	 * @param int    $user_id    User ID.
	 * @param string $emoji      Emoji character or reaction name.
	 * @return bool
	 */
	public function add_reaction( int $message_id, int $user_id, string $emoji ): bool {
		global $wpdb;

		if ( ! $this->can_react_to_message( $message_id, $user_id ) ) {
			return false;
		}

		$emoji       = self::reaction_name( $emoji );
		$react_table = $wpdb->prefix . 'mvs_message_reactions';

		// Remove existing reaction from this user.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$react_table,
			array(
				'message_id' => $message_id,
				'user_id'    => $user_id,
			),
			array( '%d', '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->insert(
			$react_table,
			array(
				'message_id' => $message_id,
				'user_id'    => $user_id,
				'emoji'      => $emoji,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);

		if ( $result ) {
			$this->touch_message( $message_id );
			/**
			 * Fires after a member reacts to a message.
			 *
			 * @since 1.0.0
			 * @since 2.8.2 $emoji is the reaction's name (like, love), whatever the client sent.
			 *
			 * @param int    $message_id Message ID.
			 * @param int    $user_id    Member who reacted.
			 * @param string $emoji      Reaction name, or the emoji itself when it has no name.
			 */
			do_action( 'mvs_message_reaction_added', $message_id, $user_id, $emoji );
		}

		return (bool) $result;
	}

	/**
	 * Stamp a message's updated_at so the poll notices a change that did not
	 * touch created_at.
	 *
	 * A reaction lives in its own table, so without this a reaction on an
	 * already-delivered message is invisible to the other participant's poll (it
	 * filters on created_at) until a full reload. Stamped on both add and remove
	 * because a removal is a hard delete that leaves no other trace.
	 * poll_reaction_updates() reads this column.
	 *
	 * @param int $message_id Message ID.
	 * @return void
	 */
	private function touch_message( int $message_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$wpdb->prefix . 'mvs_messages',
			array( 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $message_id ),
			array( '%s' ),
			array( '%d' )
		);
		$this->announce_change( $message_id );
	}

	/**
	 * Tell a live-update plugin that a message already on screen has changed.
	 *
	 * @param int $message_id Message ID.
	 * @return void
	 */
	private function announce_change( int $message_id ): void {
		if ( ! has_action( 'mvs_message_changed' ) ) {
			return;
		}
		$conversation_id = $this->get_message_conversation_id( $message_id );

		/**
		 * Fires after a sent message changes: edited, deleted, unsent, or a reaction added or removed.
		 *
		 * @since 2.8.3
		 *
		 * @param int $message_id      Message ID.
		 * @param int $conversation_id Conversation ID.
		 */
		do_action( 'mvs_message_changed', $message_id, $conversation_id );
	}

	/**
	 * Remove a reaction from a message.
	 *
	 * @param int $message_id Message ID.
	 * @param int $user_id    User ID.
	 * @return bool
	 */
	public function remove_reaction( int $message_id, int $user_id ): bool {
		global $wpdb;

		if ( ! $this->can_react_to_message( $message_id, $user_id ) ) {
			return false;
		}

		$react_table = $wpdb->prefix . 'mvs_message_reactions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$result = $wpdb->delete(
			$react_table,
			array(
				'message_id' => $message_id,
				'user_id'    => $user_id,
			),
			array( '%d', '%d' )
		);

		if ( $result ) {
			$this->touch_message( $message_id );
		}

		return (bool) $result;
	}

	/**
	 * Get reactions for a message.
	 *
	 * @param int $message_id Message ID.
	 * @return array
	 */
	public function get_message_reactions( int $message_id ): array {
		global $wpdb;

		$react_table = $wpdb->prefix . 'mvs_message_reactions';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT emoji, GROUP_CONCAT(user_id) as user_ids, COUNT(*) as count, MAX(created_at) as reacted_at
				FROM {$react_table}
				WHERE message_id = %d
				GROUP BY emoji",
				$message_id
			)
		);

		return self::shape_reactions( (array) $rows );
	}

	/**
	 * Reactions for every message on a page, in one query.
	 *
	 * Replaces `get_message_reactions()` called once per message. Same
	 * per-emoji shape, grouped by message_id.
	 *
	 * @since 2.6.0
	 *
	 * @param int[] $message_ids Message ids on the page.
	 * @return array<int,array> Reactions keyed by message_id.
	 */
	private function get_reactions_for_messages( array $message_ids ): array {
		$message_ids = array_values( array_unique( array_map( 'intval', $message_ids ) ) );
		if ( empty( $message_ids ) ) {
			return array();
		}

		global $wpdb;
		$react_table  = $wpdb->prefix . 'mvs_message_reactions';
		$placeholders = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT message_id, emoji, GROUP_CONCAT(user_id) as user_ids, COUNT(*) as count, MAX(created_at) as reacted_at
				FROM {$react_table}
				WHERE message_id IN ({$placeholders})
				GROUP BY message_id, emoji",
				$message_ids
			)
		);

		$by_message = array();
		foreach ( (array) $rows as $row ) {
			$by_message[ (int) $row->message_id ][] = $row;
		}

		return array_map( array( self::class, 'shape_reactions' ), $by_message );
	}

	// -------------------------------------------------------------------------
	// Online Status
	// -------------------------------------------------------------------------

	/**
	 * Update user's last active timestamp.
	 *
	 * @param int $user_id User ID.
	 */
	public function update_online_status( int $user_id ): void {
		update_user_meta( $user_id, '_mvs_last_active', time() );
	}

	/**
	 * Check if a user is online.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function is_user_online( int $user_id ): bool {
		if ( $this->presence_hidden( get_current_user_id(), $user_id ) ) {
			return false;
		}

		$last = (int) get_user_meta( $user_id, '_mvs_last_active', true );
		return $last && ( time() - $last ) < self::ONLINE_THRESHOLD;
	}

	/**
	 * Get last active time for a user.
	 *
	 * @param int $user_id User ID.
	 * @return string ISO 8601 datetime or empty.
	 */
	public function get_last_active( int $user_id ): string {
		if ( $this->presence_hidden( get_current_user_id(), $user_id ) ) {
			return '';
		}

		$last = (int) get_user_meta( $user_id, '_mvs_last_active', true );
		return $last ? gmdate( 'c', $last ) : '';
	}

	// -------------------------------------------------------------------------
	// Unread Counts
	// -------------------------------------------------------------------------

	/**
	 * Get unread count for a specific conversation.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @param int $user_id         User ID.
	 * @return int
	 */
	public function get_conversation_unread_count( int $conversation_id, int $user_id ): int {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$msg_table  = $wpdb->prefix . 'mvs_messages';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		$participant = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT last_read_at, cleared_up_to FROM {$part_table} WHERE conversation_id = %d AND user_id = %d",
				$conversation_id,
				$user_id
			)
		);

		$last_read     = $participant ? (string) $participant->last_read_at : '';
		$cleared_up_to = $participant ? (int) $participant->cleared_up_to : 0;

		$not_removed = self::not_removed_sql( $user_id, '' );

		// History this user deleted can never count as unread.
		if ( '' === $last_read ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$msg_table}
					WHERE conversation_id = %d AND sender_id != %d AND message_type != 'system' AND " . self::visible_sql() . $not_removed . ' AND id > %d',
					$conversation_id,
					$user_id,
					$cleared_up_to
				)
			);
		}

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$msg_table}
				WHERE conversation_id = %d AND sender_id != %d AND message_type != 'system' AND created_at > %s AND " . self::visible_sql() . $not_removed . ' AND id > %d',
				$conversation_id,
				$user_id,
				$last_read,
				$cleared_up_to
			)
		);

		// phpcs:enable
	}

	/**
	 * Get total unread count across all conversations.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function get_total_unread( int $user_id ): int {
		$cached = get_transient( 'mvs_dm_unread_' . $user_id );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$msg_table  = $wpdb->prefix . 'mvs_messages';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		// The mute predicate mirrors is_conversation_muted(): an EXPIRED timed mute
		// must stop suppressing here too, or the badge keeps undercounting a thread
		// the member already un-muted by the clock.
		$visible = self::visible_sql( 'm' ) . self::not_removed_sql( $user_id );
		$count   = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM {$msg_table} m
				INNER JOIN {$part_table} p ON p.conversation_id = m.conversation_id AND p.user_id = %d
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id AND c.type <> 'channel'
				WHERE p.status = 'active'
				AND ( p.is_muted = 0 OR ( p.muted_until IS NOT NULL AND p.muted_until <= UTC_TIMESTAMP() ) )
				AND m.sender_id != %d
				AND m.message_type != 'system'
				AND {$visible}
				AND (p.last_read_at IS NULL OR m.created_at > p.last_read_at)
				AND m.id > p.cleared_up_to",
				$user_id,
				$user_id
			)
		);

		// phpcs:enable

		set_transient( 'mvs_dm_unread_' . $user_id, $count, 60 );

		return $count;
	}

	// -------------------------------------------------------------------------
	// Polling
	// -------------------------------------------------------------------------

	/**
	 * Get new messages since a timestamp (for polling).
	 *
	 * @param int    $user_id    User ID.
	 * @param string $since      ISO 8601 datetime.
	 * @param int    $channel_id A channel the caller has checked this member can read: only its messages.
	 *                           0 = every other conversation; channels are left out, or a busy one would fill the page.
	 * @return array
	 */
	public function poll( int $user_id, string $since, int $channel_id = 0 ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$msg_table  = $wpdb->prefix . 'mvs_messages';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';

		$since_ts  = strtotime( $since );
		$since_gmt = gmdate( 'Y-m-d H:i:s', $since_ts );

		/*
		 * Sweep POLL_OVERLAP seconds BEHIND the cursor — the message cursor has
		 * the same second-precision race the reaction sweep does.
		 *
		 * `created_at` is a second-precision DATETIME and the client's cursor is
		 * the previous response's `server_time`, stamped AFTER this query ran. A
		 * message inserted in the remainder of that same second was therefore
		 * missed by this query AND excluded by the next poll's strict `>`, so it
		 * never reached the other participant until a reload or a thread switch
		 * refetched the list. The exposed window is up to a full second against
		 * a ~5s poll — the same arithmetic that lost roughly one reaction in five
		 * before the sweep was added below.
		 *
		 * Re-serving a couple of seconds of messages the client already has is
		 * free: the client keys off the message id (`appendMessage()` returns
		 * early when `.bn-dm-msg[data-msg-id]` is already in the log, which is
		 * how our own optimistic send survives being echoed back).
		 */
		$sweep_gmt = gmdate( 'Y-m-d H:i:s', $since_ts - self::POLL_OVERLAP );

		// Unsent (deleted_for_all) messages must still be POLLED so other
		// participants' open chats learn about the unsend without a refresh
		// (excluding them leaves the original
		// bubble in every other client until a hard reload). There is no
		// updated_at column to scope "unsent since the last poll", but unsend
		// is only allowed within UNSEND_WINDOW_SECONDS of created_at — so any
		// row that just flipped is younger than the window (+1 min clock
		// slack). The client merge is idempotent, so re-serving an unsent row
		// for a few polls is harmless.
		$unsend_window_start = gmdate( 'Y-m-d H:i:s', time() - self::UNSEND_WINDOW_SECONDS - MINUTE_IN_SECONDS );

		$hidden = $channel_id > 0 ? Channels::hidden_senders( $channel_id, $user_id ) : array();
		$scope  = self::poll_scope_sql( $channel_id ) . self::not_from_sql( $hidden ) . self::not_removed_sql( $user_id );

		// Get new messages across all user's conversations.
		$new_messages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.*
				FROM {$msg_table} m
				INNER JOIN {$part_table} p ON p.conversation_id = m.conversation_id AND p.user_id = %d
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id
				WHERE p.status IN ('active', 'request_pending'){$scope}
				AND m.id > p.cleared_up_to
				AND (
					( m.deleted_for_all = 0 AND m.created_at > %s )
					OR ( m.deleted_for_all = 1 AND m.created_at > %s )
				)
				ORDER BY m.created_at ASC
				LIMIT 100",
				$user_id,
				$sweep_gmt,
				$unsend_window_start
			)
		);

		// phpcs:enable

		$removed   = self::removed_ids( $user_id );
		$refusals  = array();
		$reactions = $this->get_reactions_for_messages( wp_list_pluck( (array) $new_messages, 'id' ) );

		// Enrich messages.
		foreach ( $new_messages as &$msg ) {
			// Same blanking as get_messages(): an unsent message must never
			// ship its original content/metadata to other participants.
			$deleted = self::is_hidden( $msg );
			if ( $deleted ) {
				$msg->content  = '';
				$msg->metadata = null;
			}
			$sender = get_userdata( (int) $msg->sender_id );
			if ( $sender ) {
				$msg->sender_name        = $sender->display_name;
				$msg->sender_avatar      = get_avatar_url( $msg->sender_id, array( 'size' => 64 ) );
				$msg->sender_profile_url = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $msg->sender_id );
			} elseif ( 'system' !== ( $msg->message_type ?? '' ) ) {
				// A message from an account deleted since: it stays, from "Deleted account".
				$msg->sender_name   = self::deleted_account()['name'];
				$msg->sender_avatar = self::deleted_account()['avatar'];
			}
			$this->open_metadata( $msg, $user_id, $refusals );
			// Additive UTC-ISO timestamp for the app (stored value is UTC but unmarked).
			$msg->created_at_gmt = self::to_iso8601( (string) $msg->created_at );
			$msg->reactions      = $deleted ? array() : ( $reactions[ (int) $msg->id ] ?? array() );
			// Don't ship attachment/media data for unsent messages either.
			if ( $msg->attachment_id && ! $deleted ) {
				$msg->attachment = $this->get_attachment_data( (int) $msg->attachment_id );
			}
			if ( $msg->media_id && ! $deleted ) {
				$msg->media_share = $this->media_share_for( (int) $msg->media_id, $user_id );
				$this->attach_from_media( $msg );
			}
			if ( $msg->parent_id && ! $deleted && ! in_array( (int) $msg->parent_id, $removed, true ) ) {
				$msg->parent_preview = $this->get_message_preview( (int) $msg->parent_id, (int) $msg->conversation_id, $hidden );
			}
		}

		return $new_messages;
	}

	/**
	 * Which conversations a poll reads: one channel, or everything that is not a channel.
	 *
	 * @since 2.8.3
	 *
	 * @param int $channel_id Channel, 0 for the rest.
	 * @return string
	 */
	private static function poll_scope_sql( int $channel_id ): string {
		return $channel_id > 0 ? " AND c.id = {$channel_id}" : " AND c.type <> 'channel'";
	}

	/**
	 * Already-seen messages whose reactions changed since the last poll.
	 *
	 * The poll only returns messages newer than the client's last-seen time, so a
	 * reaction on an ALREADY-delivered message is invisible to it — the reason
	 * reactions did not appear live for the other participant.
	 * This is the companion query: messages the viewer participates in, created on
	 * or before `$since` (a newer message already ships its reactions in poll()),
	 * whose updated_at moved past `$since` because a reaction was added or removed.
	 *
	 * Returns id + conversation_id + the fresh reaction set, and the words only of an
	 * edited message that can still be read (a deleted one stays blank).
	 *
	 * @param int    $user_id Viewer.
	 * @param string $since   Client's last-poll time (any strtotime-able string).
	 * @param int    $channel_id Only this channel, 0 for everything that is not one. As in poll().
	 * @return array<int,array{id:int,conversation_id:int,reactions:array,deleted:bool,content?:string,edited_at_gmt?:string}>
	 */
	public function poll_reaction_updates( int $user_id, string $since, int $channel_id = 0 ): array {
		global $wpdb;

		$msg_table  = $wpdb->prefix . 'mvs_messages';
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$since_ts   = strtotime( $since );
		$scope      = self::poll_scope_sql( $channel_id ) . ( $channel_id > 0 ? self::not_from_sql( Channels::hidden_senders( $channel_id, $user_id ) ) : '' ) . self::not_removed_sql( $user_id );

		/*
		 * Sweep a couple of seconds BEHIND the cursor.
		 *
		 * `updated_at` is a second-precision DATETIME and the client's cursor is
		 * the previous response's server_time, so a reaction landing in the SAME
		 * second as that cursor was skipped forever by the strict `>` below: the
		 * row's updated_at equals the cursor, the next poll asks for strictly
		 * greater, and the client never learned about it until a full reload.
		 * With a ~5s poll that silently lost roughly one reaction in five —
		 * measured live, two-actor, on 2.2.0.
		 *
		 * Re-sending a reaction set the client already has is harmless: the
		 * client rebuilds a message's chips from the authoritative set in this
		 * payload, so a repeated render is idempotent.
		 *
		 * Both bounds below use the SWEPT cursor, which keeps this set disjoint
		 * from poll()'s: poll() returns messages created after the sweep point
		 * and enriches each with its own reactions, so anything newer than that
		 * must not be re-shipped here.
		 */
		$sweep_gmt = gmdate( 'Y-m-d H:i:s', $since_ts - self::POLL_OVERLAP );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.conversation_id, m.sender_id, m.message_type, m.content, m.metadata, m.created_at, m.is_deleted, m.deleted_for_all
				FROM {$msg_table} m
				INNER JOIN {$part_table} p ON p.conversation_id = m.conversation_id AND p.user_id = %d
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id
				WHERE p.status IN ('active', 'request_pending'){$scope}
				AND m.id > p.cleared_up_to
				AND m.updated_at > %s
				AND m.created_at <= %s
				ORDER BY m.updated_at ASC
				LIMIT 100",
				$user_id,
				$sweep_gmt,
				$sweep_gmt
			)
		);

		$updates   = array();
		$refusals  = array();
		$reactions = $this->get_reactions_for_messages( wp_list_pluck( (array) $rows, 'id' ) );
		foreach ( (array) $rows as $row ) {
			$deleted = self::is_hidden( $row );
			$this->open_metadata( $row, $user_id, $refusals );
			$update = array(
				'id'              => (int) $row->id,
				'conversation_id' => (int) $row->conversation_id,
				'reactions'       => $deleted ? array() : ( $reactions[ (int) $row->id ] ?? array() ),
				'deleted'         => $deleted,
			);
			// An edited message carries its new words: the reader has the old ones on screen.
			if ( ! $deleted && '' !== $row->edited_at_gmt ) {
				$update['content']       = (string) $row->content;
				$update['edited_at_gmt'] = $row->edited_at_gmt;
			}
			$updates[] = $update;
		}

		return $updates;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * A stored message as moderation must read it: the text a reader sees (the page and the app show
	 * it this way, so "b&#97;d" is "bad"), then every link's address and title, which a reader never
	 * sees but a link can still carry.
	 *
	 * @param string $html Message HTML.
	 * @return string Plain text.
	 */
	public static function moderation_text( string $html ): string {
		$parts = array( wp_strip_all_tags( (string) preg_replace( '/<br\s*\/?>/i', "\n", $html ) ) );
		$tags  = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$parts[] = (string) $tags->get_attribute( 'href' ); // The processor decodes entities in attribute values.
			$parts[] = (string) $tags->get_attribute( 'title' );
		}
		$parts[0] = html_entity_decode( $parts[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // decode-ok: handed to moderation filters as text, never output.
		return trim( implode( ' ', array_filter( $parts, static fn( string $part ): bool => '' !== $part ) ) );
	}

	/**
	 * Sanitize message content.
	 *
	 * @param string $content Raw content.
	 * @return string
	 */
	private function sanitize_message( string $content ): string {
		return wp_kses(
			\WPMediaVerse\Core\TemplateHelpers::description_to_save( $content ), // "x<y please" is text: kses alone drops everything after the "<".
			array(
				'a'      => array(
					'href'  => array(),
					'title' => array(),
					'rel'   => array(),
				),
				'br'     => array(),
				'em'     => array(),
				'strong' => array(),
				'code'   => array(),
			)
		);
	}

	/**
	 * Get attachment data for a WP attachment.
	 *
	 * @param int $attachment_id WP attachment ID.
	 * @return array|null
	 */
	private function get_attachment_data( int $attachment_id ) {
		$url  = wp_get_attachment_url( $attachment_id );
		$mime = get_post_mime_type( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );

		if ( ! $url ) {
			return null;
		}

		$data = array(
			'id'   => $attachment_id,
			'url'  => set_url_scheme( $url ),
			'mime' => $mime,
			'name' => get_the_title( $attachment_id ),
			'size' => filesize( get_attached_file( $attachment_id ) ) ?: 0,
		);

		// Thumbnail for images.
		if ( strpos( $mime, 'image/' ) === 0 ) {
			$thumb = wp_get_attachment_image_url( $attachment_id, 'medium' );
			if ( $thumb ) {
				$data['thumbnail'] = set_url_scheme( $thumb );
			}
		}

		// Thumbnail for videos.
		if ( strpos( $mime, 'video/' ) === 0 && ! empty( $meta['thumb'] ) ) {
			$data['thumbnail'] = set_url_scheme( $meta['thumb'] );
		}

		return $data;
	}

	/**
	 * Give a chat attachment stored as 'dm' media the `attachment` shape the chat
	 * UI reads (image, video, voice and file messages), from the share payload
	 * already signed for this viewer. Shares of an existing item keep only
	 * `media_share`.
	 *
	 * @param \stdClass $msg Message row with media_share set.
	 * @return void
	 */
	private function attach_from_media( \stdClass $msg ): void {
		$is_file = 'document' === ( $msg->media_share['type'] ?? '' ); // Shown by name even when it cannot be opened.
		if ( 'media_share' === $msg->message_type || ! empty( $msg->attachment ) || ( empty( $msg->media_share['url'] ) && ! $is_file ) ) {
			return;
		}
		$repo            = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$media_id        = (int) $msg->media_id;
		$msg->attachment = array(
			'id'        => $media_id,
			'url'       => $msg->media_share['url'],
			'mime'      => (string) $repo->get( $media_id, 'file_type' ),
			'name'      => (string) $msg->media_share['title'],
			'size'      => (int) $repo->get( $media_id, 'file_size' ),
			'detail'    => (string) ( $msg->media_share['detail'] ?? '' ),
			'thumbnail' => '' !== (string) ( $msg->media_share['thumbnail'] ?? '' ) ? $msg->media_share['thumbnail'] : null,
		);
	}

	/**
	 * Get media share data for an mvs_media post, scoped to a specific viewer.
	 *
	 * All URLs are signed for the explicit conversation viewer (NOT the ambient
	 * current user — message formatting can run outside the viewer's auth
	 * context, e.g. background poll enrichment, which is why the thumbnail used
	 * to come back empty) and routed through the access-controlled mvs serve
	 * endpoint. That makes conversation-scoped ('dm'-privacy) attachments
	 * viewable AND downloadable by the conversation's participants while staying
	 * inaccessible to everyone else. The public /media/{slug}/ permalink is
	 * intentionally NOT exposed — DM media must only be reachable via the signed
	 * serve URL.
	 *
	 * @param int $media_id  mvs_media post ID.
	 * @param int $viewer_id User the URLs are signed for (the message viewer).
	 * @return array<string, mixed>|null
	 */
	public function media_share_for( int $media_id, int $viewer_id ) {
		$container = \WPMediaVerse\Core\Plugin::container();
		$repo      = $container->get( 'media_repository' );
		if ( ! $repo->exists( $media_id ) ) {
			return null;
		}

		// A viewer who may not see the media learns nothing about it, not even its title: any member can
		// put any media id in a message. The owner's own share is visible to the thread (PrivacyService).
		$su   = $container->has( 'signed_urls' ) ? $container->get( 'signed_urls' ) : null;
		$view = $su ? $su->generate( $media_id, $viewer_id ) : false;
		if ( $su ? ! is_string( $view ) : ! $container->get( 'privacy' )->can_view( $media_id, $viewer_id ) ) {
			return null;
		}

		$allow_download = $repo->downloads_allowed( $media_id );
		$data           = array(
			'id'             => $media_id,
			'title'          => $repo->get( $media_id, 'title' ),
			'type'           => $repo->get( $media_id, 'media_type' ) ?: 'image',
			'size'           => (int) $repo->get( $media_id, 'file_size' ),
			'allow_download' => $allow_download,
		);

		if ( $su ) {
			$thumb                = $su->generate_thumbnail( $media_id, $viewer_id );
			$download             = $allow_download ? $su->generate( $media_id, $viewer_id, 0, true ) : '';
			$data['thumbnail']    = is_string( $thumb ) ? $thumb : '';
			$data['url']          = is_string( $view ) ? $view : '';
			$data['download_url'] = is_string( $download ) ? $download : '';
		}

		/**
		 * Filters the item a message carries, as sent to one viewer who may open it.
		 *
		 * @since 2.8.3
		 *
		 * @param array $data      id, title, type, url, download_url, thumbnail, allow_download, size; `detail` is an optional second line ("PDF, 240 KB").
		 * @param int   $media_id  Media id.
		 * @param int   $viewer_id Viewer the links are for.
		 */
		$data = (array) apply_filters( 'mvs_message_media_share', $data, $media_id, $viewer_id );

		return $data;
	}

	// -------------------------------------------------------------------------
	// GDPR
	// -------------------------------------------------------------------------

	/**
	 * Export user messages for GDPR.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public function export_user_data( int $user_id ): array {
		global $wpdb;

		$msg_table = $wpdb->prefix . 'mvs_messages';
		$data      = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$messages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, conversation_id, content, message_type, metadata, created_at FROM {$msg_table} WHERE sender_id = %d AND is_deleted = 0 ORDER BY created_at ASC",
				$user_id
			)
		);

		foreach ( $messages as $msg ) {
			$earlier = array_column( (array) ( json_decode( (string) $msg->metadata, true )['earlier'] ?? array() ), 'content' );
			$data[]  = array(
				'group_id'    => 'mvs-messages',
				'group_label' => 'WPMediaVerse Messages',
				'item_id'     => 'message-' . $msg->id,
				'data'        => array(
					array(
						'name'  => 'Conversation ID',
						'value' => $msg->conversation_id,
					),
					array(
						'name'  => 'Content',
						'value' => $msg->content,
					),
					array(
						'name'  => 'Earlier wording',
						'value' => implode( "\n", $earlier ),
					),
					array(
						'name'  => 'Type',
						'value' => $msg->message_type,
					),
					array(
						'name'  => 'Date',
						'value' => $msg->created_at,
					),
				),
			);
		}

		return $data;
	}

	/**
	 * Erase user messages for GDPR.
	 *
	 * @param int $user_id User ID.
	 * @return int Number of items erased.
	 */
	public function erase_user_data( int $user_id ): int {
		global $wpdb;

		$msg_table = $wpdb->prefix . 'mvs_messages';

		// Conversations the user has messages in - captured BEFORE the soft-delete
		// so each one's stored preview can be refreshed afterwards.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$conversation_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT conversation_id FROM {$msg_table} WHERE sender_id = %d",
				$user_id
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$count = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$msg_table} SET is_deleted = 1, content = '', metadata = NULL WHERE sender_id = %d",
				$user_id
			)
		);

		// Refresh each affected conversation's stored last-message preview so the
		// sidebar never keeps showing an erased message (same
		// staleness as delete/unsend).
		foreach ( $conversation_ids as $conversation_id ) {
			$this->refresh_conversation_last_message( (int) $conversation_id );
		}

		return (int) $count;
	}
}
