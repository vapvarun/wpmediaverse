// Run: node --test tests/js/messaging-typed-text.test.mjs
//
// The messages route reads a message as HTML, so "if a<b then c" sent raw lost everything after
// the "<". The page sends what was typed as HTML and shows a stored message as text. The store is
// loaded with a stub of @wordpress/interactivity and a jsdom window, so this runs in plain Node.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { JSDOM } from 'jsdom';

const dom = new JSDOM( '<!doctype html><body></body>' );
globalThis.window = dom.window;
globalThis.document = dom.window.document;
globalThis.DOMParser = dom.window.DOMParser;

const stores = {};
const posted = [];
let reply = null; // What a GET answers; a POST echoes the message it was sent.
globalThis.__mvsStub = {
	store( ns, def = {} ) {
		stores[ ns ] = stores[ ns ] || { state: {}, actions: {} };
		Object.defineProperties( stores[ ns ].state, Object.getOwnPropertyDescriptors( def.state || {} ) );
		Object.assign( stores[ ns ].actions, def.actions || {} );
		return stores[ ns ];
	},
	getContext: () => ( {} ),
	getElement: () => ( { ref: null } ),
};
window.mvsMessagingConfig = { currentUser: { id: 2, name: 'Maya' } };
window.mvsRest = {
	restFetch: async ( url, opts = {} ) => {
		if ( ! opts.body || 'DELETE' === opts.method ) {
			return { ok: true, data: reply };
		}
		const body = JSON.parse( opts.body );
		posted.push( body );
		return { ok: true, data: { id: 9, conversation_id: 1, sender_id: 2, content: body.content, message_type: 'text' } };
	},
};

const src = ( await readFile( new URL( '../../assets/js/messaging.js', import.meta.url ), 'utf8' ) )
	.replace( /import\s*\{[^}]*\}\s*from\s*'@wordpress\/interactivity';/, 'const { store, getContext, getElement } = globalThis.__mvsStub;' )
	.replace( /import\s*\{[^}]*\}\s*from\s*'\.\/frontend\/sync-events\.js';/, 'const syncEvents = ( a ) => a;' );
await import( 'data:text/javascript;base64,' + Buffer.from( src ).toString( 'base64' ) );
const { state, actions } = stores[ 'mvs/messaging' ];

async function drive( gen ) {
	let step = gen.next();
	while ( ! step.done ) {
		let value;
		try {
			value = await step.value;
		} catch ( e ) {
			step = gen.throw( e );
			continue;
		}
		step = gen.next( value );
	}
}

test( 'a message with < and & is sent as HTML and shown exactly as typed', async () => {
	state.activeConversationId = 1;
	state.conversations = [ { id: 1 } ];
	state.messages = [];
	state.composerText = 'if a<b then c & R&D';

	await drive( actions.sendMessage() );

	assert.equal( posted[ 0 ].content, 'if a&lt;b then c &amp; R&amp;D' );
	assert.equal( state.messages.at( -1 ).text, 'if a<b then c & R&D' );
} );

test( 'a loaded thread, its quote and the sidebar preview read as text, once', async () => {
	reply = [
		{ id: 3, conversation_id: 1, sender_id: 3, message_type: 'text', content: 'literal &amp;lt; stays &lt;3 &lt;script&gt;x&lt;/script&gt;', parent_preview: { content: 'Q&amp;A &lt;3' } },
	];
	state.activeConversationId = 1;
	await drive( actions.loadMessages() );
	const msg = state.messages[ 0 ];
	assert.equal( msg.text, 'literal &lt; stays <3 <script>x</script>' );
	assert.equal( msg.parentText, 'Q&A <3' );
	assert.equal( msg.content, reply[ 0 ].content, 'the stored HTML is kept, so a second pass cannot decode it again' );

	reply = [ { id: 1, type: 'direct', participants: [], last_message_preview: 'x&lt;y &amp; y&lt;z' } ];
	await drive( actions.loadConversations() );
	assert.equal( state.conversations[ 0 ].last_message_preview, 'x<y & y<z' );
} );

test( 'unsending a quoted message empties the quote in a reply at once', async () => {
	reply = [
		{ id: 5, conversation_id: 1, sender_id: 3, message_type: 'text', content: 'secret &lt;3' },
		{ id: 6, conversation_id: 1, sender_id: 2, message_type: 'text', content: 'ok', parent_preview: { id: 5, content: 'secret &lt;3' } },
	];
	state.activeConversationId = 1;
	await drive( actions.loadMessages() );
	assert.equal( state.messages[ 1 ].parentText, 'secret <3' );

	reply = { success: true };
	await drive( actions.unsendMessageNow( 5 ) );
	assert.equal( state.messages[ 1 ].parentText, 'This message was deleted' );
} );
