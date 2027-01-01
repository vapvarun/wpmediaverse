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
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->id ] = (int) $row->sender_id;
		}
		return $out;
	}

	/**
	 * Whether one of these messages carries a media item. Read by message id, so it stays fast on a large table.
	 *
	 * Only `media_id` is compared: `attachment_id` holds a WordPress attachment (a legacy chat file), a different
	 * number space, and no media item maps to an attachment, so attachment N must never open media item N.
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
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->prefix}mvs_messages WHERE id IN ({$in}) AND media_id = %d LIMIT 1", ...array_merge( $ids, array( $media_id ) ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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
		return 'direct' === $this->conversation_type( $conversation_id );
	}

	/**
	 * A conversation's type: direct, group or channel; '' when it is gone.
	 *
	 * @since 2.8.3
	 *
	 * @param int $conversation_id Conversation id.
	 * @return string
	 */
	public function conversation_type( int $conversation_id ): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT type FROM {$wpdb->prefix}mvs_conversations WHERE id = %d", $conversation_id ) );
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
			$wpdb->prepare( "SELECT sender_id, content, metadata, is_deleted, deleted_for_all FROM {$msg_table} WHERE id = %d", $message_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return $msg ? $msg : null;
	}

	/**
	 * A whole message row, whatever its state.
	 *
	 * @since 2.8.3
	 *
	 * @param int $message_id Message id.
	 * @return object|null Null when it is gone.
	 */
	public function find( int $message_id ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$msg = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}mvs_messages WHERE id = %d", $message_id ) );
		return $msg ? $msg : null;
	}

	/**
	 * Save an edited message's words and its metadata (edit time, earlier wordings).
	 *
	 * @since 2.8.3
	 *
	 * @param int    $message_id Message id.
	 * @param string $content    The new words.
	 * @param string $metadata   Metadata JSON.
	 * @param string $now        UTC time of the edit; also the row's updated_at, which open threads poll.
	 * @return bool Whether the row changed.
	 */
	public function save_edit( int $message_id, string $content, string $metadata, string $now ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (bool) $wpdb->update(
			$wpdb->prefix . 'mvs_messages',
			array(
				'content'    => $content,
				'metadata'   => $metadata,
				'updated_at' => $now,
			),
			array( 'id' => $message_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * The newest message of a conversation a reader still sees, or null.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $conversation_id Conversation id.
	 * @param int    $after           Only messages after this id (the reader's cleared history).
	 * @param string $and             More conditions on `m`, already safe SQL.
	 * @return object|null
	 */
	public function newest_visible( int $conversation_id, int $after, string $and ): ?object {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->prepare( "SELECT m.id, m.content, m.message_type, m.attachment_id, m.media_id FROM {$wpdb->prefix}mvs_messages m WHERE m.conversation_id = %d AND m.id > %d AND m.is_deleted = 0 AND m.deleted_for_all = 0{$and} ORDER BY m.id DESC LIMIT 1", $conversation_id, $after )
		);
	}

	/**
	 * The place a channel belongs to, or null when the conversation is not a channel.
	 *
	 * @since 2.8.3
	 *
	 * @param int $conversation_id Conversation id.
	 * @return array{type:string,id:int}|null
	 */
	public function channel_place( int $conversation_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT container_type, container_id FROM {$wpdb->prefix}mvs_conversations WHERE id = %d AND type = 'channel'", $conversation_id )
		);
		return $row ? array(
			'type' => (string) $row->container_type,
			'id'   => (int) $row->container_id,
		) : null;
	}

	/**
	 * The channel of a place.
	 *
	 * @since 2.8.3
	 *
	 * @param string $container_type Place namespace.
	 * @param int    $container_id   Place id.
	 * @return int Conversation id, 0 when there is none.
	 */
	public function channel_id( string $container_type, int $container_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mvs_conversations WHERE container_type = %s AND container_id = %d AND type = 'channel' ORDER BY id LIMIT 1", $container_type, $container_id )
		);
	}

	/**
	 * Channels a member has opened, with the place each belongs to.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id Member.
	 * @return object[] Rows with id, container_type and container_id.
	 */
	public function channels_of_member( int $user_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT c.id, c.container_type, c.container_id FROM {$wpdb->prefix}mvs_conversation_participants p
				INNER JOIN {$wpdb->prefix}mvs_conversations c ON c.id = p.conversation_id AND c.type = 'channel'
				WHERE p.user_id = %d AND p.status = 'active'",
				$user_id
			)
		);
	}

	/**
	 * Store a new channel.
	 *
	 * @since 2.8.3
	 *
	 * @param string $container_type Place namespace.
	 * @param int    $container_id   Place id.
	 * @param int    $user_id        Member who opened it first.
	 * @param string $title          Name.
	 * @return int Conversation id, 0 on failure.
	 */
	public function create_channel( string $container_type, int $container_id, int $user_id, string $title ): int {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_conversations',
			array(
				'type'             => 'channel',
				'container_type'   => $container_type,
				'container_id'     => $container_id,
				'title'            => $title,
				'created_by'       => $user_id,
				'last_activity_at' => $now,
				'created_at'       => $now,
			),
			array( '%s', '%s', '%d', '%s', '%d', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Give a member their own row in a channel, and keep the channel's name current.
	 *
	 * What was said before they came is history, not unread.
	 *
	 * @since 2.8.3
	 *
	 * @param int    $conversation_id Channel.
	 * @param int    $user_id         Member.
	 * @param string $title           Name.
	 */
	public function join_channel( int $conversation_id, int $user_id, string $title ): void {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}mvs_conversation_participants (conversation_id, user_id, role, status, last_read_at, joined_at)
				VALUES (%d, %d, 'member', 'active', %s, %s) ON DUPLICATE KEY UPDATE status = 'active'",
				$conversation_id,
				$user_id,
				$now,
				$now
			)
		);
		if ( '' !== $title ) {
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "UPDATE {$wpdb->prefix}mvs_conversations SET title = %s WHERE id = %d AND title <> %s", $title, $conversation_id, $title )
			);
		}
	}

	/**
	 * Delete a conversation with its messages, reactions and participants.
	 *
	 * @since 2.8.3
	 *
	 * @param int $conversation_id Conversation id.
	 */
	public function delete_conversation( int $conversation_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// The conversation goes last: while its row is there, a delete that was cut short can be found and run again.
		$wpdb->delete( $wpdb->prefix . 'mvs_conversation_participants', array( 'conversation_id' => $conversation_id ), array( '%d' ) );
		$this->delete_messages( $conversation_id );
		$wpdb->delete( $wpdb->prefix . 'mvs_conversations', array( 'id' => $conversation_id ), array( '%d' ) );
		// A message sent, or a member who opened the chat, while the rest was being removed.
		$this->delete_messages( $conversation_id );
		$wpdb->delete( $wpdb->prefix . 'mvs_conversation_participants', array( 'conversation_id' => $conversation_id ), array( '%d' ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Delete a conversation's messages and their reactions, 1000 at a time so a long one does not lock the table.
	 *
	 * @param int $conversation_id Conversation id.
	 */
	private function delete_messages( int $conversation_id ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		do {
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mvs_messages WHERE conversation_id = %d LIMIT 1000", $conversation_id ) ) );
			if ( ! $ids ) {
				return;
			}
			$in = implode( ',', $ids );
			$wpdb->query( "DELETE FROM {$wpdb->prefix}mvs_message_reactions WHERE message_id IN ({$in})" ); // gate-ok: $in is a list of ints.
		} while ( $wpdb->query( "DELETE FROM {$wpdb->prefix}mvs_messages WHERE id IN ({$in})" ) ); // gate-ok: $in is a list of ints.
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
