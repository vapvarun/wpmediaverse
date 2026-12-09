// Run: node --test tests/js/sync-events.test.mjs
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// The helper imports @wordpress/interactivity; stand in a withSyncEvent that marks the function, as core's does.
const src = readFileSync( new URL( '../../assets/js/frontend/sync-events.js', import.meta.url ), 'utf8' ).replace(
	/import \* as iapi from '@wordpress\/interactivity';/,
	'const iapi = { withSyncEvent: ( fn ) => { fn.sync = true; return fn; } };'
);
const { syncEvents, needsSyncEvent } = await import( 'data:text/javascript,' + encodeURIComponent( src ) );

const openSharedLightbox = ( event ) => event.preventDefault();

test( 'an action that hands its event to a helper is wrapped', () => {
	const actions = syncEvents( {
		openMediaLightbox( event ) {
			openSharedLightbox( event, 3 );
		},
		handleKeydown( e ) {
			if ( 'Tab' === e.key ) {
				dialogTrapTab( e );
			}
		},
		*navigate( event ) {
			yield actions.other( 1, event );
		},
		arrow: ( ev ) => helper( ev ),
	} );
	for ( const name of [ 'openMediaLightbox', 'handleKeydown', 'navigate', 'arrow' ] ) {
		assert.equal( actions[ name ].sync, true, name );
	}
} );

test( 'an action that cancels its event itself is wrapped', () => {
	assert.equal( needsSyncEvent( function ( event ) {
		event.preventDefault();
	} ), true );
} );

test( 'an action that only reads its event, or passes something else, stays async', () => {
	const actions = syncEvents( {
		readOnly( event ) {
			setValue( event.target.value );
		},
		passesContext( event ) {
			const ctx = getContext();
			applyToolbar( ctx );
			track( event.type );
		},
		noArgs() {
			refresh( 1 );
		},
		eventual( events ) {
			helper( events );
		},
	} );
	for ( const name of [ 'readOnly', 'passesContext', 'noArgs' ] ) {
		assert.equal( actions[ name ].sync, undefined, name );
	}
	// A parameter with another name is followed by its own name.
	assert.equal( actions.eventual.sync, true );
} );
