/**
 * Interactivity API store: shared UI components.
 *
 * Provides global components available on every frontend page:
 * - Toast notifications
 * - Confirm dialogs
 * - Tag autocomplete
 * - Upload modal (photo, gallery, video, audio)
 * - Media lightbox (view, react, comment without page navigation)
 *
 * Other stores import via: store( 'mvs/shared-ui' ).actions.showToast( msg, type )
 *
 * @package WPMediaVerse
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import { syncEvents } from '../../../assets/js/frontend/sync-events.js';
import {
	plainText,
	editableText,
	tagSlug,
} from '../../../assets/js/frontend/plain-text.js';
import { neighbourTile, groupStart, orderLikeGrid } from './lightbox-steps.js';

// i18n: this is a script MODULE, so window.wp.i18n.__() is English-locked here
// (no getLocaleData for the domain). Strings are PHP-translated and injected into
// interactivity state by shared-ui-frame.php via wp_interactivity_state(); read
// them as `state.i18n.<key>` with an English fallback.
let toastTimer = null;
let tagSearchTimer = null;
let savedListenerAdded = false;

/**
 * Parse a comment's REST `date` (comment_date_gmt, "Y-m-d H:i:s" with no zone)
 * to epoch ms as UTC. new Date() would read the zone-less string as LOCAL time,
 * so on a non-UTC browser a just-posted comment looked hours old and its edit
 * window read as expired.
 *
 * @param {string} s Date string.
 * @return {number} Epoch ms (NaN-safe: returns Date.now() on an unparseable value).
 */
// Date options in the site timezone PHP passes (Time Standard); an offset zone an older browser rejects falls back to its own.
const inSiteZone = ( tz, opts = {} ) => {
	try {
		return new Intl.DateTimeFormat( undefined, { timeZone: tz || undefined } ) && { ...opts, timeZone: tz || undefined };
	} catch {
		return opts;
	}
};

/**
 * The MediaVerse REST root, ending in a slash. It comes from rest_url() in PHP, so a site in a subfolder
 * (example.com/site/) or on plain permalinks (?rest_route=) gets the right address; the page's origin would not.
 *
 * @return {string} The REST root URL.
 */
function restRoot() {
	return (
		window.mvsBpActions?.restUrl ||
		`${ String(
			window.mvsRestConfig?.restBase || '/wp-json/mvs/v1'
		).replace( /\/+$/, '' ) }/`
	);
}

function gmtToMs( s ) {
	s = String( s || '' );
	const base = /[tT]/.test( s ) ? s : s.replace( ' ', 'T' );
	const iso = /[zZ]|[+-]\d\d:?\d\d$/.test( base ) ? base : base + 'Z';
	const ms = new Date( iso ).getTime();
	return isNaN( ms ) ? Date.now() : ms;
}

/**
 * After lightbox data is set, tell <video>/<audio> to load the new src.
 * The Interactivity API updates `src` via data-wp-bind, but <video>/<audio>
 * elements require an explicit .load() call to fetch a dynamically changed src.
 */
/**
 * Tags typed or pasted as "rain, lisbon, street" are three tags, as the upload form promises ("comma
 * separated"); the edit dialog used to store the whole line as one tag.
 *
 * @param {string} text Raw input.
 * @return {string[]} Trimmed, non-empty tags.
 */
function splitTags( text ) {
	return String( text || '' ).split( ',' ).map( ( t ) => t.trim() ).filter( Boolean );
}

function loadLightboxMedia() {
	requestAnimationFrame( () => {
		const video = document.querySelector( '.mvs-lightbox-video:not([hidden])' );
		if ( video ) {
			video.load();
		}
		const audio = document.querySelector( '.mvs-lightbox-audio:not([hidden])' );
		if ( audio ) {
			audio.load();
		}
	} );
}

/**
 * Whether a key event is destined for somewhere the member is typing.
 *
 * Document-level shortcuts must not steal keys from a field. Covers the three
 * cases that exist in these surfaces: <input> (any text-ish type), <textarea>,
 * and anything contenteditable. Non-text inputs (checkbox, radio, button) are
 * NOT text entry — space and arrows are legitimate shortcuts there.
 *
 * @param {EventTarget} target Event target.
 * @return {boolean} True when the target takes text input.
 */
function isTextEntry( target ) {
	if ( ! target || ! target.tagName ) {
		return false;
	}

	const tag = target.tagName.toLowerCase();

	if ( 'textarea' === tag || target.isContentEditable ) {
		return true;
	}

	if ( 'input' !== tag ) {
		return false;
	}

	// Everything except the handful of inputs a keystroke cannot land text in.
	return ! [ 'checkbox', 'radio', 'button', 'submit', 'reset', 'file', 'range', 'color' ].includes(
		( target.type || 'text' ).toLowerCase()
	);
}

/**
 * Focus management for the lightbox, which is a modal dialog in behaviour and
 * was not one in fact.
 *
 * Three things were missing and they only work together: the dialog never took
 * focus, never held it, and never gave it back. A member pressed Enter on a
 * grid tile, the overlay covered the page, and their next Tab walked the 27
 * controls BEHIND it — reachable, invisible, and with no way to tell they had
 * left.
 *
 * Kept as plain functions over the live DOM rather than store state: the
 * lightbox markup is server-rendered once and shown by a `hidden` binding, so
 * there is no per-open component instance to hang a ref on.
 */
const FOCUSABLE = 'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/** The element that had focus when the lightbox opened, so it can be handed back. */
let lightboxReturnFocus = null;

/**
 * The shell upload modal is the same kind of dialog and reuses the same
 * focusables + Tab trap below, keyed by its own selector.
 */
const UPLOAD_MODAL = '.mvs-upload-modal-overlay .mvs-modal';

/** The element that opened the upload modal, so it can be handed back. */
let uploadReturnFocus = null;

function dialogFocusables( selector ) {
	const box = document.querySelector( selector );

	if ( ! box ) {
		return [];
	}

	return Array.from( box.querySelectorAll( FOCUSABLE ) ).filter( ( el ) => {
		// Visible in practice — the fullscreen toggle hides the comment column,
		// and tabbing into something nobody can see is the bug in miniature.
		const r = el.getBoundingClientRect();
		return r.width > 0 && r.height > 0 && el.offsetParent !== null;
	} );
}

/**
 * Remember who opened the lightbox. The focus MOVE itself happens in
 * `callbacks.lightboxFocus`, not here.
 *
 * That split is deliberate. The overlay is revealed by a `hidden` binding, and
 * an element inside a hidden ancestor cannot take focus — so this originally
 * deferred with two requestAnimationFrames and still lost the race: the
 * Interactivity API renders on its own schedule, and measuring showed focus
 * still on the grid tile after the overlay was open. Guessing a frame count is
 * how that becomes flaky on a slower machine. `data-wp-watch` runs AFTER the
 * render that reveals the overlay, which is the only moment that is actually
 * correct.
 */
function lightboxRememberTrigger() {
	// Stepping to a neighbouring tile starts from inside the lightbox: keep the tile it was opened from.
	if ( document.activeElement?.closest?.( '.mvs-lightbox' ) ) {
		return;
	}
	lightboxReturnFocus = document.activeElement;
}

/**
 * Keep Tab inside the dialog.
 *
 * Without this the trap is only half-built: focus starts inside but the first
 * Tab past the last control walks straight out into the page behind.
 */
// Who opened the edit modal / the confirm, so focus can go back on close.
let editReturnFocus = null;
// Media id whose lightbox opened the edit modal: dismissing the modal goes back to that lightbox (one layer at a time).
let editFromLightbox = 0;
let confirmReturnFocus = null;

/**
 * Put focus back on the control that opened a dialog, if it is still there.
 *
 * @param {Element|null} el Opener.
 */
function focusWhenShown( selector, tries = 10 ) {
	const el = document.querySelector( selector );
	if ( el && el.getClientRects().length ) {
		el.focus();
	} else if ( tries > 0 ) {
		window.requestAnimationFrame( () => focusWhenShown( selector, tries - 1 ) );
	}
}

function returnFocus( el ) {
	window.requestAnimationFrame( () => {
		if ( el && document.contains( el ) && el.getClientRects().length ) {
			el.focus();
		}
	} );
}

function dialogTrapTab( event, selector ) {
	const items = dialogFocusables( selector );

	if ( ! items.length ) {
		return;
	}

	const first = items[ 0 ];
	const last = items[ items.length - 1 ];
	const active = document.activeElement;

	if ( event.shiftKey ) {
		if ( active === first || ! document.querySelector( selector ).contains( active ) ) {
			event.preventDefault();
			last.focus();
		}
		return;
	}

	if ( active === last ) {
		event.preventDefault();
		first.focus();
	}
}

/**
 * Shape one API comment for the lightbox.
 *
 * Identity, edit window and moderation rights all come from STATE, never from
 * context: the loader runs in whichever grid item's context opened the lightbox
 * (or a synthetic { restUrl, nonce, isLoggedIn } from openLightboxById), and
 * neither carries them. Reading canModerate from a caller-supplied ctx made it
 * silently false everywhere, so moderators lost Delete on other members'
 * comments in the lightbox while the single page and the DELETE route still
 * allowed it (the same goes for
 * currentUserId / commentEditWindow).
 *
 * canEdit is own-comment within the edit window; canDelete is own OR moderator
 * with no time limit — matching the API.
 *
 * @param {Object} c Comment from the REST API.
 * @return {Object} Comment shaped for the lightbox template.
 */
function mapLightboxComment( c ) {
	const canModerate = !! state.canModerateComments;
	const editWindow = ( state.commentEditWindow || 15 * 60 ) * 1000;
	const age = Date.now() - gmtToMs( c.date );
	const isOwn = state.currentUserId && c.author === state.currentUserId;
	return {
		id: c.id,
		author: c.author,
		author_name: c.author_name || 'Anonymous',
		author_avatar: c.author_avatar || '',
		author_url: c.author_url || '',
		date: c.date,
		date_human: c.date_human || new Date( c.date ).toLocaleDateString( document.documentElement.lang || undefined, inSiteZone( state.timeZone ) ),
		// Shown as text; the saved form stays in raw for the edit field.
		content: plainText( c.content ),
		raw: c.content,
		// Kept so the delete confirm can say how many replies go with it.
		replies: Array.isArray( c.replies ) ? c.replies : [],
		canEdit: !! ( isOwn && age < editWindow ),
		canDelete: !! ( isOwn || canModerate ),
		canReport: !! ( state.reportsEnabled && state.currentUserId && ! isOwn ),
		reported: false,
		editing: false,
		editText: '',
		editError: '',
	};
}

// Set by lightboxPrev / lightboxNext when they step into a neighbouring tile, so a
// gallery entered backwards opens on its last photo and forwards on its first.
let enterGroupAt = '';

// REST context of the open lightbox, so stepping inside a gallery can load the
// shown item's own reactions and comments.
let lightboxCtx = null;

/**
 * The /media/{id}/group query for a tile: the filter its listing printed on its
 * grid (data-mvs-gallery-filter), else Explore's URL filter (Pro layouts), so
 * the lightbox steps through the set the badge counted.
 *
 * @param {number} mediaId Tile media id.
 * @return {string} '' or '?media_type=...'.
 */
function galleryQuery( mediaId ) {
	const tile = document.querySelector( '[data-media-id="' + mediaId + '"]' );
	const holder = tile && tile.closest( '[data-mvs-gallery-filter]' );
	if ( holder ) {
		const q = holder.getAttribute( 'data-mvs-gallery-filter' ) || '';
		return q ? '?' + q : '';
	}
	const url = new URLSearchParams( window.location.search );
	const out = new URLSearchParams();
	[ [ 'mvs_type', 'media_type' ], [ 'mvs_tag', 'tag' ], [ 'mvs_category', 'category' ], [ 'q', 's' ] ].forEach( ( [ from, to ] ) => {
		if ( url.get( from ) ) {
			out.set( to, url.get( from ) );
		}
	} );
	const q = out.toString();
	return q ? '?' + q : '';
}

/**
 * The URL slug a title would produce. Mirrors the server's sanitize_title (the
 * server still runs its own pass and the collision check), so this is only
 * optimistic formatting. The one copy: every edit surface uses it.
 *
 * @param {string} title Title as typed.
 * @return {string} Lowercase, dash-separated slug.
 */
function slugFromTitle( title ) {
	return String( title || '' )
		.toLowerCase()
		.replace( /[^\w\s-]/g, '' )
		.trim()
		.replace( /\s+/g, '-' )
		.replace( /-+/g, '-' );
}

/**
 * Tell the page an edit went through. A surface that shows the item (My Media
 * list, the single media page) listens and refreshes it in place.
 *
 * @param {number}  id       Media ID.
 * @param {Object}  item     Item as the REST API returned it after the edit.
 * @param {boolean} replaced True when the file itself was replaced.
 */
function announceMediaUpdated( id, item, replaced ) {
	window.mvsEmit( 'media-updated', { id, item, replaced } );
}

