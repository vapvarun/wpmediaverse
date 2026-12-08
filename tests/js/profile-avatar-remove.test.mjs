// Run: node --test tests/js/profile-avatar-remove.test.mjs
//
// Removing the profile photo deletes the uploaded file (ProfileService::
// delete_avatar() calls wp_delete_attachment( $id, true )), so one click must
// only open the shared confirm dialog. The store is loaded with a stub of
// @wordpress/interactivity, so this runs in plain Node.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';

const stores = {};
const confirms = [];
const fetches = [];
const ctx = { restUrl: '/wp-json/mvs/v1/', hasCustomAvatar: true, avatarUrl: 'old.jpg' };

globalThis.__mvsStub = {
	store( ns, def = {} ) {
		stores[ ns ] = stores[ ns ] || { state: {}, actions: {} };
		Object.assign( stores[ ns ].state, def.state || {} );
		Object.assign( stores[ ns ].actions, def.actions || {} );
		return stores[ ns ];
	},
	getContext: () => ctx,
	getElement: () => ( { ref: null } ),
};
globalThis.__mvsStub.store( 'mvs/shared-ui', {
	actions: { showConfirm: ( ...args ) => confirms.push( args ) },
} );
globalThis.window = {
	mvsRest: {
		restFetch: async ( url, opts ) => {
			fetches.push( [ url, opts?.method ] );
			return { ok: true, data: { avatar_url: 'gravatar.jpg' } };
		},
	},
};

const src = ( await readFile( new URL( '../../assets/js/profile-edit.js', import.meta.url ), 'utf8' ) ).replace(
	/import\s*\{[^}]*\}\s*from\s*'@wordpress\/interactivity';/,
	'const { store, getContext, getElement } = globalThis.__mvsStub;'
);
await import( 'data:text/javascript;base64,' + Buffer.from( src ).toString( 'base64' ) );
const { actions } = stores[ 'mvs/profile-edit' ];

test( 'Remove asks first and deletes nothing until the member confirms', async () => {
	const run = actions.deleteAvatar();
	// The pre-2.8.0 action was a generator that went straight to DELETE: drive it like the runtime does.
	if ( run && typeof run.next === 'function' ) {
		await run.next().value;
	}

	assert.equal( fetches.length, 0, 'no DELETE before the member confirms' );
	assert.equal( confirms.length, 1, 'the shared confirm dialog opens' );
	assert.equal( confirms[ 0 ][ 2 ], 'Remove', 'the button names the act' );

	await confirms[ 0 ][ 1 ]();
	assert.deepEqual( fetches, [ [ '/wp-json/mvs/v1/me/avatar', 'DELETE' ] ] );
	assert.equal( ctx.hasCustomAvatar, false );
	assert.equal( ctx.avatarUrl, 'gravatar.jpg' );
} );
