<?php
/**
 * Member suspension: who may be suspended, and the one write.
 *
 * @package WPMediaVerse
 * @since   2.8.3
 */

namespace WPMediaVerse\Services;

defined( 'ABSPATH' ) || exit;

/**
 * The profile screen, the Users list and the set-member-suspension ability all
 * suspend through here, so the rule and the hook are the same on every path.
 * RestGuards::deny_if_suspended() enforces the flag on every write.
 */
class MemberSuspension {

	/**
	 * Whether the current user may suspend this member.
	 *
	 * An administrator is never suspendable: a moderator could otherwise lock
	 * the site owner out, and a suspended admin cannot un-suspend themselves.
	 *
	 * @param int $user_id Target member.
	 * @return bool
	 */
	public static function can_suspend( int $user_id ): bool {
		if ( ! current_user_can( 'edit_users' ) || get_current_user_id() === $user_id ) {
			return false;
		}
		return ! user_can( $user_id, 'manage_options' );
	}

	/**
	 * Whether a member is suspended.
	 *
	 * @param int $user_id Member.
	 * @return bool
	 */
	public static function is_suspended( int $user_id ): bool {
		return (bool) get_user_meta( $user_id, 'mvs_suspended', true );
	}

	/**
	 * Flip the flag and announce it. Callers check can_suspend() first.
	 *
	 * @param int  $user_id   Member.
	 * @param bool $suspended Whether to suspend.
	 */
	public static function set( int $user_id, bool $suspended ): void {
		$deletion = \WPMediaVerse\Core\Plugin::container()->get( 'account_deletion' );
		// During a pending deletion the suspension is now the moderator's: a later
		// cancel by the member must not lift it.
		if ( '' !== (string) get_user_meta( $user_id, AccountDeletionService::META_SUSPENDED_BY_DELETION, true ) ) {
			update_user_meta( $user_id, AccountDeletionService::META_SUSPENDED_BY_DELETION, '0' );
		}
		if ( $suspended ) {
			update_user_meta( $user_id, 'mvs_suspended', 1 );
		} else {
			delete_user_meta( $user_id, 'mvs_suspended' );
			// Restoring a member whose deletion is pending must not leave the
			// deletion running: they would be active until the cron deletes them.
			if ( $deletion->scheduled_at( $user_id ) ) {
				$deletion->cancel( $user_id );
			}
		}

		/**
		 * Fires when a member's suspension state changes.
		 *
		 * @since 2.1.0
		 *
		 * @param int  $user_id   Member.
		 * @param bool $suspended Whether they are now suspended.
		 */
		do_action( 'mvs_member_suspension_changed', $user_id, $suspended );
	}
}
