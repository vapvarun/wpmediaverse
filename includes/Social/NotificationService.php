<?php
/**
 * Notification service.
 *
 * Native notification center — works standalone, optionally syncs with BuddyPress.
 *
 * @package    WPMediaVerse
 * @subpackage Social
 * @since      1.1.0
 */

namespace WPMediaVerse\Social;

defined( 'ABSPATH' ) || exit;

/**
 * Handles notification creation, listing, read status, and counts.
 */
class NotificationService {

	/**
	 * Notification types.
	 *
	 * @var string[]
	 */
	const TYPES = array(
		'new_follower',
		'media_reaction',
		'media_comment',
		'comment_reply',
		'media_mention',
		'media_favorite',
		'new_message',
		'report_resolved',
	);

	/**
	 * Register hooks for auto-creating notifications.
	 *
	 * Guarded with a static flag so accidental double-instantiation (via the
	 * service container or a stray `new NotificationService()`) cannot register
	 * the same callbacks twice — which would produce duplicate rows.
	 *
	 * @since 1.1.0
	 */
	public function init(): void {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;

		add_action( 'mvs_user_followed', array( $this, 'on_follow' ), 10, 2 );
		add_action( 'mvs_reaction_added', array( $this, 'on_reaction' ), 10, 3 );
		add_action( 'mvs_comment_created', array( $this, 'on_comment' ), 10, 3 );
		add_action( 'delete_comment', array( $this, 'on_comment_deleted' ), 10, 2 );
		add_action( 'mvs_conversation_read', array( $this, 'on_conversation_read' ), 10, 2 );
		add_action( 'mvs_mentions_created', array( $this, 'on_mentions' ), 10, 4 );
		add_action( 'mvs_favorite_added', array( $this, 'on_favorite' ), 10, 2 );
		add_action( 'mvs_report_resolved', array( $this, 'on_report_resolved' ), 10, 3 );
		// `mvs_message_sent` is handled by Messaging\NotificationListener (mute,
		// coalescing, BuddyNext routing, unread-cache). This service must not
		// ALSO hook it: that would produce a second, un-muted, un-coalesced
		// notification for every DM. The listener owns it.
	}

	/**
	 * Tell the reporter their report was reviewed (mvs_report_resolved).
	 *
	 * Deliberately says nothing about what was decided: the reporter learns
	 * that someone looked, not what happened to another member.
	 *
	 * @since 2.6.0
	 *
	 * @param int    $report_id   Report id.
	 * @param int    $reporter_id Reporter.
	 * @param string $status      resolved | dismissed.
	 */
	public function on_report_resolved( $report_id, $reporter_id, $status ): void {
		unset( $report_id, $status );
		if ( (int) $reporter_id ) {
			$this->create( (int) $reporter_id, 'report_resolved', 0 );
		}
	}

