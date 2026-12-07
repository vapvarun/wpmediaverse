<?php
// phpcs:ignoreFile -- dev CLI gate shared by Free and Pro; never loaded by the plugin at runtime.
/**
 * Hook contract gate: every MediaVerse hook is fired one way and documented once.
 *
 * Kept with hook-contract-check.test.php (copy both together). Free runs it as coding Rule 14, Pro as Rule 12,
 * and bin/hooks-reference.php reuses scan() to write the docs quick reference.
 *
 * Usage: php hook-contract-check.php <plugin-dir> [plugin-dir ...]
 *   Scans every given plugin together (pass Free and Pro: a hook fired in both is one contract).
 *   Prints one line per finding and exits 1 when there is any; prints nothing and exits 0 otherwise.
 *
 * A hook is any do_action / apply_filters (plus the _ref_array and _deprecated forms) whose name starts mvs_ or
 * wpmediaverse_. Read from PHP tokens, so a hook name in a comment or a string never counts. Rules:
 *   1. args:     every call site of a hook passes the same number of arguments (after the name), and it is fired
 *                as the same kind (action or filter) everywhere. A callback written for one site must not get an
 *                ArgumentCountError at another.
 *   2. docblock: every call site has a docblock just before it (nothing but whitespace, comments and code without
 *                `;`, `{` or `}` between). It is either the hook's full docblock or a pointer,
 *                "This filter|action is documented in <file>", naming a file that holds the full docblock.
 *   3. full:     each hook has exactly one full docblock; it has @since and one @param per argument.
 *   4. prefix:   a wpmediaverse_ name may only be fired through do_action_deprecated / apply_filters_deprecated
 *                (new hooks are mvs_; the old prefix lives on only as a deprecated alias).
 * Dynamic names ("mvs_x_{$y}", 'mvs_x_' . $y['slot']) are checked as their literal prefix plus a {placeholder}: the
 * last string key in the variable part, else the variable's name (mvs_x_{y}, mvs_x_{slot}).
 * A name given as a class constant (DriveContract::FILTER_DRIVE_ACCESS) is resolved through the `const X = 'mvs_...'`
 * declarations in the scanned code, matched on the constant's name, which must be unique.
 * _ref_array and _deprecated calls count the elements of their literal argument array. A _deprecated call is the
 * old name kept alive for a renamed hook: its version and replacement are in the call itself, so it needs no
 * docblock.
 *
 * Not scanned: vendor/, node_modules/, libs/, dist/, build/, tests/, bin/ and .git/ (not shipped, or generated).
 */

namespace Wbcom\HookContract;

const PREFIXES  = array( 'mvs_', 'wpmediaverse_' );
const FUNCTIONS = array(
	'do_action'                => 'action',
	'do_action_ref_array'      => 'action',
	'do_action_deprecated'     => 'action',
	'apply_filters'            => 'filter',
	'apply_filters_ref_array'  => 'filter',
	'apply_filters_deprecated' => 'filter',
);
const POINTER   = '#This (filter|action) is documented in\s+([^\s*]+)#';

/**
 * Index of the next (+1) or previous (-1) code token, skipping whitespace and comments.
 */
