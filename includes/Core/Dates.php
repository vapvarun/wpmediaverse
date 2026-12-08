<?php
/**
 * Date/time helpers and the REST response timestamp-normalization seam.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Single source for UTC -> ISO-8601 conversion and the one REST seam that makes
 * every app-facing timestamp unambiguous.
 *
 * Rather than each controller emitting `<field>_gmt` by hand (partial, drift-
 * prone, forgotten on new endpoints), filter_rest_response() runs once at
 * rest_post_dispatch for the mvs namespaces and adds an ISO-8601 `<key>_gmt`
 * sibling for every whitelisted timestamp key it finds in the response — so web
 * and app share one contract and future endpoints inherit it for free.
 */
final class Dates {

	/**
	 * REST namespaces whose responses get timestamp normalization.
	 *
	 * @var string[]
	 */
	private const NAMESPACES = array( '/mvs/v1/', '/mvs-pro/v1/' );

	/**
	 * The one place that picks the timezone a time is SHOWN in.
	 *
	 * Stored times are UTC; this is the site's timezone unless a site (or Pro) shows each member their own.
	 *
	 * @param int $user_id Member the time is shown to, or 0.
	 * @return \DateTimeZone
	 */
	public static function display_timezone( int $user_id = 0 ): \DateTimeZone {
		/**
		 * Filters the timezone MediaVerse shows times in.
		 *
		 * @since 2.7.0
		 *
		 * Return a DateTimeZone or a timezone string (IANA name or "+05:30" offset);
		 * anything PHP cannot read falls back to the site timezone.
		 *
		 * @param \DateTimeZone|string $timezone The site timezone.
		 * @param int                  $user_id  Member the time is shown to, or 0.
		 */
		$timezone = apply_filters( 'mvs_display_timezone', wp_timezone(), $user_id );
		if ( $timezone instanceof \DateTimeZone ) {
			return $timezone;
		}
		try {
			return new \DateTimeZone( (string) $timezone );
		} catch ( \Exception $e ) {
			return wp_timezone();
		}
	}

