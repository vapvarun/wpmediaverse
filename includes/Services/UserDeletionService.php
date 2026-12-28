<?php
/**
 * User deletion cleanup service.
 *
 * Hooks into WordPress's user-deletion lifecycle and removes every row
 * owned by the deleted user across wpmediaverse custom tables, preventing
 * orphaned records from living on after `deleted_user` fires.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;


/**
 * Registers WordPress hooks that cascade user deletion across MVS tables.
 */
class UserDeletionService {

	/**
	 * Action Scheduler hook that processes one batch of the media cascade.
	 *
	 * @since 2.6.0
	 */
	public const CASCADE_HOOK = 'mvs_user_deletion_cascade';

	/**
	 * Action Scheduler hook that finishes erasing a member's rows.
	 *
	 * @since 2.6.2
	 */
	public const PURGE_HOOK = 'mvs_user_deletion_purge';

	/**
	 * Purge passes run inside the delete request before the rest moves to a PURGE_HOOK job.
	 */
	private const PURGE_INLINE_PASSES = 40;

	/**
	 * Media items torn down per batch. Running the whole cascade (file I/O + child-table deletes per
	 * item) inline on the `deleted_user` request does not scale for a member with thousands of uploads; this bounds each request
	 * / AS run to a fixed amount of work.
	 */
	private const CASCADE_BATCH_SIZE = 100;

	/**
	 * Register WordPress hooks.
	 */
	public function init(): void {
		// Both carry WordPress's "Attribute all content to" choice as $reassign.
		add_action( 'deleted_user', array( $this, 'handle_user_deletion' ), 10, 2 );
		add_action( 'remove_user_from_blog', array( $this, 'handle_user_removed_from_blog' ), 10, 3 );
		// WordPress only offers that choice when the user owns posts, so a member
		// with only media was never asked and lost it all.
		add_filter( 'users_have_additional_content', array( $this, 'users_have_media' ), 10, 2 );
		add_action( self::CASCADE_HOOK, array( $this, 'process_cascade_batch' ), 10, 2 ); // 1 arg from 2.6.2, 2 for older jobs.
		add_action( self::PURGE_HOOK, array( $this, 'purge_member_rows' ) );
	}

