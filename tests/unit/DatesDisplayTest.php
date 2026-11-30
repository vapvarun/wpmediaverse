<?php
/**
 * The one formatter and the one timezone picker for every time shown.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tests\Unit;

use WP_UnitTestCase;
use WPMediaVerse\Core\Dates;

/**
 * Stored UTC is shown in the display timezone, and edit fields round trip.
 */
class DatesDisplayTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Asia/Kolkata' );
	}

	public function tear_down(): void {
		delete_option( 'timezone_string' );
		remove_all_filters( 'mvs_display_timezone' );
		parent::tear_down();
	}

	public function test_a_stored_utc_time_is_shown_in_the_site_timezone(): void {
		$this->assertSame( '2026-12-05 10:00', Dates::date_label( '2026-12-05 04:30:00', '', 'Y-m-d H:i' ) );
	}

	public function test_a_unix_timestamp_gives_the_same_label(): void {
		$this->assertSame( '2026-12-05 10:00', Dates::date_label( gmmktime( 4, 30, 0, 12, 5, 2026 ), '', 'Y-m-d H:i' ) );
	}

	public function test_an_empty_or_unparseable_value_gives_the_fallback(): void {
		$this->assertSame( 'n/a', Dates::date_label( '', 'n/a' ) );
		$this->assertSame( 'n/a', Dates::date_label( 'not a date', 'n/a' ) );
		$this->assertSame( 'n/a', Dates::date_label( null, 'n/a' ) );
	}

	public function test_the_edit_field_shows_local_time_and_a_site_can_show_each_member_their_own_timezone(): void {
		$this->assertSame( '2026-12-05T10:00', Dates::datetime_local_input( '2026-12-05 04:30:00' ) );
		add_filter(
			'mvs_display_timezone',
			static function () {
				return new \DateTimeZone( 'America/New_York' );
			}
		);
		$this->assertSame( '2026-12-04T23:30', Dates::datetime_local_input( '2026-12-05 04:30:00' ) );
		$this->assertSame( '', Dates::datetime_local_input( null ) );
	}
}
