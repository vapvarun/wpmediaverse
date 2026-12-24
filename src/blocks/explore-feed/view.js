/**
 * Interactivity API store for the explore-feed block.
 *
 * @package WPMediaVerse
 */

import { store, getContext, getElement } from '@wordpress/interactivity';
import { syncEvents } from '../../../assets/js/frontend/sync-events.js';
import { plainText } from '../../../assets/js/frontend/plain-text.js';

// i18n: this is a script MODULE, so window.wp.i18n.__() is English-locked here
// (no getLocaleData for the domain). Strings are PHP-translated and injected into
// interactivity state by render.php via wp_interactivity_state(); read them as
// `state.i18n.<key>` with an English fallback.

/**
 * Build the thumbnail node(s) for a Load More media item.
 *
 * Prefers the canonical shared builder (window.mvsCardBuilders.buildThumbnail,
 * the JS mirror of PHP TemplateHelpers::media_thumbnail) so every JS-rendered
 * card — image, video, audio — renders identical markup to the server-rendered
 * grid and always uses thumbnail_url instead of the full-resolution file_url.
 *
 * The explore-feed block can be placed on any page, where mvsCardBuilders is
 * not guaranteed to be enqueued. When it's absent we fall back to a minimal
 * inline mirror that still (a) renders all media types and (b) prefers the
 * thumbnail over the full-res file.
 *
 * @param {Object} item  REST API media object.
 * @return {Array<HTMLElement>} Nodes to append to the link wrapper.
 */
function buildThumbnailNodes( item ) {
	const builders = window.mvsCardBuilders;
	if ( builders && typeof builders.buildThumbnail === 'function' ) {
		return builders.buildThumbnail( item, { alt: item.alt || item.title } );
	}

	// Fallback mirror of TemplateHelpers::media_thumbnail() type handling.
	const mediaType = item.media_type || '';
	const thumbUrl = item.thumbnail_url || '';
	const fileUrl = item.file_url || '';
	const alt = plainText( item.alt || item.title );
	const nodes = [];

	// Video-first, mirroring PHP media_thumbnail() / card-builders
	// buildMediaThumbnail: a streamable video ALWAYS renders as a <video>
	// first-frame preview (poster = thumbUrl fallback), so a posterless upload
	// shows its real first frame instead of the default-poster placeholder.
	if ( 'video' === mediaType && fileUrl ) {
		const video = document.createElement( 'video' );
		video.className = 'mvs-grid-video-preview';
		video.src = fileUrl;
		video.preload = 'none';
		video.muted = true;
		video.setAttribute( 'playsinline', 'playsinline' );
		video.setAttribute( 'aria-hidden', 'true' );
		// Downloads off: the player guard refuses "Save video as" on it.
		if ( false === item.allow_download ) {
			video.setAttribute( 'controlsList', 'nodownload' );
		}
		if ( thumbUrl ) {
			video.poster = thumbUrl;
		}
		nodes.push( video );
		return nodes;
	}

	// Static <img> — images (and audio with embedded art). Videos handled above.
	if ( thumbUrl ) {
		const img = document.createElement( 'img' );
		img.className = 'mvs-media-thumb';
		img.src = thumbUrl;
		img.alt = alt;
		img.loading = 'lazy';
		nodes.push( img );
		return nodes;
	}

	const placeholderClass =
		'audio' === mediaType
			? 'mvs-grid-item-placeholder mvs-grid-item-placeholder--audio'
			: 'video' === mediaType
				? 'mvs-grid-item-placeholder mvs-grid-item-placeholder--video'
				: 'mvs-grid-item-placeholder mvs-grid-item-placeholder--generic';
	const placeholder = document.createElement( 'div' );
	placeholder.className = placeholderClass;
	nodes.push( placeholder );
	return nodes;
}

// Debounce-state map keyed by IA context so concurrent block instances
// on a single page don't share a timer.
const searchTimers = new WeakMap();

// In-flight AbortController per context so a slow first request can't
// land its results AFTER a fast second request — fixes the search
// autocomplete race where typing "ne" then "new" could leave "ne"
// suggestions visible if the "ne" response arrived second.
const searchAborters = new WeakMap();

// In-flight feed request per block grid: a newer filter or page aborts the
// older one so a slow response cannot land on top of the current type.
const feedAborters = new WeakMap();

/**
 * The grid of the block whose control fired the current action.
 *
 * Scoped to the block's own root so two feeds on one page never fill each
 * other. Must run before the first await, while the element scope is live.
 *
 * @return {HTMLElement|null} The block's .mvs-media-grid.
 */
function blockGrid() {
	const root = getElement()?.ref?.closest( '.mvs-explore-feed-block' );
	return root ? root.querySelector( '.mvs-media-grid' ) : null;
}

