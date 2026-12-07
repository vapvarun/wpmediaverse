<?php
// phpcs:ignoreFile -- dev self-test for the shared hook contract gate.
/**
 * Self-test for hook-contract-check.php (keep beside it; copy both together).
 *
 * Run: php hook-contract-check.test.php   -> "hook contract gate: N cases pass", exit 0; a failing case exits 1.
 * Each case is a set of files (path => PHP source) and the findings the gate must report, by rule prefix.
 */

namespace Wbcom\HookContract;

require __DIR__ . '/hook-contract-check.php';

$doc  = "/**\n * Filters x.\n *\n * @since 1.0.0\n *\n * @param int \$x X.\n */\n";
$doc2 = "/**\n * Filters x.\n *\n * @since 1.0.0\n *\n * @param int \$x X.\n * @param int \$y Y.\n */\n";
$ptr  = "/** This filter is documented in a/one.php */\n";

$cases = array(
	'documented once, pointer elsewhere'    => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 1 );", 'a/two.php' => "<?php\n{$ptr}apply_filters( 'mvs_x', 2 );" ), array() ),
	'different argument counts'             => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 1 );", 'a/two.php' => "<?php\n{$ptr}apply_filters( 'mvs_x', 2, null );" ), array( 'args' => 1 ) ),
	'action in one place, filter in other'  => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 1 );", 'a/two.php' => "<?php\n/** This action is documented in a/one.php */\ndo_action( 'mvs_x', 2 );" ), array( 'args' => 1 ) ),
	'no docblock'                           => array( array( 'a/one.php' => "<?php\napply_filters( 'mvs_x', 1 );" ), array( 'docblock' => 1 ) ),
	'line comment is not a docblock'        => array( array( 'a/one.php' => "<?php\n// Filters x.\napply_filters( 'mvs_x', 1 );" ), array( 'docblock' => 1 ) ),
	'method docblock is not the hook doc'   => array( array( 'a/one.php' => "<?php\nclass A {\n{$doc}function f() {\napply_filters( 'mvs_x', 1 ); } }" ), array( 'docblock' => 1 ) ),
	'docblock above an assignment counts'   => array( array( 'a/one.php' => "<?php\n{$doc}\$v = (int) apply_filters( 'mvs_x', 1 );" ), array() ),
	'docblock inside an array counts'       => array( array( 'a/one.php' => "<?php\n\$a = array(\n'k' => 1,\n{$doc}'v' => apply_filters( 'mvs_x', 1 ),\n);" ), array() ),
	'pointer to a file without the doc'     => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 1 );", 'a/two.php' => "<?php\n/** This filter is documented in a/three.php */\napply_filters( 'mvs_x', 2 );" ), array( 'docblock' => 1 ) ),
	'only pointers'                         => array( array( 'a/two.php' => "<?php\n{$ptr}apply_filters( 'mvs_x', 2 );" ), array( 'docblock' => 2 ) ),
	'two full docblocks'                    => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 1 );", 'a/two.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 2 );" ), array( 'docblock' => 1 ) ),
	'full docblock without @since'          => array( array( 'a/one.php' => "<?php\n/**\n * Filters x.\n *\n * @param int \$x X.\n */\napply_filters( 'mvs_x', 1 );" ), array( 'docblock' => 1 ) ),
	'@param count differs from the call'    => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'mvs_x', 1, 2 );" ), array( 'docblock' => 1 ) ),
	'@param count matches two arguments'    => array( array( 'a/one.php' => "<?php\n{$doc2}apply_filters( 'mvs_x', 1, 2 );" ), array() ),
	'trailing comma is not an argument'     => array( array( 'a/one.php' => "<?php\n{$doc2}apply_filters(\n'mvs_x',\n1,\n2,\n);" ), array() ),
	'ref_array counts its array elements'   => array( array( 'a/one.php' => "<?php\n{$doc2}do_action_ref_array( 'mvs_x', array( 1, 2 ) );" ), array() ),
	'old prefix fired directly'             => array( array( 'a/one.php' => "<?php\n{$doc}apply_filters( 'wpmediaverse_x', 1 );" ), array( 'prefix' => 1 ) ),
	'old prefix through _deprecated is ok'  => array( array( 'a/one.php' => "<?php\n{$doc}\$v = apply_filters( 'mvs_x', 1 );\nif ( has_filter( 'wpmediaverse_x' ) ) { \$v = apply_filters_deprecated( 'wpmediaverse_x', array( \$v ), '2.8.0', 'mvs_x' ); }" ), array() ),
	'hook name in a comment or string'      => array( array( 'a/one.php' => "<?php\n// apply_filters( 'mvs_x', 1 );\n\$s = \"apply_filters( 'mvs_x' )\";" ), array() ),
	'method named like a hook function'     => array( array( 'a/one.php' => "<?php\n\$o->apply_filters( 'mvs_x', 1 );" ), array() ),
	'someone else\'s hook is ignored'       => array( array( 'a/one.php' => "<?php\napply_filters( 'the_content', 1 );" ), array() ),
	'second hook in one statement'          => array( array( 'a/one.php' => "<?php\n{$doc}\$v = apply_filters( 'mvs_x', 1 ) && apply_filters( 'mvs_y', 1 );" ), array( 'docblock' => 1 ) ),
);

$failed = 0;
foreach ( $cases as $label => list( $files, $want ) ) {
	$sites = array();
	foreach ( $files as $file => $src ) {
		$sites = array_merge( $sites, scan_source( $src, $file ) );
	}
	$got = array();
	foreach ( check( $sites ) as $line ) {
		$rule         = strstr( $line, ':', true );
		$got[ $rule ] = ( $got[ $rule ] ?? 0 ) + 1;
	}
	ksort( $got );
	ksort( $want );
	if ( $got !== $want ) {
		++$failed;
		echo "FAIL $label: want ", json_encode( $want ), ', got ', json_encode( $got ), "\n";
		foreach ( check( $sites ) as $line ) {
			echo "    $line\n";
		}
	}
}

// A hook name given as a class constant resolves through its declaration.
$consts = constants( array( 'a/c.php' => "<?php class C { const FILTER_X = 'mvs_x'; }" ) );
$sites  = scan_source( "<?php\napply_filters( C::FILTER_X, 1 );", 'a/one.php', $consts );
if ( array( 'mvs_x' ) !== array_column( $sites, 'name' ) || 1 !== count( check( $sites ) ) ) {
	++$failed;
	echo 'FAIL class constant name: got ', json_encode( array_column( $sites, 'name' ) ), "\n";
}

// Dynamic names keep a readable placeholder.
$names = array_column( scan_source( "<?php\n{$doc}do_action( 'mvs_render_' . \$section['renderer'], 1 );\n{$doc}apply_filters( \"mvs_page_id_{\$slot}\", 1 );", 'a/one.php' ), 'name' );
if ( array( 'mvs_render_{renderer}', 'mvs_page_id_{slot}' ) !== $names ) {
	++$failed;
	echo 'FAIL dynamic names: got ', json_encode( $names ), "\n";
}

if ( $failed ) {
	exit( 1 );
}
echo 'hook contract gate: ', count( $cases ) + 2, " cases pass\n";
