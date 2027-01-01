<?php
/**
 * Stand-ins for other plugins' two-factor APIs, with the same class and method names. Each answers yes only for the
 * user ids a test puts in its lists, so loading them changes nothing for other tests.
 *
 * @package Tests
 */

// phpcs:disable

namespace WordfenceLS {
	class Controller_Users {
		public static array $active   = array();
		public static array $required = array();
		public static function shared(): self {
			return new self();
		}
		public function has_2fa_active( $user ): bool {
			return in_array( $user->ID, self::$active, true );
		}
		public function requires_2fa( $user, &$grace = false, &$at = null ): bool {
			return in_array( $user->ID, self::$required, true );
		}
	}
}

namespace WP2FA\Admin\Helpers {
	class User_Helper {
		public static array $enforced = array();
		public static function is_user_using_two_factor( $user = null ): bool {
			return false;
		}
		public static function is_enforced( $user = null, bool $login_check = false ): bool {
			return in_array( (int) $user, self::$enforced, true );
		}
	}
}

namespace {
	class ITSEC_Two_Factor {
		public static array $required = array();
		public static bool $broken    = false;
		public static function get_instance(): self {
			if ( self::$broken ) {
				throw new \RuntimeException( 'Not ready.' );
			}
			return new self();
		}
		public function is_user_using_two_factor( $user_id = null ) {
			return false;
		}
		public function user_requires_two_factor( $user_id = null ): bool {
			return in_array( (int) $user_id, self::$required, true );
		}
	}

	class Test_Simba_TFA {
		public array $required = array();
		public function is_activated_for_user( $user_id ): bool {
			return true;
		}
		public function is_activated_by_user( $user_id ): bool {
			return false;
		}
		public function is_required_for_user( $user_id ): bool {
			return in_array( (int) $user_id, $this->required, true );
		}
	}
}
