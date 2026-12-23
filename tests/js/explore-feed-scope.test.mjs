// Run: node --test tests/js/explore-feed-scope.test.mjs
// Two Explore Feed blocks on one page: a type button and Load More act on their own block's grid only.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

let currentRef = null;
let currentCtx = null;
let registered = null;
globalThis.__iapi = {
	store: ( ns, def ) => {
		if ( def ) {
			registered = def;
		}
		return def || { actions: { showToast() {} } };
	},
	getContext: () => currentCtx,
	getElement: () => ( { ref: currentRef } ),
};

const src = readFileSync( new URL( '../../src/blocks/explore-feed/view.js', import.meta.url ), 'utf8' )
	.replace( /import \{ store, getContext, getElement \} from '@wordpress\/interactivity';/, 'const { store, getContext, getElement } = globalThis.__iapi;' )
	.replace( /import \{ syncEvents \} from [^;]+;/, 'const syncEvents = ( a ) => a;' )
	.replace( /import \{ plainText \} from [^;]+;/, 'const plainText = ( s ) => String( s ?? "" );' );

// Minimal DOM: enough for the card builder and the grid lookups.
const el = () => ( {
	children: [],
	style: { setProperty() {} },
	setAttribute() {},
	appendChild( c ) {
		this.children.push( c );
	},
	replaceChildren() {
		this.children = [];
	},
} );
globalThis.document = {
	createElement: el,
	querySelector: () => {
		throw new Error( 'document-wide lookup' );
	},
};
const block = () => {
	const grid = el();
	grid.children.push( el() );
	const root = { querySelector: ( sel ) => ( '.mvs-media-grid' === sel ? grid : null ) };
	const button = { closest: ( sel ) => ( '.mvs-explore-feed-block' === sel ? root : null ) };
	return { grid, button, ctx: { restUrl: 'http://x/wp-json/mvs/v1/media', page: 1, perPage: 4, filter: '', search: '', hasMore: true, loading: false, typeEmpty: false } };
};

// A type button's context: the IA proxy writes inherited keys to the block context.
const buttonCtx = ( blockCtx, filterValue ) => {
	const own = Object.assign( Object.create( blockCtx ), { filterValue } );
	return new Proxy( own, { set: ( t, k, v ) => ( ( k in blockCtx ? blockCtx : t )[ k ] = v, true ) } );
};

const urls = [];
// A video request matches nothing; everything else returns two images.
globalThis.window = {
	mvsRest: {
		restFetch: async ( url ) => {
			urls.push( url );
			const data = /media_type=video/.test( url ) ? [] : [ { id: 1, title: 't', media_type: 'image' }, { id: 2, title: 'u', media_type: 'image' } ];
			return { ok: true, data, headers: { get: () => '3' } };
		},
	},
};

await import( 'data:text/javascript,' + encodeURIComponent( src ) );
const { actions } = registered;

test( 'Load More fills the block whose button was pressed', async () => {
	const a = block();
	const b = block();
	currentRef = b.button;
	currentCtx = b.ctx;
	await actions.loadMore();
	assert.equal( a.grid.children.length, 1 );
	assert.equal( b.grid.children.length, 3 );
	assert.equal( b.ctx.page, 2 );
} );

test( 'a type button replaces its own block grid with page 1 of that type', async () => {
	const a = block();
	const b = block();
	b.ctx.page = 3;
	currentRef = a.button;
	currentCtx = buttonCtx( a.ctx, 'image' );
	await actions.setFilter();
	assert.equal( a.ctx.filter, 'image' );
	assert.equal( a.ctx.page, 1 );
	assert.match( urls.at( -1 ), /media_type=image/ );
	assert.match( urls.at( -1 ), /page=1/ );
	assert.equal( a.grid.children.length, 2 );
	assert.equal( b.grid.children.length, 1 );
	assert.equal( b.ctx.page, 3 );
} );

test( 'Load More sends the search as s, the parameter the API reads', async () => {
	const a = block();
	a.ctx.search = 'sun';
	currentRef = a.button;
	currentCtx = a.ctx;
	await actions.loadMore();
	const url = new URL( urls.at( -1 ) );
	assert.equal( url.searchParams.get( 's' ), 'sun' );
	assert.equal( url.searchParams.get( 'search' ), null );
} );

test( 'a type with no media shows the empty panel and All brings the grid back', async () => {
	const a = block();
	currentRef = a.button;
	currentCtx = buttonCtx( a.ctx, 'video' );
	await actions.setFilter();
	assert.equal( a.ctx.typeEmpty, true );
	assert.equal( a.grid.children.length, 0 );

	currentCtx = buttonCtx( a.ctx, '' );
	await actions.setFilter();
	assert.equal( a.ctx.typeEmpty, false );
	assert.equal( a.grid.children.length, 2 );
} );
