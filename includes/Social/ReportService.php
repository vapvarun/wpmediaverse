<?php
/**
 * Report and block service.
 *
 * Handles content/user reporting and user blocking for safety.
 *
 * @package    WPMediaVerse
 * @subpackage Social
 * @since      1.1.0
 */

namespace WPMediaVerse\Social;

use WPMediaVerse\Services\ModerationService;

defined( 'ABSPATH' ) || exit;


/**
 * Report media/users, block users, admin report queue.
 */
class ReportService {

	/**
	 * Valid report reasons.
	 *
	 * @var string[]
	 */
	const REASONS = array(
		'spam',
		'harassment',
		'nudity',
		'violence',
		'copyright',
		'misinformation',
		'other',
	);

	/**
	 * Reasons with their labels, in REASONS order, for report pickers.
	 *
	 * @since 2.6.0
	 *
	 * @return array<int, array{value:string, label:string}>
	 */
	public static function reason_labels(): array {
		$labels = array(
			'spam'           => __( 'Spam', 'wpmediaverse' ),
			'harassment'     => __( 'Harassment', 'wpmediaverse' ),
			'nudity'         => __( 'Nudity or sexual content', 'wpmediaverse' ),
			'violence'       => __( 'Violence or dangerous acts', 'wpmediaverse' ),
			'copyright'      => __( 'Copyright infringement', 'wpmediaverse' ),
			'misinformation' => __( 'Misinformation', 'wpmediaverse' ),
			'other'          => __( 'Other', 'wpmediaverse' ),
		);

		$out = array();
		foreach ( self::REASONS as $reason ) {
			$out[] = array(
				'value' => $reason,
				'label' => $labels[ $reason ],
			);
		}
		return $out;
	}

	/**
	 * The translated label of a stored reason; an unknown value is shown as stored.
	 *
	 * @since 2.8.0
	 *
	 * @param string $reason Stored reason.
	 * @return string
	 */
	public static function reason_label( string $reason ): string {
		foreach ( self::reason_labels() as $item ) {
			if ( $item['value'] === $reason ) {
				return $item['label'];
			}
		}
		return $reason;
	}

