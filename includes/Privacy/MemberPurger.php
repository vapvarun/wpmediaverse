<?php
/**
 * Erases a member from every table that holds them, and proves it.
 *
 * @package WPMediaVerse
 * @since   2.1.0
 */

namespace WPMediaVerse\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * The one purge, generated from the one map.
 *
 * Data Lifecycle Standard §9a: **the delete list and the verify list are the
 * same list.** The sweep below is generated from `MemberDataMap::erase_map()`,
 * and `residue()` COUNTs from that same map — so the purge cannot report
 * finished while a registered table still holds the member. Two hand-maintained
 * lists drift; one cannot.
 *
 * And **`done` must be earned.** A destructive compliance process reports
 * finished only after counting what is left and finding zero. Asserting
 * completion is the one lie a compliance path cannot tell, because WordPress
 * core takes `done` at its word and emails the member to say their data is gone.
 */
class MemberPurger {

	/**
	 * Rows deleted per table per pass. Keeps an oversized member from
	 * half-erasing on a timeout: the eraser is resumable, so core calls it again
	 * until residue() is zero.
	 */
	private const BATCH = 500;

	/**
	 * Media items deleted per pass. Each one removes files from storage, so the
	 * pass is smaller than a plain row delete.
	 */
	private const MEDIA_BATCH = 50;

	/**
	 * Delete the member from every ERASE table, and anonymise them in every
	 * RETAIN table.
	 *
	 * @param int      $user_id       Member being erased.
	 * @param bool     $keep_messages The member's own account deletion: the messages they sent stay in the other
	 *                                person's conversation, from a deleted account (sender cleared), instead of going.
	 * @param int      $batch         Rows per table and column; 0 for the eraser's own page size.
	 * @param string[] $skip          Mapped tables the caller clears itself (the delete job's media, views, threads).
	 * @return array{removed:int, retained:int} Counts.
	 */
	public function purge( int $user_id, bool $keep_messages = false, int $batch = 0, array $skip = array() ): array {
		global $wpdb;

		$removed  = 0;
		$retained = 0;

		if ( $user_id <= 0 ) {
			return array(
				'removed'  => 0,
				'retained' => 0,
			);
		}

		list( $erase_map, $retain_map ) = self::maps( $keep_messages );
		$erase_map                      = array_diff_key( $erase_map, array_flip( $skip ) );
		$limit                          = $batch > 0 ? $batch : self::BATCH;

		// Media comments are WordPress comments, not a mapped table: a page of them, each with its replies.
		$removed += $this->purge_comments( $user_id, $batch > 0 ? $batch : self::MEDIA_BATCH );

		foreach ( $erase_map as $table => $spec ) {
			$full = $wpdb->prefix . $table;

			if ( ! $this->table_exists( $full ) ) {
				continue;
			}

			// A media row owns files, meta and stats that a row delete would
			// leave behind, publicly reachable. Only delete_cascade() removes them.
			if ( 'mvs_media_index' === $table ) {
				$removed += $this->purge_media( $user_id );
				continue;
			}

			// Rows that a count or a preview stands on: the like counts and each thread's last line are set again.
			if ( 'mvs_reactions' === $table ) {
				$removed += ( new \WPMediaVerse\Repository\MemberEraseRepository() )->delete_reactions( $user_id, $limit );
				continue;
			}
			if ( 'mvs_messages' === $table ) {
				$removed += ( new \WPMediaVerse\Repository\MemberEraseRepository() )->delete_messages( $user_id, $limit );
				continue;
			}

			foreach ( $spec['columns'] as $column ) {
				if ( ! $this->column_exists( $full, $column ) ) {
					continue;
				}

				$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- condition from MemberDataMap::member_condition(), prepared there.
					"DELETE FROM `{$full}` WHERE " . MemberDataMap::member_condition( $spec, $column, $user_id ) . ' LIMIT ' . $limit
				);

				$removed += max( 0, (int) $deleted );
			}
		}

