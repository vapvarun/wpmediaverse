/**
 * Interactivity API store: single media + album social interactions.
 *
 * Replaces assets/js/media-single.js (603 lines).
 * Handles reactions, favorites, comments, share, stats, owner edit/delete.
 *
 * IMPORTANT: getContext() only works inside direct directive handlers.
 * Internal helper functions receive `ctx` as a parameter instead.
 *
 * @package WPMediaVerse
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import { syncEvents } from '../../../assets/js/frontend/sync-events.js';
import { plainText, editableText } from '../../../assets/js/frontend/plain-text.js';

/**
 * Parse a comment's REST `date` (comment_date_gmt, "Y-m-d H:i:s", no zone) to
 * epoch ms as UTC. new Date() would read the zone-less string as LOCAL time, so
 * on a non-UTC browser a just-posted comment looked hours old and its edit
 * window read as expired.
 *
 * @param {string} s Date string.
 * @return {number} Epoch ms (returns Date.now() on an unparseable value).
 */
// Date options in the site timezone PHP passes (Time Standard); an offset zone an older browser rejects falls back to its own.
const inSiteZone = ( tz, opts = {} ) => {
	try {
		return new Intl.DateTimeFormat( undefined, { timeZone: tz || undefined } ) && { ...opts, timeZone: tz || undefined };
	} catch {
		return opts;
	}
};

function gmtToMs( s ) {
	s = String( s || '' );
	const base = /[tT]/.test( s ) ? s : s.replace( ' ', 'T' );
	const iso = /[zZ]|[+-]\d\d:?\d\d$/.test( base ) ? base : base + 'Z';
	const ms = new Date( iso ).getTime();
	return isNaN( ms ) ? Date.now() : ms;
}

// i18n: this is a script MODULE, so window.wp.i18n.__() is English-locked here
// (no getLocaleData for the domain). Strings are PHP-translated and injected into
// interactivity state by TemplateHelpers::media_social_i18n_state() via
// wp_interactivity_state(); read them as `state.i18n.<key>` with an English
// fallback.
// Reactions render as the vendored Microsoft Fluent emoji SVGs (the same set as
// BuddyNext) so they look identical on every platform; state.emojiBase is seeded
// by TemplateHelpers::media_social_i18n_state().
const REACTION_TYPES = [ 'like', 'love', 'haha', 'wow', 'sad', 'angry' ];

const sharedUI = store( 'mvs/shared-ui' );

function endpoint( ctx ) {
	return ctx.type === 'album' ? 'albums/' : 'media/';
}

/* --- Internal helpers (receive ctx, no getContext() calls) --- */

async function fetchReactions( ctx ) {
	if ( ctx.type === 'album' ) return;
	try {
		const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/reactions' );
		const data = res.data;
		ctx.userReaction = data.user_reaction || '';
		ctx.reactions = REACTION_TYPES.map( ( type ) => ( {
			type,
			label: state.reactionLabels?.[ type ] || type,
			icon: ( state.emojiBase || '' ) + type + '.svg',
			count: data.counts?.[ type ] || 0,
			active: data.user_reaction === type,
		} ) );
	} catch {
		// Ignore.
	}
}

