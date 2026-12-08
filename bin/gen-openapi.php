<?php
/**
 * Generate an OpenAPI 3.1 spec for the WPMediaVerse REST API (Free + Pro) from
 * the LIVE route registrations, scoped to the namespaces in
 * docs/api/openapi.config.json (mvs/v1 and mvs-pro/v1) only.
 *
 * Copied from eventonomy/bin/gen-openapi.php (the portfolio reference). The
 * logic is generic; everything plugin-specific lives in the config. Because it
 * reads only the configured namespaces, the output never contains routes from
 * other plugins on the same install (BuddyNext, Reign, core).
 *
 * Free owns mvs/v1, Pro owns mvs-pro/v1, and the one spec covers both, so it
 * must run on a COMBO install (Free + Pro active). A configured namespace with
 * no routes is an error, never a partial spec.
 *
 * Several route groups only register when a feature is on (Messages,
 * competitions, connectors, stories, streaks). The catalogue documents the
 * whole surface, not what one install has enabled, so this must run with
 * bin/openapi-all-features.php preloaded (see RUN). That file switches every
 * route-gating feature on for this one process through filters; it writes
 * nothing. Without it this script refuses to run.
 *
 * NOTE ON `put`: WP_REST_Server::EDITABLE is literally 'POST, PUT, PATCH', so every
 * route registered with it emits post/put/patch operations here. That is a faithful
 * record of what the server accepts, not an API-design statement - the documented
 * contract is PATCH for partial updates and the reference does not advertise PUT.
 *
 * RUN:   D=wp-content/plugins/wpmediaverse
 *        wp --require=$D/bin/openapi-all-features.php eval-file $D/bin/gen-openapi.php
 *        (bin/local-ci.sh stage 3.4 and bin/build-release.sh step 3d do this.)
 * OUT:   docs/api/openapi.json   (+ merges docs/api/openapi.overlay.json if present)
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run through wp eval-file (WordPress must be loaded).\n" );
	exit( 1 );
}

if ( ! defined( 'MVS_OPENAPI_ALL_FEATURES' ) ) {
	fwrite( STDERR, "Preload bin/openapi-all-features.php with --require, or feature-gated routes are missing from the spec.\n" );
	exit( 1 );
}

// The preload hardcodes Pro's competition options; fail if Pro added one it misses.
if ( class_exists( '\WPMediaVersePro\Core\Plugin' ) ) {
	foreach ( \WPMediaVersePro\Core\Plugin::COMPETITION_FEATURES as $mvs_feature => $mvs_option ) {
		if ( '1' !== get_option( $mvs_option ) ) {
			fwrite( STDERR, "bin/openapi-all-features.php does not force {$mvs_option} ({$mvs_feature}) on. Add it there.\n" );
			exit( 1 );
		}
	}
}

$plugin_dir = dirname( __DIR__ );
$api_dir    = $plugin_dir . '/docs/api';
$config     = json_decode( (string) @file_get_contents( $api_dir . '/openapi.config.json' ), true );

if ( ! is_array( $config ) || empty( $config['namespaces'] ) ) {
	fwrite( STDERR, "Missing or invalid docs/api/openapi.config.json (need at least namespaces[]).\n" );
	exit( 1 );
}

/**
 * Resolve the spec version from the plugin itself, so a release bump is picked up
 * automatically and the spec can never claim an older version than the code that
 * produced it. The plugin main file (the `<dir>/<dir>.php` convention every plugin
 * in the portfolio follows) is the single source of truth. This is deliberately NOT
 * config-first: a hand-maintained version string in the config rots the moment
 * someone bumps the plugin header and forgets the JSON.
 *
 * There is deliberately NO config fallback any more. The config used to carry a
 * `version` key for a non-standard directory layout, and it sat two releases
 * stale (1.2.0 while the plugin shipped 1.4.0) precisely BECAUSE it is
 * unreachable in normal use: nothing read it, so nothing ever contradicted it.
 * A silent fallback to a stale string - or worse, to a hardcoded '1.0.0' - makes
 * the spec claim a version that was never true, which is harder to notice than a
 * failed build. If the header cannot be read, that is a real misconfiguration and
 * it now says so.
 *
 * @param string $plugin_dir Absolute plugin directory.
 * @return string Version string.
 */
$resolve_version = static function ( string $plugin_dir ): string {
	$main_file = $plugin_dir . '/' . basename( $plugin_dir ) . '.php';

	if ( is_readable( $main_file ) ) {
		$headers = get_file_data( $main_file, array( 'version' => 'Version' ), 'plugin' );
		$version = trim( (string) ( $headers['version'] ?? '' ) );
		if ( '' !== $version ) {
			return $version;
		}
	}

	fwrite(
		STDERR,
		"Cannot resolve the spec version: no readable Version header at {$main_file}.\n"
		. "The generator reads the plugin header on purpose - see the note above this check.\n"
		. "If this plugin uses a non-standard directory layout, fix the layout or teach this\n"
		. "resolver where the main file is. Do NOT reintroduce a hand-maintained version in\n"
		. "openapi.config.json: that is the value that rotted two releases behind.\n"
	);
	exit( 1 );
};