	/**
	 * The one formatter for every time shown (admin screens, member pages, emails).
	 *
	 * @param string|int|null $utc      Stored UTC "Y-m-d H:i:s" (a naive string is read as UTC) or a Unix timestamp.
	 * @param string          $fallback Returned when the value is empty or unparseable.
	 * @param string|null     $format   PHP date format; the site's date format when null.
	 * @param int             $user_id  Member the time is shown to, or 0.
	 * @return string
	 */
	public static function date_label( $utc, string $fallback = '', ?string $format = null, int $user_id = 0 ): string {
		$ts = is_int( $utc ) ? $utc : ( is_string( $utc ) && '' !== $utc ? strtotime( $utc . ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', $utc ) ? '' : ' UTC' ) ) : false );
		if ( ! $ts ) {
			return $fallback;
		}
		return wp_date( $format ?? (string) get_option( 'date_format' ), $ts, self::display_timezone( $user_id ) );
	}

	/**
	 * A stored UTC time as the value of a datetime-local field, in the display timezone.
	 *
	 * @param string|null $utc Stored UTC "Y-m-d H:i:s".
	 * @return string "Y-m-d\TH:i", or '' when empty.
	 */
	public static function datetime_local_input( ?string $utc ): string {
		return self::date_label( (string) $utc, '', 'Y-m-d\TH:i' );
	}

	/**
	 * What an editor typed into a datetime-local field, read in the display timezone, as stored UTC.
	 *
	 * The exact inverse of datetime_local_input(), so a value round-trips. Feeding the field to strtotime() would
	 * read it in PHP's timezone (UTC under WordPress) and store a 12:54 IST time 5.5 hours late. With $stored_utc, a
	 * field saved unchanged keeps the stored seconds: the field shows minutes only.
	 *
	 * @since 2.8.0 Moved from Pro's ChallengeService::parse_local_datetime() and parse_edited_datetime().
	 *
	 * @param string|null $local      "2026-04-17T12:54", "2026-04-17 12:54" or "2026-04-17 12:54:30".
	 * @param string      $stored_utc The value stored before this edit ("Y-m-d H:i:s" UTC), or ''.
	 * @return string|null UTC "Y-m-d H:i:s", or null when blank or unparseable.
	 */
	public static function datetime_input_to_utc( ?string $local, string $stored_utc = '' ): ?string {
		$local = str_replace( 'T', ' ', trim( (string) $local ) );
		if ( '' === $local ) {
			return null;
		}
		$tz = self::display_timezone();
		try {
			$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $local, $tz )
				?: \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $local, $tz )
				?: new \DateTimeImmutable( $local, $tz );
		} catch ( \Exception $e ) {
			return null;
		}
		$ts  = $dt->getTimestamp();
		$old = '' !== $stored_utc ? strtotime( $stored_utc . ' UTC' ) : false;
		// Same minute, and the field carried no seconds of its own: the editor did not change it.
		if ( false !== $old && 0 === $ts % 60 && intdiv( $ts, 60 ) === intdiv( $old, 60 ) ) {
			$ts = $old;
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Resolve an optional caller-supplied backdated timestamp.
	 *
	 * Importer seam: a migration
	 * replaying a source DM history needs conversations and messages to keep
	 * their original dates instead of the migration run time. Mirrors the
	 * contract of BuddyNext's Core\Backdate and Jetonomy's Journey_Backdate:
	 *
	 *   - input is a UTC "Y-m-d H:i:s" string;
	 *   - future or unparseable values resolve to null so the caller's own
	 *     now-stamp applies — this seam BACKDATES only;
	 *   - absent input resolves to null: live behaviour is byte-identical.
	 *
	 * @param string|null $value Caller-supplied UTC datetime, or null.
	 * @return string|null Normalized UTC mysql datetime, or null to use now.
	 */
	public static function resolve_backdate( ?string $value ): ?string {
		if ( null === $value || '' === trim( $value ) ) {
			return null;
		}

		$timestamp = strtotime( trim( $value ) . ' UTC' );
		if ( false === $timestamp || $timestamp > time() ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Convert a stored UTC "Y-m-d H:i:s" timestamp to an ISO-8601 'Z' string.
	 *
	 * Plugin timestamps are written with current_time('mysql', true) (UTC) or
	 * come from *_gmt columns, but are shipped as unmarked MySQL strings, which
	 * is timezone-ambiguous for the app. This yields e.g. 2026-07-18T19:44:27Z.
	 *
	 * @param string $mysql_utc UTC datetime as stored (no timezone marker).
	 * @return string ISO-8601 UTC ('...Z'), or '' when empty/zero/invalid.
	 */
	public static function iso8601( string $mysql_utc ): string {
		$mysql_utc = trim( $mysql_utc );
		if ( '' === $mysql_utc || 0 === strpos( $mysql_utc, '0000-00-00' ) ) {
			return '';
		}
		$ts = strtotime( $mysql_utc . ' UTC' );
		return false === $ts ? '' : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	/**
	 * Response keys known to hold a UTC datetime.
	 *
	 * A sibling `<key>_gmt` (ISO-Z) is added for each. Every plugin timestamp is
	 * written with current_time('mysql', true) or read from a *_gmt column, so
	 * these keys are UTC by construction — never add a key here that can carry
	 * site-local time.
	 *
	 * @return string[]
	 */
	public static function timestamp_keys(): array {
		/**
		 * Filters the response keys that receive an ISO-8601 `<key>_gmt` sibling.
		 *
		 * Pro / add-ons extend this to cover their own UTC timestamp fields.
		 *
		 * @since 2.1.0
		 *
		 * @param string[] $keys Timestamp key names (must hold UTC values).
		 */
		return (array) apply_filters(
			'mvs_rest_timestamp_keys',
			array(
				'created_at',
				'updated_at',
				'date',
				'added_at',
				'last_activity_at',
				'last_read_at',
				'last_message_at',
				'joined_at',
				'reacted_at',
				'muted_until',
				'expires_at',
				'starts_at',
				'ends_at',
			)
		);
	}

	/**
	 * Recursively add `<key>_gmt` ISO-8601 siblings for whitelisted timestamp
	 * keys.
	 *
	 * Idempotent: skips a key that already has a `_gmt` sibling (so a controller
	 * that emits one by hand is not double-processed), and only touches strings
	 * shaped like a MySQL datetime — ints, nulls, and already-ISO values pass
	 * through untouched. Recurses through arrays and stdClass only; WP_Post /
	 * WP_User and other objects are left alone.
	 *
	 * @param mixed    $data Response data (array/object/scalar).
	 * @param string[] $keys Timestamp key whitelist.
	 * @return mixed Data with sibling *_gmt fields added.
	 */
	public static function add_gmt_fields( $data, array $keys ) {
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = self::add_gmt_fields( $v, $keys );
			}
			foreach ( $keys as $key ) {
				$gmt = $key . '_gmt';
				if ( array_key_exists( $key, $data ) && ! array_key_exists( $gmt, $data ) ) {
					$iso = self::maybe_iso( $data[ $key ] );
					if ( '' !== $iso ) {
						$data[ $gmt ] = $iso;
					}
				}
			}
			return $data;
		}

		if ( $data instanceof \stdClass ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = self::add_gmt_fields( $v, $keys );
			}
			foreach ( $keys as $key ) {
				$gmt = $key . '_gmt';
				if ( isset( $data->$key ) && ! isset( $data->$gmt ) ) {
					$iso = self::maybe_iso( $data->$key );
					if ( '' !== $iso ) {
						$data->$gmt = $iso;
					}
				}
			}
			return $data;
		}

		return $data;
	}

	/**
	 * Convert a value to ISO-8601 only when it is a MySQL-datetime string.
	 *
	 * @param mixed $value Candidate value.
	 * @return string ISO-8601 string, or '' when not a MySQL datetime.
	 */
	private static function maybe_iso( $value ): string {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d+)?$/', $value ) ) {
			return '';
		}
		return self::iso8601( $value );
	}

	/**
	 * rest_request_after_callbacks callback: add ISO-8601 sibling timestamps to
	 * responses in the mvs namespaces.
	 *
	 * Runs inside WP_REST_Server::dispatch(), so it covers both real HTTP
	 * requests and internal rest_do_request() calls. A WP_Error (failed request)
	 * passes straight through.
	 *
	 * @param mixed $result  Response (WP_REST_Response) or WP_Error.
	 * @param mixed $handler Matched route handler (unused).
	 * @param mixed $request The request (WP_REST_Request expected).
	 * @return mixed
	 */
	public static function filter_rest_response( $result, $handler, $request ) {
		unset( $handler );

		if ( ! $result instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $result;
		}

		$route = (string) $request->get_route();
		$owned = false;
		foreach ( self::NAMESPACES as $ns ) {
			if ( 0 === strpos( $route, $ns ) ) {
				$owned = true;
				break;
			}
		}
		if ( ! $owned ) {
			return $result;
		}

		$data = $result->get_data();
		if ( is_array( $data ) || $data instanceof \stdClass ) {
			$result->set_data( self::add_gmt_fields( $data, self::timestamp_keys() ) );
		}

		return $result;
	}
}
