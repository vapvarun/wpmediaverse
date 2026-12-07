<?php
// phpcs:ignoreFile -- dev self-test for the shared logical-properties gate.
/**
 * Self-test for css-logical-check.php (keep beside it; copy both together).
 *
 * Run: php css-logical-check.test.php   -> "css logical gate: N cases pass", exit 0; a failing case exits 1.
 * Each case is a CSS snippet and the number of findings the gate must report for it.
 */

namespace Wbcom\CssLogical;

require __DIR__ . '/css-logical-check.php';

$cases = array(
	// Physical sides are caught.
	'left offset'                 => array( '.a { left: 8px; }', 1 ),
	'right offset'                => array( ".a {\n  right: 0;\n}", 1 ),
	'margin-left'                 => array( '.a { margin-left: auto; }', 1 ),
	'padding-right'               => array( '.a { padding-right: 4px !important; }', 1 ),
	'border-left accent'          => array( '.a { border-left: 4px solid red; }', 1 ),
	'border-right-color longhand' => array( '.a { border-right-color: red; }', 1 ),
	'corner radius'               => array( '.a { border-top-left-radius: 4px; }', 1 ),
	'text-align left'             => array( '.a { text-align: left; }', 1 ),
	'float right'                 => array( '.a { float: right; }', 1 ),
	'symmetric pair counts twice' => array( '.a { left: 0; right: 0; }', 2 ),
	'one-line rule, two sides'    => array( '.a { margin-left: 4px; padding-right: 2px; }', 2 ),
	'left: 50% with a unit tail'  => array( '.a { left: 50px; }', 1 ),
	// Allowed.
	'logical properties'          => array( '.a { inset-inline-start: 8px; margin-inline: auto; border-inline-start: 4px solid; }', 0 ),
	'centring left: 50%'          => array( '.a { left: 50%; transform: translateX(-50%); }', 0 ),
	'text-align start/center'     => array( '.a { text-align: start; } .b { text-align: center; }', 0 ),
	'marker on the line'          => array( ".a {\n  left: 12px; /* rtl-physical: arrows are not mirrored */\n}", 0 ),
	'marker on another line'      => array( "/* rtl-physical: x */\n.a { left: 12px; }", 1 ),
	'comment mentioning a side'   => array( "/* used margin-left:auto before */\n.a { display: flex; }", 0 ),
	'multi-line comment'          => array( "/* a\n   right: 0;\n*/ .a { top: 0; }", 0 ),
	'property suffix not a side'  => array( '.a { scroll-margin-left: 4px; background-position: left top; mask: linear-gradient(to left, #000, transparent); }', 0 ),
	'custom property'             => array( '.a { --x-left: 4px; }', 0 ),
	'class named left in a selector' => array( '.left:hover { color: red; }', 0 ),
);

$failed = 0;
foreach ( $cases as $label => $case ) {
	$got = count( scan_css( $case[0], 'case' ) );
	if ( $got !== $case[1] ) {
		++$failed;
		echo "FAIL {$label}: expected {$case[1]}, got {$got}\n";
	}
}
if ( $failed ) {
	exit( 1 );
}
echo 'css logical gate: ' . count( $cases ) . " cases pass\n";
