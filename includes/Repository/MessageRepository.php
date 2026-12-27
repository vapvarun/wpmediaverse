<?php
/**
 * Data access for direct messages and conversation membership.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Named queries over mvs_messages and mvs_conversation_participants.
 *
 * MessagingService owns the rules; this class owns the SQL it needs, so other
 * plugins read messages through MessagingService rather than querying tables.
 *
 * @since 2.6.2
 */
class MessageRepository {

	/**
	 * Conversation a message belongs to.
	 *
	 * @param int $message_id Message id.
	 * @return int Conversation id, 0 when the message is gone.
	 */
	public function conversation_of( int $message_id ): int {
		global $wpdb;
		if ( $message_id <= 0 ) {
			return 0;
		}
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT conversation_id FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $message_id )
		);
	}

	/**
	 * Sender of each message, in one query.
	 *
	 * @param int[] $message_ids Message ids.
	 * @return array<int,int> message id => sender id (missing messages are left out).
	 */
	public function senders_of( array $message_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $message_ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id, sender_id FROM {$wpdb->prefix}mvs_messages WHERE id IN ({$in})", ...$ids ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->id ] = (int) $row->sender_id;
		}
		return $out;
	}

	/**
	 * Whether one of these messages carries a media item. Read by message id, so it stays fast on a large table.
	 *
	 * @since 2.8.3
	 *
	 * @param int[] $message_ids Message ids.
	 * @param int   $media_id    Media id.
	 * @return bool
	 */
	public function any_carries_media( array $message_ids, int $media_id ): bool {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $message_ids ) ) ) );
		if ( ! $ids || $media_id <= 0 ) {
			return false;
		}
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}mvs_messages WHERE id IN ({$in}) AND ( media_id = %d OR attachment_id = %d ) LIMIT 1", ...array_merge( $ids, array( $media_id, $media_id ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * How many members are active in a conversation.
	 *
	 * @param int $conversation_id Conversation id.
	 * @return int
	 */
	public function active_participant_count( int $conversation_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}mvs_conversation_participants WHERE conversation_id = %d AND status = 'active'", $conversation_id )
		);
	}

	/**
	 * User ids of a conversation's active admins.
	 *
	 * @since 2.8.2
	 *
	 * @param int $conversation_id Conversation id.
	 * @return string[] User ids as the database returns them.
	 */
	public function active_admin_ids( int $conversation_id ): array {
		global $wpdb;
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$part_table} WHERE conversation_id = %d AND status = 'active' AND role = 'admin'", $conversation_id ) );
	}

	/**
	 * Groups in which this member is an active admin.
	 *
	 * @since 2.8.2
	 *
	 * @param int $user_id Member.
	 * @return int[]
	 */
	public function admin_group_ids( int $user_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.conversation_id FROM {$wpdb->prefix}mvs_conversation_participants p
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id AND c.type = 'group'
				WHERE p.user_id = %d AND p.status = 'active' AND p.role = 'admin'",
				$user_id
			)
		);
		return array_map( 'intval', $ids );
	}

	/**
	 * Whether a conversation is between two people, not a group.
	 *
	 * @since 2.8.3
	 *
	 * @param int $conversation_id Conversation id.
	 * @return bool
	 */
	public function is_direct( int $conversation_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return 'direct' === $wpdb->get_var( $wpdb->prepare( "SELECT type FROM {$wpdb->prefix}mvs_conversations WHERE id = %d", $conversation_id ) );
	}

	/**
	 * Whether this is a group with active members and no active admin.
	 *
	 * @since 2.8.2
	 *
	 * @param int $conversation_id Conversation id.
	 * @return bool
	 */
	public function is_headless_group( int $conversation_id ): bool {
		global $wpdb;
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		$conv_table = $wpdb->prefix . 'mvs_conversations';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$headless = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$conv_table} c
				WHERE c.id = %d AND c.type = 'group'
				AND EXISTS ( SELECT 1 FROM {$part_table} WHERE conversation_id = c.id AND status = 'active' )
				AND NOT EXISTS ( SELECT 1 FROM {$part_table} WHERE conversation_id = c.id AND status = 'active' AND role = 'admin' )",
				$conversation_id
			)
		);
		// phpcs:enable
		return 1 === $headless;
	}

	/**
	 * Participant row of the member who joined a conversation first (row id breaks a tie), among active members.
	 *
	 * @since 2.8.2
	 *
	 * @param int $conversation_id Conversation id.
	 * @return int Participant row id, 0 when there is none.
	 */
	public function first_active_participant_row( int $conversation_id ): int {
		global $wpdb;
		$part_table = $wpdb->prefix . 'mvs_conversation_participants';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pick = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$part_table} WHERE conversation_id = %d AND status = 'active' ORDER BY joined_at ASC, id ASC LIMIT 1",
				$conversation_id
			)
		);
		// phpcs:enable
		return $pick;
	}

	/**
	 * Make one participant row an admin.
	 *
	 * @since 2.8.2
	 *
	 * @param int $row_id Participant row id.
	 */
	public function make_admin( int $row_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'role' => 'admin' ), array( 'id' => $row_id ), array( '%s' ), array( '%d' ) );
	}

	/**
	 * A message's stored sender, words and delete flags, whatever its state (moderation reads deleted ones too).
	 *
	 * @since 2.8.2
	 *
	 * @param int $message_id Message id.
	 * @return object|null Row with sender_id, content, is_deleted and deleted_for_all; null when it is gone.
	 */
	public function moderation_row( int $message_id ): ?object {
		global $wpdb;
		$msg_table = $wpdb->prefix . 'mvs_messages';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$msg = $wpdb->get_row(
			$wpdb->prepare( "SELECT sender_id, content, is_deleted, deleted_for_all FROM {$msg_table} WHERE id = %d", $message_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return $msg ? $msg : null;
	}
}
