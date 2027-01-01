/**
 * Load More button handler + delegated lightbox click.
 *
 * Pure vanilla JS — no Interactivity API, no jQuery.
 * Reads config from data attributes on the button element.
 * Appends cards built by window.mvsCardBuilders[layout].
 * Maintains window.mvsGridRegistry for lightbox prev/next.
 *
 * Nav-safe by DOCUMENT-LEVEL DELEGATION: both the grid lightbox click and the
 * Load More click are bound once on `document`, so they survive client-side
 * region swaps with zero re-wiring. An earlier version re-wired per-element on
 * `mvs:navigated` guarded by a `data-mvs-wired` attribute — but the iAPI router
 * morphs/reuses region nodes, leaving that attribute and the click listener in
 * an inconsistent state (race: sometimes the swapped button was left dead,
 * sometimes double-bound). Delegation removes the element-identity dependency
 * entirely. Per-button state (page cursor, loading) lives on the button's own
 * dataset/class so a freshly-swapped button starts clean from its server values.
 *
 * @package WPMediaVerse
 */

( function () {
	'use strict';

	// Auto-load observer (set up at the bottom), re-armed after each page.
	var autoObserver = null;

	// Album owner: the same wrap templates/album.php renders, so an appended item can be moved too, and an appended
	// image can be picked as the cover.
	function wrapForOwner( node, mediaId, label, isImage, moveButtons ) {
		var wrap = document.createElement( 'div' );
		wrap.className = 'mvs-album-item-wrap';
		wrap.dataset.mediaId = String( mediaId );
		wrap.dataset.mvsOrderItem = String( mediaId );
		// The wrap is the grid's tile, so it takes the tile's width.
		wrap.style.setProperty( '--mvs-ar', node.style.getPropertyValue( '--mvs-ar' ) );
		wrap.appendChild( node );
		if ( moveButtons ) {
			wrap.appendChild( moveButtons.cloneNode( true ) );
		}
		if ( ! isImage ) {
			return wrap;
		}
		var btn = document.createElement( 'button' );
		btn.type = 'button';
		btn.className = 'mvs-album-set-cover';
		btn.dataset.mediaId = String( mediaId );
		btn.innerHTML = '<span class="mvs-icon"><i data-lucide="star" aria-hidden="true"></i></span><span class="mvs-album-set-cover__label"></span>';
		btn.lastChild.textContent = label;
		wrap.appendChild( btn );
		return wrap;
	}

	// Rebuild the flat media-id registry the lightbox uses for prev/next from
	// whatever grid container is on the page right now (current or swapped-in).
	function rebuildRegistry( gridContainer ) {
		if ( ! gridContainer ) {
			return;
		}
		var ids = [];
		gridContainer.querySelectorAll( '[data-media-id]' ).forEach( function ( el ) {
			var id = parseInt( el.dataset.mediaId, 10 );
			if ( id && ids.indexOf( id ) === -1 ) {
				ids.push( id );
			}
		} );
		window.mvsGridRegistry = ids;
	}

	// The links that open the lightbox instead of navigating, in every layout.
	// Published so the client-nav handler (shared-ui navigate) skips exactly
	// these: with one list, a layout added here can't be half-claimed by both.
	var MEDIA_TILE_LINK = '.mvs-grid-item-link, .mvs-flickr-item__link, .mvs-dribbble-card__image, .mvs-pinterest-card__image';
	window.mvsMediaTileLink = MEDIA_TILE_LINK;

	// --- Delegated lightbox open: any [data-media-id] click inside a grid. ---
	document.addEventListener( 'click', function ( e ) {
		// If the IAPI navigate action on #mvs-app already claimed this click
		// (client-nav is enabled and the link targets an internal route), it will
		// have called event.preventDefault() before bubbling reaches document.
		// Stand down — the page is already navigating; opening the lightbox on
		// top of a navigation would stack the overlay on the wrong page.
		if ( e.defaultPrevented ) {
			return;
		}

		var card = e.target.closest( '[data-media-id]' );
		if ( ! card ) {
			return;
		}
		var gridContainer = card.closest( '[data-mvs-grid-container]' );
		if ( ! gridContainer ) {
			return;
		}

		// Don't intercept clicks on links that should navigate (author links,
		// etc.). Only intercept the card itself or its primary media link.
		var clickedLink = e.target.closest( 'a' );
		if ( clickedLink && clickedLink !== card ) {
			if ( ! clickedLink.matches( MEDIA_TILE_LINK ) ) {
				return; // author / navigation link — let it through.
			}
		}

		// Opening the link in a new tab or window is the browser's to handle.
		if ( clickedLink && ( e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) ) {
			return;
		}

		// Interactive control BUTTONS inside a card (like, comment, bookmark,
		// share, mute, follow, carousel, expand, etc.) run their own action — the
		// generic lightbox-open must not swallow their clicks (the expand button
		// even opens the lightbox via its own action). Match only <button>, NOT
		// any [data-wp-on--click] ancestor: the whole app is wrapped in
		// #mvs-app[data-wp-on--click="actions.navigate"] (client-nav), so matching
		// that ancestor bailed on every click and the lightbox never opened.
		// Form controls too, not just buttons: Pro's Instagram layout puts a
		// comment <input> inside the [data-media-id] card, so typing in it opened
		// the lightbox instead. Asking "is this an
		// interactive control" beats listing the layouts that have one — the next
		// layout with a field would have reintroduced it (Coding Rule 22).
		if ( e.target.closest( 'button, input, textarea, select, label, [contenteditable]' ) ) {
			return;
		}
		// The owner is arranging this album: a tap beside the arrows opens nothing.
		if ( gridContainer.closest( '.is-arranging' ) ) {
			e.preventDefault();
			return;
		}

		var mediaId = parseInt( card.dataset.mediaId, 10 );
		// Never cancel a click nothing will handle: without the lightbox the
		// tile's own link opens the media page.
		if ( ! mediaId || ! window.mvsOpenLightbox ) {
			return;
		}
		e.preventDefault();

		// Registry reflects the CURRENT grid (handles appended + swapped items).
		rebuildRegistry( gridContainer );

		// Bridge to the Interactivity API lightbox via the global exposed by the
		// shared-ui store.
		window.mvsOpenLightbox( mediaId );
	} );

	// --- Delegated Load More: any .mvs-load-more-btn click. ---
	document.addEventListener( 'click', function ( e ) {
		var loadMoreBtn = e.target.closest( '.mvs-load-more-btn' );
		if ( ! loadMoreBtn ) {
			return;
		}
		if ( loadMoreBtn.classList.contains( 'is-loading' ) ) {
			return;
		}

		var loadMoreWrap = loadMoreBtn.closest( '.mvs-load-more' );
		var endMessage   = document.querySelector( '.mvs-load-more-end' );

		var config = {
			restUrl: loadMoreBtn.dataset.restUrl || '/wp-json/mvs/v1/',
			perPage: parseInt( loadMoreBtn.dataset.perPage, 10 ) || 12,
			endpoint: loadMoreBtn.dataset.endpoint || 'media',
			layout: loadMoreBtn.dataset.layout || 'grid',
			setCover: loadMoreBtn.dataset.setCover || '',
			tag: loadMoreBtn.dataset.tag || '',
			category: loadMoreBtn.dataset.category || '',
			mediaType: loadMoreBtn.dataset.mediaType || '',
			search: loadMoreBtn.dataset.search || '',
			scope: loadMoreBtn.dataset.scope || '',
			author: loadMoreBtn.dataset.author || '',
			group: loadMoreBtn.dataset.group || '',
			groupCovers: loadMoreBtn.dataset.groupCovers === 'true',
		};

		// Page cursor lives on the button's dataset so it persists across clicks
		// AND a freshly-swapped button (which carries only its server data-page)
		// resumes correctly. dataset.currentPage tracks our running position.
		var page = parseInt( loadMoreBtn.dataset.currentPage || loadMoreBtn.dataset.page, 10 ) || 1;
		page += 1;
		loadMoreBtn.dataset.currentPage = String( page );

		loadMoreBtn.classList.add( 'is-loading' );

		function showEnd() {
			if ( loadMoreWrap ) {
				loadMoreWrap.style.display = 'none';
			}
			if ( endMessage ) {
				endMessage.removeAttribute( 'hidden' );
			}
			loadMoreBtn.classList.remove( 'is-loading' );
		}

		// A network/server error is NOT end-of-feed. Keep the button visible and
		// clickable (clicking retries the same page) and tell the user — never
		// call showEnd() on error, which would falsely read "You're all caught up".
		function showError() {
			loadMoreBtn.classList.remove( 'is-loading' );
			// No auto-retry loop: the retry is a deliberate tap.
			loadMoreBtn.dataset.autoFailed = '1';
			var msg = ( window.wp && window.wp.i18n )
				? window.wp.i18n.__( 'Couldn’t load more. Tap to retry.', 'wpmediaverse' )
				: 'Couldn’t load more. Tap to retry.';
			if ( typeof window.mvsToast === 'function' ) {
				window.mvsToast( msg, 'error' );
			}
		}

		var gridContainer = document.querySelector( '[data-mvs-grid-container]' );

		var url = new URL( config.restUrl + config.endpoint, window.location.origin );
		url.searchParams.set( 'page', page );
		url.searchParams.set( 'per_page', config.perPage );
		if ( config.tag ) url.searchParams.set( 'tag', config.tag );
		if ( config.category ) url.searchParams.set( 'category', config.category );
		if ( config.search ) url.searchParams.set( 's', config.search );
		if ( config.scope ) url.searchParams.set( 'scope', config.scope );
		if ( config.author ) url.searchParams.set( 'author', config.author );
		if ( config.group ) url.searchParams.set( 'group', config.group );
		if ( config.groupCovers ) url.searchParams.set( 'group_covers', '1' );

		// Keep the order the visitor chose. The Explore / profile toolbar on
		// every layout writes ?sort= & ?order= into the page URL and page 1 is
		// rendered in that order, so pages 2+ must ask for the same one.
		var pageQuery = new URLSearchParams( window.location.search );
		var sortKey   = pageQuery.get( 'sort' );
		if ( 'media' === config.endpoint && 'oldest' === sortKey ) {
			// The one-select spelling of created_at ascending (2.6.0).
			url.searchParams.set( 'orderby', 'created_at' );
			url.searchParams.set( 'order', 'asc' );
		} else if ( 'media' === config.endpoint && sortKey && [ 'created_at', 'title', 'views', 'trending' ].indexOf( sortKey ) !== -1 ) {
			url.searchParams.set( 'orderby', sortKey );
			url.searchParams.set( 'order', 'asc' === pageQuery.get( 'order' ) ? 'asc' : 'desc' );
		}
		// And the type: a gallery's fixed type first, else the one the toolbar filtered to.
		var typeKey = config.mediaType || pageQuery.get( 'mvs_type' );
		if ( 'media' === config.endpoint && [ 'image', 'video', 'audio' ].indexOf( typeKey ) !== -1 ) {
			url.searchParams.set( 'media_type', typeKey );
		}

		window.mvsRest.restFetch( url.toString() )
			.then( function ( response ) {
				if ( ! response.ok ) {
					// Throw so the .catch below shows the retry state — returning
					// [] here would fall through to showEnd() = false "all caught up".
					throw new Error( 'mvs-load-more-failed' );
				}
				return response.data;
			} )
			.then( function ( items ) {
				if ( ! items || ! items.length ) {
					showEnd();
					return;
				}

				var builder = window.mvsCardBuilders && window.mvsCardBuilders[ config.layout ];
				if ( ! builder ) {
					builder = window.mvsCardBuilders && window.mvsCardBuilders.grid;
				}

				if ( builder && gridContainer ) {
					items.forEach( function ( item ) {
						var node = builder( item, gridContainer );
						if ( node && config.setCover ) {
							node = wrapForOwner( node, item.id, config.setCover, 'image' === item.media_type, gridContainer.querySelector( '.mvs-album-move' ) );
						}
						if ( node ) {
							gridContainer.appendChild( node );
						}
					} );
					gridContainer.dispatchEvent( new CustomEvent( 'mvs:items-appended', { bubbles: true } ) );
				}

				// Re-render any Lucide placeholders the builder added.
				if ( window.lucide && typeof window.lucide.createIcons === 'function' ) {
					window.lucide.createIcons();
				}

				// Keep the lightbox prev/next registry current.
				rebuildRegistry( gridContainer );

				if ( items.length < config.perPage ) {
					showEnd();
				}

				loadMoreBtn.classList.remove( 'is-loading' );

				// Re-arm: if the button is still in view (a short page), the
				// observer only fires again after a fresh observe().
				delete loadMoreBtn.dataset.autoFailed;
				if ( autoObserver ) {
					autoObserver.unobserve( loadMoreBtn );
					autoObserver.observe( loadMoreBtn );
				}
			} )
			.catch( function () {
				showError();
			} );
	} );

	// --- Auto-load: press Load More as it nears the viewport. The button stays
	// as the keyboard and no-IntersectionObserver fallback.
	// Only the first AUTO_PAGES pages load by themselves; after that the button
	// takes over so the footer stays reachable on a long feed.
	var AUTO_PAGES = 3;
	if ( 'IntersectionObserver' in window ) {
		autoObserver = new IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					var btn = entry.target;
					var start = parseInt( btn.dataset.page, 10 ) || 1;
					var at    = parseInt( btn.dataset.currentPage, 10 ) || start;
					if ( entry.isIntersecting && at < start + AUTO_PAGES && ! btn.classList.contains( 'is-loading' ) && ! btn.dataset.autoFailed ) {
						btn.click();
					}
				} );
			},
			{ rootMargin: '400px 0px' }
		);

		var watchButtons = function () {
			autoObserver.disconnect();
			document.querySelectorAll( '.mvs-load-more-btn' ).forEach( function ( btn ) {
				autoObserver.observe( btn );
			} );
		};
		watchButtons();
		// Client-side navigation swaps the region, and with it the button.
		document.addEventListener( 'mvs:navigated', watchButtons );
	}
}() );
