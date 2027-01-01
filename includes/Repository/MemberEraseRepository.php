<?php
/**
 * Reads and writes of a member's account deletion (AccountDeletionService, MemberPurger).
 *
 * Every query is bounded (`LIMIT`) or keyed on an indexed column, so one page of the delete job is small however
 * much the member posted. Erasure reads tables directly on purpose: it must reach every row, whatever a query
 * filter or a visibility plugin would hide.
 *
 * @package WPMediaVerse
 * @since   2.8.3
 */

namespace WPMediaVerse\Repository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from $wpdb.

/**
 * Account deletion queries.
 */
class MemberEraseRepository {

	/**
	 * Users holding a per-site user option (the deletion pause), read through the indexed meta_key.
	 *
	 * @param string $meta_key Full meta key (blog prefix included).
	 * @return int[]
	 */
	public function users_with_meta( string $meta_key ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", $meta_key ) ) );
	}

	/**
	 * A page of the member's albums and collections.
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Page size.
	 * @param int $after   Only ids above this one (keyset paging).
	 * @return int[]
	 */
	public function album_ids( int $user_id, int $limit, int $after = 0 ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'mvs_album', 'mvs_collection' ) AND post_author = %d AND ID > %d ORDER BY ID ASC LIMIT %d", $user_id, $after, $limit ) ) );
	}

	/**
	 * Make posts private at once; one in the trash stays there.
	 *
	 * @since 2.8.3
	 *
	 * @param int[] $ids Post ids.
	 */
	public function make_private( array $ids ): void {
		global $wpdb;
		$list = implode( ',', array_map( 'intval', $ids ) );
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_status = 'private' WHERE post_status <> 'trash' AND ID IN ( {$list} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: a list of ints.
		array_map( 'clean_post_cache', $ids );
	}

	/**
	 * Delete a page of the member's views and recount the items they were on.
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Rows per page.
	 * @return int View rows deleted.
	 */
	public function delete_views( int $user_id, int $limit ): int {
		global $wpdb;
		$views = $wpdb->prefix . 'mvs_media_views';
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, media_id FROM {$views} WHERE user_id = %d LIMIT %d", $user_id, $limit ) );
		if ( ! $rows ) {
			return 0;
		}
		$ids     = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		$media   = implode( ',', array_unique( array_map( 'intval', wp_list_pluck( $rows, 'media_id' ) ) ) );
		$deleted = (int) $wpdb->query( "DELETE FROM {$views} WHERE id IN ( {$ids} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: lists of ints.
		$wpdb->query( "UPDATE {$wpdb->prefix}mvs_media_stats s SET views = ( SELECT COUNT(*) FROM {$views} v WHERE v.media_id = s.media_id ) WHERE s.media_id IN ( {$media} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: lists of ints.
		return $deleted;
	}

	/**
	 * Delete a page of the member's reactions and recount the items they were on: a like count never counts someone
	 * who is gone. The recount reads the (media_id, user_id) key.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Rows per page.
	 * @return int Reaction rows deleted.
	 */
	public function delete_reactions( int $user_id, int $limit ): int {
		global $wpdb;
		$reactions = $wpdb->prefix . 'mvs_reactions';
		$rows      = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, media_id FROM {$reactions} WHERE user_id = %d LIMIT %d", $user_id, $limit ) );
		if ( ! $rows ) {
			return 0;
		}
		$ids     = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		$media   = implode( ',', array_unique( array_map( 'intval', wp_list_pluck( $rows, 'media_id' ) ) ) );
		$deleted = (int) $wpdb->query( "DELETE FROM {$reactions} WHERE id IN ( {$ids} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: lists of ints.
		$wpdb->query( "UPDATE {$wpdb->prefix}mvs_media_stats s SET reactions = ( SELECT COUNT(*) FROM {$reactions} r WHERE r.media_id = s.media_id ) WHERE s.media_id IN ( {$media} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: lists of ints.
		\WPMediaVerse\Core\Plugin::container()->get( 'media_repository' )->recount_reactions( array_map( 'intval', wp_list_pluck( $rows, 'media_id' ) ) );
		return $deleted;
	}

	/**
	 * Delete a page of the messages the member sent (an erase that does not keep them) and set each thread's last
	 * line again, so the inbox never previews a message that is gone.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Rows per page.
	 * @return int Message rows deleted.
	 */
	public function delete_messages( int $user_id, int $limit ): int {
		global $wpdb;
		$messages = $wpdb->prefix . 'mvs_messages';
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, conversation_id FROM {$messages} WHERE sender_id = %d LIMIT %d", $user_id, $limit ) );
		if ( ! $rows ) {
			return 0;
		}
		$ids     = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		$deleted = (int) $wpdb->query( "DELETE FROM {$messages} WHERE id IN ( {$ids} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: list of ints.
		$service = \WPMediaVerse\Core\Plugin::messaging_service();
		foreach ( array_unique( array_map( 'intval', wp_list_pluck( $rows, 'conversation_id' ) ) ) as $conversation_id ) {
			$service->refresh_conversation_last_message( $conversation_id );
		}
		return $deleted;
	}

	/**
	 * The member leaves a page of their conversations; each thread that leaves empty goes, with its messages. Only
	 * the threads of this page are checked (both reads use indexed columns).
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Page size.
	 * @return int Participant rows deleted.
	 */
	public function leave_conversations( int $user_id, int $limit ): int {
		global $wpdb;
		$participants = $wpdb->prefix . 'mvs_conversation_participants';
		$ids          = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT conversation_id FROM {$participants} WHERE user_id = %d ORDER BY conversation_id LIMIT %d", $user_id, $limit ) ) );
		if ( ! $ids ) {
			return 0;
		}
		$in   = implode( ',', $ids );
		$left = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$participants} WHERE user_id = %d AND conversation_id IN ( {$in} )", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- list of ints.
		$kept = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT conversation_id FROM {$participants} WHERE conversation_id IN ( {$in} )" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: list of ints.
		$gone = implode( ',', array_diff( $ids, $kept ) );
		if ( '' !== $gone ) {
			$wpdb->query( "DELETE FROM {$wpdb->prefix}mvs_messages WHERE conversation_id IN ( {$gone} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: list of ints.
			$wpdb->query( "DELETE FROM {$wpdb->prefix}mvs_conversations WHERE id IN ( {$gone} )" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: list of ints.
		}
		return $left;
	}

	/**
	 * Remove every push device of a departing user at once: no push may reach a phone of an account that is gone.
	 * A member has a handful of devices, on an indexed column.
	 *
	 * @param int $user_id User.
	 * @return int Rows deleted.
	 */
	public function delete_devices( int $user_id ): int {
		global $wpdb;
		return (int) $wpdb->delete( $wpdb->prefix . 'mvs_device_tokens', array( 'user_id' => $user_id ), array( '%d' ) );
	}

	/**
	 * Whether a table holds a row matching a prepared member condition.
	 *
	 * @param string $table     Prefixed table name.
	 * @param string $condition SQL condition, prepared by MemberDataMap::member_condition().
	 * @return bool
	 */
	public function any_row( string $table, string $condition ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( "SELECT 1 FROM `{$table}` WHERE {$condition} LIMIT 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- gate-ok: prepared by MemberDataMap::member_condition().
	}
}
