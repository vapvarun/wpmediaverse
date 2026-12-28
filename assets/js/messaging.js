/**
 * WPMediaVerse — Messaging Store (Interactivity API)
 *
 * @package WPMediaVerse
 * @since   1.1.0
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import { syncEvents } from './frontend/sync-events.js';

// The open thread's list, and whether it should follow new content.
let messagesEl = null;
let pinnedToBottom = true;

const config = window.mvsMessagingConfig || {};

// i18n — script modules can't import @wordpress/i18n and the global wp.i18n
// carries no 'wpmediaverse' catalog on the frontend, so reading it there just
// returned the English source. Instead PHP seeds mvsMessagingConfig.i18n with
// __()-translated strings keyed by their English source (gettext-style); the
// shim looks the source up, falling back to the literal. Matches how the
// Interactivity stores read wp_interactivity_state i18n.
const I18N = config.i18n || {};
const __ = ( str ) => ( Object.prototype.hasOwnProperty.call( I18N, str ) ? I18N[ str ] : str );

const REST   = config.restBase || '/wp-json/mvs/v1';
// The server returns a reaction by name; these have a vendored Fluent picture, so chat reactions look
// like media reactions on every platform. Anything else stays text.
const REACTION_PICTURES = [ 'like', 'love', 'haha', 'wow', 'sad', 'angry' ];
const emojiIcon = ( name ) => ( REACTION_PICTURES.includes( name ) && config.emojiBase ) ? config.emojiBase + name + '.svg' : '';
// A reaction's name as the picker says it; an emoji with no name is read as itself, an add-on's own as "Reaction".
const REACTION_NAMES = config.reactionNames || {};
const reactionName = ( name ) => {
	if ( Object.prototype.hasOwnProperty.call( REACTION_NAMES, name ) ) {
		return REACTION_NAMES[ name ];
	}
	return /^[\p{L}\p{N}_-]+$/u.test( name ) ? __( 'Reaction' ) : name;
};
const NONCE  = config.nonce || '';
const ME     = config.currentUser || {};
const TRANSPORT = config.transport || { type: 'polling', intervals: { active: 3000, list: 10000, background: 30000 } };
// Group DM management routes (Pro). Empty on a Free-only site — the UI hides
// "New group" and every roster management control when this is ''.
const GROUPS_REST = config.groupsRestBase || '';

// Helper: REST fetch with auth.
async function apiFetch( path, options = {} ) {
	const url = path.startsWith( 'http' ) ? path : REST + path;

	// Call sites pre-stringify JSON bodies, so restFetch() (which only
	// auto-sets Content-Type for plain-object bodies) leaves the header off.
	// Without it WordPress REST never parses the JSON body and required
	// params 400. Set it here for every string body — the single chokepoint
	// all messaging POST/PATCH calls flow through. FormData uploads bypass
	// apiFetch and must keep the browser's multipart boundary, so they are
	// unaffected.
	if ( typeof options.body === 'string' ) {
		options.headers = Object.assign(
			{ 'Content-Type': 'application/json' },
			options.headers
		);
	}

	// Fail loudly, not silently. Every caller below wraps apiFetch in a
	// "silently fail, keep existing data" catch, so a missing REST client used
	// to surface as an empty conversation list — indistinguishable from "you
	// have no conversations". That is exactly how the chat panel reported "No
	// conversations" on any page that didn't enqueue mvs-rest
	// Core\Plugin enqueues it, but keep
	// this guard so a delivery failure is diagnosable instead of
	// looking like an empty state.
	if ( ! window.mvsRest || typeof window.mvsRest.restFetch !== 'function' ) {
		throw new Error(
			'mvsRest unavailable — the mvs-rest script was not enqueued on this page.'
		);
	}

	const res = await window.mvsRest.restFetch( url, options );

	if ( res.status === 204 ) return null;
	const data = res.data;
	if ( ! res.ok ) {
		// The sentence first: some routes answer { error: 'code', message: 'sentence' }.
		const err = new Error( ( data && ( data.message || data.error ) ) || __( 'Request failed', 'wpmediaverse' ) );
		err.status = res.status;
		throw err;
	}
	return data;
}

// MySQL DATETIME ("2026-09-09 13:47:10") is UTC, but `new Date()` parses that
// shape as LOCAL time — so every comparison below was wrong by the viewer's
// offset, and the 15-minute unsend window was already spent on load for every
// user east of UTC. Stamp the Z; leave ISO-8601 strings (which carry their own
// zone) untouched. Not `created_at_gmt`: Core\Dates only adds that sibling for
// whitelisted keys, and `last_active` is not one of them.
function parseServerDate( value ) {
	if ( ! value ) return NaN;
	const s = String( value );
	return new Date(
		/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/.test( s )
			? s.replace( ' ', 'T' ) + 'Z'
			: s
	).getTime();
}

// Helper: format duration.
function formatDuration( seconds ) {
	const m = Math.floor( seconds / 60 );
	const s = Math.floor( seconds % 60 );
	return m + ':' + String( s ).padStart( 2, '0' );
}

// Date options in the site timezone PHP passes (Time Standard); an offset zone an older browser rejects falls back to its own.
const inSiteZone = ( tz, opts = {} ) => {
	try {
		return new Intl.DateTimeFormat( undefined, { timeZone: tz || undefined } ) && { ...opts, timeZone: tz || undefined };
	} catch {
		return opts;
	}
};

// Calendar-day key in the site timezone. Used only to detect day
// boundaries between adjacent messages.
function dayKey( dateStr ) {
	const d = new Date( parseServerDate( dateStr ) );
	if ( isNaN( d.getTime() ) ) return '';
	return d.toLocaleDateString( 'en-CA', inSiteZone( config.timeZone ) );
}

// "Today" / "Yesterday" / weekday within the last week / full date beyond that,
// matching how WhatsApp, Messenger and Telegram label day separators.
function dayLabel( dateStr ) {
	const d = new Date( parseServerDate( dateStr ) );
	if ( isNaN( d.getTime() ) ) return '';
	const now = new Date();
	if ( dayKey( d ) === dayKey( now ) ) return __( 'Today', 'wpmediaverse' );
	const yest = new Date( now.getTime() - 86400000 );
	if ( dayKey( d ) === dayKey( yest ) ) return __( 'Yesterday', 'wpmediaverse' );
	const ageDays = ( now - d ) / 86400000;
	if ( ageDays < 7 ) return d.toLocaleDateString( document.documentElement.lang || undefined, inSiteZone( config.timeZone, { weekday: 'long' } ) );
	return d.toLocaleDateString( document.documentElement.lang || undefined, inSiteZone( config.timeZone, { year: 'numeric', month: 'long', day: 'numeric' } ) );
}

// Time-only label for a message bubble.
function messageTimeLabel( dateStr ) {
	const d = new Date( parseServerDate( dateStr ) );
	if ( isNaN( d.getTime() ) ) return '';
	return d.toLocaleTimeString( document.documentElement.lang || undefined, inSiteZone( config.timeZone, { hour: 'numeric', minute: '2-digit' } ) );
}

// Temp ID counter for optimistic messages.
let tempIdCounter = 0;

// Bumped on every attachment upload start and on cancel; lets an in-flight
// upload detect that it was cancelled and drop its stale response.
let attachmentRequestId = 0;

// What a member typed, as the HTML the messages route reads. Sent raw, "a<b then c" is an
// unfinished tag there and everything after the "<" is dropped.
function typedHtml( text ) {
	return String( text ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
}

// A stored message as the text a reader sees ("R&amp;D" is "R&D"). The parsed document is
// inert: no script runs and nothing loads.
function messageText( html ) {
	const source = String( html == null ? '' : html ).replace( /<br\s*\/?>\n?/gi, '\n' );
	return /[<&]/.test( source ) ? new DOMParser().parseFromString( source, 'text/html' ).body.textContent : source;
}

// Derive the sidebar preview string for a single message, mirroring the
// server's MessagingService::send_message() preview rules so the frontend
// recompute (after a delete) matches what the API would have stored.
function messagePreview( msg ) {
	if ( ! msg ) return '';
	const content = messageText( msg.content ).trim();
	if ( content ) return content.slice( 0, 100 );
	switch ( msg.message_type ) {
		case 'voice':
			return __( 'Voice message' );
		case 'audio':
			return __( 'Audio' );
		case 'media_share':
			return __( 'Shared a media' );
		case 'image':
			return __( 'Photo' );
		case 'video':
			return __( 'Video' );
		case 'file':
			return __( 'File' );
		default:
			// Attachment under message_type 'text' (mobile clients / MIME
			// strings the server allow-list resets) —
			return ( msg.attachment || msg.attachment_id || msg.media_id ) ? __( 'Attachment' ) : '';
	}
}

// Unsent-message ids the poll handler has already reacted to. The poll
// re-serves an unsent row for the whole unsend window (mvs_messages has no
// updated_at to scope "unsent since last poll"), so without this the client
// would re-render and reload the sidebar on every poll tick.
const seenUnsendIds = new Set();

// onInit idempotency guards.
// The composer textarea grows with what is typed (onComposerInput sets an inline height), so when the text is
// cleared, on send, that height has to go with it or the box stays as tall as the long message was.
const resetComposerHeight = () => {
	document.querySelectorAll( '.mvs-chat-composer__input' ).forEach( ( input ) => {
		input.style.height = '';
	} );
};

// openConversationBound: ensures the mvs:open-conversation listener is added at
// most once across the page lifetime (the slide-out persists in wp_footer and
// its store is never re-mounted, but onInit can be called again by the
// Interactivity API on partial hydration).
let openConversationBound = false;

// Enrich message with pre-computed boolean flags for Interactivity API directives.
/**
 * The fields a conversation row in the list renders, worked out once.
 *
 * Every path that puts a row in the list goes through this (list load, new
 * conversation, new group, member changes); a row pushed raw showed no name
 * and a broken picture until the next reload.
 *
 * Group threads reuse otherName/otherAvatar/otherOnline: the title (or the
 * first 3 active members' names), the first active member's avatar, and no
 * online dot (presence is not a group concept).
 *
 * @param {Object} conv Conversation from the REST API.
 * @return {Object} The same object, with the row fields set.
 */
function listRow( conv ) {
	if ( 'group' === conv.type ) {
		const activeOthers = ( conv.participants || [] ).filter( p => p.status === 'active' && p.id !== ME.id );
		conv.otherName   = conv.title || activeOthers.slice( 0, 3 ).map( p => p.display_name ).filter( Boolean ).join( ', ' );
		conv.otherAvatar = activeOthers[0]?.avatar_url || '';
		conv.otherOnline = false;
		conv.isGroup     = true;
	} else {
		const other = ( conv.participants || [] ).find( p => p.id !== ME.id ) || conv.participants?.[0] || {};
		conv.otherName   = other.display_name || '';
		conv.otherAvatar = other.avatar_url || '';
		conv.otherOnline = !! other.is_online;
		conv.isGroup     = false;
	}
	conv.hasUnread = !! conv.unread_count;
	conv.isRequest = 'request_pending' === conv.participant_status;
	// The server's preview is the stored HTML with tags stripped, so "&lt;" is still an entity.
	conv.last_message_preview = messageText( conv.last_message_preview );
	return conv;
}

/**
 * Set my one reaction on a message (null takes it off), then show it at once:
 * the backend keeps one reaction per member, so adding drops me from any other.
 *
 * @param {number|string} msgId Message id.
 * @param {string|null}   emoji Reaction name, or null to remove.
 */