const { state, actions } = store( 'mvs/shared-ui', {
	state: {
		// --- Toast (flat) ---
		toastMessage: '',
		// The role=status region's text. Set when a toast shows, emptied when
		// it hides, so the region is blank between toasts and every toast -
		// the same message again included - is a change to announce.
		toastLive: '',
		toastType: 'success',
		toastVisible: false,
		// Derived from the type, not enumerated per type. assets/js/admin/toast.js
		// already builds the class this way; the frontend template listed the
		// modifiers by hand, so showToast( msg, 'warning' ) - which the upload
		// duplicate path passes - produced a bare, unstyled toast (Coding Rule 22).
		get toastClass() { return 'mvs-toast mvs-toast--' + ( state.toastType || 'success' ); },

		// --- Confirm (flat) ---
		confirmMessage: '',
		confirmVisible: false,
		confirmCallback: null,
		confirmButtonLabel: 'Confirm',

		// --- Tag Autocomplete (flat) ---
		tagQuery: '',
		tagResults: [],
		tagVisible: false,

		// --- Upload Modal (flat) ---
		uploadModalVisible: false,
		uploadModalMode: 'photo', // photo | gallery | video | audio (auto-detected from files)
		uploadModalFiles: [],
		uploadModalPreviews: [],
		uploadModalUploading: false,
		uploadModalProgress: 0,
		lightboxFailedUrl: '',
		uploadModalTotal: 0,
		uploadModalDone: 0,
		uploadModalFailed: 0,
		uploadModalDuplicates: 0,
		uploadModalDuplicateNames: [],
		uploadModalLastError: '',
		uploadModalError: '', // Why nothing went up, shown inside the window.
		uploadModalTitle: '',
		uploadModalDescription: '',
		uploadModalTags: '',
		uploadModalPrivacy: 'public',
		uploadModalStory: false,
		uploadModalMediaGroup: null,
		uploadModalAlbum: 0, // chosen album: 0 = none, -1 = create new, >0 = existing id
		uploadModalNewAlbumName: '', // typed name when "Create new album" is chosen
		userAlbums: [], // [{ id, title }] for the "Add to album" select
		get uploadModalPrivacyUnlisted() {
			return state.privacyUnlisted( state.uploadModalPrivacy );
		},
		// The placeholder option carries a value and text only for a level the picker does not offer;
		// otherwise it would match the real option and be selected (and read) in its place.
		get uploadModalPrivacyLabel() {
			return state.uploadModalPrivacyUnlisted ? state.privacyLabelFor( state.uploadModalPrivacy ) : '';
		},
		get uploadModalPrivacyUnlistedValue() {
			return state.uploadModalPrivacyUnlisted ? state.uploadModalPrivacy : '';
		},
		get editModalPrivacyUnlisted() {
			return state.privacyUnlisted( state.editModalPrivacy );
		},
		// The placeholder option carries a value and text only for a level the picker does not offer;
		// otherwise it would match the real option and be selected (and read) in its place.
		get editModalPrivacyLabel() {
			return state.editModalPrivacyUnlisted ? state.privacyLabelFor( state.editModalPrivacy ) : '';
		},
		get editModalPrivacyUnlistedValue() {
			return state.editModalPrivacyUnlisted ? state.editModalPrivacy : '';
		},
		/**
		 * Is the stored level one the picker does not offer?
		 *
		 * privacy_options() renders the offered levels server-side; this only
		 * decides whether the extra disabled option is shown. The offered set
		 * comes from privacy_choices() via PHP - filterable, and BP-conditional
		 * - so it is never restated here.
		 */
		privacyUnlisted( stored ) {
			const offered = state.i18n?.privacyChoices || [];
			return !! stored && ! offered.includes( stored );
		},
		privacyLabelFor( stored ) {
			return ( state.i18n?.privacyLabels || {} )[ stored ] || stored;
		},
		// Short word in running text: "Members", not "Members: logged-in users
		// only" - the same rule as TemplateHelpers::privacy_short_label().
		privacyShortLabel( stored ) {
			return String( state.privacyLabelFor( stored ) ).split( ':' )[ 0 ].trim();
		},
		get hideUploadMetaFields() {
			return state.uploadModalUploading;
		},
		get hasUserAlbums() {
			return Array.isArray( state.userAlbums ) && state.userAlbums.length > 0;
		},
		get isCreatingNewAlbum() {
			// "Create new album" chosen in the "Add to album" select (value -1).
			return state.uploadModalAlbum === -1;
		},
		/*
		 * A photo in an album shows with the album's privacy, so a privacy picker next to an album would offer a
		 * choice that is ignored. Where an album decides, the picker becomes a
		 * plain sentence saying which album and what that means.
		 */
		get uploadAlbumChosen() {
			const id = state.uploadModalAlbum;
			return id > 0 ? ( state.userAlbums || [] ).find( ( a ) => a.id === id ) || null : null;
		},
		get uploadPrivacyFollowsAlbum() {
			return !! state.uploadAlbumChosen;
		},
		get uploadPrivacyFollowsText() {
			const album = state.uploadAlbumChosen;
			return album ? state.followsAlbumText( album ) : '';
		},
		get editPrivacyFollowsAlbum() {
			return !! state.editModalAlbum;
		},
		get editPrivacyFollowsText() {
			const album = state.editModalAlbum;
			return album
				? ( state.i18n?.editFollowsAlbum || 'This photo follows album "%1$s" (%2$s). Change the album\'s privacy, or take the photo out of the album.' )
					.replace( '%1$s', plainText( album.title ) )
					.replace( '%2$s', state.privacyShortLabel( album.privacy || 'public' ) )
				: '';
		},
		followsAlbumText( album ) {
			return ( state.i18n?.followsAlbum || 'Follows album "%1$s" (%2$s)' )
				.replace( '%1$s', plainText( album.title ) )
				.replace( '%2$s', state.privacyShortLabel( album.privacy || 'public' ) );
		},
		get editModalOverlayVisible() {
			return state.editModalVisible && 'modal' === state.editModalMode;
		},
		get editInlineVisible() {
			return state.editModalVisible && 'inline' === state.editModalMode;
		},
		/** The title box is empty: Save stays off and the form says why. */
		get editTitleMissing() {
			return state.editModalVisible && ! state.editModalLoading
				&& '' === String( state.editModalTitle || '' ).trim();
		},
		get editModalSaveDisabled() {
			// Runbook contract C.member.lightbox-edit-modal: "save disabled
			// while title empty". While saving the button is only aria-disabled
			// (saveEditModal ignores a second press), so focus stays on it.
			return '' === String( state.editModalTitle || '' ).trim();
		},
		get uploadModalHeading() {
			const titles = {
				// The + button's default mode accepts every type (auto-detect).
				photo: ( state.i18n?.uploadMedia || 'Upload media' ),
				gallery: ( state.i18n?.createGallery || 'Create Gallery Post' ),
				video: state.uploadModalFiles.length > 1
					? ( state.i18n?.uploadVideos || 'Upload Videos' )
					: ( state.i18n?.uploadVideo || 'Upload Video' ),
				audio: ( state.i18n?.uploadAudio || 'Upload Audio' ),
			};
			return titles[ state.uploadModalMode ] || ( state.i18n?.upload || 'Upload' );
		},
		get uploadAccept() {
			// Auto-detect flow: accept every supported type; the picked file(s)
			// determine the mode (photo/gallery/video/audio). Prefer acceptAttr —
			// MIME types AND extensions, so the OS picker does not grey out files
			// the server accepts; fall back to the MIME-only list, then wildcards.
			const ctx = getContext();
			return ctx.acceptAttr || ctx.allowedTypes || 'image/*,video/*,audio/*';
		},
		get uploadMultiple() {
			return true;
		},
		get isPhotoMode() {
			return state.uploadModalMode === 'photo';
		},
		get isGalleryMode() {
			return state.uploadModalMode === 'gallery';
		},
		get isVideoMode() {
			return state.uploadModalMode === 'video';
		},
		get isAudioMode() {
			return state.uploadModalMode === 'audio';
		},
		get hasFiles() {
			return state.uploadModalFiles.length > 0;
		},
		// One title only names one thing: a single file, or a gallery post. For
		// several separate items it is not sent, so the field is not offered.
		get uploadTitleUnused() {
			return state.uploadModalFiles.length > 1 && state.uploadModalMode !== 'gallery';
		},
		get uploadProgressText() {
			if ( ! state.uploadModalUploading ) return '';
			return 'Uploading ' + ( state.uploadModalDone + 1 ) + ' of ' + state.uploadModalTotal + '...';
		},
		get uploadProgressWidth() {
			return state.uploadProgressPercent + '%';
		},
		// Files finished plus how much of the current one has been sent, so a
		// single large video moves the bar instead of sitting at 0% until done.
		get uploadProgressPercent() {
			if ( ! state.uploadModalTotal ) return 0;
			return Math.min( 100, Math.round( ( ( state.uploadModalDone + state.uploadModalProgress ) / state.uploadModalTotal ) * 100 ) );
		},
		get uploadProgressPercentText() {
			return state.uploadModalUploading ? state.uploadProgressPercent + '%' : '';
		},

		// --- Lightbox (flat) ---
		lightboxVisible: false,
		lightboxFullscreen: false,
		lightboxMediaId: null,
		// The grid tile the lightbox was opened from (grid navigation); lightboxMediaId follows the item shown.
		lightboxTileId: null,
		lightboxMediaData: null,
		lightboxGroupItems: [],
		lightboxCurrentIndex: 0,
		lightboxLoading: false,
		lightboxCommentText: '',
		lightboxCommentSubmitting: false,

		// Disable the Post button while a comment is in flight as well as when
		// the box is empty. Interactivity directives cannot express OR, so the
		// combination is derived here.
		get lightboxCannotPostComment() {
			return ! state.lightboxCommentText.trim() || state.lightboxCommentSubmitting;
		},
		lightboxComments: [],
		lightboxTotalComments: 0,
		lightboxReactions: {},
		// True while a reaction request is in flight: a second click then would toggle the server again and leave the
		// screen out of step with what is stored.
		lightboxReactionBusy: false,
		lightboxUserReaction: '',
		lightboxIsFavorited: false,
		lightboxStats: {},

		// --- Edit Media modal (per-media settings: title, description,
		// privacy, allow_download). Opened via window.mvsOpenEditModal( id )
		// from the .mvs-media-edit-btn delegated click in bp-actions.js.
		editModalVisible: false,
		editModalMediaId: 0,
		editModalLoading: false,
		editModalSaving: false,
		editModalTitle: '',
		editModalDescription: '',
		editModalPrivacy: 'public',
		editModalAlbum: null, // { id, title, privacy } when the photo is in an album
		editModalAllowDownload: true,
		editModalAllowComments: true,
		// 'modal' (My Media, lightbox, BuddyPress tab) or 'inline' (single media page).
		editModalMode: 'modal',
		editModalTagList: [],
		editModalTagInput: '',
		editModalTagResults: [],
		editModalTagDropdown: false,
		editModalReplaceProgress: '',
		editModalReplaceAccept: '',
		editModalCanReplace: true,
		// Off by default — title edits leave the URL slug alone. The user
		// can opt in via the "Update URL slug from title" checkbox; the
		// save handler will compute sanitize_title(title) on the JS side
		// and pass it as `slug` so the REST controller's explicit-slug
		// branch applies.
		editModalRegenerateSlug: false,
		editModalError: '',
		// A failed save that sending again may fix (network, server error): shows Retry. A refusal does not.
		editModalCanRetry: false,


		// --- Popular tag pills (cached for the session, lazily loaded the
		// first time the upload or edit modal opens).
		popularTags: [],
		popularTagsLoaded: false,
		get hasPopularTags() {
			return state.popularTags.length > 0;
		},

		get lightboxImageUrl() {
			const d = state.lightboxMediaData;
			if ( ! d || d.media_type !== 'image' ) {
				return '';
			}
			// Prefer the admin-chosen lightbox_url (honors `mvs_lightbox_image_source`);
			// fallback to file_url (original) over thumbnail so upgrades from 1.1.2 still
			// open full-size images instead of the low-res grid thumbnail.
			return d.lightbox_url || d.file_url || d.thumbnail_url || '';
		},
		get lightboxImageSrc() {
			// Bound to the <img src>. When there is no image (document/video/audio)
			// a bound empty string makes the browser resolve src="" to the page URL
			// and fetch it — harmless (the <img> is hidden) but wasteful. A 1x1
			// transparent GIF is inert.
			return state.lightboxImageUrl || 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';
		},
		get lightboxImageWebpUrl() {
			// WebP sibling of the lightbox image. Empty string when the upload
			// pre-dates 1.2.2 optimization or the variant is not safe to embed
			// directly (gated /serve route). Empty `srcset` makes the browser
			// skip the `<source>` and use the JPEG `<img>` fallback.
			const d = state.lightboxMediaData;
			if ( ! d || d.media_type !== 'image' ) {
				return '';
			}
			return d.lightbox_webp_url || '';
		},
		get lightboxHideImageWebp() {
			// Hide the `<source>` when WebP is missing OR when the lightbox is
			// showing a non-image item. `data-wp-bind--hidden` on a `<source>`
			// element makes the browser ignore it during type negotiation.
			const d = state.lightboxMediaData;
			if ( ! d || d.media_type !== 'image' ) {
				return true;
			}
			return ! d.lightbox_webp_url;
		},
		get lightboxImageAvifUrl() {
			// AVIF sibling — same contract as the WebP getter. Browsers walk
			// `<source>` elements in document order so we put the AVIF source
			// FIRST in the template; AVIF-capable browsers (Chrome, Firefox,
			// Safari 16.4+, Edge) pick it and skip the WebP/JPEG fallbacks.
			const d = state.lightboxMediaData;
			if ( ! d || d.media_type !== 'image' ) {
				return '';
			}
			return d.lightbox_avif_url || '';
		},
		get lightboxHideImageAvif() {
			const d = state.lightboxMediaData;
			if ( ! d || d.media_type !== 'image' ) {
				return true;
			}
			return ! d.lightbox_avif_url;
		},
		get lightboxIsVideo() {
			return state.lightboxMediaData?.media_type === 'video';
		},
		get lightboxIsAudio() {
			return state.lightboxMediaData?.media_type === 'audio';
		},
		get lightboxIsDocument() {
			return state.lightboxMediaData?.media_type === 'document';
		},
		get lightboxHideDocument() {
			// The download card is for documents we cannot preview. When Pro
			// returned viewer HTML the card would duplicate it, so it steps aside.
			return state.lightboxMediaData?.media_type !== 'document'
				|| !! state.lightboxMediaData?.doc_viewer_html;
		},
		get lightboxHideDocViewer() {
			return ! ( state.lightboxMediaData?.media_type === 'document'
				&& state.lightboxMediaData?.doc_viewer_html );
		},
		get lightboxDocGlyphClass() {
			// Per-type glyph from the REST doc_icon (resolved server-side from the
			// single DocumentTypes map), so a spreadsheet is not drawn as a text
			// file. Falls back to the generic file glyph.
			//
			// MUST return the FULL class string, not just the `--<icon>` modifier:
			// the template binds this with `data-wp-bind--class`, which REPLACES
			// the element's whole class attribute. Drop the base classes here and
			// the glyph loses `mvs-doc-glyph` and stops painting its mask.
			const icon = state.lightboxMediaData?.doc_icon || 'file-text';
			return 'mvs-doc-card__glyph mvs-doc-glyph mvs-doc-glyph--' + icon;
		},
		get lightboxDocLabel() {
			// Friendly type label ("Excel · 12 KB") from the REST doc_label, never
			// the raw MIME. Falls back to file_type only if the label is absent.
			return state.lightboxMediaData?.doc_label || state.lightboxMediaData?.file_type || '';
		},
		get lightboxHideImage() {
			// Show the <img> only when there is a real image URL. lightboxImageUrl
			// now returns '' for every non-image type, so a document (or any item
			// with no displayable image) never synthesises a broken <img> under
			// the media chrome.
			return ! state.lightboxImageUrl;
		},
		get lightboxHideVideo() {
			return state.lightboxMediaData?.media_type !== 'video' || state.lightboxVideoFailed;
		},
		// The browser could not play this video. Keyed on the URL that failed, so
		// opening another item clears it without any reset bookkeeping.
		get lightboxVideoFailed() {
			return '' !== state.lightboxVideoUrl && state.lightboxFailedUrl === state.lightboxVideoUrl;
		},
		get lightboxHideAudio() {
			return state.lightboxMediaData?.media_type !== 'audio';
		},
		get lightboxVideoUrl() {
			return state.lightboxMediaData?.file_url || '';
		},
		// null removes the attribute, so a video without captions gets no track source.
		get lightboxCaptionsUrl() {
			return state.lightboxMediaData?.captions_url || null;
		},
		get lightboxCaptionsLang() {
			return state.lightboxMediaData?.captions_lang || null;
		},
		get lightboxPosterUrl() {
			// Poster for the lightbox <video>, matching what media-single.php
			// already does. Without it the player shows a black rectangle while
			// the file buffers — on a large MP4 that is the whole "slow" feel.
			// MediaController falls back to the bundled default poster for
			// posterless videos, so thumbnail_url is always safe here.
			const d = state.lightboxMediaData;
			if ( ! d || d.media_type !== 'video' ) {
				return '';
			}
			return d.thumbnail_url || '';
		},
		// Audio: cover art (embedded ID3 art becomes the thumbnail variants) and
		// no fullscreen, since there is nothing to enlarge.
		get lightboxAudioCoverUrl() {
			const d = state.lightboxMediaData;
			return d?.media_type === 'audio' ? ( d.large_url || d.thumbnail_url || '' ) : '';
		},
		get lightboxHideFullscreen() {
			return state.lightboxMediaData?.media_type === 'audio';
		},
		get lightboxFullscreenActive() {
			return state.lightboxFullscreen && ! state.lightboxHideFullscreen;
		},
		get lightboxFileType() {
			return state.lightboxMediaData?.file_type || '';
		},
		get lightboxTitle() {
			return plainText( state.lightboxMediaData?.title );
		},
		// Same alt as the grid card.
		get lightboxAlt() {
			return plainText( state.lightboxMediaData?.alt || state.lightboxMediaData?.title );
		},
		get lightboxDescription() {
			return plainText( state.lightboxMediaData?.description );
		},
		// Each tag links to Explore filtered by it, like the single media page.
		get lightboxTags() {
			const base = state.exploreUrl || '';
			return ( state.lightboxMediaData?.tags || [] ).map( ( name ) => ( {
				name,
				url: base ? `${ base }${ base.includes( '?' ) ? '&' : '?' }mvs_tag=${ encodeURIComponent( tagSlug( name ) ) }` : '',
			} ) );
		},
		get lightboxHasTags() {
			return ( state.lightboxMediaData?.tags || [] ).length > 0;
		},
		get lightboxAuthor() {
			return state.lightboxMediaData?.author_data?.name || '';
		},
		// Trusted decoration (currently bp-verified-member badge `<img>`)
		// rendered in a sibling node via `data-wp-html`. Source is the REST
		// `author_data.badge_html` field — see MediaController for the
		// payload contract. Empty string when the integration is inactive
		// or the user isn't verified; the template's sibling node degrades
		// silently in that case.
		get lightboxAuthorBadgeHtml() {
			return state.lightboxMediaData?.author_data?.badge_html || '';
		},
		get lightboxAuthorAvatar() {
			return state.lightboxMediaData?.author_data?.avatar || '';
		},
		get lightboxAuthorUrl() {
			const d = state.lightboxMediaData;
			if ( ! d?.author ) return '#';
			return d.author_data?.profile_url || '#';
		},
		get lightboxPermalink() {
			return state.lightboxMediaData?.link || '#';
		},
		// Per-media download flag — defaults to true when the response
		// doesn't carry the field (older builds, public callers without
		// /media/{id} expansion). The lightbox Download button uses this
		// AND the global mvs_allow_downloads toggle (rendered server-
		// side; if global is off the button is not in the DOM at all).
		get lightboxAllowDownload() {
			const d = state.lightboxMediaData;
			if ( ! d ) return false;
			return d.allow_download !== false;
		},
		get lightboxHideDownload() {
			return ! state.lightboxAllowDownload;
		},
		// The owner's per-item switch, or this viewer may not comment here; absent means on.
		get lightboxCommentsOff() {
			const d = state.lightboxMediaData;
			return d?.allow_comments === false || d?.can_comment === false;
		},
		get lightboxReactionsOff() {
			return state.lightboxMediaData?.can_react === false;
		},
		// May look but not take part. Taking back what was saved stays possible.
		get lightboxHideShare() {
			return state.lightboxMediaData?.can_take_part === false;
		},
		get lightboxHideSave() {
			return state.lightboxHideShare && ! state.lightboxIsFavorited;
		},
		// "Be the first to say something" invites a comment the item refuses.
		get lightboxHideNoComments() {
			return state.lightboxHasComments || state.lightboxCommentsOff;
		},
		// Same gate on the player itself: no Download in the browser's player
		// menu, and the player guard refuses the right-click menu. false drops
		// the attribute while no item is loaded.
		get lightboxControlsList() {
			return state.lightboxMediaData && state.lightboxHideDownload ? 'nodownload' : false;
		},
		get lightboxViewsText() {
			const s = state.lightboxStats;
			const views = s?.views || 0;
			const downloads = s?.downloads || 0;
			// The stats route sends labels made with _n() and the real count (every plural form); the seeded pair is the fallback.
			const i = state.i18n || {};
			let text = s?.views_label || ( views === 1 ? ( i.viewOne || '%s view' ) : ( i.viewMany || '%s views' ) ).replace( '%s', views );
			if ( downloads > 0 ) {
				text += ' · ' + ( s?.downloads_label || ( downloads === 1 ? ( i.downloadOne || '%s download' ) : ( i.downloadMany || '%s downloads' ) ).replace( '%s', downloads ) );
			}
			const date = state.lightboxMediaData?.date_label;
			return date ? date + ' · ' + text : text;
		},
		get lightboxFavoriteLabel() {
			// Icon is rendered separately via Lucide (data-lucide="star"); label is plain text.
			return state.lightboxIsFavorited ? ( state.i18n?.favorited || 'Favorited' ) : ( state.i18n?.favorite || 'Favorite' );
		},
		get lightboxSaveLabel() {
			return state.lightboxIsFavorited ? ( state.i18n?.saved || 'Saved' ) : ( state.i18n?.save || 'Save' );
		},
		get lightboxHasComments() {
			return state.lightboxComments.length > 0;
		},
		get lightboxHasMoreComments() {
			return state.lightboxTotalComments > state.lightboxComments.length;
		},
		// Per-comment action visibility (in the data-wp-each loop, item = comment).
		get hideLightboxCommentActions() {
			const item = getContext().item;
			return ( ! item?.canEdit && ! item?.canDelete && ! item?.canReport ) || item?.editing;
		},
		get hideLightboxReportComment() {
			const item = getContext().item;
			return ! item?.canReport || item?.reported || item?.editing;
		},
		get hideLightboxEditComment() {
			const item = getContext().item;
			return ! item?.canEdit || item?.editing;
		},
		get hideLightboxDeleteComment() {
			const item = getContext().item;
			return ! item?.canDelete || item?.editing;
		},
		// The inline edit form shows only while editing this comment.
		get hideLightboxCommentEditForm() {
			return ! getContext().item?.editing;
		},
		get hideLightboxCommentEditError() {
			return ! getContext().item?.editError;
		},
		get hideEditModalRetry() {
			return ! state.editModalCanRetry;
		},
		get hideLightboxCommentContent() {
			return !! getContext().item?.editing;
		},
		// Reaction count getters.
		get lightboxReactionCount_like() { return state.lightboxReactions?.like || ''; },
		get lightboxReactionCount_love() { return state.lightboxReactions?.love || ''; },
		get lightboxReactionCount_haha() { return state.lightboxReactions?.haha || ''; },
		get lightboxReactionCount_wow() { return state.lightboxReactions?.wow || ''; },
		get lightboxReactionCount_sad() { return state.lightboxReactions?.sad || ''; },
		get lightboxReactionCount_angry() { return state.lightboxReactions?.angry || ''; },
		// Active reaction checks.
		get lightboxUserReactionIsLike() { return state.lightboxUserReaction === 'like'; },
		get lightboxUserReactionIsLove() { return state.lightboxUserReaction === 'love'; },
		get lightboxUserReactionIsHaha() { return state.lightboxUserReaction === 'haha'; },
		get lightboxUserReactionIsWow() { return state.lightboxUserReaction === 'wow'; },
		get lightboxUserReactionIsSad() { return state.lightboxUserReaction === 'sad'; },
		get lightboxUserReactionIsAngry() { return state.lightboxUserReaction === 'angry'; },
		get lightboxIsOwner() {
			const ctx = getContext();
			const authorId = state.lightboxMediaData?.author;
			return ctx.currentUserId > 0 && authorId > 0 && ctx.currentUserId === authorId;
		},
		get lightboxIsGroup() {
			return state.lightboxGroupItems.length > 1;
		},
		get lightboxGroupCount() {
			return state.lightboxGroupItems.length;
		},
		get lightboxPositionText() {
			if ( state.lightboxGroupItems.length < 2 ) return '';
			return ( state.lightboxCurrentIndex + 1 ) + ' / ' + state.lightboxGroupItems.length;
		},
		get lightboxHasPrev() {
			if ( state.lightboxGroupItems.length > 1 && state.lightboxCurrentIndex > 0 ) return true;
			return neighbourTile( window.mvsGridRegistry || [], state.lightboxTileId, state.lightboxGroupItems.map( ( i ) => i.id ), -1 ) > 0;
		},
		get lightboxHasNext() {
			if ( state.lightboxGroupItems.length > 1 && state.lightboxCurrentIndex < state.lightboxGroupItems.length - 1 ) return true;
			return neighbourTile( window.mvsGridRegistry || [], state.lightboxTileId, state.lightboxGroupItems.map( ( i ) => i.id ), 1 ) > 0;
		},
	},
	actions: syncEvents( {
		// --- Toast ---
		showToast( msg, type = 'success' ) {
			// The live region only speaks when its text changes. It is emptied
			// whenever a toast hides, and blanked here too so a toast replacing
			// one still on screen is announced.
			state.toastLive = '';
			state.toastVisible = false;
			clearTimeout( toastTimer );
			toastTimer = setTimeout( () => {
				state.toastMessage = msg;
				state.toastLive = msg;
				state.toastType = type;
				state.toastVisible = true;
				toastTimer = setTimeout( actions.hideToast, 3000 );
			}, 100 );
		},
		hideToast() {
			clearTimeout( toastTimer );
			state.toastLive = '';
			state.toastVisible = false;
		},

		// --- Confirm ---
		// tone 'primary' for an invitation (Log in); the default 'danger' is for
		// the destructive confirms this dialog was built for.
		showConfirm( msg, callback, buttonLabel = state.i18n?.confirm || 'Confirm', tone = 'danger' ) {
			state.confirmMessage = msg;
			state.confirmCallback = callback;
			state.confirmButtonLabel = buttonLabel;
			state.confirmPrimary = 'primary' === tone;
			state.confirmVisible = true;
			confirmReturnFocus = document.activeElement;
			// The confirm button is the dangerous one, so Cancel takes focus:
			// an Enter pressed without reading never destroys or exposes anything.
			window.requestAnimationFrame( () => {
				document.querySelector( '.mvs-confirm-overlay:not([hidden]) .mvs-confirm-cancel' )?.focus();
			} );
		},
		handleConfirmYes() {
			const cb = state.confirmCallback;
			state.confirmVisible = false;
			state.confirmCallback = null;
			returnFocus( confirmReturnFocus );
			if ( typeof cb === 'function' ) {
				cb();
			}
		},
		handleConfirmCancel() {
			state.confirmVisible = false;
			state.confirmCallback = null;
			returnFocus( confirmReturnFocus );
		},

		// --- Report ---
		// One report flow for everything a member can report (media, comments,
		// messages): the confirm dialog with a reason picker, then POST to the
		// target's /report route. Reasons come from the server (ReportService).
		// Resolves true when the report was filed.
		promptReport( url ) {
			return new Promise( ( resolve ) => {
				const select = document.createElement( 'select' );
				select.className = 'mvs-report-reason-select';
				select.setAttribute( 'aria-label', state.i18n?.reportPrompt || 'Why are you reporting this?' );
				( state.reportReasons || [] ).forEach( ( r ) => {
					const opt = document.createElement( 'option' );
					opt.value = r.value;
					opt.textContent = r.label;
					select.appendChild( opt );
				} );
				const details = document.createElement( 'textarea' );
				details.className = 'mvs-report-details-input';
				details.rows = 3;
				details.maxLength = 1000;
				details.placeholder = state.i18n?.reportDetails || 'Add details (optional)';
				details.setAttribute( 'aria-label', details.placeholder );

				actions.showConfirm(
					state.i18n?.reportPrompt || 'Why are you reporting this?',
					async () => {
						const res = await window.mvsRest.restFetch( url, {
							method: 'POST',
							body: { reason: select.value || 'other', details: details.value.trim() },
						} );
						if ( res.ok ) {
							actions.showToast( state.i18n?.reportSubmitted || 'Report submitted. Thank you.', 'success' );
						} else {
							actions.showToast( res.data?.message || state.i18n?.reportAlready || 'Already reported or error occurred.', 'error' );
						}
						resolve( !! res.ok );
					},
					state.i18n?.reportAction || 'Report'
				);

				// The dialog renders on the next frame; put the picker under its message.
				requestAnimationFrame( () => {
					const container = document.querySelector( '.mvs-confirm' );
					if ( container ) {
						container.querySelectorAll( '.mvs-report-reason-select, .mvs-report-details-input' ).forEach( ( el ) => el.remove() );
						container.querySelector( 'p' )?.after( select, details );
					}
				} );
			} );
		},

		// --- Tag Autocomplete ---
		// Resolves once state.tagResults holds this query's answer, so a caller
		// can await it instead of guessing a delay. The callers that guessed
		// (350ms, against a 300ms debounce plus a round trip) always read the
		// previous keystroke's results, which is why their dropdowns never
		// opened. A superseded call never resolves: its newer replacement does.
		searchTags( query, restUrl ) {
			state.tagQuery = query;
			if ( query.length < 2 ) {
				state.tagResults = [];
				state.tagVisible = false;
				return Promise.resolve();
			}
			clearTimeout( tagSearchTimer );

			return new Promise( ( resolve ) => {
				tagSearchTimer = setTimeout( async () => {
					try {
						const res = await window.mvsRest.restFetch(
							restUrl + 'tags?search=' + encodeURIComponent( query ) + '&per_page=8'
						);
						const data = res.data;
						state.tagResults = data.map( ( t ) => t.name || t );
						state.tagVisible = state.tagResults.length > 0;
					} catch {
						state.tagResults = [];
						state.tagVisible = false;
					}
					resolve();
				}, 300 );
			} );
		},
		hideTagAutocomplete() {
			state.tagVisible = false;
			state.tagResults = [];
		},

		// --- FAB ---
		// 2.6.0 dropped the Media / Documents menu: one tap uploads. Kept for a
		// theme copy of shared-ui-frame.php that still binds the old toggle.
		toggleFabMenu() {
			actions.openUploadModal();
		},

		// --- Upload Modal ---
		openUploadModal() {
			const ctx = getContext();
			state.uploadModalMode = ctx.uploadMode || 'photo';
			uploadReturnFocus = document.activeElement;
			state.uploadModalVisible = true;
			state.uploadModalFiles = [];
			state.uploadModalPreviews = [];
			state.uploadModalUploading = false;
			state.uploadModalProgress = 0;
			state.uploadModalDone = 0;
			state.uploadModalFailed = 0;
			state.uploadModalDuplicates = 0;
			state.uploadModalDuplicateNames = [];
			state.uploadModalLastError = '';
			state.uploadModalError = '';
			state.uploadModalTitle = '';
			state.uploadModalDescription = '';
			state.uploadModalTags = '';
			state.uploadModalPrivacy = ctx.defaultPrivacy || 'public';
			state.uploadModalMediaGroup = null;
			state.uploadModalAlbum = 0;
			state.uploadModalNewAlbumName = '';
			document.body.style.overflow = 'hidden';
			actions.loadPopularTags(); // fire-and-forget; pills lazy-load.
			actions.loadUserAlbums(); // fire-and-forget; "Add to album" options.
		},
		// Backdrop click: an accidental click outside must not discard picked files or typed details.
		dismissUploadModal() {
			const dirty = state.uploadModalUploading || state.uploadModalFiles.length > 0
				|| state.uploadModalTitle || state.uploadModalDescription || state.uploadModalTags;
			if ( ! dirty ) actions.closeUploadModal();
		},
		closeUploadModal() {
			state.uploadModalVisible = false;
			state.uploadModalFiles = [];
			state.uploadModalPreviews = [];
			state.uploadModalTitle = '';
			state.uploadModalDescription = '';
			state.uploadModalTags = '';
			state.uploadModalPrivacy = 'public';
			state.uploadModalUploading = false;
			state.uploadModalDone = 0;
			state.uploadModalFailed = 0;
			state.uploadModalDuplicates = 0;
			state.uploadModalDuplicateNames = [];
			state.uploadModalLastError = '';
			state.uploadModalError = '';
			state.uploadModalAlbum = 0;
			state.uploadModalNewAlbumName = '';
			document.body.style.overflow = '';
		},
		// --- Edit Media modal actions ---
		async loadPopularTags() {
			if ( state.popularTagsLoaded ) return;
			state.popularTagsLoaded = true; // race-guard before the await.
			try {
				const restUrl = restRoot();
				const res = await window.mvsRest.restFetch( `${ restUrl }tags/cloud?limit=8`, {
					headers: { Accept: 'application/json' },
				} );
				if ( ! res.ok ) return;
				const data = res.data;
				state.popularTags = Array.isArray( data )
					? data.map( ( t ) => ( { name: t.name || t.slug || '', slug: t.slug || '' } ) ).filter( ( t ) => !! t.name )
					: [];
			} catch {
				// Silent — pills are an enhancement, not load-blocking.
			}
		},
		// Click on a popular-tag pill in the upload modal: append the tag
		// name to the existing tag input, comma-separated, without dupes.
		addUploadTag() {
			const wrap = getElement().ref?.closest( '[data-mvs-tag-name]' );
			const tag = wrap?.getAttribute( 'data-mvs-tag-name' );
			if ( ! tag ) return;
			const current = ( state.uploadModalTags || '' ).split( ',' ).map( ( s ) => s.trim() ).filter( Boolean );
			// A matching-tags pill completes the word being typed, so it replaces
			// it (search matches anywhere in a name: "la" suggests "island").
			if ( wrap.closest( '[data-mvs-tag-complete]' ) && current.length && ! /,\s*$/.test( state.uploadModalTags || '' ) ) {
				current.pop();
			}
			actions.hideTagAutocomplete();
			if ( ! current.includes( tag ) ) {
				current.push( tag );
			}
			state.uploadModalTags = current.join( ', ' );

			// Back to the field, cursor at the end, so the member keeps typing.
			const field = document.querySelector( '[data-wp-on--input="actions.updateUploadTags"]' );
			if ( field ) {
				requestAnimationFrame( () => {
					field.focus();
					field.setSelectionRange( field.value.length, field.value.length );
				} );
			}
		},
		async openEditModal( mediaId, options = {} ) {
			actions.loadPopularTags(); // fire-and-forget; pills lazy-load.

			const id = parseInt( mediaId, 10 );
			if ( ! id ) return;
			const inline = !! options.inline;
			state.editModalMediaId = id;
			state.editModalMode = inline ? 'inline' : 'modal';
			// The inline panel is part of the page: no scroll lock, no focus trap.
			if ( ! inline ) {
				// lightboxEdit() presets the tile behind the lightbox; anything else
				// returns focus to the control that opened the modal.
				if ( ! editReturnFocus ) {
					editReturnFocus = document.activeElement;
				}
				document.body.style.overflow = 'hidden';
			}
			state.editModalVisible = true;
			if ( ! inline ) {
				// Focus into the dialog once it renders (Close is there even while it loads).
				focusWhenShown( '.mvs-edit-modal-overlay:not([hidden]) .mvs-modal-close' );
			}
			state.editModalLoading = true;
			state.editModalError = '';

			try {
				const restUrl = restRoot();
				const res = await window.mvsRest.restFetch( `${ restUrl }media/${ id }` );
				if ( ! res.ok ) throw new Error( 'fetch_failed' );
				const data = res.data;
				state.editModalTitle = editableText( data.title );
				state.editModalDescription = editableText( data.description );
				state.editModalPrivacy = data.privacy || 'public';
				state.editModalAlbum = data.album || null;
				state.editModalAllowDownload = data.allow_download !== false;
				state.editModalAllowComments = data.allow_comments !== false;
				// Replace takes a file of the same kind only (the server refuses another), so the picker offers just those.
				// When the owner allows no type of this kind (video switched off), there is nothing to replace it with.
				const byKind = window.mvsRestConfig?.upload?.acceptByKind || {};
				state.editModalReplaceAccept = data.media_type in byKind ? byKind[ data.media_type ] : '';
				state.editModalCanReplace = ! ( data.media_type in byKind ) || '' !== byKind[ data.media_type ];
				state.editModalTagList = Array.from( data.tags || [] );
				state.editModalTagInput = '';
				state.editModalTagResults = [];
				state.editModalTagDropdown = false;
			} catch {
				state.editModalError = state.i18n?.loadMediaFailed || 'Could not load this media. Try again.';
			}
			state.editModalLoading = false;
			if ( ! state.editModalError ) {
				// Start on the first field once it holds the item's values (the dialog held focus on Close while loading).
				focusWhenShown( inline ? '.mvs-inline-edit:not([hidden]) .mvs-modal-field-input' : '.mvs-edit-modal-overlay:not([hidden]) .mvs-modal-field-input' );
			}
		},
		closeEditModal() {
			const wasModal = 'modal' === state.editModalMode;
			state.editModalVisible = false;
			state.editModalMediaId = 0;
			state.editModalTitle = '';
			state.editModalDescription = '';
			state.editModalPrivacy = 'public';
			state.editModalAlbum = null;
			state.editModalAllowDownload = true;
			state.editModalAllowComments = true;
			state.editModalTagList = [];
			state.editModalTagInput = '';
			state.editModalTagResults = [];
			state.editModalTagDropdown = false;
			state.editModalReplaceProgress = '';
			state.editModalRegenerateSlug = false;
			state.editModalError = '';
			state.editModalCanRetry = false;
			state.editModalSaving = false;
			state.editModalMode = 'modal';
			const backTo = editFromLightbox;
			editFromLightbox = 0;
			if ( wasModal ) {
				document.body.style.overflow = '';
				if ( backTo ) {
					// Escape, X or Cancel steps back to the lightbox it came from, which keeps the tile as its return target.
					const tile = editReturnFocus;
					actions.openLightboxById( backTo );
					lightboxReturnFocus = tile;
				} else {
					returnFocus( editReturnFocus );
				}
				editReturnFocus = null;
			}
		},
		updateEditTitle() {
			state.editModalTitle = getElement().ref?.value || '';
		},
		updateEditDescription() {
			state.editModalDescription = getElement().ref?.value || '';
		},
		async updateEditTagInput() {
			state.editModalTagInput = getElement().ref?.value || '';
			const restUrl = restRoot();
			await actions.searchTags( state.editModalTagInput, restUrl );
			state.editModalTagResults = ( state.tagResults || [] )
				.filter( ( t ) => ! state.editModalTagList.includes( t ) );
			state.editModalTagDropdown = state.editModalTagResults.length > 0;
		},
		addEditTag( event ) {
			if ( event.key !== 'Enter' && event.key !== ',' ) return;
			event.preventDefault();
			const added = splitTags( state.editModalTagInput ).filter( ( t ) => ! state.editModalTagList.includes( t ) );
			if ( added.length ) {
				state.editModalTagList = [ ...state.editModalTagList, ...new Set( added ) ];
			}
			state.editModalTagInput = '';
			state.editModalTagDropdown = false;
		},
		selectEditTag( event ) {
			const tag = event.target.dataset.tagName;
			if ( tag && ! state.editModalTagList.includes( tag ) ) {
				state.editModalTagList = [ ...state.editModalTagList, tag ];
			}
			state.editModalTagInput = '';
			state.editModalTagDropdown = false;
		},
		removeEditTag( event ) {
			const tag = event.target.closest( '[data-tag-name]' )?.dataset.tagName;
			if ( tag ) {
				state.editModalTagList = state.editModalTagList.filter( ( t ) => t !== tag );
			}
		},
		updateEditPrivacy() {
			state.editModalPrivacy = getElement().ref?.value || 'public';
		},
		toggleEditAllowDownload() {
			state.editModalAllowDownload = !! getElement().ref?.checked;
		},
		toggleEditAllowComments() {
			state.editModalAllowComments = !! getElement().ref?.checked;
		},
		updateEditRegenerateSlug() {
			state.editModalRegenerateSlug = !! getElement().ref?.checked;
		},
		handleEditReplaceFile( event ) {
			const file = event.target.files[ 0 ];
			if ( ! file ) return;
			event.target.value = '';
			actions.replaceEditFile( file );
		},
		async replaceEditFile( file ) {
			const id = state.editModalMediaId;
			if ( ! id || state.editModalSaving ) return;

			state.editModalSaving = true;
			state.editModalReplaceProgress = '0%';
			let item = null;
			try {
				const restUrl = restRoot();
				// A replacement video can be large: show how much has been sent.
				const res = await window.mvsRest.uploadMedia( `${ restUrl }media/${ id }/replace`, file, {}, ( loaded, total ) => {
					state.editModalReplaceProgress = Math.min( 100, Math.round( ( loaded / total ) * 100 ) ) + '%';
				} );
				if ( res.ok ) {
					item = res.data || {};
					actions.showToast( ( state.i18n?.fileReplaced || 'File replaced!' ), 'success' );
				} else {
					const err = res.data || {};
					actions.showToast( err.message || ( state.i18n?.replaceFailed || 'Replace failed.' ), 'error' );
				}
			} catch {
				actions.showToast( ( state.i18n?.replaceFailed || 'Replace failed.' ), 'error' );
			}
			state.editModalSaving = false;
			state.editModalReplaceProgress = '';
			if ( item ) {
				announceMediaUpdated( id, item, true );
			}
		},
		async saveEditModal() {
			if ( state.editModalSaving || ! state.editModalMediaId ) return;

			// Mirrors the server guard (mvs_empty_title). Whitespace-only is
			// empty: " " is not a name.
			if ( '' === String( state.editModalTitle || '' ).trim() ) {
				state.editModalError = ( state.i18n?.titleRequired || 'Title cannot be empty.' );
				return;
			}

			// A tag typed but not yet confirmed with Enter is still the member's
			// intent when they press Save.
			const pending = splitTags( state.editModalTagInput ).filter( ( t ) => ! state.editModalTagList.includes( t ) );
			if ( pending.length ) {
				state.editModalTagList = [ ...state.editModalTagList, ...new Set( pending ) ];
			}
			state.editModalTagInput = '';
			state.editModalTagDropdown = false;

			state.editModalSaving = true;
			state.editModalError = '';
			state.editModalCanRetry = false;

			try {
				const restUrl = restRoot();
				const body = {
					title: state.editModalTitle,
					description: state.editModalDescription,
					privacy: state.editModalPrivacy,
					allow_download: state.editModalAllowDownload,
					allow_comments: state.editModalAllowComments,
					// Array.from() unwraps the Interactivity proxy: serialised raw it can
					// read as `{}` and the server then clears every tag.
					tags: Array.from( state.editModalTagList ),
				};
				// Only include `slug` when the owner explicitly opted into
				// regenerating it from the new title. Leaving it out keeps the
				// existing URL, the safer default (inbound links stay valid).
				if ( state.editModalRegenerateSlug ) {
					body.slug = slugFromTitle( state.editModalTitle );
				}
				const res = await window.mvsRest.restFetch( `${ restUrl }media/${ state.editModalMediaId }`, {
					method: 'PUT',
					body,
				} );
				if ( ! res.ok ) {
					const failure = new Error( ( res.data && res.data.message ) || '' );
					// A 4xx with a reason is a refusal (expired session, no permission, item gone): sending it
					// again changes nothing, so show the reason and no Retry. Anything else may be passing.
					failure.refused = res.status >= 400 && res.status < 500 && ! [ 408, 429 ].includes( res.status ) && '' !== failure.message;
					throw failure;
				}
				const updated = res.data || {};
				const id = state.editModalMediaId;

				// When the owner opted into a slug change AND they are on the
				// media's own page (`/media/{old-slug}/`), that page now points at
				// a dead URL: go to the new permalink so a reload does not 404. On
				// other pages (Explore, profile, My Media) the page is unaffected.
				if (
					updated.link &&
					typeof window !== 'undefined' &&
					window.location.pathname !== new URL( updated.link ).pathname &&
					/\/media\/[^/]+\/?$/.test( window.location.pathname )
				) {
					actions.showToast( ( state.i18n?.savedRedirecting || 'Saved! Redirecting to the new URL…' ), 'success' );
					editFromLightbox = 0;
					actions.closeEditModal();
					window.location.replace( updated.link );
					return;
				}

				actions.showToast( ( state.i18n?.settingsSaved || 'Media settings saved.' ), 'success' );
				editFromLightbox = 0;
				actions.closeEditModal();
				announceMediaUpdated( id, updated, false );
			} catch ( err ) {
				// The form stays open with what the member typed, and focus moves to the message so it is heard.
				// Save (or Retry) sends the same values again; Escape closes as before.
				state.editModalSaving = false;
				state.editModalCanRetry = ! err.refused;
				state.editModalError = err.refused
					? err.message
					: ( state.i18n?.saveFailedKept || 'Could not save. Your changes are still here.' );
				focusWhenShown( '.mvs-modal-error:not([hidden]) [role="alert"]' );
			}
		},
		// A blank player told a member nothing; show why and offer the file.
		lightboxVideoError() {
			if ( 'video' === state.lightboxMediaData?.media_type && state.lightboxVideoUrl ) {
				state.lightboxFailedUrl = state.lightboxVideoUrl;
			}
		},
		handleUploadClick() {
			const input = document.getElementById( 'mvs-modal-file-input' );
			if ( input ) {
				input.click();
			}
		},
		// The placeholder is the dropzone's keyboard-reachable button.
		handleUploadKeydown( event ) {
			if ( 'Enter' === event.key || ' ' === event.key ) {
				event.preventDefault();
				actions.handleUploadClick();
			}
		},
		handleFileSelect( event ) {
			actions.ingestFiles( Array.from( event.target.files ) );
		},
		handleUploadDrop( event ) {
			event.preventDefault();
			actions.ingestFiles( Array.from( event.dataTransfer.files ) );
		},
		// Auto-detect: key off the first picked file's type, keep only that media
		// group, set the mode (photo/gallery/video/audio), and preview.
		ingestFiles( rawFiles ) {
			if ( ! rawFiles.length ) return;
			// Photos, videos and audio in any mix, as on the Upload page and My Media: a mixed pick is one gallery.
			// The site's own rules (type and size) keep what it takes and name every file left out, with the reason.
			// The note goes in the window's role="alert" line, which stays put and is announced (a toast fades).
			const sorted = window.mvsRest.sortPicked( rawFiles );
			const valid = sorted.kept;
			state.uploadModalError = sorted.note;
			if ( ! valid.length ) return;
			// Picking more adds to what is already picked.
			state.uploadModalFiles = [ ...state.uploadModalFiles, ...valid ];
			state.uploadModalMode = actions.detectMode();
			actions.generatePreviews();
		},
		// One kind keeps its own mode (several videos or audio files upload as separate items); several photos, or
		// any mix of kinds, upload as one gallery.
		detectMode() {
			const f = state.uploadModalFiles;
			if ( ! f.length ) return 'photo';
			const kinds = new Set( f.map( ( x ) => ( x.type || '' ).split( '/' )[ 0 ] ) );
			if ( kinds.size > 1 ) return 'gallery';
			const t = f[ 0 ].type || '';
			if ( t.startsWith( 'video/' ) ) return 'video';
			if ( t.startsWith( 'audio/' ) ) return 'audio';
			return f.length > 1 ? 'gallery' : 'photo';
		},
		handleUploadDragOver( event ) {
			event.preventDefault();
		},
		generatePreviews() {
			// Each preview is { uid, src, name, type, isAudio, isOther }
			// so the template can render filename + an icon for non-image
			// types (audio especially: an empty <img> gives no visual cue at all).
			// uid is a stable per-file marker
			// so removeUploadFile can identify which entry to drop without
			// relying on array index (which data-wp-each doesn't expose
			// directly in template context).
			const stamp = Date.now();
			const previews = state.uploadModalFiles.map( ( file, i ) => ( {
				uid: stamp + ':' + i + ':' + ( file.size || 0 ) + ':' + ( file.name || '' ),
				src: '',
				name: file.name || 'file',
				type: file.type || '',
				isAudio: file.type.startsWith( 'audio/' ),
				isOther: ! file.type.startsWith( 'image/' )
					&& ! file.type.startsWith( 'video/' )
					&& ! file.type.startsWith( 'audio/' ),
			} ) );
			state.uploadModalPreviews = previews;

			state.uploadModalFiles.forEach( ( file, idx ) => {
				if ( file.type.startsWith( 'image/' ) ) {
					const reader = new FileReader();
					reader.onload = ( e ) => {
						const next = [ ...state.uploadModalPreviews ];
						if ( next[ idx ] ) {
							next[ idx ] = { ...next[ idx ], src: e.target.result };
							state.uploadModalPreviews = next;
						}
					};
					reader.readAsDataURL( file );
				} else if ( file.type.startsWith( 'video/' ) ) {
					const video = document.createElement( 'video' );
					video.preload = 'metadata';
					video.muted = true;
					video.playsInline = true;
					const url = URL.createObjectURL( file );
					video.src = url;
					video.addEventListener( 'loadeddata', () => {
						video.currentTime = 1;
					} );
					video.addEventListener( 'seeked', () => {
						try {
							const canvas = document.createElement( 'canvas' );
							canvas.width = video.videoWidth || 320;
							canvas.height = video.videoHeight || 180;
							canvas.getContext( '2d' ).drawImage( video, 0, 0, canvas.width, canvas.height );
							const thumb = canvas.toDataURL( 'image/jpeg', 0.7 );
							const next = [ ...state.uploadModalPreviews ];
							if ( next[ idx ] ) {
								next[ idx ] = { ...next[ idx ], src: thumb };
								state.uploadModalPreviews = next;
							}
						} catch {
							// CORS / decode failure — leave src empty; template
							// shows the video icon as a fallback.
						}
						URL.revokeObjectURL( url );
					} );
				}
				// Audio + other types: no thumbnail. Template renders an
				// icon based on the type flags above.
			} );
		},
		removeUploadFile( event ) {
			const wrap = event.target?.closest?.( '[data-mvs-file-uid]' );
			if ( ! wrap ) {
				return;
			}
			const uid = wrap.getAttribute( 'data-mvs-file-uid' );
			if ( ! uid ) {
				return;
			}
			const idx = state.uploadModalPreviews.findIndex( ( p ) => p.uid === uid );
			if ( idx < 0 ) {
				return;
			}
			state.uploadModalFiles = state.uploadModalFiles.filter( ( _, i ) => i !== idx );
			state.uploadModalPreviews = state.uploadModalPreviews.filter( ( _, i ) => i !== idx );
			if ( state.uploadModalFiles.length === 0 ) {
				// All files removed — reset metadata so the modal shows the
				// dropzone placeholder again instead of stale field values.
				state.uploadModalTitle = '';
				state.uploadModalDescription = '';
				state.uploadModalTags = '';
			}
		},
		updateUploadTitle( event ) {
			state.uploadModalTitle = event.target.value;
		},
		updateUploadDescription( event ) {
			state.uploadModalDescription = event.target.value;
		},
		updateUploadTags( event ) {
			state.uploadModalTags = event.target.value;
			// Suggest tags for the word being typed, as pills under the field
			// Same search the edit modal uses.
			const typing = state.uploadModalTags.split( ',' ).pop().trim();
			actions.searchTags( typing, restRoot() );
		},
		updateUploadPrivacy( event ) {
			state.uploadModalPrivacy = event.target.value;
		},
		toggleUploadStory( event ) {
			state.uploadModalStory = !! event.target.checked;
		},
		updateUploadAlbum( event ) {
			// -1 = "Create new album", 0 = none, >0 = existing album id.
			const val = parseInt( event.target.value, 10 );
			state.uploadModalAlbum = Number.isNaN( val ) ? 0 : val;
			if ( state.uploadModalAlbum !== -1 ) {
				state.uploadModalNewAlbumName = '';
			}
		},
		updateNewAlbumName( event ) {
			state.uploadModalNewAlbumName = event.target.value;
		},
		async loadUserAlbums() {
			const ctx = getContext();
			if ( ! ctx || ! ctx.restUrl ) return;
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'albums?author=' + ( ctx.currentUserId || 0 ) + '&per_page=50' );
				const rows = Array.isArray( res.data ) ? res.data : [];
				state.userAlbums = rows
					.filter( ( a ) => a && ( a.can_edit || a.is_owner ) )
					.map( ( a ) => ( {
						id: a.id,
						title: plainText( a.title ) || 'Untitled',
						privacy: a.privacy || 'public',
					} ) );
			} catch {
				state.userAlbums = [];
			}
		},
		async submitUpload() {
			const ctx = getContext();
			const restUrl = ctx.restUrl;
			const nonce = ctx.nonce;
			const files = state.uploadModalFiles;

			if ( ! files.length ) {
				actions.showToast( ( state.i18n?.selectFiles || 'Please select files to upload.' ), 'error' );
				return;
			}

			state.uploadModalUploading = true;
			state.uploadModalError = '';
			state.uploadModalTotal = files.length;
			state.uploadModalDone = 0;
			state.uploadModalFailed = 0;
			state.uploadModalDuplicates = 0;
			state.uploadModalDuplicateNames = [];

			// "Create new album" chosen in the Add-to-album select: create it up
			// front via the shared validate-name + POST helper so an invalid name
			// aborts before any file is uploaded. Reuse the _pendingAlbumId path
			// below to attach the uploads and set the cover.
			if ( state.uploadModalAlbum === -1 ) {
				const newAlbum = await window.mvsRest.createAlbum(
					state.uploadModalNewAlbumName,
					{ privacy: state.uploadModalPrivacy }
				);
				if ( ! newAlbum.ok ) {
					actions.showToast( newAlbum.message, 'error' );
					state.uploadModalUploading = false;
					return;
				}
				state._pendingAlbumId = newAlbum.data.id;
				state.uploadModalAlbum = 0; // consumed — skip the existing-album attach branch
			}

			const uploadedMediaIds = [];

			// Generate group ID for gallery mode.
			let mediaGroup = null;
			if ( state.uploadModalMode === 'gallery' && files.length > 1 ) {
				mediaGroup = 'grp_' + Date.now() + '_' + Math.random().toString( 36 ).slice( 2, 8 );
			}

			// Upload files sequentially.
			for ( let i = 0; i < files.length; i++ ) {
				state.uploadModalProgress = 0;
				// The modal already made a thumbnail for each video (generatePreviews()
				// stores { uid, src, name, type }; the data URL is preview.src),
				// so it is sent as the poster instead of capturing again.
				let poster = null;
				const preview = state.uploadModalPreviews[ i ];
				const previewSrc = preview && typeof preview.src === 'string' ? preview.src : '';
				if ( files[ i ].type.startsWith( 'video/' ) && previewSrc.startsWith( 'data:' ) ) {
					try {
						poster = await ( await fetch( previewSrc ) ).blob();
					} catch { /* the helper captures one instead */ }
				}

				try {
					const res = await window.mvsRest.uploadMedia(
						restUrl + 'media',
						files[ i ],
						{
							// One title fits one item or one gallery; separate videos must
							// not all share it (same rule as My Media).
							title: 1 === files.length || mediaGroup ? state.uploadModalTitle : '',
							description: state.uploadModalDescription,
							tags: state.uploadModalTags,
							privacy: state.uploadModalPrivacy,
							mediaGroup,
							groupPosition: i,
							poster,
						},
						// Share (0-1) of the current file sent so far.
						( loaded, total ) => {
							state.uploadModalProgress = total ? loaded / total : 0;
						}
					);
					if ( res.ok ) {
						const mediaData = res.data;
						if ( mediaData && mediaData.id ) uploadedMediaIds.push( mediaData.id );
						if ( mediaData && mediaData.duplicate_warning ) {
							state.uploadModalDuplicates++;
							state.uploadModalDuplicateNames = [ ...state.uploadModalDuplicateNames, files[ i ].name ];
						}
						// "Also share as a story" (Pro). Non-fatal: the media is
						// uploaded either way.
						if ( state.uploadModalStory && mediaData && mediaData.id ) {
							await window.mvsRest.markAsStory( mediaData.id );
						}
					} else {
						state.uploadModalFailed++;
						const errData = res.data;
						if ( errData && errData.message ) {
							state.uploadModalLastError = errData.message;
						} else {
							state.uploadModalLastError = state.i18n?.uploadFailed || 'Upload failed.';
						}
					}
				} catch {
					state.uploadModalFailed++;
				}
				state.uploadModalDone = i + 1;
				state.uploadModalProgress = 0;
			}

			// "Add to album" (chosen in Add details) — link the uploads to that
			// existing album. Doesn't touch the album cover.
			let albumLinkFailed = false;
			if ( state.uploadModalAlbum && uploadedMediaIds.length ) {
				try {
					const linked = await window.mvsRest.restFetch( restUrl + 'albums/' + state.uploadModalAlbum + '/items', {
						method: 'POST',
						body: { media_ids: uploadedMediaIds },
					} );
					if ( ! linked || ! linked.ok ) {
						albumLinkFailed = true;
					}
				} catch {
					albumLinkFailed = true; // The media is uploaded either way.
				}
			}

			// Link uploaded media to album, then set the first image as the cover.
			// set_cover() is atomic (AlbumService::set_cover auto-adds media to the
			// album if not already present), but we've already linked items above,
			// so this is a single PUT. Non-fatal if cover setting fails.
			if ( state._pendingAlbumId && uploadedMediaIds.length ) {
				try {
					const linkedNew = await window.mvsRest.restFetch( restUrl + 'albums/' + state._pendingAlbumId + '/items', {
						method: 'POST',
						body: { media_ids: uploadedMediaIds },
					} );
					if ( ! linkedNew || ! linkedNew.ok ) {
						albumLinkFailed = true;
					}
				} catch {
					albumLinkFailed = true; // The media is uploaded either way.
				}
				const firstImageId = uploadedMediaIds.find( ( id, idx ) => {
					const f = files[ idx ];
					return f && f.type && f.type.startsWith( 'image/' );
				} );
				if ( firstImageId ) {
					try {
						await window.mvsRest.restFetch( restUrl + 'albums/' + state._pendingAlbumId + '/cover', {
							method: 'PUT',
							body: { media_id: firstImageId },
						} );
					} catch { /* cover failed — user can set it later from album edit */ }
				}
				state._pendingAlbumId = null;
			}

			const uploaded = files.length - state.uploadModalFailed;
			state.uploadModalUploading = false;

			if ( uploaded > 0 ) {
				let msg;
				let toastType;
				const uploadedMsg = ( 1 === uploaded ? ( state.i18n?.filesUploadedOne || '%d file uploaded!' ) : ( state.i18n?.filesUploaded || '%d files uploaded!' ) )
					.replace( '%d', uploaded );
				if ( state.uploadModalFailed > 0 ) {
					msg = ( state.i18n?.uploadedFailed || '%1$d uploaded, %2$d failed.' )
						.replace( '%1$d', uploaded )
						.replace( '%2$d', state.uploadModalFailed );
					toastType = 'error';
				} else if ( state.uploadModalDuplicates > 0 ) {
					msg = uploadedMsg + ' ' + window.mvsRest.duplicateNote( state.uploadModalDuplicateNames );
					toastType = 'warning';
				} else {
					msg = uploadedMsg;
					toastType = 'success';
				}
				if ( albumLinkFailed ) {
					// The files went up; only the album step failed. Say so, and give the message time to be read.
					msg += ' ' + ( state.i18n?.albumLinkFailed || 'They could not be added to the album; add them from the album screen.' );
					toastType = 'error';
				}
				actions.showToast( msg, toastType );
				setTimeout( () => {
					actions.closeUploadModal();
					window.location.reload();
				}, ( state.uploadModalDuplicates > 0 || albumLinkFailed ) ? 3500 : 800 );
			} else {
				// Nothing went up (over quota, too large, wrong type): say why IN the
				// window the member is looking at, not only in a toast that is gone
				// in three seconds. Stays until the next try; the
				// box is role=alert, so it is announced without a duplicate toast.
				state.uploadModalError = state.uploadModalLastError ||
					( state.i18n?.uploadFailedRetry || 'Upload failed. Please try again.' );
			}
		},

		// --- Lightbox ---
		async openLightbox( event ) {
			if ( event.target.closest( 'a[href]' ) && ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) ) return; // A link opened in a new tab or window.
			event.preventDefault();
			const ctx = getContext();
			const mediaId = ctx.mediaId;
			if ( ! mediaId ) return;

			state.lightboxVisible = true;
			state.lightboxMediaId = mediaId;
			state.lightboxTileId = mediaId;
			state.lightboxLoading = true;
			state.lightboxCommentText = '';
			state.lightboxGroupItems = [];
			state.lightboxCurrentIndex = 0;
			document.body.style.overflow = 'hidden';
			lightboxRememberTrigger();

			try {
				const res = await window.mvsRest.restFetch(
					ctx.restUrl + 'media/' + mediaId
				);
				const data = res.data;
				state.lightboxMediaData = data;
				state.lightboxLoading = false;
				loadLightboxMedia();

				// A gallery opens the members its listing counted (same filter).
				if ( data.media_group ) {
					const groupRes = await window.mvsRest.restFetch(
						ctx.restUrl + 'media/' + mediaId + '/group' + galleryQuery( mediaId )
					);
					const groupData = Array.isArray( groupRes.data ) ? orderLikeGrid( groupRes.data, window.mvsGridRegistry || [] ) : groupRes.data;
					if ( Array.isArray( groupData ) && groupData.length > 1 ) {
						const start = groupStart( groupData, mediaId );
						state.lightboxGroupItems = groupData;
						state.lightboxCurrentIndex = start;
						state.lightboxMediaData = groupData[ start ];
						state.lightboxMediaId = groupData[ start ].id;
						loadLightboxMedia();
					}
				}
			// Fetch social data in parallel.
				lightboxCtx = ctx;
				actions.lightboxLoadSocial( ctx, mediaId );
			} catch {
				state.lightboxLoading = false;
				actions.showToast( ( state.i18n?.failedLoad || 'Failed to load media.' ), 'error' );
			}
		},
		/**
		 * Remember the tile a lightbox was opened from, for openers in other stores (My Media and Favourites).
		 *
		 * @param {Element} el The clicked tile.
		 */
		rememberLightboxTrigger( el ) {
			lightboxReturnFocus = el || document.activeElement;
		},
		async openLightboxById( mediaId ) {
			if ( ! mediaId ) return;

			// This is the path the Explore grid actually uses — the tiles carry
			// no click directive of their own, so a delegated caller resolves
			// the id and lands here. Missing this call was why focus was never
			// handed back on close: openLightbox() had it and this did not, so
			// the trigger was never captured for the one route members take.
			lightboxRememberTrigger();

			state.lightboxMediaId = mediaId;
			state.lightboxTileId = mediaId;
			state.lightboxVisible = true;
			state.lightboxLoading = true;
			state.lightboxCommentText = '';
			state.lightboxGroupItems = [];
			state.lightboxCurrentIndex = 0;
			document.body.style.overflow = 'hidden';

			// Find REST URL + nonce from any existing Interactivity context on the page.
			let restUrl = restRoot();
			let nonce = '';
			let isLoggedIn = false;
			const ctxEl = document.querySelector( '[data-wp-interactive="mvs/shared-ui"][data-wp-context]' );
			if ( ctxEl ) {
				try {
					const parsed = JSON.parse( ctxEl.dataset.wpContext );
					restUrl = parsed.restUrl || restUrl;
					nonce = parsed.nonce || nonce;
					isLoggedIn = !! parsed.currentUserId;
				} catch { /* use defaults */ }
			}

			// Try to read pre-embedded media data from the grid card DOM first.
			// This avoids a REST call entirely and works even when REST is blocked.
			const cardEl = document.querySelector( '[data-media-id="' + mediaId + '"][data-media-json]' );
			let embeddedData = null;
			if ( cardEl ) {
				try {
					embeddedData = JSON.parse( cardEl.dataset.mediaJson );
				} catch { /* fall through to REST */ }
			}

			try {
				let data;

				if ( embeddedData ) {
					// Use embedded data — instant, no network request.
					data = embeddedData;
				} else {
					const res = await window.mvsRest.restFetch( restUrl + 'media/' + mediaId );
					data = res.data;
				}

				state.lightboxMediaData = data;
				state.lightboxLoading = false;
				loadLightboxMedia();

				if ( data.media_group ) {
					const groupRes = await window.mvsRest.restFetch( restUrl + 'media/' + mediaId + '/group' + galleryQuery( mediaId ) );
					const groupData = Array.isArray( groupRes.data ) ? orderLikeGrid( groupRes.data, window.mvsGridRegistry || [] ) : groupRes.data;
					if ( Array.isArray( groupData ) && groupData.length > 1 ) {
						const start = groupStart( groupData, mediaId, enterGroupAt );
						state.lightboxGroupItems = groupData;
						state.lightboxCurrentIndex = start;
						state.lightboxMediaData = groupData[ start ];
						state.lightboxMediaId = groupData[ start ].id;
						loadLightboxMedia();
					}
				}
				enterGroupAt = '';

				lightboxCtx = { restUrl, nonce, isLoggedIn };
				actions.lightboxLoadSocial( lightboxCtx, state.lightboxMediaId );
			} catch {
				enterGroupAt = '';
				state.lightboxLoading = false;
				actions.showToast( ( state.i18n?.failedLoad || 'Failed to load media.' ), 'error' );
			}
		},
		noop() {},
		async lightboxLoadSocial( ctx, mediaId ) {
			// Every opener runs through here: forget a previous "cannot play" so a
			// reopened item (network back, or a different file) gets a fresh try.
			state.lightboxFailedUrl = '';
			// Record the view. Fire-and-forget, exactly as media-social does on the
			// single-media page. The view POST was wired into that page and into
			// the BP activity driver, but never into the IA lightbox - so opening
			// media in the lightbox counted nothing, and the same item viewed two
			// ways gave two different answers.
			// This is the single funnel for all four lightbox openers
			// (openLightbox and openLightboxById; My Media and Favourites call the latter), so one
			// line covers them. record_view() is already rate-limited and
			// deduplicated server-side, so no guard is needed here.
			window.mvsRest.restFetch( ctx.restUrl + 'media/' + mediaId + '/view', { method: 'POST' } );
			// The same funnel tells the page which item the lightbox now shows.
			window.mvsEmit( 'lightbox-open', { id: mediaId } );

			// Reactions.
			try {
				const r = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + mediaId + '/reactions' );
				const rd = r.data;
				state.lightboxReactions = rd.counts || {};
				state.lightboxUserReaction = rd.user_reaction || '';
			} catch { /* ignore */ }
			// Comments (latest 20, total from the X-WP-Total response header,
			// which restFetch now exposes via result.headers).
			try {
				const c = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + mediaId + '/comments?per_page=20' );
				state.lightboxTotalComments = parseInt( ( c.headers && c.headers.get( 'X-WP-Total' ) ) || '0', 10 );
				const cd = c.data;
				state.lightboxComments = Array.isArray( cd )
					? cd.map( ( x ) => mapLightboxComment( x ) )
					: [];
			} catch ( e ) {
				// Log rather than fail silently: a code error in the map above would
				// otherwise look like an ordinary "No comments yet", indistinguishable
				// from an empty thread. A load failure still degrades to an empty list;
				// it just says so.
				state.lightboxComments = [];
				state.lightboxTotalComments = 0;
				// eslint-disable-next-line no-console
				console.error( '[WPMediaVerse] lightbox comments failed to load', e );
			}
			// Stats.
			try {
				const s = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + mediaId + '/stats' );
				state.lightboxStats = s.data;
			} catch { state.lightboxStats = {}; }
			// Favorite status, for signed-in members only. The gate is the page-wide
			// state.currentUserId: the per-card context does not always carry the
			// viewer, and gating on it once left the heart out of step with the server.
			// A visitor has no favourites: skip the call instead of logging a 401.
			if ( ! state.currentUserId ) {
				state.lightboxIsFavorited = false;
				return;
			}
			try {
				const f = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + mediaId + '/favorite' );
				if ( f.ok ) {
					state.lightboxIsFavorited = !! f.data.favorited;
				} else {
					state.lightboxIsFavorited = false;
				}
			} catch { state.lightboxIsFavorited = false; }
		},
		async lightboxToggleReaction( event ) {
			const ctx = getContext();
			const type = event.target.closest( '[data-reaction]' )?.dataset.reaction;
			if ( ! type || ! state.lightboxMediaId ) return;
			if ( ! state.currentUserId ) {
				// A way in, not just a refusal: the same login page the
				// 'Log in to comment' link opens, back to this page after
				// Nothing navigates until they choose to.
				if ( state.loginUrl ) {
					actions.showConfirm(
						state.i18n?.loginToReact || 'Please log in to react.',
						() => { window.location.href = state.loginUrl; },
						state.i18n?.logIn || 'Log in',
						'primary'
					);
				} else {
					actions.showToast( state.i18n?.loginToReact || 'Please log in to react.', 'error' );
				}
				return;
			}
			if ( state.lightboxReactionBusy ) return;
			state.lightboxReactionBusy = true;
			const isActive = state.lightboxUserReaction === type;
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + state.lightboxMediaId + '/reactions', {
					method: isActive ? 'DELETE' : 'POST',
					body: { reaction_type: type },
				} );
				// The REST client never throws on an HTTP error or a dead network: only a good answer changes
				// what the member sees, so a refused or failed reaction leaves the old one in place and says so.
				if ( ! res || ! res.ok ) {
					actions.showToast( res?.data?.message || ( state.i18n?.reactionFailed || 'Could not save your reaction. Try again.' ), 'error' );
					return;
				}
				if ( isActive ) {
					state.lightboxUserReaction = '';
					const c = state.lightboxReactions[ type ];
					state.lightboxReactions = { ...state.lightboxReactions, [ type ]: Math.max( 0, ( c || 1 ) - 1 ) };
				} else {
					// Remove old reaction count.
					if ( state.lightboxUserReaction ) {
						const old = state.lightboxUserReaction;
						state.lightboxReactions = { ...state.lightboxReactions, [ old ]: Math.max( 0, ( state.lightboxReactions[ old ] || 1 ) - 1 ) };
					}
					state.lightboxUserReaction = type;
					state.lightboxReactions = { ...state.lightboxReactions, [ type ]: ( state.lightboxReactions[ type ] || 0 ) + 1 };
				}
			} catch {
				actions.showToast( ( state.i18n?.reactionFailed || 'Could not save your reaction. Try again.' ), 'error' );
			} finally {
				state.lightboxReactionBusy = false;
			}
		},
		async lightboxToggleFavorite() {
			const ctx = getContext();
			if ( ! state.lightboxMediaId ) return;
			// Extension point (Pro multi-collection picker): cancelable event;
			// if handled, the picker opens and we skip the plain toggle.
			const handled = ! window.mvsEmit( 'favorite-click', { mediaId: state.lightboxMediaId }, {
				target: getElement()?.ref || document.body,
				cancelable: true,
			} );
			if ( handled ) {
				return;
			}
			// Optimistic flip for snappy UI; roll back on error / verify
			// against server response. An unconditional flip with a silent catch would
			// leave the heart filled with no server record after a 4xx response
			// (rate-limit, auth lapse), then a refresh would re-show it empty.
			const previous = !! state.lightboxIsFavorited;
			state.lightboxIsFavorited = ! previous;
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + state.lightboxMediaId + '/favorite', {
					method: previous ? 'DELETE' : 'POST',
				} );
				if ( res.ok ) {
					// Trust server-authoritative value if present in body.
					const body = res.data;
					if ( body && typeof body.favorited === 'boolean' ) {
						state.lightboxIsFavorited = body.favorited;
					}
				} else {
					state.lightboxIsFavorited = previous;
					actions.showToast( res.data?.message || state.i18n?.favoriteUpdateFailed || 'Could not save. Please try again.', 'error' );
				}
			} catch {
				state.lightboxIsFavorited = previous;
			}
		},
		// Open the Pro "Save to collection" picker for the current lightbox item.
		// Favoriting (the heart) and saving to a collection are deliberately
		// separate actions; this only announces the media id so the Pro picker
		// can open. No-op if Pro is not present.
		lightboxOpenCollections() {
			if ( ! state.lightboxMediaId ) return;
			// The picker announces each change; re-read the saved state so the
			// Save button fills or empties.
			if ( ! savedListenerAdded ) {
				savedListenerAdded = true;
				let lastSaved = null;
				const onSaved = async ( e ) => {
					// mvsEmit fires both names with one detail object: answer it once.
					if ( e.detail === lastSaved ) return;
					lastSaved = e.detail;
					const id = e.detail?.mediaId;
					if ( ! id || id !== state.lightboxMediaId ) return;
					const restUrl = restRoot();
					try {
						const f = await window.mvsRest.restFetch( restUrl + 'media/' + id + '/favorite' );
						if ( f.ok ) state.lightboxIsFavorited = !! f.data.favorited;
					} catch {}
				};
				document.addEventListener( 'mvs:collections-changed', onSaved );
				// shortcut: the pre-2.8.0 name a custom picker may still send; drop in 2.9.0.
				document.addEventListener( 'mvs-collections-changed', onSaved );
			}
			window.mvsEmit( 'collections-click', { mediaId: state.lightboxMediaId }, { target: getElement()?.ref || document.body } );
		},
		lightboxUpdateComment( event ) {
			state.lightboxCommentText = event.target.value;
		},
		lightboxCommentKeydown( event ) {
			if ( event.key === 'Enter' && state.lightboxCommentText.trim() ) {
				actions.lightboxPostComment();
			}
		},
		async lightboxPostComment() {
			const ctx = getContext();
			const text = state.lightboxCommentText.trim();
			// In-flight guard. The Post button's only disable was bound to the
			// text, and the text is not cleared until the response returns, so
			// the button stayed live for the whole request and every extra
			// click sent another identical comment. Enter does
			// the same thing through lightboxCommentKeydown.
			// media-social/view.js has had this pattern all along; the lightbox
			// never got it.
			if ( ! text || ! state.lightboxMediaId || state.lightboxCommentSubmitting ) return;
			state.lightboxCommentSubmitting = true;
			try {
				const r = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + state.lightboxMediaId + '/comments', {
					method: 'POST',
					body: { content: text },
				} );
				const comment = r.data;
				if ( r.ok && comment && comment.id ) {
					// Map so the just-posted comment carries its own edit/delete flags.
					state.lightboxComments = [ ...state.lightboxComments, mapLightboxComment( comment ) ];
					state.lightboxCommentText = '';
				} else {
					// Keep what they typed so they can retry, and say why nothing was posted.
					actions.showToast( r?.data?.message || ( state.i18n?.failedComment || 'Failed to post comment.' ), 'error' );
				}
			} catch {
				actions.showToast( ( state.i18n?.failedComment || 'Failed to post comment.' ), 'error' );
			} finally {
				state.lightboxCommentSubmitting = false;
			}
		},

		/* --- Lightbox comment edit / delete (mirrors media-social) --- */
		startEditLightboxComment() {
			const item = getContext().item;
			if ( ! item ) return;
			item.editText = editableText( item.raw );
			item.editing = true;
		},
		updateLightboxEditText( event ) {
			const item = getContext().item;
			if ( item ) {
				item.editText = event.target.value;
			}
		},
		cancelEditLightboxComment() {
			const item = getContext().item;
			if ( item ) {
				item.editing = false;
				item.editText = '';
				item.editError = '';
			}
		},
		async saveEditLightboxComment() {
			const ctx = getContext();
			const item = ctx.item;
			if ( ! item || ! item.editText || ! item.editText.trim() ) return;
			const { ref } = getElement();
			const form = ref ? ref.closest( '.mvs-lightbox-comment-edit' ) : null;
			const kept = state.i18n?.saveFailedKept || 'Could not save. Your changes are still here.';
			item.editError = '';
			try {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + state.lightboxMediaId + '/comments/' + item.id, {
					method: 'PUT',
					body: { content: item.editText.trim() },
				} );
				if ( res.ok && res.data ) {
					item.raw = res.data.content;
					item.content = plainText( res.data.content );
					item.editing = false;
					item.editText = '';
					actions.showToast( ( state.i18n?.commentUpdated || 'Comment updated.' ), 'success' );
					return;
				}
				// Inline, next to the text the member typed (kept); Save sends it again.
				item.editError = ( res.data && res.data.message ) || kept;
			} catch {
				item.editError = kept;
			}
			window.requestAnimationFrame( () => form?.querySelector( '[role="alert"]' )?.focus() );
		},
		// Deleting a comment deletes its replies, so the confirm says how many.
		commentDeleteConfirm( item ) {
			const n = Array.isArray( item?.replies ) ? item.replies.length : 0;
			if ( 1 === n ) {
				return state.i18n?.deleteCommentReply || 'Delete this comment and its reply?';
			}
			if ( n > 1 ) {
				return ( state.i18n?.deleteCommentReplies || 'Delete this comment and its %d replies?' ).replace( '%d', n );
			}
			return state.i18n?.deleteCommentConfirm || 'Delete this comment?';
		},

		deleteLightboxComment() {
			const ctx = getContext();
			const item = ctx.item;
			if ( ! item ) return;
			const id = item.id;
			actions.showConfirm( actions.commentDeleteConfirm( item ), async () => {
				const res = await window.mvsRest.restFetch( ctx.restUrl + 'media/' + state.lightboxMediaId + '/comments/' + id, {
					method: 'DELETE',
				} );
				if ( res.ok ) {
					state.lightboxComments = state.lightboxComments.filter( ( x ) => x.id !== id );
					state.lightboxTotalComments = Math.max( 0, state.lightboxTotalComments - 1 );
					actions.showToast( ( state.i18n?.commentDeleted || 'Comment deleted.' ), 'success' );
				} else {
					actions.showToast( ( res.data && res.data.message ) || ( state.i18n?.deleteFailed || 'Delete failed.' ), 'error' );
				}
			}, ( state.i18n?.deleteAction || 'Delete' ) );
		},

		async reportLightboxComment() {
			const ctx = getContext();
			const item = ctx.item;
			if ( ! item ) return;
			if ( await actions.promptReport( ctx.restUrl + 'comments/' + item.id + '/report' ) ) {
				item.reported = true;
			}
		},

		/**
		 * Open the edit modal for the item currently shown in the lightbox.
		 *
		 * The modal already existed but was only reachable from a dashboard
		 * grid card, so a member viewing their own upload in the lightbox had
		 * no way to add a title or caption after the fact. Closes the lightbox first so the two overlays never
		 * stack — openEditModal fetches, and the lightbox's own key handlers
		 * would otherwise still be listening underneath.
		 */
		async lightboxEdit() {
			const mediaId = state.lightboxMediaId;
			if ( ! mediaId ) {
				return;
			}
			// The edit modal takes over the lightbox's return target (the tile
			// it was opened from), so closing the lightbox doesn't pull focus
			// back to the grid behind the modal.
			editReturnFocus = lightboxReturnFocus;
			lightboxReturnFocus = null;
			actions.closeLightbox();
			editFromLightbox = mediaId;
			await actions.openEditModal( mediaId );
		},
		async lightboxShare() {
			// Two valid surfaces, in priority order:
			//   1. navigator.share — native OS share sheet on mobile +
			//      Edge/Chrome desktop where supported. Lets the user copy
			//      OR send to any installed sharing target.
			//   2. navigator.clipboard.writeText — silent copy + toast.
			// We do NOT fall back to window.prompt() any more — that
			// surfaced an ugly browser-native dialog with a pre-selected
			// URL on top of our own UI; redundant with the toast pattern.
			// Modern browsers all expose at least one of the two APIs;
			// the rare case where both are missing now shows a toast
			// pointing the user at the permalink button instead.
			const data = state.lightboxMediaData;
			const url = data?.link || window.location.href;
			let shared = false;

			if ( navigator.share ) {
				try {
					await navigator.share( { title: state.lightboxTitle, url } );
					shared = true;
				} catch { /* user cancelled — silent */ }
			} else {
				// navigator.clipboard exists only in a secure context (HTTPS /
				// localhost); on plain http it is undefined, which left Share
				// dead with a "not supported" toast. Try the async clipboard
				// first, then fall back to a temp-textarea execCommand('copy')
				// so Share copies the link on http too.
				if ( navigator.clipboard?.writeText && window.isSecureContext ) {
					try {
						await navigator.clipboard.writeText( url );
						shared = true;
					} catch { /* fall through to execCommand */ }
				}
				if ( ! shared ) {
					try {
						const ta = document.createElement( 'textarea' );
						ta.value = url;
						ta.setAttribute( 'readonly', '' );
						ta.style.position = 'fixed';
						ta.style.top = '-1000px';
						ta.style.opacity = '0';
						document.body.appendChild( ta );
						ta.select();
						shared = document.execCommand( 'copy' );
						document.body.removeChild( ta );
					} catch { shared = false; }
				}
				actions.showToast(
					shared
						? ( state.i18n?.linkCopied || 'Link copied!' )
						: ( state.i18n?.copyFailed || 'Could not copy link. Use the Open button to view this media in a new tab.' ),
					shared ? 'success' : 'error'
				);
			}

			// Best-effort stat increment — non-blocking. Only counts as a
			// share when the user actually completed the share flow (didn't
			// cancel the native picker, didn't fail clipboard).
			if ( shared && data?.id ) {
				try {
					const restUrl = restRoot();
					await window.mvsRest.restFetch( `${ restUrl }media/${ data.id }/share`, {
						method: 'POST',
					} );
				} catch {
					// Stat increment failure is non-blocking.
				}
			}
		},
		lightboxReport() {
			// Report in place, with the same reason picker every MediaVerse
			// report uses, filed to this item's queue (BuddyNext's own lightbox
			// posts to the same route). It does not navigate to the item's page with
			// #report: nothing handles that, so the member would land on a page with no
			// form and nothing would be reported.
			const id = state.lightboxMediaData?.id;
			if ( id ) {
				const restUrl = restRoot();
				actions.promptReport( `${ restUrl }media/${ id }/report` );
			}
		},
		async lightboxDownload() {
			// Browser-native download via the file URL (signed URLs already
			// carry Content-Disposition headers from the storage driver).
			// Increments the downloads stat via the /event endpoint —
			// non-blocking on failure. Gracefully degrades when the item has
			// no downloadable file_url.
			const data = state.lightboxMediaData;
			if ( ! data || ! data.file_url ) {
				actions.showToast( ( state.i18n?.notDownloadable || 'This media is not available for download.' ), 'error' );
				return;
			}

			// Hidden anchor with the download attribute — the browser honors
			// Content-Disposition; falls back to client-side rename via the
			// download attr value.
			const a = document.createElement( 'a' );
			a.href = data.file_url;
			a.download = plainText( data.title ) || 'media';
			a.rel = 'noopener';
			document.body.appendChild( a );
			a.click();
			document.body.removeChild( a );

			// Best-effort stat increment — non-blocking.
			try {
				const restUrl = restRoot();
				await window.mvsRest.restFetch( `${ restUrl }media/${ data.id }/download`, {
					method: 'POST',
				} );
			} catch {
				// Stat increment failure is non-blocking — the download still happened.
			}
		},
		// A gallery steps through its photos, then its edges hand over to the
		// neighbouring grid tile. It does not wrap: with prev/next always visible,
		// Next would cycle one gallery forever.
		// Each gallery item keeps its own comments and reactions: show it and load them.
		lightboxShowGroupItem( idx ) {
			const item = state.lightboxGroupItems[ idx ];
			state.lightboxCurrentIndex = idx;
			state.lightboxMediaData = item;
			state.lightboxMediaId = item.id;
			if ( lightboxCtx ) {
				actions.lightboxLoadSocial( lightboxCtx, item.id );
			}
		},
		lightboxPrev() {
			if ( state.lightboxGroupItems.length > 1 && state.lightboxCurrentIndex > 0 ) {
				actions.lightboxShowGroupItem( state.lightboxCurrentIndex - 1 );
				return;
			}
			const prevId = neighbourTile( window.mvsGridRegistry || [], state.lightboxTileId, state.lightboxGroupItems.map( ( i ) => i.id ), -1 );
			if ( prevId ) {
				enterGroupAt = 'end'; // Going back into a gallery starts at its last photo.
				actions.openLightboxById( prevId );
			}
		},
		lightboxNext() {
			if ( state.lightboxGroupItems.length > 1 && state.lightboxCurrentIndex < state.lightboxGroupItems.length - 1 ) {
				actions.lightboxShowGroupItem( state.lightboxCurrentIndex + 1 );
				return;
			}
			const nextId = neighbourTile( window.mvsGridRegistry || [], state.lightboxTileId, state.lightboxGroupItems.map( ( i ) => i.id ), 1 );
			if ( nextId ) {
				enterGroupAt = 'start'; // Going forward into a gallery starts at its first photo.
				actions.openLightboxById( nextId );
			}
		},
		toggleLightboxFullscreen() {
			state.lightboxFullscreen = ! state.lightboxFullscreen;
		},
		closeLightbox() {
			const closedId = state.lightboxMediaId;
			state.lightboxFullscreen = false;
			// Pause any playing video/audio before closing.
			const video = document.querySelector( '.mvs-lightbox-video' );
			if ( video ) {
				video.pause();
				video.removeAttribute( 'src' );
			}
			const audio = document.querySelector( '.mvs-lightbox-audio' );
			if ( audio ) {
				audio.pause();
				audio.removeAttribute( 'src' );
			}
			state.lightboxVisible = false;
			state.lightboxMediaData = null;
			state.lightboxGroupItems = [];
			state.lightboxComments = [];
			state.lightboxTotalComments = 0;
			state.lightboxReactions = {};
			state.lightboxUserReaction = '';
			state.lightboxIsFavorited = false;
			state.lightboxStats = {};
			state.lightboxCommentText = '';
			document.body.style.overflow = '';
			window.mvsEmit( 'lightbox-close', { id: closedId } );
		},
		handleModalClick( event ) {
			event.stopPropagation();
		},
		handleLightboxKeydown( event ) {
			// Tab is trapped BEFORE the Escape branch and before the typing
			// guard, because it applies whether or not the member is in a
			// field — a text input inside the dialog is still inside it.
			// Topmost dialog first: the confirm sits over the edit modal, which
			// can sit over the lightbox.
			if ( event.key === 'Tab' && state.confirmVisible ) {
				dialogTrapTab( event, '.mvs-confirm-overlay:not([hidden]) .mvs-confirm' );
				return;
			}
			if ( event.key === 'Tab' && state.editModalOverlayVisible ) {
				dialogTrapTab( event, '.mvs-edit-modal' );
				return;
			}
			if ( event.key === 'Tab' && state.lightboxVisible ) {
				dialogTrapTab( event, '.mvs-lightbox' );
				return;
			}
			if ( event.key === 'Tab' && state.uploadModalVisible ) {
				dialogTrapTab( event, UPLOAD_MODAL );
				return;
			}

			if ( event.key === 'Escape' ) {
				if ( state.confirmVisible ) {
					actions.handleConfirmCancel();
				} else if ( state.editModalOverlayVisible ) {
					actions.closeEditModal();
				} else if ( state.uploadModalVisible ) {
					actions.closeUploadModal();
				} else if ( state.lightboxVisible ) {
					// Escape steps out of fullscreen first, then closes — so a
					// single Escape does not both un-maximise and dismiss.
					if ( state.lightboxFullscreen ) {
						state.lightboxFullscreen = false;
					} else {
						actions.closeLightbox();
					}
				}
			} else if ( state.lightboxVisible ) {
				// Not while the member is typing. This handler is bound with
				// `data-wp-on-document--keydown`, so it sees every key in the
				// document — including the ones going into the comment box and
				// the "+ New collection" field inside the lightbox itself. The
				// f/F shortcut ate the `f` of "Office" and jumped to fullscreen,
				// and Arrow keys navigated the gallery instead of moving the
				// caret.
				//
				// Guards the SHORTCUT branch only, deliberately: Escape is
				// handled above and must keep working from inside a field —
				// that is how a member backs out of one.
				if ( isTextEntry( event.target ) ) {
					return;
				}

				// The arrow pointing at an item opens it, so right-to-left swaps the keys (as the swipe does).
				const rtl = 'rtl' === document.documentElement.dir;
				const back = rtl ? 'ArrowRight' : 'ArrowLeft';
				const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
				if ( event.key === back && state.lightboxHasPrev ) {
					actions.lightboxPrev();
				} else if ( event.key === forward && state.lightboxHasNext ) {
					actions.lightboxNext();
				} else if ( ( event.key === 'f' || event.key === 'F' ) && ! state.lightboxHideFullscreen ) {
					state.lightboxFullscreen = ! state.lightboxFullscreen;
				}
			}
		},
	} ),
	callbacks: {
		// Pro sanitises this server-side (wp_kses on the rendered document), and
		// it only ever contains the text/markdown/csv tier - no script tier
		// reaches a REST response. Written with innerHTML rather than data-wp-text
		// because it is markup, not text.
		lightboxDocViewer() {
			const el = getElement()?.ref;
			if ( ! el ) {
				return;
			}
			const html = state.lightboxMediaData?.doc_viewer_html || '';
			if ( el.innerHTML !== html ) {
				el.innerHTML = html;
			}
		},
		/**
		 * Move focus into the dialog once it is genuinely on screen.
		 *
		 * Bound with `data-wp-watch` on the overlay, so it runs after the
		 * render that removes `hidden` — the earliest point at which anything
		 * inside can take focus at all. Runs on every change, so it checks
		 * whether focus is already inside and does nothing if so; otherwise
		 * navigating between gallery images would yank focus back to Close
		 * mid-interaction.
		 */
		lightboxFocus() {
			const box = document.querySelector( '.mvs-lightbox' );

			if ( ! box ) {
				return;
			}

			// CLOSING — hand focus back to whatever opened it.
			//
			// Restoring inside closeLightbox() looked right and did not work:
			// it runs before the render, so focus landed on the trigger and was
			// then dropped to <body> when the framework re-rendered the grid.
			// Measured. Both directions therefore live here, after the render
			// that actually changed what is on screen.
			if ( ! state.lightboxVisible ) {
				// After Next or Previous, return to the visible tile of the item now shown (in the opener's list when known).
				const opener = lightboxReturnFocus;
				const scope = opener?.closest?.( '[data-wp-interactive]' ) || document;
				const shown = state.lightboxTileId
					? [ ...scope.querySelectorAll( '[data-media-id="' + Number( state.lightboxTileId ) + '"]' ) ]
						.map( ( tile ) => ( tile.matches( 'a, button' ) ? tile : tile.querySelector( 'a' ) || tile.querySelector( 'button' ) ) )
						.find( ( el ) => el && ! el.closest( '.mvs-lightbox' ) && el.getClientRects().length )
					: null;
				const stayed = opener && Number( opener.closest?.( '[data-media-id]' )?.dataset.mediaId ) === Number( state.lightboxTileId );
				const back = stayed ? opener : shown || opener;

				lightboxReturnFocus = null;

				if ( back && typeof back.focus === 'function' && document.contains( back ) ) {
					back.focus();
				}

				return;
			}

			// OPENING — put focus inside, unless it is already there. That
			// check matters: this runs on every state change, and without it
			// navigating between gallery images would yank focus back to Close
			// mid-interaction.
			if ( box.contains( document.activeElement ) ) {
				return;
			}

			// The close button first: it is the control a member most often
			// wants, and landing there makes the dialog's boundary obvious.
			const target = box.querySelector( '.mvs-lightbox-close' ) || dialogFocusables( '.mvs-lightbox' )[ 0 ];

			if ( target ) {
				target.focus();
			}
		},
		/**
		 * Same job as lightboxFocus for the shell upload modal: after the render
		 * that reveals it, move focus to Close; after the one that hides it, hand
		 * focus back to the opener.
		 */
		uploadModalFocus() {
			const box = document.querySelector( UPLOAD_MODAL );

			if ( ! box ) {
				return;
			}

			if ( ! state.uploadModalVisible ) {
				const back = uploadReturnFocus;

				uploadReturnFocus = null;

				if ( ! back ) {
					return;
				}

				// Opened from the FAB menu, whose item is hidden again by now:
				// the FAB itself is the control that brought the member here.
				const target =
					document.contains( back ) && back.getClientRects().length
						? back
						: document.querySelector( '.mvs-fab' );

				if ( target ) {
					target.focus();
				}

				return;
			}

			if ( box.contains( document.activeElement ) ) {
				return;
			}

			const target =
				box.querySelector( '.mvs-modal-close' ) ||
				dialogFocusables( UPLOAD_MODAL )[ 0 ];

			if ( target ) {
				target.focus();
			}
		},
		// Inject trusted badge HTML (verified-member, VIP, etc.) into the
		// lightbox author sibling node. The Interactivity API has no built-in
		// HTML directive — `data-wp-text` would render markup as literal text
		// and there is no `data-wp-bind--inner-html`. Wiring this through
		// `data-wp-init` (initial render) + `data-wp-watch` (reactive on
		// lightbox media change) keeps it in sync as the user navigates
		// between media in a gallery.
		//
		// Source markup is server-controlled — built by the
		// `mvs_user_badge_html` PHP filter chain and surfaced as
		// `author_data.badge_html` in the REST response. Plugins hooking
		// that filter must return trusted markup; the lightbox treats it
		// the same way PHP templates treat the existing
		// `mvs_user_display_name` filter (rendered through `wp_kses_post()`).
		// We use DOMParser + `replaceChildren` instead of `innerHTML` to
		// keep the call site explicit about the parse-then-attach flow.
		renderAuthorBadge() {
			const { ref } = getElement();
			if ( ! ref ) {
				return;
			}
			const html = state.lightboxAuthorBadgeHtml || '';
			if ( '' === html ) {
				ref.replaceChildren();
				return;
			}
			const parsed = new DOMParser().parseFromString( html, 'text/html' );
			ref.replaceChildren( ...parsed.body.childNodes );
		},
	},
} );