		// Retained rows are anonymised, not left intact. The record survives; the
		// person does not.
		foreach ( $retain_map as $table => $spec ) {
			$full = $wpdb->prefix . $table;

			if ( ! $this->table_exists( $full ) ) {
				continue;
			}

			foreach ( $spec['columns'] as $column ) {
				if ( ! $this->column_exists( $full, $column ) ) {
					continue;
				}

				// A column inside a UNIQUE key cannot hold 0 for two erased members
				// (the second update failed silently and kept the id). Such tables
				// set `anonymise_unique` and get a per-row id no account can have.
				$to      = empty( $spec['anonymise_unique'] ) ? '0' : MemberDataMap::ANONYMOUS_ID_BASE . ' - `id`';
				$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- condition from MemberDataMap::member_condition(), prepared there.
					"UPDATE `{$full}` SET `{$column}` = {$to} WHERE " . MemberDataMap::member_condition( $spec, $column, $user_id ) . ' LIMIT ' . $limit
				);

				$retained += max( 0, (int) $updated );
			}
		}

		/**
		 * Fires after a member has been purged from the mapped tables.
		 *
		 * @since 2.1.0
		 *
		 * @param int $user_id Member.
		 */
		do_action( 'mvs_member_purged', $user_id );

		return array(
			'removed'  => $removed,
			'retained' => $retained,
		);
	}

	/**
	 * The erase and retain maps, with the member's sent messages moved to retain for their own deletion.
	 *
	 * @param bool $keep_messages Keep sent messages, from a deleted account.
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, array<string, mixed>>}
	 */
	private static function maps( bool $keep_messages ): array {
		$erase  = MemberDataMap::erase_map();
		$retain = MemberDataMap::retain_map();
		if ( $keep_messages && isset( $erase['mvs_messages'] ) ) {
			$retain['mvs_messages'] = $erase['mvs_messages'];
			unset( $erase['mvs_messages'] );
		}
		return array( $erase, $retain );
	}

	/**
	 * Delete a page of the member's media comments (WordPress comments of the mvs_comment type).
	 *
	 * @param int $user_id Member.
	 * @param int $limit   Page size.
	 * @return int Comments deleted.
	 */
	private function purge_comments( int $user_id, int $limit ): int {
		$ids     = get_comments(
			array(
				'user_id' => $user_id,
				'type'    => \WPMediaVerse\Social\CommentService::COMMENT_TYPE,
				'status'  => 'all',
				'fields'  => 'ids',
				'number'  => $limit,
				'orderby' => 'comment_ID',
				'order'   => 'ASC',
			)
		);
		$deleted = 0;
		foreach ( (array) $ids as $id ) {
			$deleted += wp_delete_comment( (int) $id, true ) ? 1 : 0;
		}
		return $deleted;
	}

	/**
	 * Whether anything of this member is left: in the erase map (residue()), their media comments, or a retained row
	 * still naming them. Decides whether a delete job is queued at all.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public function holds( int $user_id ): bool {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return false;
		}
		if ( $this->residue( $user_id ) > 0 ) {
			return true;
		}
		if ( get_comments(
			array(
				'user_id' => $user_id,
				'type'    => \WPMediaVerse\Social\CommentService::COMMENT_TYPE,
				'status'  => 'all',
				'fields'  => 'ids',
				'number'  => 1,
			)
		) ) {
			return true;
		}
		$rows = new \WPMediaVerse\Repository\MemberEraseRepository();
		foreach ( MemberDataMap::retain_map() as $table => $spec ) {
			$full = $wpdb->prefix . $table;
			if ( ! $this->table_exists( $full ) ) {
				continue;
			}
			foreach ( $spec['columns'] as $column ) {
				if ( $this->column_exists( $full, $column ) && $rows->any_row( $full, MemberDataMap::member_condition( $spec, $column, $user_id ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Delete one batch of the member's media through the repository cascade.
	 *
	 * @param int $user_id Member.
	 * @return int Media items deleted.
	 */
	private function purge_media( int $user_id ): int {
		$repo    = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$deleted = 0;
		foreach ( $repo->author_media_ids( $user_id, self::MEDIA_BATCH ) as $media_id ) {
			$deleted += $repo->delete_cascade( (int) $media_id ) ? 1 : 0;
		}
		return $deleted;
	}

	/**
	 * How much of this member is still in the ERASE tables?
	 *
	 * This is what makes `done` honest. Counted from the same map the purge
	 * sweeps, so the two can never disagree.
	 *
	 * @param int $user_id Member.
	 * @return int Rows still holding this member.
	 */
	public function residue( int $user_id ): int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return 0;
		}

		$left = 0;

		foreach ( MemberDataMap::erase_map() as $table => $spec ) {
			$full = $wpdb->prefix . $table;

			if ( ! $this->table_exists( $full ) ) {
				continue;
			}

			foreach ( $spec['columns'] as $column ) {
				if ( ! $this->column_exists( $full, $column ) ) {
					continue;
				}

				$left += (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- condition from MemberDataMap::member_condition(), prepared there.
					"SELECT COUNT(*) FROM `{$full}` WHERE " . MemberDataMap::member_condition( $spec, $column, $user_id )
				);
			}
		}

		return $left;
	}

	/**
	 * Does the table exist on this install?
	 *
	 * Pro tables are absent when Pro is not installed, and a legacy table may be
	 * absent on a fresh one. A missing table is not an error.
	 *
	 * @param string $full Prefixed table name.
	 * @return bool
	 */
	private function table_exists( string $full ): bool {
		global $wpdb;

		static $cache = array();

		if ( ! isset( $cache[ $full ] ) ) {
			$cache[ $full ] = (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( 'SHOW TABLES LIKE %s', $full )
			);
		}

		return $cache[ $full ];
	}

	/**
	 * Does the column exist?
	 *
	 * Guards the map against schema drift: a renamed column would otherwise make
	 * the purge silently delete nothing, which is precisely the failure mode this
	 * whole class exists to prevent.
	 *
	 * @param string $full   Prefixed table name.
	 * @param string $column Column.
	 * @return bool
	 */
	private function column_exists( string $full, string $column ): bool {
		global $wpdb;

		static $cache = array();

		$key = $full . '.' . $column;

		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->prepare( "SHOW COLUMNS FROM `{$full}` LIKE %s", $column )
			);
		}

		return $cache[ $key ];
	}
}