	/**
	 * Create a notification.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $user_id    Recipient user ID.
	 * @param string $type       Notification type.
	 * @param int    $actor_id   User who triggered it.
	 * @param int    $media_id   Related media ID (0 if none).
	 * @param int    $comment_id Related comment ID (0 if none).
	 * @param bool   $allow_self Allow recipient === actor (system events
	 *                            announcing the recipient's own milestone).
	 *                            Default false. Added 1.3.0.
	 * @return int|false Notification ID or false.
	 */
	public function create( int $user_id, string $type, int $actor_id, int $media_id = 0, int $comment_id = 0, bool $allow_self = false ) {
		// Don't notify yourself unless explicitly opted in. Pro challenge /
		// tournament announcements ("you placed 2nd") use $allow_self=true
		// because user_id === actor_id by design — the system IS notifying
		// the user about THEIR own milestone.
		if ( ! $allow_self && $user_id === $actor_id ) {
			return false;
		}

		// A member paused for deletion gets no bell, push or email.
		if ( \WPMediaVerse\Services\AccountDeletionService::is_paused( $user_id ) ) {
			return false;
		}

		/**
		 * Filters the allowed notification type list.
		 *
		 * Pro extensions hook this to register additional notification types
		 * (e.g. challenge_entry_received) without having to fork the service.
		 *
		 * @since 1.1.2
		 *
		 * @param string[] $types Allowed notification type strings.
		 */
		$allowed_types = (array) apply_filters( 'mvs_notification_types', self::TYPES );

		if ( ! in_array( $type, $allowed_types, true ) ) {
			return false;
		}

		/**
		 * Filters whether a notification should be sent.
		 *
		 * Return false to suppress the notification.
		 *
		 * @since 1.0.0
		 *
		 * @param bool   $should_send Whether to send the notification.
		 * @param int    $user_id     Recipient user ID.
		 * @param string $type        Notification type.
		 * @param int    $actor_id    User who triggered it.
		 * @param int    $media_id    Related media ID (0 if none).
		 */
		if ( ! apply_filters( 'mvs_should_send_notification', true, $user_id, $type, $actor_id, $media_id ) ) {
			return false;
		}

		/**
		 * Filters the notification types a host community plugin (BuddyNext) shows in its own bell and email.
		 *
		 * For these MediaVerse stores no row of its own, but it still pushes the event to the member's MediaVerse
		 * app, because the push to a product's own app is that product's (owner decision 8, 2026-12-20). The host
		 * reads `PushService::member_has_app()` and skips its own push when it is true, so nothing arrives twice.
		 * Checked after `mvs_should_send_notification`, so a block or a mute still stops the push.
		 *
		 * @since 2.8.2
		 *
		 * @param string[] $types   Types the host owns. Default none.
		 * @param int      $user_id Recipient.
		 */
		if ( in_array( $type, (array) apply_filters( 'mvs_host_owned_notification_types', array(), $user_id ), true ) ) {
			$rendered = $this->render_for( $user_id, $type, $actor_id, $media_id, $comment_id );
			\WPMediaVerse\Core\Plugin::container()->get( 'push' )->dispatch( 0, $user_id, $type, $actor_id, $media_id, $rendered['message'], $rendered['link'], $comment_id );
			return false;
		}

		/**
		 * Filters the notification data before it is stored.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $data Notification data array.
		 * @param string $type Notification type.
		 */
		$notification_data = apply_filters(
			'mvs_notification_data',
			array(
				'user_id'    => $user_id,
				'type'       => $type,
				'actor_id'   => $actor_id,
				'media_id'   => $media_id,
				'comment_id' => $comment_id,
				'created_at' => current_time( 'mysql', true ),
			),
			$type
		);

		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_notifications',
			$notification_data,
			array( '%d', '%s', '%d', '%d', '%d', '%s' )
		);

		// Read the id now: a listener on mvs_notification_created that inserts a
		// row of its own (Pro queues an Action Scheduler job) overwrites
		// $wpdb->insert_id, and create() returned that id instead (QA, 2.6.0).
		$notification_id = (int) $wpdb->insert_id;

		if ( $notification_id ) {
			wp_cache_delete( 'mvs_notif_count_' . $user_id, 'mvs' );

			$rendered = $this->render_for( $user_id, $type, $actor_id, $media_id, $comment_id );
			/**
			 * Fires after a notification is created.
			 *
			 * @since 1.0.0
			 * @since 1.7.0 Added $message and $link (appended, backward-compatible)
			 *              so consumers such as BuddyNext's central notification
			 *              center can mirror the exact notification 1:1 without
			 *              re-deriving it from IDs (which drifts from our wording).
			 * @since 2.6.0 Added $object_id (appended).
			 *
			 * @param int    $notification_id New notification ID.
			 * @param int    $user_id         Recipient user ID.
			 * @param string $type            Notification type.
			 * @param int    $actor_id        User who triggered it.
			 * @param int    $media_id        Related media ID.
			 * @param string $message         Rendered notification text — identical to
			 *                                the plugin's own notifications menu.
			 * @param string $link            Deep link to the media / conversation /
			 *                                profile the notification points at.
			 * @param int    $object_id       The row's comment_id slot (2.6.0).
			 * @param array  $contract_payload The BuddyNext / community notification
			 *                                contract payload (added 2.6.0, appended so
			 *                                every listener above keeps its declared
			 *                                accepted_args). See
			 *                                CommunityNotificationContract::payload().
			 */
			do_action(
				'mvs_notification_created',
				$notification_id,
				$user_id,
				$type,
				$actor_id,
				$media_id,
				$rendered['message'],
				$rendered['link'],
				$comment_id,
				CommunityNotificationContract::payload( $notification_id, $user_id, $type, $actor_id, $media_id, $rendered['message'], $rendered['link'], $rendered['message_grouped'], (int) $comment_id, $rendered['message_single'] )
			);

			return $notification_id;
		}

