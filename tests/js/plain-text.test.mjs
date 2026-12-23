// Run: node --test tests/js/plain-text.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { tagSlug } from '../../assets/js/frontend/plain-text.js';

test( 'a tag of two words links by its slug, not with a space WordPress reads as "+"', () => {
	assert.equal( tagSlug( 'lake district' ), 'lake-district' );
	assert.equal( tagSlug( '  lake   district ' ), 'lake-district' );
} );

test( 'one-word and empty tags are unchanged', () => {
	assert.equal( tagSlug( 'hike' ), 'hike' );
	assert.equal( tagSlug( '' ), '' );
	assert.equal( tagSlug( undefined ), '' );
} );