// Bridge: expose openLightboxById to vanilla JS (used by load-more.js delegated click handler).
window.mvsOpenLightbox = function ( mediaId ) {
	actions.openLightboxById( mediaId );
};

/**
 * MVS router store — client-side navigation via @wordpress/interactivity-router.
 *
 * `state.clientNav` and `state.denyPaths` are seeded server-side by
 * templates/partials/router-region-open.php via wp_interactivity_state().
 * Do not define JS defaults here — the server seed is the source of truth.
 *
 * The navigate action is attached to the router-region wrapper via
 * data-wp-on--click="actions.navigate" so it delegates all internal link
 * clicks from a single persistent element and survives router swaps.
 */
const { state: mvsState } = store( 'mvs', {
	actions: syncEvents( {
		*navigate( event ) {
			const link = event.target?.closest?.( 'a' );
			const href = link?.href;
			if ( ! href ) return;
			if ( event.defaultPrevented ) return;
			// Grid-tile media links are owned by the lightbox handler
			// (assets/js/frontend/load-more.js): clicking a tile opens the
			// in-page lightbox and keeps the user on the current grid. Do NOT
			// client-navigate those — otherwise both handlers fire and the
			// lightbox stacks over an already-navigated single-media page
			// (the "close reveals the wrong page" / "overlay blocks clicks"
			// failures). Author and other links inside a card are not
			// .mvs-grid-item-link, so they still client-navigate normally.
			// The list is load-more.js's (window.mvsMediaTileLink), so every
			// layout's tile link is covered, load-more tiles included.
			if ( link.matches( window.mvsMediaTileLink || '.mvs-grid-item-link' ) ) return;
			const rawHref = link.getAttribute( 'href' );
			if ( ! rawHref || '#' === rawHref.charAt( 0 ) ) return;
			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ||
				event.button !== 0 || link.hasAttribute( 'download' ) ||
				( link.target && link.target !== '_self' ) ||
				link.origin !== window.location.origin ) return;
			// Feature flag (server-seeded). Disabled => native full-load.
			if ( ! mvsState.clientNav ) return;
			// Deny-list: routes that must full-load. mvsState.denyPaths is an array of
			// path-prefix strings seeded server-side (Task 6 populates it; treat an
			// empty/absent array as "deny nothing").
			const path = link.pathname || '';
			const deny = Array.isArray( mvsState.denyPaths ) ? mvsState.denyPaths : [];
			if ( deny.some( ( p ) => p && ( path === p || path.indexOf( p ) === 0 ) ) ) return;
			event.preventDefault();
			try {
				const router = yield import( '@wordpress/interactivity-router' );
				yield router.actions.navigate( href );
				// The router swaps in the fetched page's matching region. If the
				// target page has no [data-wp-router-region="mvs/main"] wrapper
				// (e.g. a Pro non-grid Explore layout whose template omits it),
				// the swap yields EMPTY content instead of throwing, leaving a
				// blank page. Detect the empty swap and fall back to a full load
				// so the user never sees a blank screen.
				const region = document.querySelector( '[data-wp-router-region="mvs/main"]' );
				// A page whose content needs scripts this page never loaded (the PDF
				// viewer) marks itself data-mvs-full-load; the router swaps markup,
				// not scripts, so load it for real.
				if ( ! region || region.children.length === 0 || region.querySelector( '[data-mvs-full-load]' ) ) {
					window.location.href = href;
					return;
				}
				window.mvsEmit( 'navigated', { href } );
				if ( ! region.hasAttribute( 'tabindex' ) ) region.setAttribute( 'tabindex', '-1' );
				region.focus( { preventScroll: true } );
				window.scrollTo( 0, 0 );
			} catch ( e ) {
				window.location.href = href; // never strand the user
			}
		},
	} ),
} );