async function fetchComments( ctx ) {
	if ( ctx.type === 'album' ) return;
	try {
		const res = await window.mvsRest.restFetch(
			ctx.restUrl + 'media/' + ctx.mediaId + '/comments?per_page=20'
		);
		const data = res.data;
		const now = Date.now();
		// Seconds from the server (filterable mvs_comment_edit_window), not a
		// hardcoded 15 minutes, which would drift from the server on any site that
		// changed it.
		const editWindow = ( ctx.commentEditWindow || 15 * 60 ) * 1000;
		ctx.comments = Array.isArray( data )
			? data.map( ( c ) => {
				const commentAge = now - gmtToMs( c.date );
				const isOwnComment = ctx.currentUserId && c.author === ctx.currentUserId;
				return {
					id: c.id,
					author: c.author,
					author_name: c.author_name || 'Anonymous',
					author_avatar: c.author_avatar || '',
					author_url: c.author_url || '',
					// Keep ISO for the <time datetime> attribute and tooltip; display
					// the human-readable "2 days ago" coming from the REST payload.
					date: c.date,
					date_human: c.date_human || new Date( c.date ).toLocaleDateString( document.documentElement.lang || undefined, inSiteZone( store( 'mvs/media-social' ).state.timeZone ) ),
					// Shown as text; the saved form stays in raw for the edit field.
					content: plainText( c.content ),
					raw: c.content,
					// Kept so the delete confirm can say how many replies go with it.
					replies: Array.isArray( c.replies ) ? c.replies : [],
					canEdit: isOwnComment && commentAge < editWindow,
					// Delete is not time-limited: the API lets an owner delete their
					// own comment at any age, and a moderator delete anyone's — hiding Delete
					// along with Edit at 15 minutes would make the control stricter than the
					// route it drives.
					canDelete: isOwnComment || !! ctx.canModerateComments,
					canReport: !! ( ctx.isLoggedIn && sharedUI.state.reportsEnabled && ! isOwnComment ),
					reported: false,
					editing: false,
					editText: '',
				};
			} )
			: [];
	} catch {
		ctx.comments = [];
	}
}

async function fetchStats( ctx ) {
	if ( ctx.type === 'album' ) return;
	try {
		const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/stats' );
		const data = res.data;
		if ( data?.views !== undefined ) {
			const i = store( 'mvs/media-social' ).state.i18n || {};
			ctx.viewCount = data.views_label || ( 1 === data.views ? ( i.viewOne || '%s view' ) : ( i.viewMany || '%s views' ) ).replace( '%s', data.views );
		}
	} catch {
		// Ignore.
	}
}

async function fetchFavorite( ctx ) {
	if ( ! ctx.isLoggedIn ) return;
	try {
		const res = await window.mvsRest.restFetch( ctx.restUrl + 'me/favorites?per_page=100' );
		const data = res.data;
		ctx.isFavorite = Array.isArray( data ) && data.some( ( f ) => f.media_id === ctx.mediaId );
	} catch {
		// Ignore.
	}
}

// The shared edit form's save event is bound once per page load.
let mediaUpdatedBound = false;

/**
 * Show a saved edit on the media page: title, description and the tag links.
 * A replaced file needs a reload: the page still shows the old file.
 *
 * @param {Object} ctx    Page context (archive address, media id).
 * @param {Object} detail Event detail: { id, item, replaced }.
 */
/**
 * Put a saved title or description back on the page as the member typed it, keeping its line breaks as the
 * server's reload does. Text nodes only, so nothing in the value runs.
 *
 * @param {string} selector Element to fill.
 * @param {string} saved    Value as REST returns it (filtered HTML).
 */
function showSavedText( selector, saved ) {
	const el = document.querySelector( selector );
	if ( ! el ) {
		return;
	}
	const lines = plainText( saved ).split( '\n' );
	el.replaceChildren( ...lines.flatMap( ( line, i ) => ( i ? [ document.createElement( 'br' ), line ] : [ line ] ) ) );
}

function showUpdatedMedia( ctx, detail ) {
	if ( detail.id !== ctx.mediaId || ! detail.item ) {
		return;
	}
	const updated = detail.item;

	if ( detail.replaced ) {
		window.setTimeout( () => window.location.reload(), 1200 );
		return;
	}

	showSavedText( '.mvs-media-title', updated.title );
	showSavedText( '.mvs-media-description', updated.description );

	const tagsContainer = document.querySelector( '.mvs-media-tags' );
	if ( tagsContainer && updated.tags ) {
		const archiveUrl = ctx.archiveUrl || '/';
		while ( tagsContainer.firstChild ) tagsContainer.removeChild( tagsContainer.firstChild );
		updated.tags.forEach( ( t ) => {
			const a = document.createElement( 'a' );
			a.className = 'mvs-tag';
			a.textContent = t;
			// The term address the server prints on a reload; the filter address is only a fallback.
			const url = new URL( archiveUrl, window.location.origin );
			url.searchParams.set( 'mvs_tag', t );
			a.href = ( updated.tag_urls && updated.tag_urls[ t ] ) || url.toString();
			tagsContainer.appendChild( a );
		} );
	}
}

