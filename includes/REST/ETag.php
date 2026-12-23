<?php
/**
 * ETag and 304 for the app's read routes.
 *
 * An app reopening a screen asks again for data it already holds. With
 * `If-None-Match` an unchanged answer costs an empty 304 instead of the whole
 * payload over a mobile connection.
 *
 * The tag is a hash of the response itself (data plus the total headers), so it
 * changes exactly when what the client would receive changes, including when a
 * filter alters it. Responses are per member, so they are marked private.
 *
 * @since 2.8.2 (moved here from ConfigController, where it has served /app/config since 2.4.0)
 *
 * @package WPMediaVerse\REST
 */

namespace WPMediaVerse\REST;

defined( 'ABSPATH' ) || exit;

/**
 * Static utility, no instance state.
 */
final class ETag {

	/**
	 * Read routes that answer If-None-Match (regexes against the request route).
	 */
	private const ROUTES = array(
		'#^/mvs/v1/me/profile$#',
		'#^/mvs/v1/users/\d+$#',
		'#^/mvs/v1/feed$#',
		'#^/mvs/v1/media$#',
		'#^/mvs/v1/me/notifications$#',
		'#^/mvs/v1/me/counts$#',
	);

	/**
	 * Hook the read routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Late, after every other filter has shaped the response.
		add_filter( 'rest_post_dispatch', array( self::class, 'on_dispatch' ), 99, 3 );
	}

	/**
	 * Apply the ETag to a successful GET on one of the read routes.
	 *
	 * @param mixed            $result  Response.
	 * @param \WP_REST_Server  $server  Server.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function on_dispatch( $result, $server, $request ) {
		if ( ! $result instanceof \WP_REST_Response || 200 !== $result->get_status() || 'GET' !== $request->get_method() ) {
			return $result;
		}
		// Embedded resources are added after this filter, so the tag could not see them change.
		if ( null !== $request->get_param( '_embed' ) ) {
			return $result;
		}
		foreach ( self::ROUTES as $pattern ) {
			if ( preg_match( $pattern, $request->get_route() ) ) {
				return self::respond( $result, $request );
			}
		}
		return $result;
	}

	/**
	 * Tag a response, answering 304 when the client already holds it.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public static function respond( \WP_REST_Response $response, $request ): \WP_REST_Response {
		$headers = $response->get_headers();
		$etag    = '"' . md5(
			(string) wp_json_encode(
				array(
					$response->get_data(),
					$headers['X-WP-Total'] ?? null,
					$headers['X-WP-TotalPages'] ?? null,
				)
			)
		) . '"';

		// A client may send several tags, and some proxies weaken them with a `W/` prefix.
		foreach ( array_map( 'trim', explode( ',', (string) $request->get_header( 'if_none_match' ) ) ) as $candidate ) {
			if ( '' !== $candidate && ltrim( $candidate, 'W/' ) === ltrim( $etag, 'W/' ) ) {
				$response = new \WP_REST_Response( null, 304 );
				break;
			}
		}

		$response->header( 'ETag', $etag );
		// must-revalidate, not a max-age: an owner's change must show on the next request.
		$response->header( 'Cache-Control', 'private, must-revalidate' );

		return $response;
	}
}