/**
 * Turn a WP route regex into an OpenAPI path template + its path-parameter names.
 * `/mvs/v1/media/(?P<id>[\d]+)` -> ['/mvs/v1/media/{id}', ['id']]
 */
$to_openapi_path = static function ( string $route ): array {
	$params = array();
	$path   = preg_replace_callback(
		'/\(\?P<([a-zA-Z0-9_]+)>[^)]*\)/',
		static function ( $m ) use ( &$params ) {
			$params[] = $m[1];
			return '{' . $m[1] . '}';
		},
		$route
	);
	// Drop any remaining bare regex groups (optional trailing slashes etc.).
	$path = preg_replace( '/\(\?[^)]*\)\??/', '', (string) $path );
	return array( rtrim( (string) $path, '/' ) ?: '/', $params );
};

/** Map a WP arg definition to an OpenAPI schema object. */
$arg_to_schema = static function ( array $arg ) use ( &$arg_to_schema ): array {
	$schema = array();
	$type   = $arg['type'] ?? null;
	if ( is_array( $type ) ) {
		$type = $type[0] ?? 'string';
	}
	if ( $type ) {
		$schema['type'] = $type;
	}
	foreach ( array( 'format', 'minimum', 'maximum', 'minLength', 'maxLength', 'pattern' ) as $k ) {
		if ( isset( $arg[ $k ] ) ) {
			$schema[ $k ] = $arg[ $k ];
		}
	}
	if ( isset( $arg['enum'] ) && is_array( $arg['enum'] ) ) {
		$schema['enum'] = array_values( $arg['enum'] );
	}
	if ( array_key_exists( 'default', $arg ) ) {
		$schema['default'] = $arg['default'];
	}
	if ( 'array' === ( $schema['type'] ?? '' ) ) {
		$schema['items'] = isset( $arg['items'] ) && is_array( $arg['items'] )
			? $arg_to_schema( $arg['items'] )
			: array( 'type' => 'string' );
	}
	if ( 'object' === ( $schema['type'] ?? '' ) && isset( $arg['properties'] ) && is_array( $arg['properties'] ) ) {
		$schema['properties'] = array();
		foreach ( $arg['properties'] as $pname => $pdef ) {
			$schema['properties'][ $pname ] = is_array( $pdef ) ? $arg_to_schema( $pdef ) : array();
		}
	}
	return $schema ?: array( 'type' => 'string' );
};

/** First path segment after the namespace, mapped to a display tag. */
$tag_for = static function ( string $ns, string $route ) use ( $config ): string {
	$rest = trim( substr( $route, strlen( '/' . $ns ) ), '/' );
	$seg  = strtok( $rest, '/' );
	$seg  = $seg ? preg_replace( '/[^a-z0-9-].*$/', '', strtolower( $seg ) ) : 'misc';
	return $config['tags'][ $seg ] ?? ( ucfirst( $seg ) ?: 'General' );
};

$server = rest_get_server();
$paths  = array();
$tagset = array();
$counts = array( 'routes' => 0, 'operations' => 0 );

