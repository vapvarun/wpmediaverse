<?php
/**
 * A Wordfence Login Security whose controller answers has_2fa_active() but has no requires_2fa().
 *
 * @package Tests
 */

// phpcs:disable

namespace WordfenceLS;

class Controller_Users {
	public static function shared(): self {
		return new self();
	}
	public function has_2fa_active( $user ): bool {
		return false;
	}
}