	/**
	 * Take reported media down: trash it (the ordinary delete, which withdraws cloud copies and mirrors) and resolve
	 * every pending report on it. Media only; other targets have their own tools.
	 *
	 * @since 2.8.0
	 *
	 * @param int $report_id Report id.
	 * @return bool True when the media was trashed.
	 */
	public function take_down( int $report_id ): bool {
		$report = ( new \WPMediaVerse\Repository\ReportRepository() )->target( $report_id );
		if ( ! $report || 'media' !== $report['target_type'] ) {
			return false;
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		if ( 'trash' !== (string) $repo->get( $report['target_id'], 'status' ) && ! $repo->trash( $report['target_id'] ) ) {
			return false;
		}

		$this->close_pending_for_target( 'media', $report['target_id'], 'resolved' );
		return true;
	}

	/**
	 * What a member can report. The REST routes check each target exists and
	 * that the reporter can see it before calling report().
	 *
	 * @since 2.6.0 comment and message.
	 * @var string[]
	 */
	const TARGET_TYPES = array( 'media', 'user', 'comment', 'message' );

	/**
	 * Whether members may file reports on this site.
	 *
	 * Single source of truth for the report write path. Every caller (REST,
	 * service, templates) must gate on this rather than re-deriving the state,
	 * so the button a member sees and the endpoint it posts to can never
	 * disagree.
	 *
	 * Defaults to ON: a default of OFF behind a filter no shipped code sets
	 * would make every install - Free and Pro alike - refuse every report with
	 * a 403 while Pro still rendered an (always empty) User Reports queue. A UGC
	 * platform whose members cannot report abuse is not shippable, and Apple
	 * App Store guideline 1.2 requires a working report mechanism, so site
	 * owners opt *out* via Settings, not in via a mu-plugin.
	 *
	 * The `mvs_reports_enabled` filter is preserved and still wins, so sites
	 * that already force it either way keep their behaviour.
	 *
	 * @since 2.1.0
	 *
	 * @return bool True when reports may be filed.
	 */
	public static function reports_enabled(): bool {
		$enabled = (bool) get_option( 'mvs_enable_reports', true );

		/**
		 * Whether abuse reporting (Report button and report write path) is available.
		 *
		 * Gates the Report buttons on the single media page and in the lightbox,
		 * the REST write path (ReportController::report_media / report_user) and
		 * ReportService::report(). Returning a value overrides the Reports setting.
		 *
		 * @since 1.6.0
		 *
		 * @param bool $enabled Whether reporting is enabled. Default: the Reports setting (on).
		 */
		return (bool) apply_filters( 'mvs_reports_enabled', $enabled );
	}

	/**
	 * Report a media item or user.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $reporter_id Reporter user ID.
	 * @param string $target_type One of TARGET_TYPES.
	 * @param int    $target_id   Target media/user ID.
	 * @param string $reason      Report reason.
	 * @param string $details     Optional details.
	 * @return int|false Report ID or false.
	 */
	public function report( int $reporter_id, string $target_type, int $target_id, string $reason, string $details = '' ) {
		// Guards every caller, not just REST, so a disabled site can never
		// collect reports nobody will read.
		if ( ! self::reports_enabled() ) {
			return false;
		}

		if ( ! in_array( $target_type, self::TARGET_TYPES, true ) ) {
			return false;
		}

		if ( ! in_array( $reason, self::REASONS, true ) ) {
			return false;
		}

		// Don't report yourself.
		if ( 'user' === $target_type && $reporter_id === $target_id ) {
			return false;
		}

		// Check for duplicate report.
		if ( $this->has_reported( $reporter_id, $target_type, $target_id ) ) {
			return false;
		}

		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_reports',
			array(
				'reporter_id' => $reporter_id,
				'target_type' => $target_type,
				'target_id'   => $target_id,
				'reason'      => $reason,
				'details'     => sanitize_textarea_field( $details ),
				'status'      => 'pending',
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( ! $wpdb->insert_id ) {
			return false;
		}

		$report_id = $wpdb->insert_id;

		// Auto-hide media if report threshold reached.
		if ( 'media' === $target_type ) {
			$threshold = (int) get_option( 'mvs_report_auto_hide_threshold', 3 );
			if ( $threshold > 0 ) {
				$count = $this->get_report_count( $target_type, $target_id );
				// Through ModerationService, not a raw column write: that is what
				// fires mvs_moderation_changed, which clears cached grids, sends the
				// media.moderated webhook and logs the action. The raw write left a
				// hidden tile in cached feeds and integrations never heard about it.
				// Only once: further reports on an already-flagged item change nothing.
				$moderation = \WPMediaVerse\Core\Plugin::container()->get( 'moderation' );
				if ( $count >= $threshold && ModerationService::STATUS_FLAGGED !== $moderation->get_status( $target_id ) ) {
					$moderation->set_status( $target_id, ModerationService::STATUS_FLAGGED );
				}
			}
		}

		// The admin menu badge counts pending reports and is cached for a minute.
		delete_transient( 'mvs_moderation_counts' );

		/**
		 * Fires after a report is submitted.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $report_id   Report ID.
		 * @param int    $reporter_id Reporter user ID.
		 * @param string $target_type Target type.
		 * @param int    $target_id   Target ID.
		 * @param string $reason      Report reason.
		 * @param string $details     What the member wrote with it. Since 2.8.3.
		 */
		do_action( 'mvs_report_submitted', $report_id, $reporter_id, $target_type, $target_id, $reason, sanitize_textarea_field( $details ) );

		return $report_id;
	}

	/**
	 * Label, link and type name for what a report is about. Shared by Free's
	 * Reports screen and Pro's User Reports tab, so a new target type is
	 * described in one place.
	 *
	 * @since 2.6.0 comment and message targets.
	 *
	 * @param string $type Target type.
	 * @param int    $id   Target id.
	 * @return array{0:string, 1:string, 2:string} Label, link ('' for none), type name.
	 */
	public function describe_target( string $type, int $id ): array {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );

		if ( 'media' === $type ) {
			// A media id is a row in mvs_media_index, NOT a wp_posts ID: the two
			// sequences collide, and get_permalink()/get_the_title() named and
			// linked whatever post happened to share the number (a report on a
			// photo showed a BuddyPress email template). Ask the repository.
			$exists = $id && $repo->exists( $id );
			$title  = $exists ? trim( (string) $repo->get( $id, 'title' ) ) : '';
			if ( '' === $title ) {
				$title = $exists
					/* translators: %d: media ID. */
					? sprintf( __( 'Media #%d', 'wpmediaverse' ), $id )
					/* translators: %d: media ID. */
					: sprintf( __( 'Media #%d (deleted)', 'wpmediaverse' ), $id );
			}
			return array( $title, $exists ? $repo->get_permalink( $id ) : '', __( 'Media', 'wpmediaverse' ) );
		}

		if ( 'comment' === $type ) {
			$comment  = get_comment( $id );
			$media_id = $comment ? \WPMediaVerse\Social\CommentService::comment_media_id( $id ) : 0;
			if ( ! $comment ) {
				/* translators: %d: comment ID. */
				return array( sprintf( __( 'Comment #%d (deleted)', 'wpmediaverse' ), $id ), '', __( 'Comment', 'wpmediaverse' ) );
			}
			return array(
				/* translators: 1: comment excerpt, 2: author name. */
				sprintf( __( '"%1$s" by %2$s', 'wpmediaverse' ), wp_trim_words( wp_strip_all_tags( $comment->comment_content ), 20 ), $comment->comment_author ),
				$media_id && $repo->exists( $media_id ) ? $repo->get_permalink( $media_id ) : '',
				__( 'Comment', 'wpmediaverse' ),
			);
		}

		if ( 'message' === $type ) {
			// Moderators see the reported message's text here; there is no admin
			// link into a private conversation.
			// Reports outlive the Messages switch: with it off there is no
			// `messaging` service, but the stored message still has to be read.
			$messaging = \WPMediaVerse\Core\Plugin::messaging_service();
			// The stored words, even after the sender deleted it: a delete must not remove the evidence.
			$preview = $messaging->get_message_for_moderation( $id );
			if ( ! $preview ) {
				/* translators: %d: message ID. */
				return array( sprintf( __( 'Message #%d (deleted)', 'wpmediaverse' ), $id ), '', __( 'Message', 'wpmediaverse' ) );
			}
			$label = $preview['deleted']
				/* translators: 1: message excerpt, 2: sender name. */
				? __( '"%1$s" from %2$s (deleted by the sender)', 'wpmediaverse' )
				/* translators: 1: message excerpt, 2: sender name. */
				: __( '"%1$s" from %2$s', 'wpmediaverse' );
			$label = sprintf( $label, $preview['content'], $preview['sender'] );
			if ( $preview['earlier'] ) {
				/* translators: %s: the message's wording before each edit, separated by " / ". */
				$label .= ' ' . sprintf( __( '(edited, before: %s)', 'wpmediaverse' ), implode( ' / ', $preview['earlier'] ) );
			}
			return array( $label, '', __( 'Message', 'wpmediaverse' ) );
		}

		$user = get_userdata( $id );
		return array(
			$user
				? $user->display_name
				/* translators: %d: user ID. */
				: sprintf( __( 'Member #%d (deleted)', 'wpmediaverse' ), $id ),
			$user ? (string) get_author_posts_url( $id ) : '',
			__( 'Member', 'wpmediaverse' ),
		);
	}

	/**
	 * Check if user already reported this target.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $reporter_id Reporter.
	 * @param string $target_type Target type.
	 * @param int    $target_id   Target ID.
	 * @return bool
	 */
	public function has_reported( int $reporter_id, string $target_type, int $target_id ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}mvs_reports WHERE reporter_id = %d AND target_type = %s AND target_id = %d",
				$reporter_id,
				$target_type,
				$target_id
			)
		);
	}

	/**
	 * Get report count for a target.
	 *
	 * @param string $target_type Target type.
	 * @param int    $target_id   Target ID.
	 * @return int
	 */
	public function get_report_count( string $target_type, int $target_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_reports WHERE target_type = %s AND target_id = %d AND status = 'pending'",
				$target_type,
				$target_id
			)
		);
	}

	/**
	 * Count reports by overall status (pending/resolved/dismissed).
	 *
	 * Used by Pro's moderation admin to render queue badges. Sister of
	 * get_report_count() which is scoped to one target.
	 *
	 * @since 1.3.0
	 *
	 * @param string $status Status value to count.
	 * @return int
	 */
	public function count_by_status( string $status ): int {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}mvs_reports WHERE status = %s",
				$status
			)
		);
	}

	/**
	 * List reports for a status, newest first, one page at a time.
	 *
	 * The read path for every reports queue (Free's Member Reports screen and
	 * Pro's richer User Reports screen). Paginated on purpose: an abuse queue on
	 * a busy community is one of the few tables that grows without bound, and a
	 * moderator opening an unbounded SELECT on 50k rows is how the admin dies.
	 * `status` is indexed, so the WHERE + LIMIT stays cheap at any size.
	 *
	 * Pair with count_by_status() for the total.
	 *
	 * @since 2.1.0
	 *
	 * @param string $status   Status to list ('pending', 'resolved', 'dismissed').
	 * @param int    $per_page Rows per page. Clamped to 1..100.
	 * @param int    $offset   Row offset.
	 * @return array<int, object> Report rows, newest first.
	 */
	public function list_reports( string $status, int $per_page = 20, int $offset = 0 ): array {
		global $wpdb;

		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, $offset );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT id, reporter_id, target_type, target_id, reason, details, status, created_at
				 FROM {$wpdb->prefix}mvs_reports
				 WHERE status = %s
				 ORDER BY created_at DESC, id DESC
				 LIMIT %d OFFSET %d",
				$status,
				$per_page,
				$offset
			)
		);
	}

	/**
	 * Update a report's status (resolved / dismissed / pending).
	 *
	 * @since 1.3.0
	 *
	 * @param int    $report_id Report row id.
	 * @param string $status    New status.
	 * @return bool True when one row was updated.
	 */
	public function update_status( int $report_id, string $status ): bool {
		global $wpdb;

		$before = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT reporter_id, target_type, target_id, status FROM {$wpdb->prefix}mvs_reports WHERE id = %d", $report_id )
		);

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_reports',
			array( 'status' => $status ),
			array( 'id' => $report_id ),
			array( '%s' ),
			array( '%d' )
		);

		$changed = false !== $updated && $updated > 0;

		if ( $changed ) {
			delete_transient( 'mvs_moderation_counts' );
		}

		if ( $changed && $before && 'pending' === (string) $before->status && in_array( $status, array( 'resolved', 'dismissed' ), true ) ) {
			/**
			 * Fires when a pending report is resolved or dismissed.
			 *
			 * @since 2.6.0
			 *
			 * @param int    $report_id   Report id.
			 * @param int    $reporter_id Who reported it.
			 * @param string $status      resolved | dismissed.
			 * @param string $target_type What was reported (media, user, comment, message). Since 2.7.0.
			 * @param int    $target_id   Id of what was reported. Since 2.7.0.
			 */
			do_action( 'mvs_report_resolved', $report_id, (int) $before->reporter_id, $status, (string) $before->target_type, (int) $before->target_id );
		}

		return $changed;
	}

	/**
	 * Close every pending report on one target.
	 *
	 * For a community plugin whose moderator acted in its own queue, so the same
	 * report is not left open here. Each row goes through update_status(), so the
	 * menu badge and the resolved hook behave exactly as for a click in this plugin.
	 *
	 * @since 2.7.0
	 *
	 * @param string $target_type Target type.
	 * @param int    $target_id   Target id.
	 * @param string $status      resolved | dismissed.
	 * @param int[]  $reporters   Only the reports of these members; empty for everyone's. Since 2.8.3.
	 * @return int Rows closed.
	 */
	public function close_pending_for_target( string $target_type, int $target_id, string $status, array $reporters = array() ): int {
		if ( ! in_array( $status, array( 'resolved', 'dismissed' ), true ) ) {
			return 0;
		}

		$closed = 0;
		foreach ( ( new \WPMediaVerse\Repository\ReportRepository() )->pending_ids_for_target( $target_type, $target_id, $reporters ) as $id ) {
			$closed += $this->update_status( $id, $status ) ? 1 : 0;
		}

		return $closed;
	}

	/**
	 * Block a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $blocker_id User doing the blocking.
	 * @param int $blocked_id User being blocked.
	 * @return bool
	 */
	public function block_user( int $blocker_id, int $blocked_id ): bool {
		if ( $blocker_id === $blocked_id || ! $blocker_id || ! $blocked_id ) {
			return false;
		}

		if ( $this->is_blocked( $blocker_id, $blocked_id ) ) {
			return true;
		}

		unset( $this->block_relations[ $blocker_id ], $this->block_relations[ $blocked_id ] );
		// The bell's unread badge hides rows across a block; drop both cached counts.
		wp_cache_delete( 'mvs_notif_count_' . $blocker_id, 'mvs' );
		wp_cache_delete( 'mvs_notif_count_' . $blocked_id, 'mvs' );
		global $wpdb;

		$result = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_blocks',
			array(
				'blocker_id' => $blocker_id,
				'blocked_id' => $blocked_id,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s' )
		);

		if ( $result ) {
			/**
			 * Fires after a user is blocked.
			 *
			 * @since 1.0.0
			 *
			 * @param int $blocker_id User doing the blocking.
			 * @param int $blocked_id User being blocked.
			 */
			do_action( 'mvs_user_blocked', $blocker_id, $blocked_id );
		}

		return (bool) $result;
	}

	/**
	 * Unblock a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $blocker_id User doing the unblocking.
	 * @param int $blocked_id User being unblocked.
	 * @return bool
	 */
	public function unblock_user( int $blocker_id, int $blocked_id ): bool {
		unset( $this->block_relations[ $blocker_id ], $this->block_relations[ $blocked_id ] );
		// The bell's unread badge hides rows across a block; drop both cached counts.
		wp_cache_delete( 'mvs_notif_count_' . $blocker_id, 'mvs' );
		wp_cache_delete( 'mvs_notif_count_' . $blocked_id, 'mvs' );
		global $wpdb;

		return (bool) $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'mvs_blocks',
			array(
				'blocker_id' => $blocker_id,
				'blocked_id' => $blocked_id,
			),
			array( '%d', '%d' )
		);
	}

	/**
	 * Check if a user is blocked by another.
	 *
	 * @since 1.1.0
	 *
	 * @param int $blocker_id Potential blocker.
	 * @param int $blocked_id Potentially blocked user.
	 * @return bool
	 */
	public function is_blocked( int $blocker_id, int $blocked_id ): bool {
		// Answered from one member's block relations, loaded once per request.
		// Privacy checks ask "did this author block the viewer?" once per tile:
		// the viewer is the constant side, so their relations (both directions,
		// one query) answer the whole page. It was one query per tile - 775 on
		// an 800-item album page (2.6.0, big-site pass).
		if ( isset( $this->block_relations[ $blocker_id ] ) ) {
			return isset( $this->block_relations[ $blocker_id ]['blocks'][ $blocked_id ] );
		}

		return isset( $this->relations_of( $blocked_id )['blocked_by'][ $blocker_id ] );
	}

	/**
	 * A member's block relations: whom they block, and who blocks them.
	 *
	 * @param int $user_id Member.
	 * @return array{blocks: array<int,bool>, blocked_by: array<int,bool>}
	 */
	private function relations_of( int $user_id ): array {
		if ( ! isset( $this->block_relations[ $user_id ] ) ) {
			global $wpdb;
			$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare( "SELECT blocker_id, blocked_id FROM {$wpdb->prefix}mvs_blocks WHERE blocker_id = %d OR blocked_id = %d", $user_id, $user_id )
			);
			$rel  = array(
				'blocks'     => array(),
				'blocked_by' => array(),
			);
			foreach ( $rows as $row ) {
				if ( (int) $row->blocker_id === $user_id ) {
					$rel['blocks'][ (int) $row->blocked_id ] = true;
				} else {
					$rel['blocked_by'][ (int) $row->blocker_id ] = true;
				}
			}
			$this->block_relations[ $user_id ] = $rel;
		}

		return $this->block_relations[ $user_id ];
	}

	/**
	 * Per-request block relations, member id => relations_of() result.
	 *
	 * @var array<int, array{blocks: array<int,bool>, blocked_by: array<int,bool>}>
	 */
	private $block_relations = array();

	/**
	 * Check if either user has blocked the other (bidirectional).
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_a First user.
	 * @param int $user_b Second user.
	 * @return bool True if either has blocked the other.
	 */
	public function is_blocked_either_way( int $user_a, int $user_b ): bool {
		// This order loads $user_a's relations once and both answers come from them, so a list asking about one member
		// against many costs one query. Callers pass the constant side first.
		// A member paused for deletion is out of reach both ways: no follows, no messages in new or existing threads.
		$paused = \WPMediaVerse\Services\AccountDeletionService::paused_ids();
		if ( $paused && $user_a !== $user_b && array_intersect( array( $user_a, $user_b ), $paused ) ) {
			return true;
		}
		return $this->is_blocked( $user_b, $user_a ) || $this->is_blocked( $user_a, $user_b );
	}

	/**
	 * Get list of blocked user IDs for a user.
	 *
	 * @since 1.1.0
	 *
	 * @param int $user_id User ID.
	 * @return int[] Blocked user IDs.
	 */
	public function get_blocked_ids( int $user_id ): array {
		global $wpdb;

		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT blocked_id FROM {$wpdb->prefix}mvs_blocks WHERE blocker_id = %d",
				$user_id
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * One page of the members this user blocked, newest block first, and how many there are.
	 *
	 * @since 2.8.2
	 *
	 * @param int $user_id  User ID.
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page.
	 * @return array{ids: int[], total: int}
	 */
	public function get_blocked_page( int $user_id, int $page, int $per_page ): array {
		return ( new \WPMediaVerse\Repository\BlockRepository() )->blocked_page( $user_id, $page, $per_page );
	}

	/**
	 * Everyone on the other side of a block with this user, in either direction.
	 *
	 * A block hides both members from each other. Lists that only excluded the
	 * people a viewer blocked still showed the viewer the media of whoever
	 * blocked THEM. Both columns are indexed.
	 *
	 * @since 2.6.0
	 *
	 * @since 2.8.3 Asked for a visitor (0) too: they block nobody, but a community plugin may hide members from everyone.
	 *
	 * @param int $user_id User ID, 0 for a visitor.
	 * @return int[]
	 */
	public function get_blocked_either_way_ids( int $user_id ): array {
		global $wpdb;

		$table = $wpdb->prefix . 'mvs_blocks';
		$ids   = $user_id <= 0 ? array() : $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT blocked_id FROM {$table} WHERE blocker_id = %d UNION SELECT blocker_id FROM {$table} WHERE blocked_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$user_id,
				$user_id
			)
		);

		$ids = array_map( 'intval', $ids );

		/**
		 * Filters the members hidden from a viewer by a block, either way.
		 *
		 * Every list, count and feed reads this one answer, so a community plugin
		 * with its own block list adds its ids here and the whole plugin follows.
		 *
		 * @since 2.7.0
		 *
		 * @param int[] $ids     Member ids in a block relationship with the viewer.
		 * @param int   $user_id The viewer, 0 for a visitor.
		 */
		$ids = (array) apply_filters( 'mvs_blocked_either_way_ids', $ids, $user_id );

		// A member paused for deletion is hidden from everyone else, the same way.
		$ids = array_merge( $ids, array_diff( \WPMediaVerse\Services\AccountDeletionService::paused_ids(), array( $user_id ) ) );

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}
}