	/**
	 * Tell the Delete Users screen that these members own media.
	 *
	 * Makes WordPress show "Attribute all content to" for a member whose only
	 * content is media.
	 *
	 * @since 2.6.0
	 *
	 * @param bool  $has_content Answer so far.
	 * @param int[] $user_ids    Users being deleted.
	 * @return bool
	 */
	public function users_have_media( $has_content, $user_ids ): bool {
		if ( $has_content ) {
			return true;
		}

		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		foreach ( (array) $user_ids as $user_id ) {
			if ( $repo->author_media_ids( (int) $user_id, 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hand a departing member's team-drive documents to a successor.
	 *
	 * MediaVerse cannot answer "who should own this now" — it does not know what
	 * a Space is, and by design it never queries `bn_*` (plan §23.3). So it asks,
	 * and whatever integration owns the drive answers. The fallback is a site
	 * administrator rather than deletion: a file whose successor nobody claims is
	 * still the team's file, and losing it is the exact harm T1 exists to stop.
	 *
	 * A successor who is themselves being deleted, or who no longer exists, is
	 * refused — otherwise the reassignment quietly re-creates the orphan it was
	 * meant to prevent.
	 *
	 * @since 2.4.0
	 *
	 * @param int $user_id The departing member.
	 * @return int[] Media ids that were reassigned and must NOT be cascaded.
	 */
	public function reassign_team_drive_media( int $user_id ): array {
		$repo = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$rows = $repo->author_team_drive_media( $user_id );

		if ( empty( $rows ) ) {
			return array();
		}

		$reassigned = array();

		foreach ( $rows as $row ) {
			/**
			 * Who inherits a document when its author's account is deleted.
			 *
			 * Answered by whatever owns the drive — for a BuddyNext Space that is
			 * the Space owner. Return 0 to decline, which falls through to a site
			 * administrator rather than to deletion.
			 *
			 * @since 2.4.0
			 *
			 * @param int    $successor_id Default 0 — nobody claimed it yet.
			 * @param string $drive_type   Drive type, e.g. 'space'.
			 * @param int    $drive_id     Drive id.
			 * @param int    $user_id      The departing member.
			 */
			$successor = (int) apply_filters(
				'mvs_document_drive_successor',
				0,
				$row['drive_type'],
				$row['drive_id'],
				$user_id
			);

			if ( $successor === $user_id || ( $successor > 0 && ! get_userdata( $successor ) ) ) {
				$successor = 0;
			}

			if ( $successor <= 0 ) {
				$successor = $this->fallback_successor( $user_id );
			}

			if ( $successor <= 0 ) {
				// No administrator to hand it to — a site in a state this service
				// cannot repair. Left for the cascade, and said out loud rather
				// than dropped silently.
				\WPMediaVerse\Services\LoggerService::error(
					'user-deletion',
					sprintf(
						'Document %d on %s:%d has no successor; falling through to deletion with its author.',
						$row['media_id'],
						$row['drive_type'],
						$row['drive_id']
					),
					array(
						'media_id'   => $row['media_id'],
						'drive_type' => $row['drive_type'],
						'drive_id'   => $row['drive_id'],
					)
				);
				continue;
			}

			$repo->set( (int) $row['media_id'], 'post_author', $successor );

			$reassigned[] = (int) $row['media_id'];

			/**
			 * Fires after a team-drive document changes hands on account deletion.
			 *
			 * @since 2.4.0
			 *
			 * @param int    $media_id   The document.
			 * @param int    $successor  Its new author.
			 * @param int    $user_id    The departing member.
			 * @param string $drive_type Drive type.
			 * @param int    $drive_id   Drive id.
			 */
			do_action( 'mvs_document_reassigned', (int) $row['media_id'], $successor, $user_id, $row['drive_type'], (int) $row['drive_id'] );
		}

		return $reassigned;
	}

	/**
	 * A site administrator to inherit documents nobody else claimed.
	 *
	 * Lowest id first, so the answer is stable across runs rather than depending
	 * on how WordPress happened to order the query.
	 *
	 * @since 2.4.0
	 *
	 * @param int $exclude The departing member.
	 * @return int
	 */
	private function fallback_successor( int $exclude ): int {
		static $cached = null;

		if ( null === $cached ) {
			$admins = get_users(
				array(
					'role'    => 'administrator',
					'fields'  => 'ID',
					'orderby' => 'ID',
					'order'   => 'ASC',
					'number'  => 5,
				)
			);

			$cached = array_map( 'intval', (array) $admins );
		}

		foreach ( $cached as $admin_id ) {
			if ( $admin_id !== $exclude ) {
				return $admin_id;
			}
		}

		return 0;
	}

	/**
	 * Whoever deletes a user (wp-admin, WP-CLI, another plugin, the member's own deletion), clear what MediaVerse
	 * stored for that id, in pages, in the background.
	 *
	 * What others depend on is handed over first, here: team-drive documents to the team (or an administrator),
	 * each group chat the member ran to a new admin, and, when the admin chose "Attribute all content to", the
	 * member's media to that person. Everything else goes in AccountDeletionService's one paged job.
	 *
	 * @param int      $user_id  User ID being deleted.
	 * @param int|null $reassign Member receiving the content, or null to erase it.
	 */
	public function handle_user_deletion( int $user_id, $reassign = null ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$container = \WPMediaVerse\Core\Plugin::container();

		$this->reassign_team_drive_media( $user_id );

		$reassign = (int) $reassign;
		if ( $reassign > 0 && $reassign !== $user_id && get_userdata( $reassign ) ) {
			$container->get( 'media_repository' )->reassign_author_media( $user_id, $reassign );
			if ( $container->has( 'cache' ) ) {
				$container->get( 'cache' )->flush_all();
			}
		}

		// A group must not wait for the background job without an admin.
		$messaging = \WPMediaVerse\Core\Plugin::messaging_service();
		foreach ( $messaging->admin_group_ids( $user_id ) as $group_id ) {
			$messaging->leave_conversation( $group_id, $user_id );
		}

		( new \WPMediaVerse\Repository\MemberEraseRepository() )->delete_devices( $user_id );
		$container->get( 'account_deletion' )->queue_erase( $user_id );

		/**
		 * Fires after a user's MediaVerse data was handed over and its deletion queued.
		 *
		 * @since 1.1.2
		 * @since 2.8.3 The rows go in a background job that starts now; `mvs_erase_user_pass` sees each page.
		 *
		 * @param int $user_id Deleted user ID.
		 */
		do_action( 'mvs_user_data_purged', $user_id );
	}

	/**
	 * Erase a member from every mapped table, however many rows they have.
	 *
	 * The purge works in batches; this runs passes until one finds nothing.
	 * When the request's share runs out with rows left, the rest continues in a
	 * background job, so erasure never stops part way.
	 *
	 * @since 2.6.2
	 *
	 * @param int $user_id Member being erased.
	 */
	public function purge_member_rows( int $user_id ): void {
		if ( $user_id <= 0 ) {
			return;
		}
		$purger = new \WPMediaVerse\Privacy\MemberPurger();
		for ( $pass = 0; $pass < self::PURGE_INLINE_PASSES; $pass++ ) {
			$counts = $purger->purge( $user_id );
			if ( 0 === $counts['removed'] + $counts['retained'] ) {
				return;
			}
		}

		if ( \WPMediaVerse\Core\Jobs::async( self::PURGE_HOOK, array( $user_id ) ) ) {
			return;
		}

		// Scheduler not ready: finish now rather than leave rows behind.
		do {
			$counts = $purger->purge( $user_id );
		} while ( $counts['removed'] + $counts['retained'] > 0 );
	}

	/**
	 * Whether a deletion cascade is still queued for this member's media.
	 *
	 * @since 2.6.2
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function cascade_pending( int $user_id ): bool {
		return \WPMediaVerse\Core\Jobs::is_queued( self::CASCADE_HOOK, array( $user_id ) );
	}

	/**
	 * Action Scheduler callback: deletes the next batch of the user's media and
	 * re-enqueues itself while more remain. Re-reading by author means a
	 * retried or duplicated job is harmless.
	 *
	 * @since 2.6.0
	 *
	 * @param int   $user_id   Deleted user id.
	 * @param int[] $media_ids Ids carried by a job queued before 2.6.2; new jobs
	 *                         carry none.
	 */
	public function process_cascade_batch( int $user_id, array $media_ids = array() ): void {
		$repo  = \WPMediaVerse\Core\Plugin::container()->get( 'media_repository' );
		$batch = $media_ids
			? array_slice( $media_ids, 0, self::CASCADE_BATCH_SIZE )
			: $repo->author_media_ids( $user_id, self::CASCADE_BATCH_SIZE );

		$deleted = 0;
		foreach ( $batch as $media_id ) {
			$deleted += $repo->delete_cascade( (int) $media_id ) ? 1 : 0;
		}

		if ( $media_ids ) {
			$rest = array_slice( $media_ids, self::CASCADE_BATCH_SIZE );
			if ( $rest ) {
				\WPMediaVerse\Core\Jobs::async( self::CASCADE_HOOK, array( $user_id, $rest ) );
			}
			return;
		}

		if ( count( $batch ) < self::CASCADE_BATCH_SIZE ) {
			return;
		}
		if ( 0 === $deleted ) {
			// A full batch that deletes nothing would re-read the same ids forever.
			\WPMediaVerse\Services\LoggerService::error( 'user_deletion', 'Media cascade stopped: a batch deleted nothing.', array( 'user_id' => $user_id ) );
			return;
		}
		\WPMediaVerse\Core\Jobs::async( self::CASCADE_HOOK, array( $user_id ) );
	}

	/**
	 * Multisite variant — `remove_user_from_blog` fires with ( user_id, blog_id ).
	 * Delegates to the same cascade so per-site data is cleaned when a user is
	 * removed from an individual site without being deleted network-wide.
	 *
	 * @param int      $user_id  User being removed.
	 * @param int      $blog_id  Blog ID (unused — $wpdb already scopes to the current blog).
	 * @param int|null $reassign Member receiving the content, or null to erase it.
	 */
	public function handle_user_removed_from_blog( int $user_id, int $blog_id, $reassign = null ): void {
		unset( $blog_id );
		$this->handle_user_deletion( $user_id, $reassign );
	}
}
