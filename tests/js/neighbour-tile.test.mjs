// Run: node --test tests/js/neighbour-tile.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { neighbourTile } from '../../src/blocks/shared-ui/neighbour-tile.js';

// A, B, a three-item post (g1 g2 g3, each its own tile as in My Media), C.
const grid = [ 1, 2, 11, 12, 13, 3 ];
const group = [ 11, 12, 13 ];

test( 'leaving a gallery by Next lands on the tile after it, whichever member was opened', () => {
	assert.equal( neighbourTile( grid, 11, group, 1 ), 3 );
	assert.equal( neighbourTile( grid, 12, group, 1 ), 3 );
	assert.equal( neighbourTile( grid, 13, group, 1 ), 3 );
} );

test( 'leaving a gallery by Previous lands on the tile before it', () => {
	assert.equal( neighbourTile( grid, 13, group, -1 ), 2 );
	assert.equal( neighbourTile( grid, 11, group, -1 ), 2 );
} );

test( 'single items step one tile, and the ends answer 0', () => {
	assert.equal( neighbourTile( grid, 2, [], 1 ), 11 );
	assert.equal( neighbourTile( grid, 3, [], 1 ), 0 );
	assert.equal( neighbourTile( grid, 1, [], -1 ), 0 );
	assert.equal( neighbourTile( [ 11, 12 ], 11, [ 11, 12 ], 1 ), 0 );
	assert.equal( neighbourTile( grid, 99, [], 1 ), 0 );
} );
