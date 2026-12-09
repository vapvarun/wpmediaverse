// Run: node --test tests/js/lightbox-steps.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { neighbourTile, groupStart, orderLikeGrid } from '../../src/blocks/shared-ui/lightbox-steps.js';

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

test( 'a gallery opens on the clicked photo, or at its edge when stepped into', () => {
	const items = [ { id: 11 }, { id: 12 }, { id: 13 } ];
	assert.equal( groupStart( items, 13 ), 2 );
	assert.equal( groupStart( items, 13, 'start' ), 0 );
	assert.equal( groupStart( items, 11, 'end' ), 2 );
	assert.equal( groupStart( items, 99 ), 0 );
} );

test( 'My Media lists gallery photos newest first: the lightbox follows the tiles, not the gallery order', () => {
	const gallery = [ { id: 11 }, { id: 12 }, { id: 13 } ]; // /group answers oldest first.
	const tiles = [ 1, 13, 12, 11, 3 ];
	const ordered = orderLikeGrid( gallery, tiles );
	assert.deepEqual( ordered.map( ( i ) => i.id ), [ 13, 12, 11 ] );
	assert.equal( groupStart( ordered, 13 ), 0, 'The first tile opens at 1/3.' );
	assert.equal( neighbourTile( tiles, 13, [ 11, 12, 13 ], 1 ), 3, 'After the last photo Next lands on the tile after the gallery.' );
} );

test( 'one tile per gallery (Explore) keeps the gallery order', () => {
	const gallery = [ { id: 11 }, { id: 12 }, { id: 13 } ];
	assert.deepEqual( orderLikeGrid( gallery, [ 1, 11, 3 ] ).map( ( i ) => i.id ), [ 11, 12, 13 ] );
	assert.deepEqual( orderLikeGrid( gallery, [] ).map( ( i ) => i.id ), [ 11, 12, 13 ] );
} );