/**
 * Fetch one page of the feed into a block's grid.
 *
 * Page 1 replaces the grid (a type filter); a later page appends (Load More).
 *
 * @param {Object}           ctx  The block's IA context.
 * @param {HTMLElement|null} grid The block's grid.
 * @param {number}           page Page to fetch.
 */
async function loadPage( ctx, grid, page ) {
	// Keyed by grid: each filter button has its own context proxy.
	const key = grid || ctx;
	const inflight = feedAborters.get( key );
	if ( inflight ) inflight.abort();
	const aborter = new AbortController();
	feedAborters.set( key, aborter );
	ctx.loading = true;

	try {
		const url = new URL( ctx.restUrl );
		url.searchParams.set( 'page', page );
		url.searchParams.set( 'per_page', ctx.perPage );
		if ( ctx.filter ) url.searchParams.set( 'media_type', ctx.filter );
		// Not ctx.search: the box only suggests, so its text never changes what the grid holds.

		const res = await window.mvsRest.restFetch( url.toString(), { signal: aborter.signal } );
		if ( feedAborters.get( key ) !== aborter ) return;
		if ( ! res.ok ) {
			// Throw so the catch surfaces a retry toast instead of swallowing.
			throw new Error( 'mvs-explore-feed-failed' );
		}
		const data = Array.isArray( res.data ) ? res.data : [];
		// X-WP-TotalPages drives infinite scroll; restFetch exposes it via res.headers.
		const total = parseInt( ( res.headers && res.headers.get && res.headers.get( 'X-WP-TotalPages' ) ) || '1', 10 );
		ctx.page = page;
		ctx.hasMore = page < total;

		if ( 1 === page ) {
			// A type that matched nothing shows the empty panel; All always brings the grid back.
			ctx.typeEmpty = '' !== ctx.filter && 0 === data.length;
			if ( grid ) grid.replaceChildren();
		}
		// Append items to the grid using safe DOM methods. Mirrors the
		// server-rendered card in render.php exactly: a typed grid item
		// wrapping a permalink anchor (with a media-type-aware thumbnail)
		// plus a title overlay. Every media type — image, video, audio —
		// renders here; appending only image/* items would silently drop video and
		// audio results from the REST page. Thumbnails come from buildThumbnailNodes (thumbnail_url),
		// never the full-resolution file_url.
		if ( grid && data.length ) {
			data.forEach( ( item ) => {
				const div = document.createElement( 'div' );
				div.className = 'mvs-grid-item';
				if ( item.media_type ) {
					div.setAttribute( 'data-media-type', item.media_type );
				}

				// Aspect ratio for `original` (justified-rows) mode — the
				// same contract as TemplateHelpers::grid_item_ar_style()
				// and card-builders.js. Without it an appended tile takes
				// a landscape share of the row whatever its real shape,
				// so page 2 would not match page 1.
				const arW = item.width || 0;
				const arH = item.height || 0;
				let ar = arW > 0 && arH > 0 ? arW / arH : 1.5;
				ar = Math.max( 0.3, Math.min( 4, ar ) );
				div.style.setProperty( '--mvs-ar', ar.toFixed( 4 ) );

				const anchor = document.createElement( 'a' );
				anchor.href = item.link || '#';
				buildThumbnailNodes( item ).forEach( ( node ) => {
					anchor.appendChild( node );
				} );
				div.appendChild( anchor );

				const overlay = document.createElement( 'div' );
				overlay.className = 'mvs-grid-item-overlay';
				const title = document.createElement( 'span' );
				title.className = 'mvs-grid-item-title';
				title.textContent = plainText( item.title );
				overlay.appendChild( title );
				div.appendChild( overlay );

				grid.appendChild( div );
			} );
		}
	} catch ( err ) {
		if ( feedAborters.get( key ) !== aborter || ( err && err.name === 'AbortError' ) ) return;
		// Surface the failure instead of swallowing it — keep ctx.hasMore so
		// the member can retry rather than seeing a silently dead feed.
		try {
			store( 'mvs/shared-ui' ).actions.showToast( ( state.i18n?.loadMoreError || 'Couldn’t load more. Tap to retry.' ), 'error' );
		} catch ( e ) {}
	}

	ctx.loading = false;
}