function* setMyReaction( msgId, emoji ) {
	const isMe = ( id ) => String( id ) === String( ME.id );
	try {
		yield apiFetch( '/messages/' + msgId + '/reactions', emoji
			? { method: 'POST', body: JSON.stringify( { emoji } ) }
			: { method: 'DELETE' }
		);

		state.messages = state.messages.map( m => {
			if ( String( m.id ) !== String( msgId ) ) return m;
			const reactions = ( m.reactions || [] ).map( r => {
				const others = r.user_ids.filter( id => ! isMe( id ) );
				return { ...r, user_ids: others, count: r.count - ( r.user_ids.length - others.length ) };
			} );
			if ( emoji ) {
				const hit = reactions.find( r => r.emoji === emoji );
				if ( hit ) {
					hit.user_ids = [ ...hit.user_ids, ME.id ];
					hit.count   += 1;
				} else {
					reactions.push( { emoji, count: 1, user_ids: [ ME.id ] } );
				}
			}
			return enrichMessage( { ...m, reactions: reactions.filter( r => r.count > 0 ) } );
		} );
	} catch ( e ) {
		// Silently fail: the next poll reconciles server truth.
	}
}

function enrichMessage( msg ) {
	// Interactivity API does NOT track underscore-prefixed properties on
	// context.item inside data-wp-each. Use plain camelCase names instead.
	msg.isSent     = msg.sender_id === ME.id || String( msg.sender_id ) === String( ME.id );
	msg.isReceived = ! msg.isSent && msg.message_type !== 'system';
	msg.isSystem   = msg.message_type === 'system';
	// Optimistic send lifecycle. Plain camelCase so Interactivity tracks them
	// inside data-wp-each (underscore-prefixed props silently don't track), and
	// so a failed send shows an error + retry instead of looking delivered.
	msg.isSending  = !! msg._sending;
	msg.isFailed   = !! msg._failed;
	msg.notSending = ! msg.isSending;
	msg.notFailed  = ! msg.isFailed;
	// A refusal (403) cannot succeed on retry: say why instead of offering Retry.
	msg.failReason     = msg.isFailed && msg._final ? ( msg._error || '' ) : '';
	msg.hideRetry      = ! msg.isFailed || !! msg._final;
	msg.hideFailReason = '' === msg.failReason;
	// Hide the delivered double-check while the message is still in flight or
	// failed (Interactivity directives can't OR, so derive it here).
	msg.hideCheck  = msg.isReceived || msg.isSending || msg.isFailed;
	// Deleted covers BOTH server flags: deleted_for_all (unsend) and
	// is_deleted (delete-for-me — get_messages still returns the row to the
	// sender, blanked). Only checking deleted_for_all left the sender's
	// reopened chat rendering a blue empty bubble.
	msg.isDeleted  = Number( msg.deleted_for_all ) === 1 || Number( msg.is_deleted ) === 1;
	msg.notDeleted = ! msg.isDeleted;
	// Normalize a deleted message before the type flags below: text type
	// (hides image/video/voice/file/media-share sections), no content, no
	// metadata — same shape the local unsend/delete transforms produce.
	if ( msg.isDeleted ) {
		msg.content      = '';
		msg.message_type = 'text';
		msg.metadata     = null;
		msg.reactions    = [];
	}
	// A message can outlive the file it carried: the media was deleted, or the
	// attachment was removed. The server then sends no attachment/media_share
	// payload and the bubble rendered an empty image or a blank file link. Show
	// it as removed instead, the way chat apps do. An optimistic send carries no
	// attachment_id yet, so it never trips this.
	const refersToFile = Number( msg.attachment_id ) > 0 || Number( msg.media_id ) > 0;
	msg.fileGone   = ! msg.isDeleted && refersToFile && ! ( msg.attachment && msg.attachment.url ) && ! msg.media_share;
	msg.noFileGone = ! msg.fileGone;
	if ( msg.fileGone ) {
		msg.message_type = 'text';
	}
	// BuddyNext and the app send a file without naming its type: draw it as what it is.
	if ( 'text' === msg.message_type && msg.attachment?.url && ! msg.isDeleted ) {
		const kind = String( msg.attachment.mime || '' ).split( '/' )[ 0 ];
		msg.message_type = [ 'image', 'video', 'audio' ].includes( kind ) ? kind : 'file';
	}
	msg.showMenu   = false;
	msg.noMenu     = true;
	// No preview: this member removed the quoted message for themselves.
	msg.hasReply   = ! msg.isDeleted && !! msg.parent_id && msg.parent_id !== '0' && !! msg.parent_preview;
	msg.noReply    = ! msg.hasReply;
	msg.hasReactions = Array.isArray( msg.reactions ) && msg.reactions.length > 0;
	msg.noReactions  = ! msg.hasReactions;
	// Attribution + toggle affordance for each reaction pill. In a 1:1 DM a
	// reaction is mine, the other person's, or both — so `mine` is the meaningful
	// "who reacted" signal, and it also decides whether tapping the pill adds or
	// removes my own reaction (removeReaction existed but was bound to nothing).
	if ( msg.hasReactions ) {
		msg.reactions = msg.reactions.map( r => {
			const ids  = Array.isArray( r.user_ids ) ? r.user_ids : [];
			const mine = ids.some( id => String( id ) === String( ME.id ) );
			// Only the `__` shim exists in this module (no _n/sprintf). In a 1:1
			// DM `mine` is the complete who-reacted signal, and it also drives the
			// tap-to-remove toggle below.
			const label = mine
				? __( 'You reacted. Tap to remove.', 'wpmediaverse' )
				: __( 'Reacted', 'wpmediaverse' );
			// messageId is carried onto the reaction so the pill — which lives
			// inside data-wp-each="reactions" where context.item is the reaction,
			// not the message — can resolve its own message. Plain camelCase: the
			// Interactivity each does not track underscore-prefixed props.
			const icon = emojiIcon( r.emoji );

			/* translators: 1: reaction name, e.g. Haha, 2: how many reacted. */
			const mineFormat = __( '%1$s, %2$s, your reaction' );
			/* translators: 1: reaction name, e.g. Haha, 2: how many reacted. */
			const otherFormat = __( '%1$s, %2$s' );
			// What a screen reader says: the reaction's name (the picker's names), its count, and whether it is mine.
			const ariaLabel = ( mine ? mineFormat : otherFormat )
				.replace( '%1$s', reactionName( r.emoji ) )
				.replace( '%2$s', String( r.count ) );
			return { ...r, mine, notMine: ! mine, reactedByLabel: label, ariaLabel, messageId: msg.id, icon, noIcon: ! icon };
		} );
	}
	msg.notText    = msg.message_type !== 'text';
	msg.notImage   = msg.message_type !== 'image';
	msg.notVideo   = msg.message_type !== 'video';
	msg.notVoice   = msg.message_type !== 'voice';
	msg.notAudio   = msg.message_type !== 'audio';
	msg.notFile    = msg.message_type !== 'file';
	msg.notMediaShare = msg.message_type !== 'media_share';
	// Every live message has a real menu button, so a keyboard reaches Reply, React, Unsend and Report.
	// Photos and videos take the tap for themselves, so theirs stays on show; on other messages it sits
	// beside the bubble and appears on hover or keyboard focus (a tap on the bubble still opens the menu).
	msg.noMoreButton = msg.isDeleted || msg.isSystem;
	msg.moreOnHover  = msg.notImage && msg.notVideo;

	// Show text content alongside attachments when both are present.
	// The shown text is its own field: content stays the stored HTML, so a re-enrich never decodes twice.
	msg.text           = messageText( msg.content );
	msg.mediaTitle     = messageText( msg.media_share?.title );
	msg.attachmentName = messageText( msg.attachment?.name );
	msg.attachmentInfo = msg.attachment?.detail || '';
	msg.hasTextContent = !! msg.text.trim();
	msg.notEdited      = msg.isDeleted || ! msg.edited_at_gmt;
	msg.noTextContent  = ! msg.hasTextContent;

	// Parse metadata if it's a JSON string.
	if ( typeof msg.metadata === 'string' && msg.metadata ) {
		try { msg.metadata = JSON.parse( msg.metadata ); } catch ( e ) { msg.metadata = null; }
	}
	if ( ! msg.metadata ) {
		msg.metadata = {};
	}

	// Ensure nested objects exist so Interactivity API bindings
	// (e.g. context.item.attachment.url) don't throw on text messages.
	if ( ! msg.attachment ) {
		msg.attachment = { url: '', thumbnail: '', name: '' };
	}
	if ( ! msg.parent_preview ) {
		msg.parent_preview = { sender: '', content: '' };
	}
	msg.parentText = messageText( msg.parent_preview.content );
	return msg;
}

/**
 * An edited message shows its new words, and so does every reply that quotes it.
 *
 * @param {Array}  messages Messages on screen.
 * @param {Object} edited   { id, content, edited_at_gmt } from the server.
 * @return {Array} Messages.
 */
function showEdited( messages, edited ) {
	return messages.map( ( m ) => {
		if ( String( m.id ) === String( edited.id ) ) {
			return enrichMessage( { ...m, content: edited.content, edited_at_gmt: edited.edited_at_gmt } );
		}
		return String( m.parent_id ) === String( edited.id )
			? enrichMessage( { ...m, parent_preview: { ...m.parent_preview, content: messageText( edited.content ).slice( 0, 100 ) } } )
			: m;
	} );
}

/**
 * A deleted or unsent message leaves the thread everywhere at once: its own
 * bubble becomes the tombstone, and every reply that quotes it loses the
 * quoted words. `flag` is the server column that changed.
 */
function hideMessage( messages, msgId, flag = 'is_deleted' ) {
	const id = String( msgId );
	return messages.map( ( m ) => {
		if ( String( m.id ) === id ) {
			return m.isDeleted ? m : enrichMessage( { ...m, [ flag ]: 1, content: '', message_type: 'text', metadata: null } );
		}
		if ( m.parent_preview && String( m.parent_preview.id ) === id && ! m.parent_preview.is_deleted ) {
			return enrichMessage( { ...m, parent_preview: { ...m.parent_preview, content: __( 'This message was deleted' ), sender: '', is_deleted: true } } );
		}
		return m;
	} );
}