// Bridge: expose openEditModal to vanilla JS (used by bp-actions.js
// delegated click handler on .mvs-media-edit-btn).
window.mvsOpenEditModal = function ( mediaId ) {
	actions.openEditModal( mediaId );
};

// Bridge: the toast for vanilla JS (bp-actions.js delete confirmations).
window.mvsSharedUI = {
	showToast: ( message, type ) => actions.showToast( message, type ),
};

// Swipe between items on touch. One listener for every lightbox: it clicks
// the visible prev/next button, so the Interactivity lightbox and the BP
// clone (whose buttons have their own delegated handlers) move the same way.
// ponytail: a swipe that starts on a <video>/<audio> is left to the player's
// scrubber; add a dedicated swipe zone if members ask for it there too.
( () => {
	let startX = 0;
	let startY = 0;
	let stage = null;

	document.addEventListener( 'touchstart', ( event ) => {
		stage = null;
		if ( event.touches.length !== 1 ) return;
		const target = event.target instanceof Element ? event.target : null;
		const media = target?.closest( '.mvs-lightbox-media' );
		if ( ! media || target.closest( 'video, audio' ) ) return;
		stage = media;
		startX = event.touches[ 0 ].clientX;
		startY = event.touches[ 0 ].clientY;
	}, { passive: true } );

	document.addEventListener( 'touchend', ( event ) => {
		if ( ! stage || ! event.changedTouches.length ) return;
		const dx = event.changedTouches[ 0 ].clientX - startX;
		const dy = event.changedTouches[ 0 ].clientY - startY;
		const media = stage;
		stage = null;
		if ( Math.abs( dx ) < 50 || Math.abs( dx ) <= Math.abs( dy ) ) return;
		// Swiping left shows the next item; mirrored in right-to-left layouts.
		const rtl = 'rtl' === document.documentElement.dir;
		const next = ( dx < 0 ) !== rtl;
		media.querySelector( next ? '.mvs-lightbox-nav--next:not([hidden])' : '.mvs-lightbox-nav--prev:not([hidden])' )?.click();
	}, { passive: true } );
} )();
