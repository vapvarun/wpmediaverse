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
	 * Register WordPress hooks.
	 */
	public function init(): void {
		// Both carry WordPress's "Attribute all content to" choice as $reassign.
		add_action( 'deleted_user', array( $this, 'handle_user_deletion' ), 10, 2 );
		add_action( 'remove_user_from_blog', array( $this, 'handle_user_removed_from_blog' ), 10, 3 );
		// WordPress only offers that choice when the user owns posts, so a member
		// with only media was never asked and lost it all.
		add_filter( 'users_have_additional_content', array( $this, 'users_have_media' ), 10, 2 );
		// The member's own photo goes before core hands their posts to the "Attribute all content to" user.
		add_action( 'delete_user', array( $this, 'delete_avatar' ) );
		// Jobs queued before 2.8.3 land on the one paged delete job.
		foreach ( array( self::CASCADE_HOOK, self::PURGE_HOOK ) as $hook ) {
			add_action(
				$hook,
				static function ( $user_id ): void {
					\WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' )->queue_erase( (int) $user_id );
				}
			);
		}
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
	 * Delete a departing member's own profile photo, never handed to another account. On multisite it stays while
	 * they still belong to another site, where it is shown too.
	 *
	 * @since 2.8.3
	 *
	 * @param int $user_id The departing member.
	 */
	public function delete_avatar( $user_id ): void {
		$user_id   = (int) $user_id;
		$container = \WPMediaVerse\Core\Plugin::container();
		if ( $user_id <= 0 || ! $container->has( 'profile' ) || ( is_multisite() && count( get_blogs_of_user( $user_id ) ) > 1 ) ) {
			return;
		}
		$container->get( 'profile' )->delete_avatar( $user_id );
	}

	/**
	 * Erase a member's rows.
	 *
	 * @since 2.6.2
	 * @deprecated 2.8.3 Use AccountDeletionService::queue_erase(). Removal 4.0.0.
	 *
	 * @param int $user_id Member being erased.
	 */
	public function purge_member_rows( int $user_id ): void {
		_deprecated_function( __METHOD__, '2.8.3', 'AccountDeletionService::queue_erase()' );
		\WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' )->queue_erase( $user_id );
	}

	/**
	 * Whether a member's erase job is still queued.
	 *
	 * @since 2.6.2
	 * @deprecated 2.8.3 The erase runs as AccountDeletionService::ERASE_HOOK. Removal 4.0.0.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function cascade_pending( int $user_id ): bool {
		_deprecated_function( __METHOD__, '2.8.3' );
		return \WPMediaVerse\Core\Jobs::is_queued( AccountDeletionService::ERASE_HOOK, array( $user_id, get_current_blog_id() ) );
	}

	/**
	 * Delete the next batch of a member's media.
	 *
	 * @since 2.6.0
	 * @deprecated 2.8.3 Use AccountDeletionService::queue_erase(). Removal 4.0.0.
	 *
	 * @param int   $user_id   Deleted user id.
	 * @param int[] $media_ids Unused.
	 */
	public function process_cascade_batch( int $user_id, array $media_ids = array() ): void {
		unset( $media_ids );
		_deprecated_function( __METHOD__, '2.8.3', 'AccountDeletionService::queue_erase()' );
		\WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' )->queue_erase( $user_id );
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
