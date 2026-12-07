<?php
// phpcs:ignoreFile -- dev CLI gate shared by Free and Pro; never loaded by the plugin at runtime.
/**
 * Logical-properties gate: hand-written CSS names a side relative to the reading direction, not a side of the screen.
 *
 * Kept with css-logical-check.test.php (copy both together). Pro's bin/coding-rules-check.sh runs this copy from
 * Free checked out beside it, so there is one gate for the family.
 *
 * Usage: php css-logical-check.php <plugin-dir>
 *   Scans <plugin-dir>/assets and <plugin-dir>/templates for *.css (never *.min.css).
 *   Prints one line per finding and exits 1 when there is any; prints nothing and exits 0 otherwise.
 *
 * Why: rtlcss left the build in 2.3.0 (see qa/rules/CSS-ORGANIZATION-RULES.md "RTL: do not reach for rtlcss"), so
 * nothing flips left/right at release. A physical side stays on that side of the screen on a right-to-left site.
 *
 * A finding is a declaration of left, right, margin-left/right, padding-left/right, border-left/right (and their
 * -width/-style/-color longhands), border-top/bottom-left/right-radius, or text-align / float / clear with the
 * value left or right. Comments never count.
 *
 * Allowed, because they read the same in both directions:
 *   - left: 50% (centring with a translate).
 *   - a declaration whose line carries a comment starting `rtl-physical:` with the reason the side is deliberate
 *     (for example prev/next arrows whose icons are not mirrored).
 * Symmetric pairs (left: 0; right: 0, margin-left/right: auto, border-left/right: none) are not allowed as pairs:
 * write inset-inline, margin-inline or border-inline instead, which say the same thing in one declaration.
 *
 * Not scanned: src/ (wp-scripts builds block CSS from it and ships an -rtl.css twin that WordPress serves on
 * right-to-left sites), build/, libs/, vendor/, node_modules/, docs/ and *.min.css (generated or third-party).
 * Not caught: four-value shorthands with unequal inline sides (margin: 0 8px 0 0) and physical inset shorthands.
 */

namespace Wbcom\CssLogical;

const PROPERTY = '(?:left|right|(?:margin|padding)-(?:left|right)|border-(?:left|right)(?:-(?:width|style|color))?|border-(?:top|bottom)-(?:left|right)-radius)';

/**
 * Findings for one stylesheet's source.
 *
 * @param string $css  Stylesheet text.
 * @param string $name Name printed in each finding.
 * @return string[] One "name:line property: value" per finding.
 */
function scan_css( $css, $name ) {
	$found = array();
	$lines = explode( "\n", $css );
	// Blank every comment (keeping newlines) so a comment never counts, but remember which lines carry the marker.
	$allowed = array();
	foreach ( $lines as $i => $line ) {
		if ( false !== strpos( $line, 'rtl-physical:' ) ) {
			$allowed[ $i ] = true;
		}
	}
	$code = preg_replace_callback(
		'#/\*.*?\*/#s',
		static function ( $m ) {
			return preg_replace( '/[^\n]/', ' ', $m[0] );
		},
		$css
	);
	foreach ( explode( "\n", $code ) as $i => $line ) {
		if ( isset( $allowed[ $i ] ) ) {
			continue;
		}
		$pattern = '/(?<![\w.#:-])(' . PROPERTY . '|text-align|float|clear)\s*:\s*([^;}]*)/i';
		if ( ! preg_match_all( $pattern, $line, $matches, PREG_SET_ORDER ) ) {
			continue;
		}
		foreach ( $matches as $m ) {
			$prop  = strtolower( $m[1] );
			$value = trim( preg_replace( '/\s*!important\s*$/i', '', $m[2] ) );
			if ( in_array( $prop, array( 'text-align', 'float', 'clear' ), true ) ) {
				if ( ! preg_match( '/^(left|right)$/i', $value ) ) {
					continue;
				}
			} elseif ( 'left' === $prop && '50%' === $value ) {
				continue;
			}
			$found[] = sprintf( '%s:%d %s: %s', $name, $i + 1, $prop, $value );
		}
	}
	return $found;
}

/**
 * Findings for every hand-written stylesheet in a plugin.
 *
 * @param string $plugin_dir Plugin root.
 * @return string[]
 */
function scan_plugin( $plugin_dir ) {
	$found = array();
	foreach ( array( 'assets', 'templates' ) as $sub ) {
		$dir = rtrim( $plugin_dir, '/' ) . '/' . $sub;
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = $file->getPathname();
			if ( '.css' !== substr( $path, -4 ) || '.min.css' === substr( $path, -8 ) ) {
				continue;
			}
			$rel   = substr( $path, strlen( rtrim( $plugin_dir, '/' ) ) + 1 );
			$found = array_merge( $found, scan_css( (string) file_get_contents( $path ), $rel ) );
		}
	}
	sort( $found );
	return $found;
}

if ( isset( $argv ) && realpath( $argv[0] ) === __FILE__ ) {
	if ( empty( $argv[1] ) || ! is_dir( $argv[1] ) ) {
		fwrite( STDERR, "Usage: php css-logical-check.php <plugin-dir>\n" );
		exit( 2 );
	}
	$found = scan_plugin( $argv[1] );
	if ( $found ) {
		echo implode( "\n", $found ), "\n";
		exit( 1 );
	}
	exit( 0 );
}