const { state } = store( 'mvs/explore-feed', {
	state: {
		get isActiveFilter() {
			const itemCtx = getContext();
			return itemCtx.filterValue === getContext().filter;
		},
		get hasSuggestions() {
			const ctx = getContext();
			return ctx.suggestionsOpen && Array.isArray( ctx.suggestions ) && ctx.suggestions.length > 0;
		},
		// Arrow keys move suggestionHighlight; these make that visible and
		// announced (aria-selected + aria-activedescendant). Options are
		// id'd by position, which is what the highlight counts.
		get suggestionId() {
			const ctx = getContext();
			return 'mvs-explore-sugg-' + ( ctx.suggestions || [] ).indexOf( ctx.item );
		},
		get isSuggestionHighlighted() {
			const ctx = getContext();
			return ( ctx.suggestions || [] ).indexOf( ctx.item ) === ( ctx.suggestionHighlight ?? -1 );
		},
		get activeSuggestionId() {
			const ctx = getContext();
			const idx = ctx.suggestionHighlight ?? -1;
			return state.hasSuggestions && idx >= 0 ? 'mvs-explore-sugg-' + idx : null;
		},
	},
	actions: syncEvents( {
		async setFilter() {
			const ctx = getContext();
			const grid = blockGrid();
			ctx.filter = ctx.filterValue;
			// Page 1 of the new type replaces this block's grid.
			await loadPage( ctx, grid, 1 );
		},
		handleSearch( event ) {
			const ctx = getContext();
			ctx.search = event.target.value;

			// Reset highlight when the query changes so arrow nav is sane.
			ctx.suggestionHighlight = -1;

			// Debounced fetch of title matches — same /media REST endpoint
			// the loadMore flow uses, just with per_page capped at 8.
			const existing = searchTimers.get( ctx );
			if ( existing ) clearTimeout( existing );

			const query = ( ctx.search || '' ).trim();
			if ( query.length < 2 ) {
				ctx.suggestions = [];
				ctx.suggestionsOpen = false;
				return;
			}

			const timer = setTimeout( async () => {
				// Abort any in-flight request for this context so its late
				// response can't overwrite the current query's results.
				const inflight = searchAborters.get( ctx );
				if ( inflight ) inflight.abort();
				const aborter = new AbortController();
				searchAborters.set( ctx, aborter );

				try {
					const url = new URL( ctx.restUrl );
					url.searchParams.set( 's', query );
					url.searchParams.set( 'per_page', '8' );
					url.searchParams.set( 'page', '1' );
					if ( ctx.filter ) url.searchParams.set( 'media_type', ctx.filter );

					const res = await window.mvsRest.restFetch( url.toString(), {
						signal: aborter.signal,
					} );
					if ( ! res.ok ) return;
					const data = res.data;
					if ( ! Array.isArray( data ) ) return;

					// Drop the result if a newer request superseded us mid-flight
					// (the WeakMap entry was reassigned by a later keystroke).
					if ( searchAborters.get( ctx ) !== aborter ) return;

					ctx.suggestions = data.slice( 0, 8 ).map( ( item ) => ( {
						id: item.id || 0,
						title: plainText( item.title ) || ( state.i18n?.untitled || '(untitled)' ),
						thumb: item.thumbnail_url || '',
						url: item.link || '',
					} ) );
					ctx.suggestionsOpen = true;
				} catch ( err ) {
					// AbortError is expected when a newer keystroke supersedes
					// us. Anything else stays silent — autocomplete is
					// enhancement, not load-blocking.
					if ( err && err.name !== 'AbortError' ) {
						// no-op — autocomplete failures shouldn't surface to UX.
					}
				}
			}, 250 );
			searchTimers.set( ctx, timer );
		},
		handleSearchKeydown( event ) {
			const ctx = getContext();
			if ( ! ctx.suggestionsOpen || ! Array.isArray( ctx.suggestions ) || ctx.suggestions.length === 0 ) {
				if ( event.key === 'Escape' ) {
					ctx.search = '';
					ctx.suggestions = [];
					ctx.suggestionsOpen = false;
				}
				return;
			}

			if ( event.key === 'ArrowDown' ) {
				event.preventDefault();
				ctx.suggestionHighlight = Math.min(
					( ctx.suggestionHighlight ?? -1 ) + 1,
					ctx.suggestions.length - 1
				);
			} else if ( event.key === 'ArrowUp' ) {
				event.preventDefault();
				ctx.suggestionHighlight = Math.max( ( ctx.suggestionHighlight ?? 0 ) - 1, -1 );
			} else if ( event.key === 'Enter' ) {
				const idx = ctx.suggestionHighlight ?? -1;
				if ( idx >= 0 && idx < ctx.suggestions.length ) {
					event.preventDefault();
					const target = ctx.suggestions[ idx ];
					if ( target?.url ) window.location.href = target.url;
				}
			} else if ( event.key === 'Escape' ) {
				event.preventDefault();
				ctx.suggestionsOpen = false;
				ctx.suggestionHighlight = -1;
			}
		},
		selectSuggestion() {
			const itemCtx = getContext();
			if ( itemCtx?.item?.url ) {
				window.location.href = itemCtx.item.url;
			}
		},
		closeSuggestions() {
			const ctx = getContext();
			// Delay so a click on a suggestion still fires before the
			// dropdown unmounts (focusout fires before click).
			setTimeout( () => {
				ctx.suggestionsOpen = false;
				ctx.suggestionHighlight = -1;
			}, 150 );
		},
		async loadMore() {
			const ctx = getContext();
			await loadPage( ctx, blockGrid(), ctx.page + 1 );
		},
	} ),
} );
