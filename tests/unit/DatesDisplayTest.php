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

	public function test_what_an_edit_field_holds_is_saved_as_utc_and_round_trips(): void {
		$this->assertSame( '2026-12-20 04:00:00', Dates::datetime_input_to_utc( '2026-12-20T09:30' ) );
		$this->assertSame( '2026-12-20T09:30', Dates::datetime_local_input( Dates::datetime_input_to_utc( '2026-12-20T09:30' ) ) );
		$this->assertSame( '2026-12-20 04:00:15', Dates::datetime_input_to_utc( '2026-12-20 09:30:15' ) );
		$this->assertNull( Dates::datetime_input_to_utc( '' ) );
		$this->assertNull( Dates::datetime_input_to_utc( 'not a date' ) );

		add_filter( 'mvs_display_timezone', static fn() => 'Asia/Tokyo' );
		$this->assertSame( '2026-12-20 00:30:00', Dates::datetime_input_to_utc( '2026-12-20T09:30' ), 'Read in the timezone the field was shown in.' );
	}

	public function test_a_field_saved_unchanged_keeps_the_stored_seconds(): void {
		$this->assertSame( '2026-12-20 04:00:42', Dates::datetime_input_to_utc( '2026-12-20T09:30', '2026-12-20 04:00:42' ) );
		$this->assertSame( '2026-12-20 04:01:00', Dates::datetime_input_to_utc( '2026-12-20T09:31', '2026-12-20 04:00:42' ), 'A changed minute is saved.' );
	}

	/**
	 * The filter's string form (documented since 2.7.0) works in the PHP helper too;
	 * it returned the string from a DateTimeZone method and fataled admin screens.
	 */
	public function test_a_string_timezone_from_the_filter_works_in_php_and_js(): void {
		$cb = static fn() => 'Asia/Kolkata';
		add_filter( 'mvs_display_timezone', $cb );
		$this->assertSame( 'Asia/Kolkata', \WPMediaVerse\Core\Dates::display_timezone()->getName() );
		$this->assertSame( 'Asia/Kolkata', \WPMediaVerse\Core\TemplateHelpers::display_timezone() );
		$this->assertSame( '2026-01-01 05:30', \WPMediaVerse\Core\Dates::date_label( '2026-01-01 00:00:00', '', 'Y-m-d H:i' ) );
		remove_filter( 'mvs_display_timezone', $cb );

		$bad = static fn() => 'Not/AZone';
		add_filter( 'mvs_display_timezone', $bad );
		$this->assertSame( wp_timezone()->getName(), \WPMediaVerse\Core\Dates::display_timezone()->getName(), 'Unreadable falls back to the site zone.' );
		remove_filter( 'mvs_display_timezone', $bad );
	}
}