function step( array $t, int $i, int $dir ): ?int {
	for ( $i += $dir; $i >= 0 && $i < count( $t ); $i += $dir ) {
		if ( ! is_array( $t[ $i ] ) || ! in_array( $t[ $i ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
			return $i;
		}
	}
	return null;
}

/**
 * Split the arguments of the call whose `(` is token $open: list of token lists, and the index of the `)`.
 */
function args( array $t, int $open ): array {
	$args  = array();
	$cur   = array();
	$depth = 0;
	for ( $i = $open; $i < count( $t ); $i++ ) {
		$tok = $t[ $i ];
		$s   = is_array( $tok ) ? $tok[1] : $tok;
		if ( in_array( $s, array( '(', '[', '{' ), true ) || ( is_array( $tok ) && in_array( $tok[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			if ( $depth++ === 0 ) {
				continue;
			}
		} elseif ( in_array( $s, array( ')', ']', '}' ), true ) ) {
			if ( --$depth === 0 ) {
				break;
			}
		} elseif ( ',' === $s && 1 === $depth ) {
			$args[] = $cur;
			$cur    = array();
			continue;
		}
		$cur[] = $tok;
	}
	$args[] = $cur;
	$args   = array_values( array_filter( array_map( 'Wbcom\HookContract\code_only', $args ) ) ); // Drops a trailing comma.
	return array( $args, $i );
}

/**
 * The tokens of a list without whitespace and comments.
 */
function code_only( array $tokens ): array {
	return array_values(
		array_filter(
			$tokens,
			static function ( $tok ) {
				return ! is_array( $tok ) || ! in_array( $tok[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true );
			}
		)
	);
}

/**
 * The hook name an argument spells, a {placeholder} standing in for a variable part, or null when it is not literal.
 */
function hook_name( array $arg, array $consts = array() ): ?string {
	$first = $arg[0] ?? null;
	if ( 3 === count( $arg ) && is_array( $arg[1] ) && T_DOUBLE_COLON === $arg[1][0] && is_array( $arg[2] ) && T_STRING === $arg[2][0] ) {
		return $consts[ $arg[2][1] ] ?? null;
	}
	if ( is_array( $first ) && T_CONSTANT_ENCAPSED_STRING === $first[0] ) {
		$name = substr( $first[1], 1, -1 );
		$rest = array_slice( $arg, 1 );
	} elseif ( '"' === $first && is_array( $arg[1] ?? null ) && T_ENCAPSED_AND_WHITESPACE === $arg[1][0] ) {
		$name = $arg[1][1];
		$rest = array_slice( $arg, 2 );
	} else {
		return null;
	}
	if ( ! $rest ) {
		return $name;
	}
	$key = null;
	$var = null;
	foreach ( $rest as $tok ) {
		if ( is_array( $tok ) && T_CONSTANT_ENCAPSED_STRING === $tok[0] ) {
			$key = substr( $tok[1], 1, -1 );
		} elseif ( is_array( $tok ) && T_VARIABLE === $tok[0] && null === $var ) {
			$var = ltrim( $tok[1], '$' );
		}
	}
	return $name . '{' . ( $key ?? $var ?? 'dynamic' ) . '}';
}

/**
 * The literal string value of an argument, or null.
 */
function literal( ?array $arg ): ?string {
	return ( $arg && 1 === count( $arg ) && is_array( $arg[0] ) && T_CONSTANT_ENCAPSED_STRING === $arg[0][0] ) ? substr( $arg[0][1], 1, -1 ) : null;
}

/**
 * Number of elements in a literal array argument (array( ... ) or [ ... ]), or null.
 */
function array_count( ?array $arg ): ?int {
	if ( ! $arg ) {
		return null;
	}
	$open = 0;
	if ( is_array( $arg[0] ) && T_ARRAY === $arg[0][0] ) {
		$open = 1;
	} elseif ( '[' !== $arg[0] ) {
		return null;
	}
	list( $items, $close ) = args( $arg, $open );
	return $close === count( $arg ) - 1 ? count( $items ) : null;
}

/**
 * The docblock that belongs to the call at token $i, or null.
 */
function docblock( array $t, int $i ): ?string {
	for ( $j = $i - 1; $j >= 0; $j-- ) {
		$tok = $t[ $j ];
		if ( is_array( $tok ) && T_DOC_COMMENT === $tok[0] ) {
			return $tok[1];
		}
		$s = is_array( $tok ) ? $tok[1] : $tok;
		if ( in_array( $s, array( ';', '{', '}' ), true ) || ( is_array( $tok ) && in_array( $tok[0], array( T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML ), true ) ) ) {
			return null;
		}
		if ( is_array( $tok ) && T_STRING === $tok[0] && isset( FUNCTIONS[ $tok[1] ] ) ) {
			return null; // Another hook in the same statement owns any docblock above it.
		}
	}
	return null;
}

/**
 * Every MediaVerse hook call in one PHP source.
 *
 * @return array<int,array{name:string,kind:string,fn:string,argc:?int,doc:?string,file:string,line:int,deprecated:?array}>
 */
function scan_source( string $src, string $file, array $consts = array() ): array {
	$t     = token_get_all( $src );
	$sites = array();
	$names = array( T_STRING );
	if ( defined( 'T_NAME_FULLY_QUALIFIED' ) ) {
		$names[] = T_NAME_FULLY_QUALIFIED;
	}
	foreach ( $t as $i => $tok ) {
		if ( ! is_array( $tok ) || ! in_array( $tok[0], $names, true ) ) {
			continue;
		}
		$fn = ltrim( $tok[1], '\\' );
		if ( ! isset( FUNCTIONS[ $fn ] ) ) {
			continue;
		}
		$prev = step( $t, $i, -1 );
		if ( null !== $prev && is_array( $t[ $prev ] ) && in_array( $t[ $prev ][0], array( T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
			continue;
		}
		$open = step( $t, $i, 1 );
		if ( null === $open || '(' !== $t[ $open ] ) {
			continue;
		}
		list( $args ) = args( $t, $open );
		$name         = $args ? hook_name( $args[0], $consts ) : null;
		if ( null === $name || ! owned( $name ) ) {
			continue;
		}
		$argc    = ( false !== strpos( $fn, '_ref_array' ) || false !== strpos( $fn, '_deprecated' ) )
			? array_count( $args[1] ?? null )
			: count( $args ) - 1;
		$sites[] = array(
			'name'       => $name,
			'kind'       => FUNCTIONS[ $fn ],
			'fn'         => $fn,
			'argc'       => $argc,
			'doc'        => docblock( $t, $i ),
			'file'       => $file,
			'line'       => $tok[2],
			// [ version, replacement ] for an old name kept alive through *_deprecated().
			'deprecated' => false !== strpos( $fn, '_deprecated' ) ? array( literal( $args[2] ?? null ), literal( $args[3] ?? null ) ) : null,
		);
	}
	return $sites;
}

/**
 * Whether a hook name belongs to this plugin family.
 */
function owned( string $name ): bool {
	foreach ( PREFIXES as $prefix ) {
		if ( 0 === strpos( $name, $prefix ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Every MediaVerse hook call in the given plugin directories; file paths are relative to each plugin's parent.
 */
function scan( array $plugin_dirs ): array {
	$sites   = array();
	$sources = array();
	foreach ( $plugin_dirs as $dir ) {
		$dir = rtrim( $dir, '/' );
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		$files = array();
		foreach ( $it as $f ) {
			$rel = substr( $f->getPathname(), strlen( $dir ) + 1 );
			if ( 'php' === $f->getExtension() && ! preg_match( '#(^|/)(vendor|node_modules|libs|dist|build|tests|bin|\.git)/#', $rel ) ) {
				$files[] = $rel;
			}
		}
		sort( $files );
		foreach ( $files as $rel ) {
			$sources[ basename( $dir ) . '/' . $rel ] = (string) file_get_contents( "$dir/$rel" );
		}
	}
	$consts = constants( $sources );
	foreach ( $sources as $file => $src ) {
		$sites = array_merge( $sites, scan_source( $src, $file, $consts ) );
	}
	return $sites;
}

/**
 * Hook names declared as constants: `const NAME = 'mvs_...'` => NAME => value. A name declared twice with different
 * values is dropped, so a call through it is not guessed.
 *
 * @param array<string,string> $sources File => PHP source.
 * @return array<string,string>
 */
function constants( array $sources ): array {
	$found = array();
	foreach ( $sources as $src ) {
		$t = token_get_all( $src );
		foreach ( $t as $i => $tok ) {
			if ( ! is_array( $tok ) || T_CONST !== $tok[0] ) {
				continue;
			}
			$n  = step( $t, $i, 1 );
			$eq = null === $n ? null : step( $t, $n, 1 );
			$v  = null === $eq ? null : step( $t, $eq, 1 );
			if ( null === $v || '=' !== $t[ $eq ] || ! is_array( $t[ $n ] ) || ! is_array( $t[ $v ] ) || T_CONSTANT_ENCAPSED_STRING !== $t[ $v ][0] ) {
				continue;
			}
			$value = substr( $t[ $v ][1], 1, -1 );
			if ( owned( $value ) ) {
				$found[ $t[ $n ][1] ][ $value ] = true;
			}
		}
	}
	$out = array();
	foreach ( $found as $name => $values ) {
		if ( 1 === count( $values ) ) {
			$out[ $name ] = (string) array_key_first( $values );
		}
	}
	return $out;
}

/**
 * Whether a docblock is a "documented in" pointer; returns the file it names, or null.
 */
function pointer( ?string $doc ): ?string {
	return ( null !== $doc && preg_match( POINTER, $doc, $m ) ) ? $m[2] : null;
}

/**
 * Findings for a list of call sites, one line each.
 *
 * @return array<int,string>
 */
function check( array $sites ): array {
	$by = array();
	foreach ( $sites as $s ) {
		$by[ $s['name'] ][] = $s;
	}
	ksort( $by );
	$out = array();
	foreach ( $by as $name => $list ) {
		$where = static function ( array $s ): string {
			return $s['file'] . ':' . $s['line'];
		};

		$counts = array_unique( array_filter( array_column( $list, 'argc' ), 'is_int' ) );
		if ( count( $counts ) > 1 ) {
			$parts = array_map(
				static function ( $s ) use ( $where ) {
					return $where( $s ) . ' (' . ( $s['argc'] ?? '?' ) . ')';
				},
				$list
			);
			$out[] = "args: $name is fired with different argument counts: " . implode( ', ', $parts );
		}
		if ( count( array_unique( array_column( $list, 'kind' ) ) ) > 1 ) {
			$out[] = "args: $name is fired both as an action and as a filter";
		}

		$full = array();
		foreach ( $list as $s ) {
			if ( null !== $s['deprecated'] ) {
				continue;
			}
			if ( 0 === strpos( $name, 'wpmediaverse_' ) ) {
				$fn    = 'action' === $s['kind'] ? 'do_action_deprecated' : 'apply_filters_deprecated';
				$out[] = "prefix: {$where( $s )} fires $name; new hooks are mvs_, the old prefix may only be fired through $fn";
			}
			if ( null === $s['doc'] ) {
				$out[] = "docblock: {$where( $s )} fires $name with no docblock (add the full one, or \"This {$s['kind']} is documented in <file>\")";
				continue;
			}
			$target = pointer( $s['doc'] );
			if ( null === $target ) {
				$full[] = $s;
			}
		}
		foreach ( $list as $s ) {
			$target = pointer( $s['doc'] );
			if ( null === $target ) {
				continue;
			}
			$hit = array_filter(
				$full,
				static function ( $f ) use ( $target ) {
					return substr( $f['file'], -strlen( $target ) ) === $target;
				}
			);
			if ( ! $hit ) {
				$out[] = "docblock: {$where( $s )} says $name is documented in $target, but that file has no full docblock for it";
			}
		}
		if ( ! $full && $list && array_filter( array_column( $list, 'doc' ) ) ) {
			$out[] = "docblock: $name has only \"documented in\" pointers; one call site needs the full docblock";
		}
		if ( count( $full ) > 1 ) {
			$out[] = "docblock: $name has " . count( $full ) . ' full docblocks (' . implode( ', ', array_map( $where, $full ) ) . '); keep one, point the others at it';
		}
		foreach ( $full as $s ) {
			if ( ! preg_match( '#@since\s+\d#', $s['doc'] ) ) {
				$out[] = "docblock: {$where( $s )} documents $name without @since";
			}
			$params = preg_match_all( '#@param\s#', $s['doc'] );
			if ( null !== $s['argc'] && $params !== $s['argc'] ) {
				$out[] = "docblock: {$where( $s )} documents $name with $params @param, but passes {$s['argc']} argument(s)";
			}
		}
	}
	return $out;
}

if ( isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	$dirs = array_slice( $argv, 1 );
	if ( ! $dirs ) {
		fwrite( STDERR, "Usage: php hook-contract-check.php <plugin-dir> [plugin-dir ...]\n" );
		exit( 2 );
	}
	$findings = check( scan( $dirs ) );
	foreach ( $findings as $line ) {
		echo $line, "\n";
	}
	exit( $findings ? 1 : 0 );
}