foreach ( $config['namespaces'] as $ns ) {
	$routes = $server->get_routes( $ns );
	if ( empty( $routes ) ) {
		// A partial catalogue is worse than none: it would commit cleanly and
		// silently drop a whole plugin's routes. Free + Pro must both be active.
		fwrite( STDERR, "Namespace {$ns} has no routes on this install. Run on a COMBO install (Free + Pro active).\n" );
		exit( 1 );
	}

	foreach ( $routes as $route => $handlers ) {
		// Skip the namespace index route itself.
		if ( rtrim( $route, '/' ) === '/' . $ns ) {
			continue;
		}

		list( $oapi_path, $path_params ) = $to_openapi_path( $route );
		$tag = $tag_for( $ns, $route );
		$tagset[ $tag ] = true;
		++$counts['routes'];

		foreach ( (array) $handlers as $handler ) {
			$methods = array();
			foreach ( (array) ( $handler['methods'] ?? array() ) as $m => $on ) {
				if ( $on ) {
					$methods[] = strtoupper( (string) $m );
				}
			}
			$args = is_array( $handler['args'] ?? null ) ? $handler['args'] : array();

			// Public when the permission callback is the literal __return_true;
			// anything else (a real gate or a closure we can't introspect) is
			// documented as requiring auth - a safe over-statement the overlay
			// can relax per route.
			$is_public = ( '__return_true' === ( $handler['permission_callback'] ?? null ) );

			foreach ( $methods as $method ) {
				if ( in_array( $method, array( 'OPTIONS', 'HEAD' ), true ) ) {
					continue;
				}
				$verb = strtolower( $method );

				// No auto "METHOD /path" summary - it just duplicates the path Swagger
				// already shows, in low-contrast grey. Real summaries come from the
				// overlay for the endpoints that have one.
				$op = array(
					'tags'        => array( $tag ),
					'operationId' => $verb . '_' . trim( preg_replace( '/[^a-zA-Z0-9]+/', '_', $oapi_path ), '_' ),
					'security'    => $is_public ? array() : ( $config['default_security'] ?? array() ),
					'parameters'  => array(),
					'responses'   => array(
						'200' => array( 'description' => 'Success' ),
						'401' => array( 'description' => 'Authentication required or invalid.' ),
						'403' => array( 'description' => 'Not permitted.' ),
						'404' => array( 'description' => 'Not found.' ),
					),
				);

				// Path parameters.
				foreach ( $path_params as $pname ) {
					$pschema = isset( $args[ $pname ] ) ? $arg_to_schema( $args[ $pname ] ) : array( 'type' => 'string' );
					$op['parameters'][] = array(
						'name'     => $pname,
						'in'       => 'path',
						'required' => true,
						'schema'   => $pschema,
						'description' => $args[ $pname ]['description'] ?? '',
					);
				}

				$body_args = array();
				foreach ( $args as $aname => $adef ) {
					if ( in_array( $aname, $path_params, true ) || ! is_array( $adef ) ) {
						continue;
					}
					if ( in_array( $method, array( 'POST', 'PUT', 'PATCH' ), true ) ) {
						$body_args[ $aname ] = $adef;
					} else {
						$op['parameters'][] = array(
							'name'        => $aname,
							'in'          => 'query',
							'required'    => ! empty( $adef['required'] ),
							'schema'      => $arg_to_schema( $adef ),
							'description' => $adef['description'] ?? '',
						);
					}
				}

				if ( $body_args ) {
					$props    = array();
					$required = array();
					foreach ( $body_args as $aname => $adef ) {
						$props[ $aname ] = $arg_to_schema( $adef );
						if ( ! empty( $adef['description'] ) ) {
							$props[ $aname ]['description'] = $adef['description'];
						}
						if ( ! empty( $adef['required'] ) ) {
							$required[] = $aname;
						}
					}
					$schema = array( 'type' => 'object', 'properties' => $props );
					if ( $required ) {
						$schema['required'] = $required;
					}
					$op['requestBody'] = array(
						'required' => (bool) $required,
						'content'  => array( 'application/json' => array( 'schema' => $schema ) ),
					);
				}

				if ( empty( $op['parameters'] ) ) {
					unset( $op['parameters'] );
				}

				$paths[ $oapi_path ][ $verb ] = $op;
				++$counts['operations'];
			}
		}
	}
}

ksort( $paths );
$tags = array();
foreach ( array_keys( $tagset ) as $t ) {
	$tags[] = array( 'name' => $t );
}
sort( $tags );

$spec = array(
	'openapi' => '3.1.0',
	'info'    => array_filter(
		array(
			'title'       => $config['title'] ?? 'REST API',
			'version'     => $resolve_version( $plugin_dir ),
			'description' => $config['description'] ?? '',
			'contact'     => $config['contact'] ?? null,
			'license'     => $config['license'] ?? null,
		)
	),
	'servers'    => $config['servers'] ?? array(),
	'tags'       => $tags,
	'security'   => $config['default_security'] ?? array(),
	'components' => array( 'securitySchemes' => $config['security_schemes'] ?? new \stdClass() ),
	'paths'      => $paths,
);

// Merge an optional hand-authored overlay (response bodies, richer descriptions,
// public-route corrections) deeply on top of the generated spec.
$overlay_file = $api_dir . '/openapi.overlay.json';
if ( is_readable( $overlay_file ) ) {
	$overlay = json_decode( (string) file_get_contents( $overlay_file ), true );
	if ( is_array( $overlay ) ) {
		$deep_merge = static function ( array $base, array $over ) use ( &$deep_merge ): array {
			foreach ( $over as $k => $v ) {
				$base[ $k ] = ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) )
					? $deep_merge( $base[ $k ], $v )
					: $v;
			}
			return $base;
		};
		$spec = $deep_merge( $spec, $overlay );
	}
}

// Re-sort: the overlay can add a path the live capture never saw - deep_merge() appends a
// genuinely new key at the end of insertion order, undoing the ksort()
// above for that one entry and making the committed file's path order
// depend on which machine last generated it. Paths are an unordered map
// in OpenAPI; sorting after the merge, not just before it, makes the
// output deterministic regardless of which routes were captured live.
if ( isset( $spec['paths'] ) && is_array( $spec['paths'] ) ) {
	ksort( $spec['paths'] );
}

if ( ! is_dir( $api_dir ) ) {
	mkdir( $api_dir, 0755, true );
}
$written = file_put_contents(
	$api_dir . '/openapi.json',
	wp_json_encode( $spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n"
);
if ( false === $written ) {
	// A failed write would let the freshness gate compare the old file with itself and pass.
	fwrite( STDERR, "OpenAPI NOT written: docs/api/openapi.json is not writable on this site.\n" );
	exit( 1 );
}

fwrite(
	STDOUT,
	sprintf(
		"OpenAPI written: docs/api/openapi.json\n  namespaces: %s\n  routes: %d  operations: %d  tags: %d\n",
		implode( ', ', $config['namespaces'] ),
		$counts['routes'],
		$counts['operations'],
		count( $tags )
	)
);