const { state, actions } = store( 'mvs/media-social', {
	state: {
		reactions: [],
		userReaction: '',
		isFavorite: false,
		comments: [],
		commentText: '',
		viewCount: '',
		editVisible: false,
		editTitle: '',
		editDesc: '',
		editPrivacy: 'public',
		saving: false,
		shareLabel: 'Share',
		/**
		 * Accessible name for the favourite button, following the state.
		 *
		 * isFavorite is per-item CONTEXT, not store state - one page can carry
		 * many of these buttons - so this reads getContext(). The visual state
		 * was already handled by data-wp-class--active; this is the half a
		 * screen reader gets.
		 */
		get favoriteLabel() {
			return getContext().isFavorite
				? ( state.i18n?.removeFromFavorites || 'Remove from saved' )
				: ( state.i18n?.addToFavorites || 'Save' );
		},
		get hideCommentActions() {
			const item = getContext().item;
			// Show the row while ANY control is available (never while editing).
			return ( ! item?.canEdit && ! item?.canDelete && ! item?.canReport ) || item?.editing;
		},
		get hideReportComment() {
			const item = getContext().item;
			return ! item?.canReport || item?.reported || item?.editing;
		},
		get hideEditComment() {
			const item = getContext().item;
			return ! item?.canEdit || item?.editing;
		},
		get hideDeleteComment() {
			const item = getContext().item;
			return ! item?.canDelete || item?.editing;
		},
	},
	actions: syncEvents( {
		/* --- Reactions --- */
		async toggleReaction( event ) {
			const ctx = getContext();
			if ( ! ctx.isLoggedIn ) {
				sharedUI.actions.showToast( ( state.i18n?.loginToReact || 'Please log in to react.' ), 'error' );
				return;
			}
			const type = event.target.closest( '[data-reaction-type]' )?.dataset.reactionType;
			if ( ! type ) return;

			const previousReaction = ctx.userReaction;
			const previousReactions = ctx.reactions.map( ( r ) => ( { ...r } ) );
			const wasActive = previousReaction === type;

			// Optimistic UI: update count + active state immediately, then call REST.
			ctx.reactions = ctx.reactions.map( ( r ) => {
				const next = { ...r };
				if ( wasActive && r.type === type ) {
					next.count = Math.max( 0, ( r.count || 0 ) - 1 );
					next.active = false;
				} else if ( ! wasActive && r.type === type ) {
					next.count = ( r.count || 0 ) + 1;
					next.active = true;
				} else if ( ! wasActive && r.type === previousReaction ) {
					// User had a different reaction — decrement the old one.
					next.count = Math.max( 0, ( r.count || 0 ) - 1 );
					next.active = false;
				} else {
					next.active = false;
				}
				return next;
			} );
			ctx.userReaction = wasActive ? '' : type;

			try {
				const res = wasActive
					? await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/reactions', {
						method: 'DELETE',
					} )
					: await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/reactions', {
						method: 'POST',
						body: { reaction_type: type },
					} );
				if ( ! res.ok ) {
					// Roll back the optimistic update.
					ctx.userReaction = previousReaction;
					ctx.reactions = previousReactions;
					sharedUI.actions.showToast( res.data?.message || ( state.i18n?.reactionSaveFailed || 'Could not save reaction.' ), 'error' );
					return;
				}
				// Reconcile with server-truth so the count matches reality after race conditions.
				await fetchReactions( ctx );
			} catch ( e ) {
				ctx.userReaction = previousReaction;
				ctx.reactions = previousReactions;
				sharedUI.actions.showToast( ( state.i18n?.networkError || 'Network error.' ), 'error' );
			}
		},

		/* --- Favorites --- */
		async toggleFavorite() {
			const ctx = getContext();
			if ( ! ctx.isLoggedIn ) {
				sharedUI.actions.showToast( ( state.i18n?.loginToFavorite || 'Please log in to save.' ), 'error' );
				return;
			}
			// Extension point: an add-on (Pro multi-collection picker) may handle
			// the click by opening a "Save to" picker instead. It listens for this
			// cancelable event and calls preventDefault; with no add-on the event
			// is ignored and the plain favorite toggle below runs unchanged.
			const handled = ! window.mvsEmit( 'favorite-click', { mediaId: ctx.mediaId }, {
				target: getElement()?.ref || document.body,
				cancelable: true,
			} );
			if ( handled ) {
				return;
			}
			// Optimistic UI: flip the state immediately so the heart fills/empties
			// before the REST round-trip. Roll back on error.
			const previous = !! ctx.isFavorite;
			ctx.isFavorite = ! previous;
			const method = previous ? 'DELETE' : 'POST';
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/favorite', {
					method,
				} );
				if ( ! res.ok ) {
					ctx.isFavorite = previous;
					// The site's reason first (a paused account, a block): it says why, and what to do.
					sharedUI.actions.showToast( res.data?.message || ( state.i18n?.favoriteUpdateFailed || 'Could not save. Please try again.' ), 'error' );
				}
			} catch ( e ) {
				ctx.isFavorite = previous;
				sharedUI.actions.showToast( ( state.i18n?.networkError || 'Network error.' ), 'error' );
			}
		},

		/* --- Comments --- */
		updateCommentText( event ) {
			const ctx = getContext();
			ctx.commentText = event.target.value;
		},

		async submitComment( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ! ctx.isLoggedIn ) {
				sharedUI.actions.showToast( ( state.i18n?.loginToComment || 'Please log in to comment.' ), 'error' );
				return;
			}
			const text = ctx.commentText.trim();
			if ( ! text || ctx.submittingComment ) return;

			ctx.submittingComment = true;
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/comments', {
					method: 'POST',
					body: { content: text },
				} );
				if ( ! res.ok ) {
					// Keep the typed text so the user can retry — do NOT clear.
					sharedUI.actions.showToast( ( res.data && ( res.data.message || res.data.error ) ) || ( state.i18n?.commentPostFailed || 'Could not post comment.' ), 'error' );
					return;
				}
				ctx.commentText = '';
				await fetchComments( ctx );
			} catch ( e ) {
				sharedUI.actions.showToast( ( state.i18n?.networkError || 'Network error.' ), 'error' );
			} finally {
				ctx.submittingComment = false;
			}
		},

		/* --- Comment Edit/Delete --- */
		startEditComment() {
			const ctx = getContext();
			const comment = ctx.item;
			if ( ! comment ) return;
			comment.editing = true;
			comment.editText = editableText( comment.raw );
		},

		updateEditCommentText( event ) {
			const ctx = getContext();
			if ( ctx.item ) {
				ctx.item.editText = event.target.value;
			}
		},

		async saveEditComment() {
			const ctx = getContext();
			const comment = ctx.item;
			if ( ! comment || ! comment.editText.trim() ) return;

			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/comments/' + comment.id, {
					method: 'PUT',
					body: { content: comment.editText.trim() },
				} );
				if ( res.ok ) {
					const updated = res.data;
					comment.raw = updated.content;
					comment.content = plainText( updated.content );
					comment.editing = false;
					comment.editText = '';
					sharedUI.actions.showToast( ( state.i18n?.commentUpdated || 'Comment updated.' ), 'success' );
				} else {
					const err = res.data;
					sharedUI.actions.showToast( err.message || ( state.i18n?.editFailed || 'Edit failed.' ), 'error' );
				}
			} catch {
				sharedUI.actions.showToast( ( state.i18n?.editFailed || 'Edit failed.' ), 'error' );
			}
		},

		cancelEditComment() {
			const ctx = getContext();
			if ( ctx.item ) {
				ctx.item.editing = false;
				ctx.item.editText = '';
			}
		},

		deleteComment() {
			const ctx = getContext();
			const comment = ctx.item;
			if ( ! comment ) return;

			sharedUI.actions.showConfirm( sharedUI.actions.commentDeleteConfirm( comment ), async () => {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/comments/' + comment.id, {
					method: 'DELETE',
				} );
				if ( res.ok ) {
					await fetchComments( ctx );
					sharedUI.actions.showToast( ( state.i18n?.commentDeleted || 'Comment deleted.' ), 'success' );
				}
			}, ( state.i18n?.deleteAction || 'Delete' ) );
		},

		/* --- Share --- */
		async handleShare() {
			const ctx = getContext();
			const url = window.location.href;
			const title = document.title;

			if ( navigator.share ) {
				try {
					await navigator.share( { title, url } );
					return;
				} catch {
					// User cancelled or share failed — fall through to clipboard.
				}
			}

			// Clipboard fallback.
			try {
				if ( navigator.clipboard ) {
					await navigator.clipboard.writeText( url );
				} else {
					// Legacy fallback for older browsers / non-HTTPS.
					const ta = document.createElement( 'textarea' );
					ta.value = url;
					ta.style.position = 'fixed';
					ta.style.opacity = '0';
					document.body.appendChild( ta );
					ta.select();
					document.execCommand( 'copy' );
					document.body.removeChild( ta );
				}
				ctx.shareLabel = ( state.i18n?.shareCopied || '✓ Copied!' );
				sharedUI.actions.showToast( ( state.i18n?.linkCopiedClipboard || 'Link copied to clipboard!' ), 'success' );
				setTimeout( () => {
					ctx.shareLabel = ( state.i18n?.shareResetLabel || 'Share' );
				}, 2000 );
			} catch {
				sharedUI.actions.showToast( ( state.i18n?.copyLinkFailed || 'Could not copy link. Please copy the URL manually.' ), 'error' );
			}
		},

		/* --- Follow --- */
		async toggleFollow() {
			const ctx = getContext();
			const authorId = ctx.followAuthorId || ctx.authorId;
			if ( ! authorId ) return;
			// Optimistic UI: flip Following/Follow label immediately, roll back on error.
			const previous = !! ctx.isFollowing;
			ctx.isFollowing = ! previous;
			const method = previous ? 'DELETE' : 'POST';
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'users/' + authorId + '/follow', {
					method,
				} );
				if ( ! res.ok ) {
					ctx.isFollowing = previous;
					sharedUI.actions.showToast( res.data?.message || ( state.i18n?.followFailed || 'Follow action failed.' ), 'error' );
				}
			} catch {
				ctx.isFollowing = previous;
				sharedUI.actions.showToast( ( state.i18n?.followFailed || 'Follow action failed.' ), 'error' );
			}
		},

		/* --- Owner Edit --- */
		toggleEdit() {
			const ctx = getContext();
			// A media item edits through the one shared form, shown inline here.
			// Albums are a different record and keep their own small form.
			if ( 'album' !== ctx.type ) {
				if ( sharedUI.state.editInlineVisible ) {
					sharedUI.actions.closeEditModal();
				} else {
					sharedUI.actions.openEditModal( ctx.mediaId, { inline: true } );
				}
				return;
			}
			ctx.editVisible = ! ctx.editVisible;
		},

		cancelEdit() {
			getContext().editVisible = false;
		},

		updateEditTitle( event ) {
			getContext().editTitle = event.target.value;
		},

		updateEditDesc( event ) {
			getContext().editDesc = event.target.value;
		},

		updateEditPrivacy( event ) {
			getContext().editPrivacy = event.target.value;
		},

		// Albums only: a media item saves through the shared edit form.
		async saveEdit( ctxArg ) {
			// Re-entered from the confirm dialog's callback, outside any directive.
			const ctx = typeof ctxArg?.restUrl === 'string' ? ctxArg : getContext();
			ctx.saving = true;
			const payload = {
				title: ctx.editTitle,
				description: ctx.editDesc,
				privacy: ctx.editPrivacy,
			};

			// A photo in an album shows with the album's privacy: ask before a
			// privacy change hides its photos or shows them to more people, as
			// My Media > Albums does.
			if ( 'album' === ctx.type && ! ctx.privacyConfirmed && ctx.editPrivacy !== ctx.initialPrivacy ) {
				const level = ( slug ) => ( state.i18n?.privacyLevels || {} )[ slug || 'public' ] || 0;
				const next = level( ctx.editPrivacy );
				let total = 0;
				let widened = 0;
				try {
					const res = await window.mvsRest.restFetch( ctx.restUrl + 'albums/' + ctx.mediaId );
					// A host's space album keeps each photo's own privacy: nothing to warn about.
					const own = false === res?.data?.inherits_privacy ? {} : res?.data?.own_privacy_counts || {};
					Object.keys( own ).forEach( ( slug ) => {
						total += own[ slug ];
						if ( level( slug ) > next ) {
							widened += own[ slug ];
						}
					} );
					// Items with no stored own level still show with the album's.
					if ( false !== res?.data?.inherits_privacy ) {
						total = Math.max( total, parseInt( res?.data?.media_count, 10 ) || 0 );
					}
				} catch { /* no count: save without the prompt rather than block it */ }

				const label = String( ( state.i18n?.privacyLabels || {} )[ ctx.editPrivacy ] || ctx.editPrivacy ).split( ':' )[ 0 ].trim();
				const confirmAndSave = () => {
					ctx.privacyConfirmed = true;
					actions.saveEdit( ctx );
				};
				let message = '';
				let button = '';
				if ( next > level( ctx.initialPrivacy ) && total > 0 ) {
					message = 1 === total ? state.i18n?.albumNarrowsOne : state.i18n?.albumNarrows;
					message = ( message || 'Changing this album to "%2$s" makes its %1$d items show as "%2$s" while they are in it.' ).replace( '%1$d', total );
					button = state.i18n?.changeAlbumPrivacy || 'Change album privacy';
				} else if ( widened > 0 ) {
					message = 1 === widened ? state.i18n?.albumWidensOne : state.i18n?.albumWidens;
					message = ( message || '%1$d items are set to be more private than "%2$s". While they are in this album, they will show as "%2$s".' ).replace( '%1$d', widened );
					button = ( state.i18n?.showThemAs || 'Show them as "%s"' ).replace( '%s', label );
				}
				if ( message ) {
					ctx.saving = false;
					sharedUI.actions.showConfirm( message.replace( /%2\$s/g, label ), confirmAndSave, button );
					return;
				}
			}
			ctx.privacyConfirmed = false;

			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + endpoint( ctx ) + ctx.mediaId, {
					method: 'PUT',
					body: payload,
				} );
				if ( ! res || ! res.ok ) {
					throw new Error( res?.data?.message || 'Save failed' );
				}
				const updated = res.data;
				ctx.saving = false;
				ctx.editVisible = false;

				showSavedText( '.mvs-album-title', updated.title );
				showSavedText( '.mvs-album-description', updated.description );
				ctx.initialPrivacy = ctx.editPrivacy;

				sharedUI.actions.showToast( ( state.i18n?.albumSaved || 'Album saved!' ), 'success' );
			} catch ( e ) {
				ctx.saving = false;
				sharedUI.actions.showToast( e?.message || ( state.i18n?.saveFailed || 'Save failed.' ), 'error' );
			}
		},

		/* --- Owner Delete --- */
		confirmDelete() {
			const ctx = getContext();
			const msg = ctx.type === 'album'
				? ( state.i18n?.deleteAlbumConfirm || 'Delete this album? Media items will not be deleted.' )
				: ( state.i18n?.deleteMediaConfirm || 'Delete this post and every photo or file in it? This cannot be undone.' );
			sharedUI.actions.showConfirm( msg, async () => {
				const ep = endpoint( ctx );
				// A media item is deleted as its whole post (every item of its gallery).
				const res = await window.mvsRest.restFetch( ctx.restUrl + ep + ctx.mediaId + ( ctx.type === 'album' ? '' : '?whole_post=1' ), {
					method: 'DELETE',
				} );
				if ( res.ok ) {
					window.location.href = ctx.archiveUrl || '/';
				}
			}, ( state.i18n?.deleteAction || 'Delete' ) );
		},

		/* --- Report Media --- */
		async reportMedia() {
			const ctx = getContext();
			if ( ! ctx.isLoggedIn ) {
				sharedUI.actions.showToast( ( state.i18n?.loginToReport || 'Please log in to report content.' ), 'error' );
				return;
			}
			if ( await sharedUI.actions.promptReport( ctx.restUrl + 'media/' + ctx.mediaId + '/report' ) ) {
				ctx.reported = true;
			}
		},

		/* --- Report Comment --- */
		async reportComment() {
			const ctx = getContext();
			const item = ctx.item;
			if ( ! item ) return;
			if ( await sharedUI.actions.promptReport( ctx.restUrl + 'comments/' + item.id + '/report' ) ) {
				item.reported = true;
			}
		},

		stopPropagation( event ) {
			event.stopPropagation();
		},
	} ),
	callbacks: {
		async init() {
			const ctx = getContext();

			// Initialize edit fields from server-rendered values.
			ctx.editTitle = ctx.initialTitle || '';
			ctx.editDesc = ctx.initialDesc || '';
			ctx.editPrivacy = ctx.initialPrivacy || 'public';

			// A media item edited in the shared form (inline here, or the lightbox's
			// modal): show what was saved without a reload.
			if ( 'album' !== ctx.type && ! mediaUpdatedBound ) {
				mediaUpdatedBound = true;
				document.addEventListener( 'mvs:media-updated', ( event ) => showUpdatedMedia( ctx, event.detail || {} ) );
			}

			// Load all data in parallel using helpers (ctx passed explicitly).
			const promises = [];
			if ( ctx.type !== 'album' ) {
				promises.push( fetchReactions( ctx ) );
				promises.push( fetchComments( ctx ) );
				promises.push( fetchStats( ctx ) );
				// Fire-and-forget view recording.
				window.mvsRest.restFetch( ctx.restUrl + 'media/' + ctx.mediaId + '/view', {
					method: 'POST',
				} );
			}
			if ( ctx.isLoggedIn ) {
				promises.push( fetchFavorite( ctx ) );
				// Check follow status for media author.
				if ( ctx.authorId && ! ctx.isOwner ) {
					promises.push( ( async () => {
						try {
							const res = await window.mvsRest.restFetch( ctx.restUrl + 'me/following' );
							const data = res.data;
							ctx.isFollowing = Array.isArray( data ) && data.some( ( f ) => f.user_id === ctx.authorId || f.id === ctx.authorId );
						} catch {
							// Ignore.
						}
					} )() );
				}
			}
			await Promise.all( promises );
		},

		async initFollow() {
			const ctx = getContext();
			if ( ! ctx.followAuthorId ) return;
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'me/following' );
				const data = res.data;
				ctx.isFollowing = Array.isArray( data ) && data.some( ( f ) => f.user_id === ctx.followAuthorId || f.id === ctx.followAuthorId );
			} catch {
				// Ignore.
			}
		},
	},
} );
