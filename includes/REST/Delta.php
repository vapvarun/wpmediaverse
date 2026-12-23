<?php
/**
 * Delta and cursor arguments for the newest-first list routes.
 *
 * `since` returns the items created at or after a time, so an app refreshing a list
 * it already holds fetches only what is new. Times are whole seconds, so the second
 * itself is included (another row may land in it) and the client merges by id. `after` is a keyset cursor: the id
 * of the last item the app shows; the next page is the items that follow it in
 * the list's own order. It replaces `page`, so a new item arriving at the top
 * never shifts the next page and repeats a row, as OFFSET does.
 *
 * The owning service runs the SQL (it owns the table); this class only reads
 * the two arguments and builds the WHERE fragments for a (created_at, id) list.
 *
 * @since 2.8.2
 *
 * @package WPMediaVerse\REST
 */

namespace WPMediaVerse\REST;

defined( 'ABSPATH' ) || exit;

/**
 * Static utility, no instance state.
 */
final class Delta {

	/**
	 * Route args for `since` and `after`.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function args(): array {
		return array(
			'since' => array(
				'description' => __( 'Only items created at or after this time (ISO 8601). Merge by id: the item the time came from is returned again.', 'wpmediaverse' ),
				'type'        => 'string',
				'format'      => 'date-time',
			),
			'after' => array(
				'description' => __( 'Cursor: the id of the last item already shown. Returns the items that follow it, and replaces page.', 'wpmediaverse' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
		);
	}

	/**
	 * Send the `after` cursor for the next page in X-MVS-Next-Cursor, empty at the end of the list.
	 *
	 * A plugin without the cursor sends no header at all, so a client follows `after` only when the
	 * header is present and keeps `page` otherwise.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param int               $next     Id of the last row read, or 0 when nothing follows.
	 */
	public static function next_header( $response, int $next ): void {
		$response->header( 'X-MVS-Next-Cursor', $next > 0 ? (string) $next : '' );
	}

	/**
	 * Read the two arguments from a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array{since:string,after:int} `since` as a UTC MySQL datetime, or ''.
	 */
	public static function from_request( $request ): array {
		$since = (string) $request->get_param( 'since' );
		$time  = '' !== $since ? rest_parse_date( $since ) : false;

		return array(
			'since' => $time ? gmdate( 'Y-m-d H:i:s', $time ) : '',
			'after' => max( 0, (int) $request->get_param( 'after' ) ),
		);
	}

	/**
	 * WHERE fragments for a list ordered by ( $date_col DESC, $id_col DESC ).
	 *
	 * @param string $date_col  Column holding the creation time (UTC).
	 * @param string $id_col    Unique id column, the tie-breaker.
	 * @param string $since     UTC MySQL datetime, or ''.
	 * @param int    $after     Cursor id, or 0.
	 * @param string $cursor_at The cursor row's creation time, or '' when it no longer exists.
	 * @return array{0:string[],1:array<int,string|int>} Fragments to AND together, and their params.
	 */
	public static function where( string $date_col, string $id_col, string $since, int $after, string $cursor_at ): array {
		$sql    = array();
		$params = array();

		if ( '' !== $since ) {
			$sql[]    = "{$date_col} >= %s";
			$params[] = $since;
		}

		if ( $after > 0 ) {
			if ( '' !== $cursor_at ) {
				$sql[] = "( {$date_col} < %s OR ( {$date_col} = %s AND {$id_col} < %d ) )";
				array_push( $params, $cursor_at, $cursor_at, $after );
			} else {
				// The cursor row was deleted: ids grow with time, so this is the nearest safe page.
				$sql[]    = "{$id_col} < %d";
				$params[] = $after;
			}
		}

		return array( $sql, $params );
	}
}