const { state, actions } = store( 'mvs/messaging', {
	state: {
		conversations: [],
		activeConversationId: null,
		messages: [],
		composerText: '',
		replyingTo: null,
		editingId: 0, // The sent message whose words are in the composer.
		draftText: '', // What was being written before the edit.
		sendingMessage: false,
		totalUnread: 0,
		requestCount: 0, // pending message requests (GET /me/messages/unread-count 'requests')
		chatPanelOpen: false,
		chatView: 'list', // list, conversation, new
		activeTab: 'all', // all, unread, requests, archived
		// searchQuery drives the NEW MESSAGE member search (chat-new.php).
		// listQuery drives the conversation-LIST filter (chat-list.php). They
		// were the same field, which is why typing in "Search conversations…"
		// ran a member search and never filtered the list.
		searchQuery: '',
		listQuery: '',
		searchResults: [],
		typingUsers: [],
		isRecordingVoice: false,
		voiceDuration: 0,
		selectedAttachment: null,
		attachmentPreview: null,
		uploadingAttachment: false,
		attachmentPercent: 0,
		attachmentName: '',
		pollingSince: new Date().toISOString(),
		pollingTimer: null,
		unreadTimer: null,
		loadingConversations: false,
		loadingMessages: false,
		hasMoreMessages: true,
		contextMenuMessageId: null,
		pendingMediaShareId: null,

		// ---- Group DMs (2.6.0) ----
		// "New group" mode inside the chat-new view.
		newGroupMode: false,
		newGroupSelected: [], // [{ id, display_name, avatar_url }]
		newGroupTitle: '',
		// Roster panel (opened from the group conversation header).
		rosterOpen: false,
		editingGroupTitle: false,
		groupTitleDraft: '',
		showGroupAddPanel: false,
		groupAddQuery: '',
		groupAddResults: [],

		// Voice recording internals.
		_mediaRecorder: null,
		_audioChunks: [],
		_voiceTimer: null,
		_voiceSpeed: 1,
		_playingVoiceId: null,
		_voiceAudio: null,

		// Derived state getters.
		get hasUnread() {
			return state.totalUnread > 0;
		},

		get hasRequests() {
			return state.requestCount > 0;
		},

		get activeConversation() {
			return state.conversations.find( c => String( c.id ) === String( state.activeConversationId ) ) || null;
		},

		get otherParticipant() {
			const conv = state.activeConversation;
			if ( ! conv || ! conv.participants ) return {};
			return conv.participants.find( p => p.id !== ME.id ) || {};
		},

		get otherName() {
			return state.otherParticipant?.display_name || '';
		},

		get otherAvatar() {
			return state.otherParticipant?.avatar_url || '';
		},

		get canSend() {
			if ( state.sendingMessage ) return false;
			if ( state.isRecordingVoice ) return false;
			// Never send while an attachment upload is in flight — the message
			// would go out without its attachment_id.
			if ( state.uploadingAttachment ) return false;
			const hasText = state.composerText.trim().length > 0;
			const hasAttachment = !! state.selectedAttachment;
			return hasText || hasAttachment;
		},

		get hasAttachmentBar() {
			return !! ( state.attachmentPreview || state.uploadingAttachment || state.selectedAttachment );
		},

		get attachmentChipLabel() {
			if ( state.uploadingAttachment ) {
				// Percent sent: a large video takes a while and a bare spinner
				// looked like nothing was happening.
				return __( 'Uploading %s…' ).replace( '%s', state.attachmentName ) + ' ' + state.attachmentPercent + '%';
			}
			if ( state.selectedAttachment && ! state.attachmentPreview ) {
				return state.selectedAttachment.name || '';
			}
			return '';
		},

		get pinnedConversations() {
			return state.conversations.filter( c => c.is_pinned );
		},

		get requestConversations() {
			return state.conversations.filter( c => c.participant_status === 'request_pending' );
		},

		// What the list actually renders. Filters the loaded page by the other
		// participant's name so the search box does something; server-side tab
		// filtering still decides which conversations are loaded at all.
		get filteredConversations() {
			const q = state.listQuery.trim().toLowerCase();
			if ( ! q ) {
				return state.conversations;
			}
			return state.conversations.filter(
				c => ( c.otherName || '' ).toLowerCase().includes( q )
			);
		},

		// What the thread actually renders. Derives the time label and the
		// day-separator flag here rather than at each of the eleven places that
		// assign state.messages. The template bound created_at directly, so
		// bubbles showed a raw MySQL datetime (2026-07-08 12:27:26) and there
		// were no day separators at all. formatMessageTime()
		// already existed in this store but was never referenced by any template.
		get displayMessages() {
			let prevKey = '';
			let prevSenderId = null;
			const isGroup = state.isGroupConversation;
			return state.messages.map( m => {
				const key = dayKey( m.created_at );
				const isNewDay = key !== '' && key !== prevKey;
				if ( key ) prevKey = key;
				// Sender name above a received bubble in a group thread — only
				// when it changed from the previous message (or a day separator
				// intervened), matching WhatsApp/Telegram grouping.
				const showSenderName = isGroup && m.isReceived && ( isNewDay || String( m.sender_id ) !== String( prevSenderId ) );
				prevSenderId = m.sender_id;
				return Object.assign( {}, m, {
					timeLabel: messageTimeLabel( m.created_at ),
					dayLabel: isNewDay ? dayLabel( m.created_at ) : '',
					showDayHeader: isNewDay,
					hideDayHeader: ! isNewDay,
					showSenderName,
					hideSenderName: ! showSenderName,
				} );
			} );
		},

		get showNoListResults() {
			return ! state.loadingConversations &&
				state.conversations.length > 0 &&
				state.listQuery.trim() !== '' &&
				this.filteredConversations.length === 0;
		},

		// The bell had NO state binding at all: no data-wp-bind, no
		// data-wp-class, a hardcoded aria-label of "Mute". It rendered
		// identically muted or unmuted, so members reported it "resetting to
		// off" — it was never on. Muting itself always worked:
		// NotificationListener and the unread counter both honour is_muted.
		get isMuted() {
			const conv = state.activeConversation;
			return !! ( conv && Number( conv.is_muted ) === 1 );
		},

		get isNotMuted() {
			return ! this.isMuted;
		},

		get muteLabel() {
			return this.isMuted
				? __( 'Unmute notifications', 'wpmediaverse' )
				: __( 'Mute notifications', 'wpmediaverse' );
		},

		get isRequest() {
			const conv = state.activeConversation;
			return conv && conv.participant_status === 'request_pending';
		},

		get otherIsOnline() {
			const p = state.otherParticipant;
			return p ? p.is_online : false;
		},

		get otherLastActive() {
			const p = state.otherParticipant;
			if ( ! p || ! p.last_active ) return '';
			// is_online covers the last 120s, so an offline user was last seen
			// at least a minute ago - there is no "Active now" case.
			if ( p.is_online ) return __( 'Online' );
			// No _n() in this module, so the plural "5 minutes ago" comes from
			// Intl in the page language, inside one translatable phrase.
			const lang = document.documentElement.lang || undefined;
			const ts   = parseServerDate( p.last_active );
			const mins = Math.max( 1, Math.floor( ( Date.now() - ts ) / 60000 ) );
			if ( mins >= 10080 ) {
				return __( 'Active on %s' ).replace( '%s', new Date( ts ).toLocaleDateString( lang, inSiteZone( config.timeZone ) ) );
			}
			const rtf = new Intl.RelativeTimeFormat( lang );
			const ago = mins < 60
				? rtf.format( -mins, 'minute' )
				: ( mins < 1440 ? rtf.format( -Math.floor( mins / 60 ), 'hour' ) : rtf.format( -Math.floor( mins / 1440 ), 'day' ) );
			return __( 'Active %s' ).replace( '%s', ago );
		},

		// ---- Group DMs (2.6.0) ----
		get hasGroupsRestBase() {
			return !! GROUPS_REST;
		},

		get isGroupConversation() {
			return state.activeConversation?.type === 'group';
		},

		// Active (non-left, non-removed) participants of the active conversation,
		// excluding me — used for the group title/avatar fallback and the "New
		// group" flow, mirroring how otherParticipant works for a 1:1 thread.
		get groupActiveOthers() {
			return ( state.activeConversation?.participants || [] )
				.filter( p => p.status === 'active' && p.id !== ME.id );
		},

		// A group with no custom title falls back to the first 3 other active
		// members' names, e.g. "Ana, Ben, Cy" — same idiom as WhatsApp/Messenger.
		get groupTitle() {
			const conv = state.activeConversation;
			if ( ! conv ) return '';
			if ( conv.title ) return conv.title;
			return state.groupActiveOthers.slice( 0, 3 ).map( p => p.display_name ).filter( Boolean ).join( ', ' );
		},

		get groupAvatar() {
			return state.groupActiveOthers[0]?.avatar_url || '';
		},

		// Active participants (incl. me), with per-row flags the template can't
		// derive itself (Interactivity directives don't do === comparisons).
		get activeGroupParticipants() {
			const conv = state.activeConversation;
			if ( ! conv || ! conv.participants ) return [];
			const canManage = state.canManageGroup;
			return conv.participants
				.filter( p => p.status === 'active' )
				.map( p => ( {
					...p,
					isAdmin: p.role === 'admin',
					canRemove: canManage && p.id !== ME.id,
				} ) );
		},

		get groupMemberCount() {
			return state.activeGroupParticipants.length;
		},

		// No _n() in this module (see otherLastActive above) — a single
		// translatable phrase avoids the plural-grammar problem entirely.
		get groupMemberSubtitle() {
			return __( '%d members' ).replace( '%d', state.groupMemberCount );
		},

		get isGroupAdmin() {
			const conv = state.activeConversation;
			if ( ! conv || conv.type !== 'group' || ! conv.participants ) return false;
			const me = conv.participants.find( p => p.id === ME.id && p.status === 'active' );
			return !! ( me && 'admin' === me.role );
		},

		// Rendering (title, roster, sender names) works on Free alone. Rename /
		// add / remove / leave all call Pro's GroupController, so the controls
		// that trigger them stay hidden without Pro rather than hitting a
		// relative URL built from an empty groupsRestBase.
		get canManageGroup() {
			return state.isGroupAdmin && state.hasGroupsRestBase;
		},

		// Unify the 1:1 and group header so chat-conversation.php binds to one
		// set of properties regardless of conversation type.
		get headerAvatar() {
			return state.isGroupConversation ? state.groupAvatar : state.otherAvatar;
		},

		get headerTitle() {
			return state.isGroupConversation ? state.groupTitle : state.otherName;
		},

		get headerSubtitle() {
			return state.isGroupConversation ? state.groupMemberSubtitle : state.otherLastActive;
		},

		get headerOnline() {
			return ! state.isGroupConversation && state.otherIsOnline;
		},

		get showNewGroupToggle() {
			return state.hasGroupsRestBase && !! config.canCreateGroup && ! state.newGroupMode;
		},

		get newMessageHeaderTitle() {
			return state.newGroupMode ? __( 'New Group' ) : __( 'New Message' );
		},

		get newGroupSelectedEmpty() {
			return state.newGroupSelected.length === 0;
		},

		get canCreateGroup() {
			return state.newGroupSelected.length >= 2;
		},

		get voiceDurationFormatted() {
			return formatDuration( state.voiceDuration );
		},

		get voiceSpeedLabel() { return state._voiceSpeed + 'x'; },

		// Report shows on other people's messages when the site takes reports.
		get hideReportMessage() {
			const msg = getContext().item;
			if ( ! msg || ! msg.isReceived || msg.reported ) return true;
			try {
				return ! store( 'mvs/shared-ui' ).state.reportsEnabled;
			} catch ( e ) {
				return true;
			}
		},

		// The server says until when the words may change ('' = never).
		get hideEdit() {
			const msg = getContext().item;
			return ! msg || ! msg.edit_until_gmt || Date.now() > Date.parse( msg.edit_until_gmt );
		},

		get hideRemoveForMe() { return ! config.removeForMe; },

		get hideUnsend() {
			const ctx = getContext();
			const msg = ctx.item;
			if ( ! msg || ! msg.isSent ) return true;
			// Only allow unsend within 15 minutes.
			const created = parseServerDate( msg.created_at );
			const fifteenMin = 15 * 60 * 1000;
			return ( Date.now() - created ) > fifteenMin;
		},

		// One "for everyone" control at a time: Unsend while its window is open
		// (it also removes the file), Delete after it closes.
		get hideDeleteMessage() {
			const msg = getContext().item;
			return ! msg || ! msg.isSent || ! state.hideUnsend;
		},

		get messageDuration() {
			const ctx = getContext();
			const meta = ctx.item?.metadata;
			if ( ! meta || ! meta.duration ) return '';
			return formatDuration( Number( meta.duration ) );
		},

		// View checks (directives can't do === comparisons).
		get isViewList() { return state.chatView === 'list'; },
		get isViewConversation() { return state.chatView === 'conversation'; },
		get isViewNew() { return state.chatView === 'new'; },

		// Tab checks.
		get isTabAll() { return state.activeTab === 'all'; },
		get isTabUnread() { return state.activeTab === 'unread'; },
		get isTabRequests() { return state.activeTab === 'requests'; },
		get isTabArchived() { return state.activeTab === 'archived'; },

		// Empty state.
		get hasConversations() { return state.conversations.length > 0; },
		get noConversations() { return state.conversations.length === 0; },
		// Distinct from noConversations: only show the "no conversations" empty
		// state once loading has finished, so a slow load shows a spinner instead
		// of falsely reading "no conversations". Likewise for an empty thread.
		get showListEmpty() { return ! state.loadingConversations && state.conversations.length === 0; },
		get showThreadEmpty() { return ! state.loadingMessages && state.messages.length === 0; },

		// Reply preview.
		get replyToName() { return state.replyingTo?.sender_name || ''; },
		get replyToContent() { return state.replyingTo?.text || ''; },
		get hasReplyTo() { return !! state.replyingTo; },

		// Search state.
		get hasSearchResults() { return state.searchResults.length > 0; },
		get searchQueryShort() { return state.searchQuery.length < 2; },
		get searchQueryReady() { return state.searchQuery.length >= 2; },
		get noSearchResults() { return state.searchQuery.length >= 2 && state.searchResults.length === 0; },
	},

	actions: syncEvents( {
		// ---- Panel ----
		toggleChatPanel() {
			state.chatPanelOpen = ! state.chatPanelOpen;
			if ( state.chatPanelOpen ) {
				actions.startPolling();
				if ( state.conversations.length === 0 ) {
					actions.loadConversations();
				}
			} else {
				actions.stopPolling();
			}
		},

		closeChatPanel() {
			state.chatPanelOpen = false;
			actions.stopPolling();
		},

		/**
		 * Open panel in "new conversation" view with a media item queued to share.
		 * Called cross-store from instagram-feed: store('mvs/messaging').actions.openWithMediaShare( mediaId ).
		 *
		 * @param {number} mediaId The mvs_media post ID to share after selecting a recipient.
		 */
		openWithMediaShare( mediaId ) {
			state.pendingMediaShareId = mediaId || null;
			// Open the conversation LIST, not the compose view. Sharing is
			// almost always to someone you already talk to, and forcing compose
			// meant the control -- which is a paper-plane "Share" icon on the
			// Instagram layout -- looked like it had opened the wrong screen
			// The list still has "New message" for the rest.
			state.chatView = 'list';
			state.chatPanelOpen = true;
			actions.startPolling();
			if ( state.conversations.length === 0 ) {
				actions.loadConversations();
			}
		},

		/**
		 * Open panel and start/open a DM with a specific user.
		 * Called cross-store from profile: store('mvs/messaging').actions.openWithRecipient( userId ).
		 *
		 * @param {number} userId The user ID to message.
		 */
		*openWithRecipient( userId ) {
			if ( ! userId ) return;
			state.chatPanelOpen = true;
			actions.startPolling();

			try {
				const data = yield apiFetch( '/conversations', {
					method: 'POST',
					body: JSON.stringify( { recipient_id: userId } ),
				} );

				if ( data.conversation ) {
					const idx = state.conversations.findIndex( c => String( c.id ) === String( data.conversation.id ) );
					if ( idx >= 0 ) {
						state.conversations[ idx ] = listRow( data.conversation );
					} else {
						state.conversations.unshift( listRow( data.conversation ) );
					}

					state.activeConversationId = data.conversation.id;
					state.chatView = 'conversation';
					state.messages = [];
					state.hasMoreMessages = true;
					yield actions.loadMessages();
				}
			} catch ( e ) {
				actions.showToast( e.message || __( 'Could not open conversation.', 'wpmediaverse' ) );
			}
		},

		goBackToList() {
			state.chatView = 'list';
			state.activeConversationId = null;
			state.messages = [];
			state.typingUsers = [];
			state.replyingTo = null;
			if ( state.editingId ) actions.cancelEdit();
			state.contextMenuMessageId = null;
			// Drop a pending media share. It was only ever consumed by
			// createOrOpenConversation(), so backing out to the list left the id
			// armed and it later fired on an unrelated new conversation.
			state.pendingMediaShareId = null;
			state.rosterOpen = false;
			state.editingGroupTitle = false;
			state.showGroupAddPanel = false;
		},

		openNewConversation() {
			state.chatView = 'new';
			state.searchQuery = '';
			state.searchResults = [];
			state.newGroupMode = false;
			state.newGroupSelected = [];
			state.newGroupTitle = '';
			// Focus the recipient search once the 'new' view renders. Replaces
			// the input's autofocus attribute, which fired on every page load
			// (the chat panel ships in the DOM site-wide) and scrolled the page
			// down to the still-hidden panel before hydration.
			setTimeout( () => {
				// Scope to the New Message view. '.mvs-chat-search__input' alone
				// matches the conversation-LIST input first (it precedes
				// chat-new.php in DOM order), so this focused a hidden field and
				// the recipient box never got the caret.
				const input = document.querySelector( '.mvs-chat-new .mvs-chat-search__input' );
				if ( input ) {
					input.focus();
				}
			}, 50 );
		},

		// ---- Tabs ----
		setTab() {
			const ctx = getContext();
			if ( ctx.tab ) {
				state.activeTab = ctx.tab;
				// A filter typed for one tab should not silently hide results in
				// the next one.
				state.listQuery = '';
				actions.loadConversations();
			}
		},

		// ---- Conversations ----
		*loadConversations() {
			state.loadingConversations = true;
			try {
				const data = yield apiFetch( '/me/conversations?tab=' + state.activeTab );
				// Pre-compute other participant for each conversation (avoids array indexing in directives).
				// Group threads reuse the same otherName/otherAvatar/otherOnline
				// fields the list row already renders — title (or a fallback of
				// the first 3 active members' names), the first active other
				// member's avatar, and no online dot (presence isn't a group
				// concept). 1:1 threads are untouched below.
				state.conversations = ( data || [] ).map( listRow );
			} catch ( e ) {
				// Silently fail, keep existing data.
			}
			state.loadingConversations = false;
		},

		/**
		 * Send a queued media share into a conversation, if one is pending.
		 *
		 * Single owner of the handoff: if only createOrOpenConversation() handled
		 * it, picking an EXISTING thread from the list would drop the media silently
		 * and leave the id armed to fire later on an unrelated conversation.
		 *
		 * @param {number|string} conversationId Target conversation.
		 */
		*flushPendingMediaShare( conversationId ) {
			if ( ! state.pendingMediaShareId || ! conversationId ) {
				return;
			}
			const mediaId = state.pendingMediaShareId;
			state.pendingMediaShareId = null;
			try {
				const msg = yield apiFetch(
					'/conversations/' + conversationId + '/messages',
					{
						method: 'POST',
						body: JSON.stringify( {
							content: '',
							message_type: 'media_share',
							media_id: mediaId,
						} ),
					}
				);
				state.messages = [ ...state.messages, enrichMessage( msg ) ];
				actions.scrollToBottom();
			} catch ( shareErr ) {
				actions.showToast( __( 'Could not share media.', 'wpmediaverse' ) );
			}
		},

		*openConversation() {
			const ctx = getContext();
			const convId = ctx.convId || ctx.item?.id;
			if ( ! convId ) return;

			state.activeConversationId = convId;
			state.chatView = 'conversation';
			state.messages = [];
			state.hasMoreMessages = true;
			state.replyingTo = null;
			if ( state.editingId ) actions.cancelEdit();
			state.contextMenuMessageId = null;

			yield actions.loadMessages();
			yield actions.markRead();
			yield actions.flushPendingMediaShare( convId );
		},

		*createOrOpenConversation() {
			const ctx = getContext();
			const userId = ctx.userId || ctx.item?.id;
			if ( ! userId ) return;

			try {
				const data = yield apiFetch( '/conversations', {
					method: 'POST',
					body: JSON.stringify( { recipient_id: userId } ),
				} );

				if ( data.conversation ) {
					// Add or update in list.
					const idx = state.conversations.findIndex( c => String( c.id ) === String( data.conversation.id ) );
					if ( idx >= 0 ) {
						state.conversations[ idx ] = listRow( data.conversation );
					} else {
						state.conversations.unshift( listRow( data.conversation ) );
					}

					state.activeConversationId = data.conversation.id;
					state.chatView = 'conversation';
					state.messages = [];
					state.hasMoreMessages = true;
					yield actions.loadMessages();

					yield actions.flushPendingMediaShare( data.conversation.id );
				}
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		// The chat-new search result button is shared between the 1:1 flow and
		// "New group" mode (one button, one handler) so the two modes don't
		// duplicate the search results template.
		*onSearchResultClick() {
			if ( state.newGroupMode ) {
				actions.addNewGroupMember();
				return;
			}
			yield actions.createOrOpenConversation();
		},

		// ---- Group DMs: "New group" (chat-new) ----
		startNewGroup() {
			state.newGroupMode = true;
			state.newGroupSelected = [];
			state.newGroupTitle = '';
			state.searchQuery = '';
			state.searchResults = [];
		},

		cancelNewGroup() {
			state.newGroupMode = false;
			state.newGroupSelected = [];
			state.newGroupTitle = '';
		},

		updateNewGroupTitle() {
			const el = getElement();
			state.newGroupTitle = el.ref.value;
		},

		addNewGroupMember() {
			const ctx = getContext();
			const user = ctx.item;
			if ( ! user || ! user.id ) return;
			if ( state.newGroupSelected.some( u => String( u.id ) === String( user.id ) ) ) return;
			// Cap at 49 invitees + the creator = 50, matching GroupController::MAX_MEMBERS.
			if ( state.newGroupSelected.length >= 49 ) {
				actions.showToast( __( 'A group can have at most 50 members.' ) );
				return;
			}
			state.newGroupSelected = [ ...state.newGroupSelected, user ];
			// Clear the search so the next name can be typed straight away,
			// instead of leaving "No users found" for the person just picked.
			state.searchQuery = '';
			state.searchResults = [];
		},

		removeNewGroupMember() {
			const ctx = getContext();
			const user = ctx.item;
			if ( ! user ) return;
			state.newGroupSelected = state.newGroupSelected.filter( u => String( u.id ) !== String( user.id ) );
		},

		*createGroup() {
			if ( ! state.canCreateGroup ) return;

			try {
				const body = { participant_ids: state.newGroupSelected.map( u => u.id ) };
				const title = state.newGroupTitle.trim();
				if ( title ) {
					body.title = title;
				}

				const created = yield apiFetch( GROUPS_REST, {
					method: 'POST',
					body: JSON.stringify( body ),
				} );

				// Re-fetch via the free /conversations/{id} route — Pro's create
				// response is the minimal shape_group() shape, while the list and
				// thread views need the same object shape every other
				// conversation already uses (last_message_preview, timestamps…).
				const conv = yield apiFetch( '/conversations/' + created.id );

				const idx = state.conversations.findIndex( c => String( c.id ) === String( conv.id ) );
				if ( idx >= 0 ) {
					state.conversations[ idx ] = listRow( conv );
				} else {
					state.conversations.unshift( listRow( conv ) );
				}

				state.newGroupMode = false;
				state.newGroupSelected = [];
				state.newGroupTitle = '';
				state.activeConversationId = conv.id;
				state.chatView = 'conversation';
				state.messages = [];
				state.hasMoreMessages = true;
				yield actions.loadMessages();
			} catch ( e ) {
				actions.showToast( e.message || __( 'Could not create the group.' ) );
			}
		},

		// ---- Group DMs: roster panel (chat-conversation) ----
		openRoster() {
			state.rosterOpen = true;
			state.editingGroupTitle = false;
			state.showGroupAddPanel = false;
			state.groupAddQuery = '';
			state.groupAddResults = [];
		},

		closeRoster() {
			state.rosterOpen = false;
			state.editingGroupTitle = false;
			state.showGroupAddPanel = false;
			state.groupAddQuery = '';
			state.groupAddResults = [];
		},

		startRenameGroup() {
			state.groupTitleDraft = state.groupTitle;
			state.editingGroupTitle = true;
		},

		updateGroupTitleDraft() {
			const el = getElement();
			state.groupTitleDraft = el.ref.value;
		},

		*saveGroupTitle() {
			const convId = state.activeConversationId;
			const title = state.groupTitleDraft.trim();
			if ( ! convId || ! title ) return;

			try {
				yield apiFetch( GROUPS_REST + '/' + convId, {
					method: 'PUT',
					body: JSON.stringify( { title } ),
				} );
				const conv = actions.resolveConversation( convId );
				if ( conv ) {
					conv.title = title;
				}
				state.editingGroupTitle = false;
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		toggleGroupAddPanel() {
			state.showGroupAddPanel = ! state.showGroupAddPanel;
			state.groupAddQuery = '';
			state.groupAddResults = [];
		},

		updateGroupAddQuery() {
			const el = getElement();
			state.groupAddQuery = el.ref.value;
			clearTimeout( state._groupAddSearchTimeout );
			state._groupAddSearchTimeout = setTimeout( () => actions.searchGroupAddUsers(), 300 );
		},

		*searchGroupAddUsers() {
			const q = state.groupAddQuery.trim();
			if ( q.length < 2 ) {
				state.groupAddResults = [];
				return;
			}

			try {
				const data = yield apiFetch( '/users/search?q=' + encodeURIComponent( q ) );
				const existingIds = ( state.activeConversation?.participants || [] )
					.filter( p => p.status === 'active' )
					.map( p => String( p.id ) );
				state.groupAddResults = ( data || [] )
					.filter( u => u.id !== ME.id && ! existingIds.includes( String( u.id ) ) )
					.map( u => ( {
						...u,
						display_name: u.display_name || u.name || '',
						avatar_url: u.avatar_url || u.avatar || '',
					} ) );
			} catch ( e ) {
				state.groupAddResults = [];
			}
		},

		*addGroupMember() {
			const ctx = getContext();
			const userId = ctx.item?.id;
			const convId = state.activeConversationId;
			if ( ! userId || ! convId ) return;

			try {
				yield apiFetch( GROUPS_REST + '/' + convId + '/participants', {
					method: 'POST',
					body: JSON.stringify( { user_id: userId } ),
				} );
				const conv = yield apiFetch( '/conversations/' + convId );
				const idx = state.conversations.findIndex( c => String( c.id ) === String( convId ) );
				if ( idx >= 0 ) {
					state.conversations[ idx ] = listRow( conv );
				}
				state.groupAddResults = state.groupAddResults.filter( u => String( u.id ) !== String( userId ) );
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		// Not a generator: the confirmation callback is async on its own, the
		// same pattern every other showConfirm() caller in this plugin uses.
		removeGroupMember() {
			const ctx = getContext();
			const member = ctx.item;
			const convId = state.activeConversationId;
			if ( ! member || ! convId ) return;

			store( 'mvs/shared-ui' ).actions.showConfirm(
				__( 'Remove this member from the group?' ),
				async () => {
					try {
						await apiFetch( GROUPS_REST + '/' + convId + '/participants/' + member.id, { method: 'DELETE' } );
						const conv = await apiFetch( '/conversations/' + convId );
						const idx = state.conversations.findIndex( c => String( c.id ) === String( convId ) );
						if ( idx >= 0 ) {
							state.conversations[ idx ] = listRow( conv );
						}
					} catch ( e ) {
						actions.showToast( e.message );
					}
				},
				__( 'Remove' )
			);
		},

		leaveGroup() {
			const convId = state.activeConversationId;
			if ( ! convId ) return;

			store( 'mvs/shared-ui' ).actions.showConfirm(
				__( 'Leave this group? You will no longer receive its messages.' ),
				async () => {
					try {
						await apiFetch( GROUPS_REST + '/' + convId + '/leave', { method: 'POST' } );
						state.conversations = state.conversations.filter( c => String( c.id ) !== String( convId ) );
						state.rosterOpen = false;
						actions.goBackToList();
					} catch ( e ) {
						actions.showToast( e.message );
					}
				},
				__( 'Leave' )
			);
		},

		*acceptRequest() {
			const convId = state.activeConversationId;
			if ( ! convId ) return;

			try {
				yield apiFetch( '/conversations/' + convId + '/accept', { method: 'POST' } );
				// Update local state.
				const conv = state.activeConversation;
				if ( conv ) {
					conv.participant_status = 'active';
					conv.isRequest = false;
				}
				actions.refreshUnreadCount();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		*declineRequest() {
			const convId = state.activeConversationId;
			if ( ! convId ) return;

			try {
				yield apiFetch( '/conversations/' + convId + '/decline', { method: 'POST' } );
				state.conversations = state.conversations.filter( c => String( c.id ) !== String( convId ) );
				actions.refreshUnreadCount();
				actions.goBackToList();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		/**
		 * Re-resolve a conversation from the live list by id.
		 *
		 * loadConversations() REPLACES state.conversations wholesale on every
		 * poll tick, so an object captured before an await is detached by the
		 * time the request resolves and writing to it updates nothing the UI
		 * renders. Any optimistic write must re-resolve after the await.
		 *
		 * @param {number|string} convId Conversation id.
		 * @return {Object|null} The current object, or null if it is gone.
		 */
		resolveConversation( convId ) {
			return state.conversations.find( c => String( c.id ) === String( convId ) ) || null;
		},

		*toggleMute() {
			const convId = state.activeConversationId;
			const conv = state.activeConversation;
			if ( ! conv ) return;

			const newMuted = ! conv.is_muted;
			try {
				yield apiFetch( '/conversations/' + convId, {
					method: 'PATCH',
					body: JSON.stringify( { is_muted: newMuted } ),
				} );
				// Re-resolve: a poll landing mid-PATCH detaches `conv`.
				const fresh = actions.resolveConversation( convId );
				if ( fresh ) {
					fresh.is_muted = newMuted ? 1 : 0;
				}
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		*togglePin() {
			const convId = state.activeConversationId;
			const conv = state.activeConversation;
			if ( ! conv ) return;

			const newPinned = ! conv.is_pinned;
			try {
				yield apiFetch( '/conversations/' + convId, {
					method: 'PATCH',
					body: JSON.stringify( { is_pinned: newPinned } ),
				} );
				const fresh = actions.resolveConversation( convId );
				if ( fresh ) {
					fresh.is_pinned = newPinned ? 1 : 0;
				}
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		*archiveConversation() {
			const convId = state.activeConversationId;
			if ( ! convId ) return;

			try {
				yield apiFetch( '/conversations/' + convId, {
					method: 'PATCH',
					body: JSON.stringify( { is_archived: true } ),
				} );
				state.conversations = state.conversations.filter( c => String( c.id ) !== String( convId ) );
				actions.goBackToList();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		*deleteConversation() {
			const convId = state.activeConversationId;
			if ( ! convId ) return;

			try {
				yield apiFetch( '/conversations/' + convId, { method: 'DELETE' } );
				state.conversations = state.conversations.filter( c => String( c.id ) !== String( convId ) );
				actions.goBackToList();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		// ---- Messages ----
		*loadMessages() {
			if ( ! state.activeConversationId || state.loadingMessages ) return;

			state.loadingMessages = true;
			try {
				const data = yield apiFetch(
					'/conversations/' + state.activeConversationId + '/messages?per_page=30'
				);
				state.messages = data.map( enrichMessage );
				state.hasMoreMessages = data.length >= 30;
				actions.scrollToBottom();
			} catch ( e ) {
				// Silently fail.
			}
			state.loadingMessages = false;
		},

		*loadOlderMessages() {
			if ( ! state.activeConversationId || state.loadingMessages || ! state.hasMoreMessages ) return;
			if ( state.messages.length === 0 ) return;

			state.loadingMessages = true;
			const firstId = state.messages[0].id;
			try {
				const data = yield apiFetch(
					'/conversations/' + state.activeConversationId + '/messages?per_page=30&before=' + firstId
				);
				state.messages = [ ...data.map( enrichMessage ), ...state.messages ];
				state.hasMoreMessages = data.length >= 30;
			} catch ( e ) {
				// Silently fail.
			}
			state.loadingMessages = false;
		},

		*sendMessage() {
			if ( ! state.canSend || ! state.activeConversationId ) return;
			if ( state.editingId ) {
				yield actions.saveEdit();
				return;
			}

			state.sendingMessage = true;
			const content = typedHtml( state.composerText.trim() );
			const parentId = state.replyingTo?.id || null;

			// Build message data.
			const body = { content, message_type: 'text' };
			if ( parentId ) body.parent_id = parentId;

			if ( state.selectedAttachment ) {
				// Chat files are conversation-scoped MediaVerse media.
				body.media_id = state.selectedAttachment.id;
				body.message_type = state.selectedAttachment.type || 'file';
			}

			// Optimistic: add temp message immediately.
			const tempId = 'temp-' + ( ++tempIdCounter );
			const tempMsg = enrichMessage( {
				id: tempId,
				conversation_id: state.activeConversationId,
				sender_id: ME.id,
				sender_name: ME.name,
				sender_avatar: ME.avatar,
				content,
				message_type: body.message_type,
				created_at: new Date().toISOString(),
				reactions: [],
				is_deleted: 0,
				deleted_for_all: 0,
				parent_id: parentId,
				parent_preview: state.replyingTo ? { id: state.replyingTo.id, content: state.replyingTo.content, sender: state.replyingTo.sender_name, type: 'text' } : null,
				_sending: true,
			} );
			state.messages = [ ...state.messages, tempMsg ];
			state.composerText = '';
			resetComposerHeight();
			state.replyingTo = null;
			state.selectedAttachment = null;
			state.attachmentPreview = null;
			state.attachmentName = '';
			actions.scrollToBottom();

			try {
				const realMsg = yield apiFetch(
					'/conversations/' + state.activeConversationId + '/messages',
					{ method: 'POST', body: JSON.stringify( body ) }
				);

				// Replace temp with real message.
				state.messages = state.messages.map( m => m.id === tempId ? enrichMessage( { ...realMsg, _sending: false } ) : m );

				// Update conversation preview. Same placeholder rules as the
				// server's build_message_preview() — the raw lowercase type
				// ('image') would flash here until the next poll refetches
				// the stored preview.
				const conv = state.activeConversation;
				if ( conv ) {
					conv.last_message_preview = messagePreview( { content: content, message_type: body.message_type, attachment_id: body.attachment_id, media_id: body.media_id } );
					conv.last_activity_at = new Date().toISOString();
				}
			} catch ( e ) {
				// Mark as failed — re-enrich so isFailed/notSending recompute and
				// the bubble shows an error + retry instead of looking delivered.
				state.messages = state.messages.map( m => m.id === tempId ? enrichMessage( { ...m, _failed: true, _sending: false, _error: e.message, _final: 403 === e.status } ) : m );
				actions.showToast( e.message );
			}

			state.sendingMessage = false;
		},

		// Retry a failed optimistic send (re-uses the failed bubble's content).
		*retrySend() {
			const ctx = getContext();
			const msgId = ctx.item?.id || ctx.messageId;
			const failed = state.messages.find( m => String( m.id ) === String( msgId ) && m.isFailed );
			if ( ! failed ) return;

			state.messages = state.messages.map( m => String( m.id ) === String( msgId ) ? enrichMessage( { ...m, _failed: false, _sending: true } ) : m );

			const body = { content: failed.content || '', message_type: failed.message_type || 'text' };
			if ( failed.parent_id && failed.parent_id !== '0' ) body.parent_id = failed.parent_id;
			if ( failed.attachment && failed.attachment.id ) body.media_id = failed.attachment.id;

			try {
				const realMsg = yield apiFetch(
					'/conversations/' + state.activeConversationId + '/messages',
					{ method: 'POST', body: JSON.stringify( body ) }
				);
				state.messages = state.messages.map( m => String( m.id ) === String( msgId ) ? enrichMessage( { ...realMsg, _sending: false } ) : m );
			} catch ( e ) {
				state.messages = state.messages.map( m => String( m.id ) === String( msgId ) ? enrichMessage( { ...m, _failed: true, _sending: false, _error: e.message, _final: 403 === e.status } ) : m );
				actions.showToast( e.message );
			}
		},

		// Permanent for both people, so it asks first (shared confirm, Cancel focused).
		deleteMessage() {
			const ctx = getContext();
			const msgId = ctx.messageId || state.contextMenuMessageId;
			if ( ! msgId ) return;
			actions.hideContextMenu();
			store( 'mvs/shared-ui' ).actions.showConfirm(
				__( 'Delete this message for everyone? This cannot be undone.' ),
				() => actions.deleteMessageNow( msgId ),
				__( 'Delete' )
			);
		},

		*deleteMessageNow( msgId ) {

			// Was this the last message in the thread? If so the sidebar preview
			// needs to be recomputed from whatever remains after the delete.
			const wasLast = state.messages.length > 0
				&& String( state.messages[ state.messages.length - 1 ].id ) === String( msgId );

			try {
				yield apiFetch( '/messages/' + msgId, { method: 'DELETE' } );
				// Leave the same tombstone the server now serves to BOTH
				// participants. Filtering the row out instead meant one action had
				// two different outcomes depending on whether you reloaded: the
				// bubble vanished, then came back as "This message was deleted".
				state.messages = hideMessage( state.messages, msgId, 'is_deleted' );

				// Recompute the conversation's last-message preview so the sidebar
				// stops showing the now-deleted message. Frontend state only — the
				// /messages DELETE route contract is unchanged.
				if ( wasLast ) {
					const conv = state.activeConversation;
					if ( conv ) {
						const remaining = state.messages.filter( m => m.notDeleted );
						const last = remaining.length > 0 ? remaining[ remaining.length - 1 ] : null;
						conv.last_message_preview = last ? messagePreview( last ) : '';
						conv.last_activity_at = last ? ( last.created_at || conv.last_activity_at ) : conv.last_activity_at;
					}
				}
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		unsendMessage() {
			const ctx = getContext();
			const msgId = ctx.messageId || state.contextMenuMessageId;
			if ( ! msgId ) return;
			actions.hideContextMenu();
			store( 'mvs/shared-ui' ).actions.showConfirm(
				__( 'Unsend this message for everyone? Any attached file is deleted too.' ),
				() => actions.unsendMessageNow( msgId ),
				__( 'Unsend' )
			);
		},

		// Edit: the words go into the composer and Send saves them.
		startEdit() {
			const msg = state.messages.find( m => String( m.id ) === String( getContext().messageId || state.contextMenuMessageId ) );
			actions.hideContextMenu();
			if ( ! msg ) return;
			if ( ! state.editingId ) state.draftText = state.composerText;
			state.replyingTo = null;
			state.editingId = msg.id;
			state.composerText = msg.text;
			setTimeout( () => document.querySelector( '.mvs-chat-composer__input' )?.focus(), 50 );
		},

		cancelEdit() {
			state.editingId = 0;
			state.composerText = state.draftText;
			state.draftText = '';
			resetComposerHeight();
		},

		*saveEdit() {
			const id = state.editingId;
			state.sendingMessage = true;
			try {
				const saved = yield apiFetch( '/messages/' + id, { method: 'PATCH', body: JSON.stringify( { content: typedHtml( state.composerText.trim() ) } ) } );
				state.messages = showEdited( state.messages, saved );
				actions.cancelEdit();
				yield actions.loadConversations();
			} catch ( e ) {
				// The words stay in the composer for another try.
				actions.showToast( e.message );
			}
			state.sendingMessage = false;
		},

		// Takes a message out of your own view; everyone else keeps it.
		removeMessage() {
			const msgId = getContext().messageId || state.contextMenuMessageId;
			actions.hideContextMenu();
			if ( ! msgId ) return;
			store( 'mvs/shared-ui' ).actions.showConfirm(
				__( 'Remove this message for you? Everyone else still sees it. This cannot be undone.' ),
				() => actions.removeMessageNow( msgId ),
				__( 'Remove' )
			);
		},

		*removeMessageNow( msgId ) {
			try {
				yield apiFetch( '/messages/' + msgId + '?for=me', { method: 'DELETE' } );
				state.messages = state.messages
					.filter( m => String( m.id ) !== String( msgId ) )
					.map( m => String( m.parent_id ) === String( msgId ) ? enrichMessage( { ...m, parent_id: null, parent_preview: null } ) : m );
				yield actions.loadConversations();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		*unsendMessageNow( msgId ) {

			try {
				yield apiFetch( '/messages/' + msgId + '/unsend', { method: 'DELETE' } );
				state.messages = hideMessage( state.messages, msgId, 'deleted_for_all' );
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		*reportMessage() {
			const ctx = getContext();
			const msgId = ctx.item?.id || state.contextMenuMessageId;
			state.contextMenuMessageId = null;
			if ( ! msgId ) return;
			const filed = yield store( 'mvs/shared-ui' ).actions.promptReport( REST + '/messages/' + msgId + '/report' );
			if ( filed ) {
				state.messages = state.messages.map( m =>
					String( m.id ) === String( msgId ) ? { ...m, reported: true } : m
				);
			}
		},

		*markRead() {
			if ( ! state.activeConversationId ) return;
			try {
				yield apiFetch( '/conversations/' + state.activeConversationId + '/read', { method: 'POST' } );
				const conv = state.activeConversation;
				if ( conv ) {
					conv.unread_count = 0;
					conv.hasUnread    = false; // the list badge hides on this, not on the count
					conv.last_read_at = new Date().toISOString();
				}
				yield actions.refreshUnreadCount();
			} catch ( e ) {
				// Silently fail.
			}
		},

		// ---- Attachments ----
		openAttachmentPicker() {
			// Safari ignores click() on an input that is not in the page, so one
			// hidden picker input lives in the document and is reused per pick
			// (a cancelled pick fires no event in older browsers to clean up after).
			let input = document.getElementById( 'mvs-dm-file-picker' );
			if ( ! input ) {
				input = document.createElement( 'input' );
				input.type = 'file';
				input.id = 'mvs-dm-file-picker';
				input.hidden = true;
				// The chat types the server takes (MessagingController::allowed_attachment_types()).
				input.accept = config.attachmentAccept || 'image/*,video/*,audio/*';
				document.body.appendChild( input );
			}
			input.value = '';
			input.onchange = ( e ) => {
				const file = e.target.files[0];
				if ( ! file ) return;

				// Determine type. The accept attribute is advisory (the picker's
				// "All Files" option bypasses it), so reject what the server does not take here too.
				const accepted = String( config.attachmentAccept || '' ).split( ',' );
				let type = '';
				if ( file.type.startsWith( 'image/' ) ) type = 'image';
				else if ( file.type.startsWith( 'video/' ) ) type = 'video';
				else if ( file.type.startsWith( 'audio/' ) ) type = 'audio';
				else if ( accepted.includes( '.' + file.name.split( '.' ).pop().toLowerCase() ) ) type = 'file';

				if ( ! type ) {
					actions.showToast( __( 'This type of file cannot be sent in a message.' ) );
					return;
				}

				// Over the attachment limit: say so now, not after the whole file
				// has been sent and refused (a 60 MB video took over a minute).
				if ( config.attachmentMaxBytes && file.size > config.attachmentMaxBytes ) {
					actions.showToast( config.attachmentTooLarge || __( 'File too large.' ) );
					return;
				}

				// Preview.
				if ( type === 'image' ) {
					const reader = new FileReader();
					reader.onload = ( re ) => { state.attachmentPreview = re.target.result; };
					reader.readAsDataURL( file );
				} else {
					state.attachmentPreview = null;
				}
				state.attachmentName = file.name;

				// Upload via FormData.
				actions.uploadAttachment( file, type );
			};
			input.click();
		},

		*uploadAttachment( file, type ) {

			// Generation token: if the user cancels while the upload is in
			// flight, the stale response must not re-attach the file.
			const requestId = ++attachmentRequestId;
			state.uploadingAttachment = true;
			state.attachmentPercent = 0;

			try {
				// A video's first frame rides along as its poster, as it does on every other upload.
				const poster = 0 === String( file.type ).indexOf( 'video/' ) && window.mvsRest.captureVideoFrame
					? yield window.mvsRest.captureVideoFrame( file )
					: null;
				const res = yield window.mvsRest.uploadMedia( REST + '/messages/upload', file, { poster }, ( loaded, total ) => {
					if ( requestId === attachmentRequestId ) {
						state.attachmentPercent = total ? Math.min( 100, Math.round( ( loaded / total ) * 100 ) ) : 0;
					}
				} );
				const data = res.data;

				if ( ! res.ok ) throw new Error( ( data && data.message ) || __( 'Upload failed', 'wpmediaverse' ) );

				if ( requestId !== attachmentRequestId ) return; // Cancelled mid-flight.

				state.selectedAttachment = {
					id: data.id,
					url: data.source_url,
					type,
					name: file.name,
					size: file.size,
				};
			} catch ( e ) {
				if ( requestId !== attachmentRequestId ) return; // Cancelled mid-flight.
				state.attachmentPreview = null;
				state.attachmentName = '';
				actions.showToast( e.message );
			} finally {
				if ( requestId === attachmentRequestId ) {
					state.uploadingAttachment = false;
				}
			}
		},

		cancelAttachment() {
			attachmentRequestId++; // Invalidate any in-flight upload.
			state.uploadingAttachment = false;
			state.selectedAttachment = null;
			state.attachmentPreview = null;
			state.attachmentName = '';
		},

		// ---- Voice Recording ----
		*startVoiceRecording() {
			// navigator.mediaDevices is undefined on a non-secure origin, so
			// the getUserMedia() call below threw a TypeError BEFORE the browser
			// could show a permission prompt, and the catch swallowed it. From
			// the member's side the microphone button simply did nothing, with
			// no prompt and no error. Tell them why.
			if ( ! window.isSecureContext || ! navigator.mediaDevices || ! window.MediaRecorder ) {
				actions.showToast(
					__( 'Voice messages need a secure (https) connection.', 'wpmediaverse' )
				);
				return;
			}
			try {
				const stream = yield navigator.mediaDevices.getUserMedia( { audio: true } );
				const mimeType = MediaRecorder.isTypeSupported( 'audio/webm;codecs=opus' )
					? 'audio/webm;codecs=opus'
					: 'audio/mp4';

				const recorder = new MediaRecorder( stream, { mimeType } );
				state._audioChunks = [];
				state._mediaRecorder = recorder;
				state.isRecordingVoice = true;
				state.voiceDuration = 0;

				recorder.ondataavailable = ( e ) => {
					if ( e.data.size > 0 ) state._audioChunks.push( e.data );
				};

				recorder.start( 250 );

				// Duration timer.
				const maxDuration = 300; // 5 min.
				state._voiceTimer = setInterval( () => {
					state.voiceDuration++;
					if ( state.voiceDuration >= maxDuration ) {
						actions.stopVoiceRecording();
					}
				}, 1000 );

			} catch ( e ) {
				actions.showToast( __( 'Microphone access denied', 'wpmediaverse' ) );
			}
		},

		*stopVoiceRecording() {
			if ( ! state._mediaRecorder || state._mediaRecorder.state === 'inactive' ) return;

			const recorder = state._mediaRecorder;
			const duration = state.voiceDuration;

			return new Promise( ( resolve ) => {
				recorder.onstop = () => {
					clearInterval( state._voiceTimer );
					state.isRecordingVoice = false;

					const blob = new Blob( state._audioChunks, { type: recorder.mimeType } );
					state._audioChunks = [];

					// Stop all tracks.
					recorder.stream.getTracks().forEach( t => t.stop() );

					// Upload and send.
					actions.sendVoiceMessage( blob, duration, recorder.mimeType );
					resolve();
				};
				recorder.stop();
			} );
		},

		cancelVoiceRecording() {
			if ( state._mediaRecorder && state._mediaRecorder.state !== 'inactive' ) {
				state._mediaRecorder.stream.getTracks().forEach( t => t.stop() );
				state._mediaRecorder.stop();
			}
			clearInterval( state._voiceTimer );
			state.isRecordingVoice = false;
			state.voiceDuration = 0;
			state._audioChunks = [];
		},

		*sendVoiceMessage( blob, duration, mimeType ) {
			const ext = mimeType.includes( 'webm' ) ? '.webm' : '.mp4';
			const file = new File( [ blob ], 'voice' + ext, { type: mimeType } );

			try {
				const res = yield window.mvsRest.uploadMedia( REST + '/messages/upload', file, {} );
				const data = res.data;
				if ( ! res.ok ) throw new Error( ( data && data.message ) || __( 'Upload failed', 'wpmediaverse' ) );

				// Send message.
				const msg = yield apiFetch(
					'/conversations/' + state.activeConversationId + '/messages',
					{
						method: 'POST',
						body: JSON.stringify( {
							content: '',
							message_type: 'voice',
							media_id: data.id,
							metadata: { duration },
						} ),
					}
				);

				state.messages = [ ...state.messages, enrichMessage( msg ) ];
				actions.scrollToBottom();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		toggleVoicePlayback( event ) {
			event.stopPropagation();
			const ctx = getContext();
			const msgId = ctx.item?.id;

			if ( state._playingVoiceId === msgId && state._voiceAudio ) {
				if ( state._voiceAudio.paused ) {
					state._voiceAudio.play().catch( () => {} );
				} else {
					state._voiceAudio.pause();
				}
				return;
			}

			// Stop current playback.
			if ( state._voiceAudio ) {
				state._voiceAudio.pause();
				state._voiceAudio = null;
				state._playingVoiceId = null;
			}

			const msg = state.messages.find( m => String( m.id ) === String( msgId ) );
			if ( ! msg || ! msg.attachment || ! msg.attachment.url ) return;

			// Use <audio> element — works for both audio/* and video/webm with audio tracks.
			const audio = document.createElement( 'audio' );
			audio.src = msg.attachment.url;
			audio.preload = 'auto';
			audio.playbackRate = state._voiceSpeed;

			state._voiceAudio = audio;
			state._playingVoiceId = msgId;

			audio.play().catch( ( err ) => {
				console.error( 'Voice playback failed:', err, msg.attachment.url );
				state._playingVoiceId = null;
				state._voiceAudio = null;
			} );

			audio.onended = () => {
				state._playingVoiceId = null;
				state._voiceAudio = null;
			};
		},

		setVoiceSpeed( event ) {
			event.stopPropagation();
			const speeds = [ 1, 1.5, 2 ];
			const idx = speeds.indexOf( state._voiceSpeed );
			state._voiceSpeed = speeds[ ( idx + 1 ) % speeds.length ];
			if ( state._voiceAudio ) {
				state._voiceAudio.playbackRate = state._voiceSpeed;
			}
		},

		// ---- Media Share ----
		*sendMediaShare() {
			const ctx = getContext();
			const mediaId = ctx.mediaId;
			if ( ! mediaId || ! state.activeConversationId ) return;

			try {
				const msg = yield apiFetch(
					'/conversations/' + state.activeConversationId + '/messages',
					{
						method: 'POST',
						body: JSON.stringify( {
							content: '',
							message_type: 'media_share',
							media_id: mediaId,
						} ),
					}
				);
				state.messages = [ ...state.messages, enrichMessage( msg ) ];
				actions.scrollToBottom();
			} catch ( e ) {
				actions.showToast( e.message );
			}
		},

		// ---- Reactions ----
		// The image link opens the file; keep the click from opening the menu.
		openChatImage( event ) {
			event.stopPropagation();
		},

		showContextMenu( event ) {
			event.preventDefault();
			event.stopPropagation();
			const ctx = getContext();
			const msgId = ctx.item?.id;
			if ( ! msgId ) return;

			// Toggle: if already open on this message, close it.
			if ( state.contextMenuMessageId === msgId ) {
				state.messages.forEach( m => { m.showMenu = false; m.noMenu = true; } );
				state.contextMenuMessageId = null;
				return;
			}

			// Clear previous menu.
			state.messages.forEach( m => { m.showMenu = false; m.noMenu = true; } );

			// Show menu on this message.
			const msg = state.messages.find( m => String( m.id ) === String( msgId ) );
			// A deleted message or a system note ("X added Y") has nothing to react to, reply to, report or unsend.
			if ( msg && ( msg.isDeleted || msg.isSystem ) ) {
				state.contextMenuMessageId = null;
				return;
			}
			if ( msg ) {
				msg.showMenu = true;
				msg.noMenu = false;
				state.contextMenuMessageId = msgId;
			}
		},

		hideContextMenu() {
			state.messages.forEach( m => { m.showMenu = false; m.noMenu = true; } );
			state.contextMenuMessageId = null;
		},

		// The message menu: the reaction you already gave takes it off, another one replaces it.
		*addReaction() {
			const ctx   = getContext();
			const msgId = ctx.messageId || state.contextMenuMessageId;
			const emoji = ctx.emoji;
			state.contextMenuMessageId = null;
			state.messages.forEach( m => { m.showMenu = false; m.noMenu = true; } );
			if ( ! msgId || ! emoji ) return;
			const msg  = state.messages.find( m => String( m.id ) === String( msgId ) );
			const mine = ( msg?.reactions || [] ).find( r => r.user_ids.some( id => String( id ) === String( ME.id ) ) );
			yield* setMyReaction( msgId, mine && mine.emoji === emoji ? null : emoji );
		},

		// Tapping a reaction pill toggles MY reaction: remove it if it is already
		// mine, otherwise add it. The pill's context.item IS the reaction (it sits
		// inside data-wp-each="reactions"), so the message id comes from the
		// reaction's carried messageId, not ctx.messageId (which is only set while
		// the context menu is open).
		*toggleReaction() {
			const reaction = getContext().item || {};
			if ( ! reaction.messageId || ! reaction.emoji ) return;
			yield* setMyReaction( reaction.messageId, reaction.mine ? null : reaction.emoji );
		},

		// ---- Reply ----
		setReplyTo() {
			if ( state.editingId ) actions.cancelEdit();
			const ctx = getContext();
			// Reply is triggered from the message context menu, which records the
			// target in state.contextMenuMessageId — ctx.messageId is not set on
			// that path. Use the same fallback as deleteMessage/unsendMessage so
			// the lookup resolves and replyingTo is actually set.
			const msgId = ctx.messageId || state.contextMenuMessageId;
			const msg = state.messages.find( m => String( m.id ) === String( msgId ) );
			if ( msg ) {
				state.replyingTo = msg;
				state.contextMenuMessageId = null;
				// Focus composer.
				setTimeout( () => {
					const input = document.querySelector( '.mvs-chat-composer__input' );
					if ( input ) input.focus();
				}, 50 );
			}
		},

		clearReply() {
			state.replyingTo = null;
		},

		// ---- Typing ----
		onComposerInput() {
			const el = getElement();
			state.composerText = el.ref.value;

			// Auto-resize textarea.
			el.ref.style.height = 'auto';
			el.ref.style.height = Math.min( el.ref.scrollHeight, 120 ) + 'px';

			// Send typing indicator (debounced).
			if ( state.activeConversationId ) {
				if ( ! state._typingTimeout ) {
					apiFetch( '/conversations/' + state.activeConversationId + '/typing', { method: 'POST' } ).catch( () => {} );
				}
				clearTimeout( state._typingTimeout );
				state._typingTimeout = setTimeout( () => { state._typingTimeout = null; }, 3000 );
			}
		},

		handleComposerKeydown( event ) {
			if ( event.key === 'Escape' && state.editingId ) {
				event.stopPropagation(); // Leave the edit, not the whole panel.
				actions.cancelEdit();
				return;
			}
			if ( event.key === 'Enter' && ! event.shiftKey ) {
				event.preventDefault();
				actions.sendMessage();
			}
		},

		// ---- Search ----
		*searchUsers() {
			const q = state.searchQuery.trim();
			if ( q.length < 2 ) {
				state.searchResults = [];
				return;
			}

			try {
				const data = yield apiFetch(
					REST + '/users/search?q=' + encodeURIComponent( q )
				);
				// Free's UserController returns `name` and `avatar`; normalize for template consistency.
				state.searchResults = ( data || [] ).filter( u => u.id !== ME.id ).map( u => {
					u.display_name = u.display_name || u.name || '';
					u.avatar_url = u.avatar_url || u.avatar || '';
					return u;
				} );
			} catch ( e ) {
				state.searchResults = [];
			}
		},

		// New Message view: debounced MEMBER search.
		updateSearchQuery() {
			const el = getElement();
			state.searchQuery = el.ref.value;
			// Debounced search.
			clearTimeout( state._searchTimeout );
			state._searchTimeout = setTimeout( () => actions.searchUsers(), 300 );
		},

		// Conversation list: filter the loaded conversations. Deliberately not
		// debounced and not a network call — it is a local filter over a page
		// that is already in memory, so it should feel instant. The list input
		// does not call updateSearchQuery(): it searches MEMBERS and renders
		// its results only in the hidden New Message view, so the list itself
		// would never change.
		updateListQuery() {
			const el = getElement();
			state.listQuery = el.ref.value;
		},

		// ---- Polling ----
		startPolling() {
			actions.stopPolling();
			state.pollingSince = new Date().toISOString();

			const interval = state.chatView === 'conversation'
				? TRANSPORT.intervals.active
				: ( state.chatPanelOpen ? TRANSPORT.intervals.list : TRANSPORT.intervals.background );

			state.pollingTimer = setInterval( () => actions.pollForUpdates(), interval );

			// Unread count polling (always).
			state.unreadTimer = setInterval( () => actions.refreshUnreadCount(), TRANSPORT.intervals.background );

			// Visibility change.
			document.addEventListener( 'visibilitychange', actions.handleVisibilityChange );
		},

		stopPolling() {
			if ( state.pollingTimer ) {
				clearInterval( state.pollingTimer );
				state.pollingTimer = null;
			}
			if ( state.unreadTimer ) {
				clearInterval( state.unreadTimer );
				state.unreadTimer = null;
			}
			document.removeEventListener( 'visibilitychange', actions.handleVisibilityChange );
		},

		*pollForUpdates() {
			if ( document.hidden ) return;

			try {
				const params = new URLSearchParams( { since: state.pollingSince } );
				if ( state.activeConversationId ) {
					params.set( 'conversation_id', state.activeConversationId );
				}

				const data = yield apiFetch( '/messages/poll?' + params.toString() );

				// Update since.
				if ( data.server_time ) {
					state.pollingSince = data.server_time;
				}

				// New messages.
				if ( data.messages && data.messages.length > 0 ) {
					let appended = false;
					let changed  = false;
					for ( const rawMsg of data.messages ) {
						const msg      = enrichMessage( rawMsg );
						const inActive = String( msg.conversation_id ) === String( state.activeConversationId );

						if ( msg.isDeleted ) {
							// Unsent message. The poll re-serves it for the whole
							// unsend window (no updated_at column to scope it), so
							// dedupe via seenUnsendIds: react to each unsend ONCE,
							// so "Unsend for everyone" reaches other participants without a refresh.
							if ( ! seenUnsendIds.has( String( msg.id ) ) ) {
								seenUnsendIds.add( String( msg.id ) );
								changed = true;
							}
							if ( inActive ) {
								// Update the rendered bubble and any quote of it in place.
								// Never ADD a deleted message that isn't in the DOM.
								state.messages = hideMessage( state.messages, msg.id, 'deleted_for_all' );
							}
						} else if ( inActive ) {
							const exists = state.messages.some( m => String( m.id ) === String( msg.id ) );
							if ( ! exists ) {
								state.messages = [ ...state.messages, msg ];
								appended = true;
								changed  = true;
							} else if ( msg.edited_at_gmt ) {
								state.messages = showEdited( state.messages, msg );
							}
						} else {
							// New message in another conversation — refresh the
							// sidebar so its preview/unread state updates.
							changed = true;
						}
					}
					if ( appended ) {
						actions.scrollToBottom();
					}

					// Refresh conversation list — but not for the re-served
					// unsent rows the poll repeats for the unsend window.
					if ( changed ) {
						yield actions.loadConversations();
					}
				}

				// Reactions on already-delivered messages. A reaction never moves
				// created_at, so it does not arrive in data.messages above — the
				// server sends it separately, or the other participant's reaction
				// only appeared after a full reload. Re-enrich
				// just the affected message with the server's fresh reaction set.
				if ( Array.isArray( data.reaction_updates ) && data.reaction_updates.length > 0 ) {
					// A deleted or edited message changes its conversation's row, open or not. The poll repeats a change: act once.
					const stale = data.reaction_updates.filter( ( u ) => {
						const key = u.id + ':' + ( u.deleted ? 'deleted' : u.edited_at_gmt || '' );
						return ( u.deleted || u.edited_at_gmt ) && ! seenUnsendIds.has( key ) && seenUnsendIds.add( key );
					} );
					if ( stale.length ) {
						yield actions.loadConversations();
					}
					for ( const u of data.reaction_updates ) {
						if ( String( u.conversation_id ) !== String( state.activeConversationId ) ) {
							continue;
						}
						if ( u.deleted ) {
							state.messages = hideMessage( state.messages, u.id, 'is_deleted' );
							continue;
						}
						if ( u.edited_at_gmt ) {
							state.messages = showEdited( state.messages, u );
						}
						state.messages = state.messages.map( m =>
							String( m.id ) === String( u.id )
								? enrichMessage( { ...m, reactions: u.reactions } )
								: m
						);
					}
				}

				// Typing indicators.
				state.typingUsers = data.typing || [];

			} catch ( e ) {
				// Silently fail.
			}
		},

		handleVisibilityChange() {
			if ( document.hidden ) {
				actions.stopPolling();
			} else {
				actions.startPolling();
				actions.refreshUnreadCount();
			}
		},

		*refreshUnreadCount() {
			try {
				const data = yield apiFetch( '/me/messages/unread-count' );
				const unread = data.unread || 0;
				const requests = data.requests || 0;
				const changed = unread !== state.totalUnread || requests !== state.requestCount;
				state.totalUnread = unread;
				state.requestCount = requests;
				// A host page (BuddyNext's nav badge) keeps its own count in step with the chat's.
				if ( changed && window.mvsEmit ) {
					window.mvsEmit( 'unread-changed', { unread, requests } );
				}
			} catch ( e ) {
				// Silently fail.
			}
		},

		// ---- Helpers ----
		scrollToBottom() {
			setTimeout( () => {
				const container = messagesEl && messagesEl.isConnected ? messagesEl : document.querySelector( '.mvs-chat-messages' );
				if ( container ) {
					pinnedToBottom = true;
					container.scrollTop = container.scrollHeight;
				}
			}, 50 );
		},

		// Every messaging toast today reports a failure (a caught API error, a
		// refused file type, a denied or unavailable microphone), so the default
		// is 'error': the shared store defaults to 'success', so a failure with no
		// type would render in success green. Pass a type
		// for anything that is not an error.
		showToast( message, type = 'error' ) {
			// Use shared UI toast if available.
			try {
				const sharedStore = store( 'mvs/shared-ui' );
				if ( sharedStore && sharedStore.actions.showToast ) {
					sharedStore.actions.showToast( message, type );
					return;
				}
			} catch ( e ) {
				// Fallback: no shared UI store.
			}
			console.warn( '[MVS Messaging]', message );
		},

		// Format time for display (used in templates via derived state).
		formatMessageTime( dateStr ) {
			if ( ! dateStr ) return '';
			const d = new Date( parseServerDate( dateStr ) );
			return d.toLocaleTimeString( document.documentElement.lang || undefined, inSiteZone( config.timeZone, { hour: '2-digit', minute: '2-digit' } ) );
		},
	} ),

	callbacks: {
		// Auto-scroll on mount.
		onMessagesMount() {
			// Videos and images get their height after the first scroll, which left
			// the newest message below the fold. Stay at the
			// bottom while media loads, unless the member has scrolled up.
			const { ref } = getElement();
			messagesEl = ref;
			if ( ref && ! ref.dataset.mvsPinBound ) {
				ref.dataset.mvsPinBound = '1';
				ref.addEventListener( 'scroll', () => {
					pinnedToBottom = ref.scrollHeight - ref.clientHeight - ref.scrollTop < 48;
				}, { passive: true } );
				const keepPinned = () => {
					if ( pinnedToBottom ) {
						ref.scrollTop = ref.scrollHeight;
					}
				};
				// load / loadedmetadata do not bubble; capture sees every bubble's media.
				ref.addEventListener( 'load', keepPinned, true );
				ref.addEventListener( 'loadedmetadata', keepPinned, true );
			}
			actions.scrollToBottom();
		},

		// Check deep link hash.
		onInit() {
			const hash = window.location.hash;
			if ( hash.startsWith( '#mvs-chat/user/' ) ) {
				// Deep link to DM a specific user: #mvs-chat/user/{userId}
				const userId = parseInt( hash.split( '/' )[2], 10 );
				if ( userId ) {
					actions.openWithRecipient( userId );
				}
			} else if ( hash.startsWith( '#mvs-chat/' ) ) {
				const convId = hash.split( '/' )[1];
				if ( convId ) {
					state.chatPanelOpen = true;
					state.activeConversationId = parseInt( convId, 10 );
					state.chatView = 'conversation';
					actions.loadMessages();
					actions.startPolling();
				}
			}

			// Listen for message-user events from non-Interactivity templates.
			// Guard: bind at most once per page — the slide-out lives in wp_footer
			// and persists across client-side navigations, so re-running onInit
			// must not stack duplicate listeners.
			if ( ! openConversationBound ) {
				openConversationBound = true;
				// A host page that read or sent messages elsewhere (BuddyNext's /messages/) asks for a fresh count.
				document.addEventListener( 'mvs:unread-refresh', () => actions.refreshUnreadCount() );
				document.addEventListener( 'mvs:open-conversation', ( e ) => {
					if ( e.detail?.userId ) {
						actions.openWithRecipient( e.detail.userId );
					} else if ( e.detail?.conversationId ) {
						state.chatPanelOpen = true;
						state.activeConversationId = e.detail.conversationId;
						state.chatView = 'conversation';
						state.messages = [];
						state.hasMoreMessages = true;
						actions.loadMessages();
						actions.startPolling();
					}
				} );
			}

			// Full /messages/ page: auto-load conversations and start polling.
			if ( document.querySelector( '.mvs-messages-page' ) ) {
				state.chatPanelOpen = true;
				actions.loadConversations();
				actions.startPolling();
			}

			// Start background unread polling for all logged-in pages.
			// Guard: never stack a second timer if one is already running. Without
			// this guard, a second onInit call (e.g. partial re-hydration) would
			// launch a duplicate setInterval and double the polling rate.
			actions.refreshUnreadCount();
			if ( ! state.unreadTimer ) {
				state.unreadTimer = setInterval( () => actions.refreshUnreadCount(), TRANSPORT.intervals.background );
			}

		},
	},
} );

// Teardown: stop the active chat polling timer on every client-side navigation
// (mvs:navigated fires after each swap). Registered at module level — NOT inside
// onInit — so it persists for the page lifetime and fires on EVERY navigation, not
// just the first. A conversation opened on a later client-nav page (which starts a
// fresh pollingTimer) is therefore still cleaned up even if the slide-out stays
// open. The background unreadTimer is intentionally kept alive so the unread badge
// keeps updating while browsing.
document.addEventListener( 'mvs:navigated', () => {
	if ( state.pollingTimer ) {
		clearInterval( state.pollingTimer );
		state.pollingTimer = null;
	}
} );

// Escape closes the slide-out. A panel that traps a keyboard user with no way
// out but the mouse is not an acceptable dialog, and every other drawer on the
// web dismisses this way. Registered at module level alongside the teardown
// above so it survives client-side navigation.
//
// Deliberately a no-op when the panel is already closed, so Escape keeps
// working normally for the lightbox, modals and anything else on the page.
document.addEventListener( 'keydown', ( event ) => {
	if ( 'Escape' !== event.key ) {
		return;
	}
	// An open message menu closes first; the next Escape closes the panel.
	if ( state.contextMenuMessageId ) {
		actions.hideContextMenu();
		return;
	}
	if ( ! state.chatPanelOpen ) {
		return;
	}
	actions.closeChatPanel();
} );
