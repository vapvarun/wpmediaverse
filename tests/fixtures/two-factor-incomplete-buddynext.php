<?php
/**
 * A BuddyNext whose service answers is_enabled() but has no is_required_for().
 *
 * @package Tests
 */

// phpcs:disable

namespace BuddyNext\Auth;

class TwoFactorService {
	public static function is_enabled( int $user_id ): bool {
		return false;
	}
}