		return false;
	}

	/**
	 * Get notifications for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int                 $user_id  User ID.
	 * @param int                 $per_page Results per page.
	 * @param int                 $page     Page number.
	 * @param string              $filter   'all', 'unread', or a specific type.
	 * @param array<string,mixed> $delta    Optional `since` / `after` from \WPMediaVerse\REST\Delta::from_request().
	 * @return array { notifications: array, total: int }
	 */
	public function get_notifications( int $user_id, int $per_page = 20, int $page = 1, string $filter = 'all', array $delta = array() ): array {
		global $wpdb;

		$offset = ( $page - 1 ) * $per_page;
		$where  = 'user_id = %d';
		$params = array( $user_id );

		if ( 'unread' === $filter ) {
			$where .= ' AND read_at IS NULL';
		} elseif ( in_array( $filter, self::TYPES, true ) ) {
			$where   .= ' AND type = %s';
			$params[] = $filter;
		}

		list( $block_sql, $block_params ) = $this->block_clause( $user_id );
		$where                           .= $block_sql;
		$params                           = array_merge( $params, $block_params );

		// `since` / `after` (2.8.2): newer items only, or the page after a cursor row.
		$after                            = (int) ( $delta['after'] ?? 0 );
		$cursor_at                        = $after > 0 ? ( new \WPMediaVerse\Repository\NotificationRepository() )->created_at_of( $after, $user_id ) : '';
		list( $delta_sql, $delta_params ) = \WPMediaVerse\REST\Delta::where( 'created_at', 'id', (string) ( $delta['since'] ?? '' ), $after, $cursor_at );
		foreach ( $delta_sql as $fragment ) {
			$where .= ' AND ' . $fragment;
		}
		$params = array_merge( $params, $delta_params );
		if ( $after > 0 ) {
			$offset = 0;
		}

		$total = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications WHERE {$where}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$params
			)
		);

		$params[] = $per_page;
		$params[] = $offset;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}mvs_notifications WHERE {$where} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				...$params
			)
		);

		// Prime caches in bulk to avoid N+1 queries.
		$actor_ids = array();
		$media_ids = array();
		foreach ( $rows as $row ) {
			$actor_ids[] = (int) $row->actor_id;
			if ( $row->media_id ) {
				$media_ids[] = (int) $row->media_id;
			}
		}
		if ( $actor_ids ) {
			// Pre-load all actor user objects in one query.
			new \WP_User_Query(
				array(
					'include' => array_unique( $actor_ids ),
					'fields'  => 'all',
				)
			);
		}
		if ( $media_ids ) {
			// NOT _prime_post_caches(): mvs_media_index is not CPT-backed (see
			// Module Map), so priming the wp_posts cache primed nothing that
			// format_notification()'s MediaRepository::get()/get_permalink()
			// calls actually read — every notification with a media_id still
			// ran its own query. This is the cache format_notification() reads.
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->prefetch( array_unique( $media_ids ) );
		}

		$notifications = array();
		foreach ( $rows as $row ) {
			$notifications[] = $this->format_notification( $row );
		}

		return array(
			'notifications' => $notifications,
			'total'         => $total,
			// The `after` cursor for the next page: the last row read, in the query's own order. 0 at the end.
			'next'          => $rows && $offset + count( $rows ) < $total ? (int) end( $rows )->id : 0,
		);
	}

	/**
	 * The WHERE fragment that keeps a block out of the bell.
	 *
	 * Across a block, neither the other member's actions nor anything about
	 * their items reaches the bell: those rows' title and link point at an item
	 * that answers 404. Both block columns and the
	 * index's post_author are indexed.
	 *
	 * @param int $user_id Notification recipient.
	 * @return array{0: string, 1: int[]} SQL starting with " AND", and its params.
	 */
	private function block_clause( int $user_id ): array {
		$blocked = \WPMediaVerse\Core\Plugin::container()->get( 'reports' )->get_blocked_either_way_ids( $user_id );
		if ( ! $blocked ) {
			return array( '', array() );
		}

		$in    = implode( ',', array_fill( 0, count( $blocked ), '%d' ) );
		$index = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->index_table();

		return array(
			" AND actor_id NOT IN ({$in}) AND ( media_id = 0 OR media_id IS NULL OR media_id NOT IN ( SELECT media_id FROM {$index} WHERE post_author IN ({$in}) ) )",
			array_merge( $blocked, $blocked ),
		);
	}

	/**
	 * Get unread notification count for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	public function get_unread_count( int $user_id ): int {
		$cached = wp_cache_get( 'mvs_notif_count_' . $user_id, 'mvs' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		global $wpdb;

		// Same block rule as the list, or the badge would count rows the bell hides.
		list( $block_sql, $block_params ) = $this->block_clause( $user_id );

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_notifications WHERE user_id = %d AND read_at IS NULL{$block_sql}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( $user_id ), $block_params )
			)
		);

		wp_cache_set( 'mvs_notif_count_' . $user_id, $count, 'mvs', 300 );

		return $count;
	}

	/**
	 * Mark notifications as read.
	 *
	 * @since 1.1.0
	 *
	 * @param int   $user_id User ID.
	 * @param int[] $ids     Notification IDs to mark read. Empty = mark all.
	 * @return int Number of notifications marked.
	 */
	public function mark_read( int $user_id, array $ids = array() ): int {
		global $wpdb;

		$now = current_time( 'mysql', true );

		if ( empty( $ids ) ) {
			$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}mvs_notifications SET read_at = %s WHERE user_id = %d AND read_at IS NULL",
					$now,
					$user_id
				)
			);
		} else {
			$id_list = implode( ',', array_map( 'absint', $ids ) );
			$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"UPDATE {$wpdb->prefix}mvs_notifications SET read_at = %s WHERE user_id = %d AND id IN ({$id_list})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$now,
					$user_id
				)
			);
		}

		wp_cache_delete( 'mvs_notif_count_' . $user_id, 'mvs' );

		return (int) $updated;
	}

	/**
	 * Handle follow notification.
	 *
	 * @param int $follower_id  Follower.
	 * @param int $following_id Followed user.
	 */
	public function on_follow( int $follower_id, int $following_id ): void {
		// Unfollow and follow again must not notify twice, as with reactions.
		if ( $this->already_notified( $following_id, $follower_id, 'new_follower' ) ) {
			return;
		}
		$this->create( $following_id, 'new_follower', $follower_id );
	}

	/**
	 * Handle reaction notification.
	 *
	 * @param int    $media_id Media ID.
	 * @param int    $user_id  Reactor.
	 * @param string $type     Reaction type.
	 */
	public function on_reaction( int $media_id, int $user_id, string $type ): void {
		unset( $type );
		// One "reacted to" per member per item: removing a reaction and reacting
		// again must not notify the owner twice.
		$this->notify_owner_once( $media_id, $user_id, 'media_reaction' );
	}

	/**
	 * Whether this actor already notified this member of this kind of event
	 * (about this item, when one is given). Toggling an action off and on must
	 * not notify twice.
	 *
	 * @param int    $user_id  Recipient.
	 * @param int    $actor_id Actor.
	 * @param string $type     Notification type.
	 * @param int    $media_id Item, 0 for none.
	 */
	private function already_notified( int $user_id, int $actor_id, string $type, int $media_id = 0 ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return null !== $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$wpdb->prefix}mvs_notifications WHERE media_id = %d AND user_id = %d AND actor_id = %d AND type = %s LIMIT 1",
				$media_id,
				$user_id,
				$actor_id,
				$type
			)
		);
	}

	/**
	 * Handle comment notification.
	 *
	 * @param int $media_id   Media ID.
	 * @param int $user_id    Commenter.
	 * @param int $comment_id Comment ID.
	 */
	public function on_comment( int $media_id, int $user_id, int $comment_id ): void {
		$owner = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'post_author' );
		$this->create( $owner, 'media_comment', $user_id, $media_id, $comment_id );

		// A reply also tells the member who wrote the comment it answers. Replies hang off the top comment of
		// their thread, so that is who hears. The owner is skipped: media_comment above already told them.
		$comment = get_comment( $comment_id );
		$parent  = $comment && $comment->comment_parent ? get_comment( (int) $comment->comment_parent ) : null;
		$author  = $parent ? (int) $parent->user_id : 0;
		if ( $author > 0 && $author !== $owner ) {
			$this->create( $author, 'comment_reply', $user_id, $media_id, $comment_id );
		}
	}

	/**
	 * A deleted media comment takes its notifications with it (reply cascade included).
	 *
	 * @param int|string $comment_id Comment being deleted.
	 * @param mixed      $comment    The comment.
	 */
	public function on_comment_deleted( $comment_id, $comment = null ): void {
		if ( ! $comment instanceof \WP_Comment || \WPMediaVerse\Social\CommentService::COMMENT_TYPE !== $comment->comment_type ) {
			return;
		}
		$media_id = \WPMediaVerse\Social\CommentService::comment_media_id( (int) $comment_id );
		if ( $media_id ) {
			\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->delete_comment_notifications( $media_id, (int) $comment_id );
		}
	}

	/**
	 * Reading a conversation clears its "sent you a message" notifications.
	 *
	 * @param int $conversation_id Conversation read.
	 * @param int $user_id         Reader.
	 */
	public function on_conversation_read( int $conversation_id, int $user_id ): void {
		$senders = array();
		foreach ( (array) \WPMediaVerse\Core\Plugin::container()->get( 'messaging' )->get_participants( $conversation_id ) as $p ) {
			if ( (int) ( $p['id'] ?? 0 ) !== $user_id ) {
				$senders[] = (int) $p['id'];
			}
		}
		if ( \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->mark_notifications_read_from( $user_id, 'new_message', $senders ) ) {
			wp_cache_delete( 'mvs_notif_count_' . $user_id, 'mvs' );
		}
	}

	/**
	 * Handle mention notifications.
	 *
	 * @param int    $media_id      Media ID.
	 * @param int[]  $mentioned_ids Mentioned user IDs.
	 * @param string $context      Context.
	 * @param int    $comment_id    Comment ID.
	 */
	public function on_mentions( int $media_id, array $mentioned_ids, string $context, int $comment_id ): void {
		$actor = get_current_user_id();

		// For comment mentions, the media owner already receives a
		// media_comment row from on_comment() for the SAME comment — sending
		// a media_mention too means two notifications for one action. Same one-owner-per-path rule as the
		// DM fix above: on_comment() owns the media owner; on_mentions()
		// owns everyone else.
		$owner = 0;
		if ( 'comment' === $context ) {
			$owner = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'post_author' );
		}

		$privacy = \WPMediaVerse\Core\Plugin::container()->get( 'privacy' );
		foreach ( $mentioned_ids as $uid ) {
			if ( $owner && (int) $uid === $owner ) {
				continue;
			}
			// A mention in a private item must not tell someone who cannot
			// open it that it exists, or what it is called.
			if ( ! $privacy->can_view( $media_id, (int) $uid ) ) {
				continue;
			}
			$this->create( (int) $uid, 'media_mention', $actor, $media_id, $comment_id );
		}
	}

	/**
	 * Handle favorite notification.
	 *
	 * @param int $media_id Media ID.
	 * @param int $user_id  User who favorited.
	 */
	public function on_favorite( int $media_id, int $user_id ): void {
		$this->notify_owner_once( $media_id, $user_id, 'media_favorite' );
	}

	/**
	 * Notify a media item's owner, once per actor and type.
	 *
	 * @param int    $media_id Media ID.
	 * @param int    $actor_id Member who acted.
	 * @param string $type     Notification type.
	 */
	private function notify_owner_once( int $media_id, int $actor_id, string $type ): void {
		$owner = (int) \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'post_author' );
		if ( $this->already_notified( $owner, $actor_id, $type, $media_id ) ) {
			return;
		}
		$this->create( $owner, $type, $actor_id, $media_id );
	}

	/**
	 * Format a notification row for REST output.
	 *
	 * @param object $row Database row.
	 * @return array
	 */
	private function format_notification( object $row ): array {
		$actor      = get_userdata( (int) $row->actor_id );
		$actor_name = $actor ? $actor->display_name : __( 'Someone', 'wpmediaverse' );

		// Message + deep link come from the single shared builder so REST
		// output and the mvs_notification_created hook never drift apart.
		$rendered = $this->build_message_and_link( (string) $row->type, (int) $row->actor_id, (int) $row->media_id, (int) $row->comment_id, (int) $row->user_id );

		return array(
			'id'         => (int) $row->id,
			'type'       => $row->type,
			'message'    => $rendered['message'],
			'url'        => $rendered['link'],
			'actor'      => array(
				'id'          => (int) $row->actor_id,
				'name'        => $actor_name,
				'avatar'      => get_avatar_url( (int) $row->actor_id, array( 'size' => 48 ) ),
				'profile_url' => \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' )->get_user_profile_url( (int) $row->actor_id ),
			),
			'media_id'   => (int) $row->media_id,
			'comment_id' => (int) $row->comment_id,
			'is_read'    => ! empty( $row->read_at ),
			'created_at' => $row->created_at,
			// created_at is UTC; the label is relative, so no timezone guess in the browser.
			'date_human' => sprintf( /* translators: %s: human-readable time difference, e.g. "2 days" */ __( '%s ago', 'wpmediaverse' ), human_time_diff( (int) strtotime( $row->created_at . ' UTC' ), time() ) ),
		);
	}

	/**
	 * Render a notification the way its recipient reads it: in their language, with the
	 * title kept out of an item they can no longer see.
	 *
	 * Every outbound copy (push, the mvs_notification_created mirror, email) goes
	 * through this, so the text never arrives in the language of whoever acted.
	 *
	 * @since 2.8.2
	 *
	 * @param int    $user_id   Recipient.
	 * @param string $type      Notification type.
	 * @param int    $actor_id  User who triggered it.
	 * @param int    $media_id  Related media ID (0 if none).
	 * @param int    $object_id The row's comment_id slot.
	 * @return array{message:string,link:string,message_grouped:string,message_single:string}
	 */
	public function render_for( int $user_id, string $type, int $actor_id, int $media_id, int $object_id = 0 ): array {
		$switched = $user_id > 0 && switch_to_user_locale( $user_id );
		try {
			return $this->build_message_and_link( $type, $actor_id, $media_id, $object_id, $user_id );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Build the rendered message + deep link for a notification.
	 *
	 * Single source of truth shared by format_notification() (REST output)
	 * and the mvs_notification_created hook, so the plugin's own notifications
	 * menu and any external consumer (e.g. BuddyNext's central notification
	 * center) always show identical wording + destination.
	 *
	 * @since 1.7.0
	 * @since 2.4.2 Public, so the BuddyPress mirror renders the same words and link.
	 * @since 2.6.0 $object_id, the mvs_notification_link filter, and message_grouped.
	 *
	 * @param string $type      Notification type.
	 * @param int    $actor_id  User who triggered it.
	 * @param int    $media_id  Related media ID (0 if none).
	 * @param int    $object_id The row's comment_id slot: a comment id, or the
	 *                          id of whatever a custom type is about.
	 * @param int    $recipient Member reading it (0 = not known). When set, an
	 *                          item they may no longer see keeps its title out.
	 * @return array{message:string,link:string,message_grouped:string,message_single:string}
	 */
	public function build_message_and_link( string $type, int $actor_id, int $media_id, int $object_id = 0, int $recipient = 0 ): array {
		$actor       = get_userdata( $actor_id );
		$actor_name  = $actor ? $actor->display_name : __( 'Someone', 'wpmediaverse' );
		$media_title = '';
		// Read at render time, so the title (and the slug-based link, which spells
		// it) stays out once the item turned private for this reader.
		$can_see = $media_id && ( $recipient <= 0 || \WPMediaVerse\Core\Plugin::container()->get( 'privacy' )->can_view( $media_id, $recipient ) );
		if ( $can_see ) {
			$media_title = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get( $media_id, 'title' ) ?: '';
		}

		$message = $this->build_notification_message( $type, $actor_name, $media_title );

		$link = '';
		if ( $media_id ) {
			$link = $can_see ? \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->get_permalink( $media_id ) : '';
		} elseif ( 'new_follower' === $type ) {
			// Route to the canonical author-profile URL — BP profile when BP
			// is active, plugin's /media/@user/ otherwise. NEVER hard-code
			// `/media/@` here: when the notification text is rendered into a
			// BP content path, `bp_activity_at_name_filter` rewrites the
			// `@user` substring into mention HTML and corrupts the URL.
			$tpl  = \WPMediaVerse\Core\Plugin::container()->get( 'template_helpers' );
			$link = ( $actor_id > 0 ) ? $tpl->get_user_profile_url( $actor_id ) : '';
		} elseif ( 'new_message' === $type ) {
			$link = \WPMediaVerse\Core\Plugin::messages_url();
		}

		/**
		 * Filters where a notification points. Custom types (Pro competitions)
		 * have no media or profile to link to and supply their own page here.
		 *
		 * @since 2.6.0
		 *
		 * @param string $link      Deep link, '' when none was built.
		 * @param string $type      Notification type.
		 * @param int    $actor_id  User who triggered it.
		 * @param int    $media_id  Related media ID (0 if none).
		 * @param int    $object_id The row's comment_id slot.
		 */
		$link = (string) apply_filters( 'mvs_notification_link', $link, $type, $actor_id, $media_id, $object_id );

		return array(
			'message'         => $message,
			'link'            => $link,
			// The same words with the actor as a group, for a host bell that
			// merges repeats: "{actor} and {others} reacted to Sunset".
			'message_grouped' => $media_id ? $this->build_notification_message(
				$type,
				/* translators: {actor} and {others} are placeholders the community bell fills in. Keep them as-is. */
				__( '{actor} and {others}', 'wpmediaverse' ),
				$media_title
			) : '',
			// And with one person, for a merged row that is left with only one of them.
			'message_single'  => $media_id ? $this->build_notification_message( $type, '{actor}', $media_title ) : '',
		);
	}

	/**
	 * Build a human-readable notification message.
	 *
	 * @param string $type       Notification type.
	 * @param string $actor_name Actor display name.
	 * @param string $media_title Media title (if applicable).
	 * @return string
	 */
	private function build_notification_message( string $type, string $actor_name, string $media_title ): string {
		/**
		 * Allows Pro / extensions to supply a label for custom notification types
		 * without having to extend the switch below. Return a non-empty string to
		 * override the default label; return null to fall through.
		 *
		 * @since 1.1.2
		 *
		 * @param string|null $label       Custom label or null to use the default switch.
		 * @param string      $type        Notification type.
		 * @param string      $actor_name  Actor display name.
		 * @param string      $media_title Media title (if any).
		 */
		$custom_label = apply_filters( 'mvs_notification_message', null, $type, $actor_name, $media_title );
		if ( is_string( $custom_label ) && '' !== $custom_label ) {
			return $custom_label;
		}

		switch ( $type ) {
			case 'new_follower':
				/* translators: %s: user name */
				return sprintf( __( '%s started following you', 'wpmediaverse' ), $actor_name );

			case 'media_reaction':
				if ( $media_title ) {
					/* translators: 1: user name, 2: media title */
					return sprintf( __( '%1$s reacted to %2$s', 'wpmediaverse' ), $actor_name, $media_title );
				}
				/* translators: %s: user name */
				return sprintf( __( '%s reacted to your media', 'wpmediaverse' ), $actor_name );

			case 'media_comment':
				if ( $media_title ) {
					/* translators: 1: the member who commented, 2: the media item. */
					return sprintf( __( '%1$s commented on %2$s', 'wpmediaverse' ), $actor_name, $media_title );
				}
				/* translators: %s: user name */
				return sprintf( __( '%s commented on your media', 'wpmediaverse' ), $actor_name );

			case 'comment_reply':
				if ( $media_title ) {
					/* translators: 1: the member who replied, 2: the media item. */
					return sprintf( __( '%1$s replied to your comment on %2$s', 'wpmediaverse' ), $actor_name, $media_title );
				}
				/* translators: %s: user name */
				return sprintf( __( '%s replied to your comment', 'wpmediaverse' ), $actor_name );

			case 'media_mention':
				/* translators: %s: user name */
				return sprintf( __( '%s mentioned you', 'wpmediaverse' ), $actor_name );

			case 'media_favorite':
				if ( $media_title ) {
					/* translators: 1: user name, 2: media title */
					return sprintf( __( '%1$s saved %2$s', 'wpmediaverse' ), $actor_name, $media_title );
				}
				/* translators: %s: user name */
				return sprintf( __( '%s saved your media', 'wpmediaverse' ), $actor_name );

			case 'new_message':
				/* translators: %s: user name */
				return sprintf( __( '%s sent you a message', 'wpmediaverse' ), $actor_name );

			case 'report_resolved':
				return __( 'A moderator reviewed your report. Thank you for helping keep the community safe.', 'wpmediaverse' );

			default:
				/* translators: %s: user name */
				return sprintf( __( '%s interacted with your content', 'wpmediaverse' ), $actor_name );
		}
	}
}
