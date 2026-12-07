<?php
/**
 * Schema validation for every MediaVerse route argument.
 *
 * @package WPMediaVerse\REST
 * @since   2.8.0
 */

namespace WPMediaVerse\REST;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress validates an argument against its schema (enum, minimum, maximum) only when the argument has a
 * validate_callback, or has no sanitize_callback at all. An argument that declares its allowed values and also
 * sanitizes them was never checked, so a bad value got a 200 with the value ignored instead of core's
 * 400 rest_invalid_param. This adds core's validator to every such argument on the mvs/v1 and mvs-pro/v1
 * routes, so no route can miss it. An argument with its own validate_callback keeps it.
 */
final class ArgValidation {

	/**
	 * Hook the endpoint filter.
	 */
	public static function register(): void {
		add_filter( 'rest_endpoints', array( self::class, 'add_validators' ) );
	}

	/**
	 * Add rest_validate_request_arg to every MediaVerse argument that declares a schema bound.
	 *
	 * @param array<string, mixed> $endpoints Registered endpoints.
	 * @return array<string, mixed>
	 */
	public static function add_validators( $endpoints ) {
		foreach ( (array) $endpoints as $route => $handlers ) {
			if ( ! is_array( $handlers ) || ! preg_match( '#^/mvs(-pro)?/v1(/|$)#', (string) $route ) ) {
				continue;
			}
			foreach ( $handlers as $i => $handler ) {
				if ( ! is_array( $handler ) || empty( $handler['args'] ) || ! is_array( $handler['args'] ) ) {
					continue;
				}
				foreach ( $handler['args'] as $name => $arg ) {
					if ( is_array( $arg ) && empty( $arg['validate_callback'] ) && self::has_bounds( $arg ) ) {
						$endpoints[ $route ][ $i ]['args'][ $name ]['validate_callback'] = 'rest_validate_request_arg';
					}
				}
			}
		}
		return $endpoints;
	}

	/**
	 * Whether the argument declares allowed values or a numeric range.
	 *
	 * @param array<string, mixed> $arg Argument definition.
	 */
	private static function has_bounds( array $arg ): bool {
		return isset( $arg['enum'] ) || isset( $arg['minimum'] ) || isset( $arg['maximum'] );
	}
}
