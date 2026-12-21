<?php
/**
 * Idempotency key for REST creates: a retry with the same key returns the first result.
 *
 * An app that posts, loses the connection and sends the same request again must not post twice (owner
 * decision 5, the same in every plugin; reference: Jetonomy API\Idempotency). The client sends
 * `client_request_id` (8-64 letters, digits, - or _; a UUID in practice) or the same value in an
 * `Idempotency-Key` header, as the shared app kit's outbox does. The first success is remembered for 24 hours
 * per member, route scope and key, and a repeat gets that item back with 200 instead of a second row. A MySQL
 * named lock covers the create window, because wp_cache_add is not a lock without a persistent object cache;
 * a repeat that arrives while the first is still running gets 409 `mvs_request_in_progress`. No key: the
 * create runs as before. Stored in a transient (mvs_idem_*, removed by uninstall): no table, column or option.
 *
 * @package WPMediaVerse
 * @since   2.8.2
 */

namespace WPMediaVerse\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Runs a create once per member and key.
 */
final class Idempotency {

	/** Request parameter the client sends. */
	public const PARAM = 'client_request_id';

	/** The same key as a header. */
	public const HEADER = 'Idempotency-Key';

	/** Shape of a key, for the param (route arg) and the header (checked here). */
	private const PATTERN = '^[A-Za-z0-9_-]{8,64}$';

	/**
	 * The key's route argument, to merge into a create route's args: `'args' => array( ... ) + Idempotency::args()`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function args(): array {
		return array(
			self::PARAM => array(
				'type'        => 'string',
				'required'    => false,
				'pattern'     => self::PATTERN,
				'description' => 'Client-generated id; a repeat with the same id returns the first result instead of creating again.',
			),
		);
	}

	/**
	 * Run a create once per member and key.
	 *
	 * @param string          $scope   What is created and where, e.g. 'comment' or 'message:12'; keeps keys apart.
	 * @param WP_REST_Request $request The create request.
	 * @param callable        $create  Does the create; returns the route's response (201 carrying the new `id`).
	 * @param callable        $replay  Given the stored id, returns the response data, or null when the item is gone.
	 * @return WP_REST_Response|WP_Error|mixed Whatever `$create` returns, the replayed item, or the 409 error.
	 */
	public static function run( string $scope, WP_REST_Request $request, callable $create, callable $replay ) {
		$key = (string) $request->get_param( self::PARAM );
		if ( '' === $key ) {
			$key = trim( (string) $request->get_header( self::HEADER ) );
			if ( '' !== $key && 1 !== preg_match( '/' . self::PATTERN . '/', $key ) ) {
				return new WP_Error(
					'rest_invalid_param',
					__( 'The Idempotency-Key header must be 8 to 64 letters, digits, - or _.', 'wpmediaverse' ),
					array( 'status' => 400 )
				);
			}
		}
		$user_id = get_current_user_id();
		if ( '' === $key || ! $user_id ) {
			return $create();
		}

		global $wpdb;
		$hash      = md5( $scope . '|' . $user_id . '|' . $key );
		$transient = 'mvs_idem_' . $hash;
		$lock      = 'mvs_idem_' . md5( $wpdb->prefix . $hash );

		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// '0': another request holds it. NULL: the server refused named locks (some clusters and proxies do); then run
		// unlocked, the stored key still catching a later retry, rather than answer 409 forever.
		if ( '0' === (string) $got ) {
			return new WP_Error(
				'mvs_request_in_progress',
				__( 'This request is still being processed. Try again in a moment.', 'wpmediaverse' ),
				array( 'status' => 409 )
			);
		}

		try {
			$done = (int) get_transient( $transient );
			if ( $done ) {
				$data = $replay( $done );
				if ( null !== $data ) {
					return new WP_REST_Response( $data, 200 );
				}
				// Deleted since: the retry is a new create.
				delete_transient( $transient );
			}

			$result = $create();
			if ( $result instanceof WP_REST_Response && 201 === $result->get_status() ) {
				$data = $result->get_data();
				$id   = (int) ( is_array( $data ) ? ( $data['id'] ?? 0 ) : ( is_object( $data ) ? ( $data->id ?? 0 ) : 0 ) );
				if ( $id ) {
					set_transient( $transient, $id, DAY_IN_SECONDS );
				}
			}
			return $result;
		} finally {
			if ( null !== $got ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}
}
