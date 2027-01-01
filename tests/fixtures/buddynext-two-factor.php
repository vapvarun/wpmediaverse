<?php
/**
 * Stand-in for BuddyNext's two-factor service, loaded only by the test that needs BuddyNext present.
 *
 * @package Tests
 */

namespace BuddyNext\Auth;

/**
 * The two answers the app sign-in asks BuddyNext; tests set them.
 */
class TwoFactorService {

	/**
	 * Member ids BuddyNext reports as using a second factor.
	 *
	 * @var int[]
	 */
	public static $enabled = array();

	/**
	 * Member ids whose role BuddyNext requires a second factor for.
	 *
	 * @var int[]
	 */
	public static $required = array();

	/**
	 * Whether the member has a second factor.
	 *
	 * @param int $user_id Member.
	 */
	public static function is_enabled( int $user_id ): bool {
		return in_array( $user_id, self::$enabled, true );
	}

	/**
	 * Whether BuddyNext requires a second factor for this member's role.
	 *
	 * @param \WP_User $user Member.
	 */
	public static function is_required_for( $user ): bool {
		return in_array( (int) $user->ID, self::$required, true );
	}
}
