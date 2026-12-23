/**
 * Layout-specific JS card builders for Load More.
 *
 * Each function takes a REST API media JSON object and returns a DOM element
 * matching the corresponding PHP template's card HTML structure.
 *
 * ALL builders use safe DOM methods (createElement, textContent, setAttribute)
 * — NO innerHTML.
 *
 * @package WPMediaVerse
 * @since   1.1.0
 */
/* global DOMParser */
( function () {
	'use strict';

	/* ── Helpers ─────────────────────────────────────────────────────────── */

	/**
	 * A saved title, alt or description as the member typed it: titles keep "<" as "&lt;" and filtered HTML keeps
	 * "&" as "&amp;". Parsed into an inert document, so nothing in it runs (plain-text.js does the same for the blocks).
	 *
	 * @param {string} saved Value as REST returns it.
	 * @return {string} The text with tags dropped and entities decoded.
	 */
	function plain( saved ) {
		return saved
			? new DOMParser().parseFromString( String( saved ), 'text/html' )
					.body.textContent
			: '';
	}

	/**
	 * Shorthand for createElement.
	 *
	 * @param {string} tag
	 * @param {string} [className]
	 * @param {Object} [attrs]
	 * @return {HTMLElement}
	 */
	function el( tag, className, attrs ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( attrs ) {
			Object.keys( attrs ).forEach( function ( key ) {
				node.setAttribute( key, attrs[ key ] );
			} );
		}
		return node;
	}

	/**
	 * Create an SVG element with the given markup path.
	 *
	 * @param {string}  width
	 * @param {string}  height
	 * @param {string}  viewBox
	 * @param {Array}   children  Array of { tag, attrs } objects
	 * @param {Object}  [rootAttrs]
	 * @return {SVGElement}
	 */
	function svg( width, height, viewBox, children, rootAttrs ) {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'width', width );
		s.setAttribute( 'height', height );
		s.setAttribute( 'viewBox', viewBox );
		s.setAttribute( 'aria-hidden', 'true' );
		if ( rootAttrs ) {
			Object.keys( rootAttrs ).forEach( function ( key ) {
				s.setAttribute( key, rootAttrs[ key ] );
			} );
		}
		children.forEach( function ( child ) {
			var c = document.createElementNS( ns, child.tag );
			if ( child.attrs ) {
				Object.keys( child.attrs ).forEach( function ( key ) {
					c.setAttribute( key, child.attrs[ key ] );
				} );
			}
			s.appendChild( c );
		} );
		return s;
	}

	/**
	 * Get the media ID from a REST item, handling both `id` and `media_id`.
	 *
	 * @param {Object} item
	 * @return {number}
	 */
	function getId( item ) {
		return item.media_id || item.id;
	}

	/**
	 * The review marker page 1 prints (TemplateHelpers::review_badge()): "Under
	 * review" for a held or flagged item, "Not approved" for a rejected one.
	 *
	 * @param {Object} item REST media item.
	 * @return {HTMLElement|null}
	 */
	function reviewBadge( item ) {
		var i18n = window.mvsCardBuildersI18n || {};
		var state = item.moderation_status || 'approved';
		var label = '';
		if ( 'pending' === state || 'flagged' === state ) {
			label = i18n.underReview;
		} else if ( 'rejected' === state ) {
			label = i18n.notApproved;
		}
		if ( ! label ) {
			return null;
		}
		var badge = el( 'span', 'mvs-review-badge mvs-review-badge--tile' );
		badge.textContent = label;
		return badge;
	}

	/**
	 * Append the review marker to a tile's media container, when the item has one.
	 *
	 * @param {HTMLElement} parent Media container.
	 * @param {Object}      item   REST media item.
	 */
	function appendReviewBadge( parent, item ) {
		var badge = reviewBadge( item );
		if ( badge ) {
			parent.appendChild( badge );
		}
	}

	// Pro's own builders (Instagram) print the same marker.
	window.mvsReviewBadge = reviewBadge;

	/**
	 * A gallery cover's badge, as TemplateHelpers::gallery_badge() prints it: the count, and for a mixed gallery
	 * one icon per kind with the kinds named. Every layout builder adds it, since each hides the gallery's members.
	 *
	 * @param {Element} parent Positioned tile element.
	 * @param {Object}  item   REST media item (group_count, group_kinds).
	 */
	function appendGalleryBadge( parent, item ) {
		var count = parseInt( item.group_count, 10 ) || 0;
		if ( count < 2 ) {
			return;
		}
		var cbI18n = window.mvsCardBuildersI18n || {};
		var kinds = Array.isArray( item.group_kinds ) ? item.group_kinds : [];
		var mixed = kinds.length > 1;
		var badgeTitle = ( cbI18n[ 1 === count ? 'galleryItem' : 'galleryItems' ] || '%d' ).replace( '%d', count );
		if ( mixed ) {
			badgeTitle = ( cbI18n.galleryMix || '%1$s: %2$s' )
				.replace( '%1$s', badgeTitle )
				.replace( '%2$s', kinds.map( function ( k ) { return ( cbI18n.kinds || {} )[ k ] || k; } ).join( ', ' ) );
		}
		var badge = el( 'span', 'mvs-gallery-badge', { title: badgeTitle, 'aria-label': badgeTitle } );
		var kindIcons = { image: 'format-image', video: 'format-video', audio: 'format-audio', document: 'media-document', legacy_document: 'media-document' };
		( mixed ? kinds : [ '' ] ).forEach( function ( k ) {
			badge.appendChild( el( 'span', 'dashicons dashicons-' + ( kindIcons[ k ] || 'images-alt2' ) ) );
		} );
		badge.appendChild( document.createTextNode( ' ' + count ) );
		parent.appendChild( badge );
	}

	/**
	 * A tile's counts, the same markup as TemplateHelpers::render_grid_stats():
	 * Lucide icons (hydrated with the rest of the card), a screen-reader label
	 * and an aria-hidden number.
	 *
	 * @param {Object} stats { views, reactions, comments }.
	 * @return {HTMLElement}
	 */
	function statsBlock( stats ) {
		var i18n = window.mvsCardBuildersI18n || {};
		var wrap = el( 'div', 'mvs-grid-item-stats' );
		var labels = i18n.statLabels || {};
		[
			[ 'eye', stats.views, 'views' ],
			[ 'heart', stats.reactions || 0, 'reactions' ],
			[ 'message-circle', stats.comments || 0, 'comments' ],
		].forEach( function ( row, idx ) {
			if ( 0 === idx && ! row[ 1 ] ) {
				return; // Views only when there are some, as on page 1.
			}
			var stat = el( 'span', 'mvs-grid-stat' );
			stat.appendChild( el( 'i', '', { 'data-lucide': row[ 0 ], 'aria-hidden': 'true' } ) );
			var label = el( 'span', 'mvs-sr-only' );
			// shortcut: singular for 1, plural otherwise; languages with more plural forms get the plural.
			var forms = labels[ row[ 2 ] ] || [ '%s', '%s' ];
			label.textContent = forms[ 1 === Number( row[ 1 ] ) ? 0 : 1 ].replace( '%s', fmtNum( row[ 1 ] ) );
			stat.appendChild( label );
			var num = el( 'span', '', { 'aria-hidden': 'true' } );
			num.textContent = fmtNum( row[ 1 ] );
			stat.appendChild( num );
			wrap.appendChild( stat );
		} );
		return wrap;
	}

	/**
	 * Format a number with locale separators (mimics number_format_i18n).
	 *
	 * @param {number} n
	 * @return {string}
	 */
	function fmtNum( n ) {
		return ( typeof n === 'number' ) ? n.toLocaleString( document.documentElement.lang || undefined ) : '0';
	}

	/* ── Canonical media thumbnail builder ─────────────────────────────
	 * Mirror of PHP TemplateHelpers::media_thumbnail(). Every JS-rendered
	 * grid card MUST use this helper so video-preview / poster / placeholder
	 * branching stays identical across Explore, BP load-more, and any future
	 * layout. Returns one or more DOM nodes to append to the link wrapper.
	 *
	 * @param {Object} item      REST API media object.
	 * @param {Object} [opts]    { alt, showPlay }
	 * @return {Array<HTMLElement>} Nodes in order.
	 * ──────────────────────────────────────────────────────────────── */

	/* Inline Lucide SVG builders — match PHP TemplateHelpers::icon_* output
	 * so server-rendered and JS-rendered cards produce identical markup. */

	function lucideIconSvg( size, children, rootAttrs ) {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'xmlns', ns );
		s.setAttribute( 'width', size );
		s.setAttribute( 'height', size );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'focusable', 'false' );
		s.setAttribute( 'aria-hidden', 'true' );
		if ( rootAttrs ) {
			Object.keys( rootAttrs ).forEach( function ( k ) { s.setAttribute( k, rootAttrs[ k ] ); } );
		}
		children.forEach( function ( child ) {
			var c = document.createElementNS( ns, child.tag );
			Object.keys( child.attrs ).forEach( function ( k ) { c.setAttribute( k, child.attrs[ k ] ); } );
			s.appendChild( c );
		} );
		return s;
	}

	function iconPlay() {
		var span = el( 'span', 'mvs-grid-play-icon' );
		span.setAttribute( 'aria-hidden', 'true' );
		span.appendChild( lucideIconSvg( 24, [
			{ tag: 'path', attrs: { d: 'M6 4l15 8-15 8V4z' } },
		], { fill: 'currentColor', stroke: 'none' } ) );
		return span;
	}

	function iconMusic() {
		var span = el( 'span', 'mvs-grid-audio-icon' );
		span.setAttribute( 'aria-hidden', 'true' );
		span.appendChild( lucideIconSvg( 28, [
			{ tag: 'path', attrs: { d: 'M9 18V5l12-2v13' } },
			{ tag: 'circle', attrs: { cx: '6', cy: '18', r: '3' } },
			{ tag: 'circle', attrs: { cx: '18', cy: '16', r: '3' } },
		], { fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' } ) );
		return span;
	}

	function iconImage() {
		var span = el( 'span', 'mvs-grid-generic-icon' );
		span.setAttribute( 'aria-hidden', 'true' );
		span.appendChild( lucideIconSvg( 28, [
			{ tag: 'rect', attrs: { x: '3', y: '3', width: '18', height: '18', rx: '2', ry: '2' } },
			{ tag: 'circle', attrs: { cx: '8.5', cy: '8.5', r: '1.5' } },
			{ tag: 'polyline', attrs: { points: '21 15 16 10 5 21' } },
		], { fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' } ) );
		return span;
	}

	function buildMediaThumbnail( item, opts ) {
		opts = opts || {};
		var alt       = plain( opts.alt || item.alt || item.title );
		var showPlay  = opts.showPlay !== false;
		var mediaType = item.media_type || '';
		var thumbUrl  = item.thumbnail_url || '';
		var fileUrl   = item.file_url || '';
		var nodes     = [];

		// Video-first, mirroring PHP TemplateHelpers::media_thumbnail(): a
		// streamable video ALWAYS renders as a <video> first-frame preview with
		// thumbUrl as the <video poster> fallback. thumbUrl for a posterless
		// video is the bundled default-poster SVG (REST 1.7.0), so gating the
		// <video> on an empty thumbUrl would make every posterless
		// upload show the generic placeholder instead of its real first frame.
		if ( 'video' === mediaType && fileUrl ) {
			var vidAttrs = {
				src: fileUrl,
				preload: 'none',
				muted: 'muted',
				playsinline: 'playsinline',
				disablepictureinpicture: 'disablepictureinpicture',
				'aria-hidden': 'true',
			};
			if ( thumbUrl ) {
				vidAttrs.poster = thumbUrl;
			}
			// Downloads off: the player guard refuses "Save video as" on it.
			if ( false === item.allow_download ) {
				vidAttrs.controlslist = 'nodownload';
			}
			nodes.push( el( 'video', 'mvs-grid-video-preview', vidAttrs ) );
			if ( showPlay ) {
				nodes.push( iconPlay() );
			}
			return nodes;
		}

		// Static <img> path — images (and audio with embedded art). Videos are
		// handled above (or fall through to the placeholder when not streamable).
		if ( thumbUrl ) {
			nodes.push( el( 'img', 'mvs-media-thumb', {
				src: thumbUrl,
				alt: alt,
				loading: 'lazy',
			} ) );
			return nodes;
		}

		if ( 'audio' === mediaType ) {
			var audioCard = el( 'div', 'mvs-grid-item-placeholder mvs-grid-item-placeholder--audio' );
			audioCard.appendChild( iconMusic() );
			nodes.push( audioCard );
			return nodes;
		}

		if ( 'video' === mediaType ) {
			var vp = el( 'div', 'mvs-grid-item-placeholder mvs-grid-item-placeholder--video' );
			if ( showPlay ) {
				vp.appendChild( iconPlay() );
			}
			nodes.push( vp );
			return nodes;
		}

		var generic = el( 'div', 'mvs-grid-item-placeholder mvs-grid-item-placeholder--generic' );
		generic.appendChild( iconImage() );
		nodes.push( generic );
		return nodes;
	}

	/* ── Heart SVG (filled, 12x12) for Pinterest stats ───────────────── */

	function heartSvg12() {
		return svg( '12', '12', '0 0 24 24', [
			{
				tag: 'path',
				attrs: {
					d: 'M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z',
					fill: 'currentColor',
				},
			},
		] );
	}

	/* ── Comment SVG (12x12) for Pinterest stats ─────────────────────── */

	function commentSvg12() {
		return svg( '12', '12', '0 0 24 24', [
			{
				tag: 'path',
				attrs: {
					d: 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z',
				},
			},
		], { fill: 'none', stroke: 'currentColor', 'stroke-width': '2' } );
	}

	/* ── Dribbble heart SVG (outline) ────────────────────────────────── */

	function dribbbleHeartSvg() {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'xmlns', ns );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'fill', 'none' );
		s.setAttribute( 'stroke', 'currentColor' );
		s.setAttribute( 'stroke-width', '2' );
		s.setAttribute( 'stroke-linecap', 'round' );
		s.setAttribute( 'stroke-linejoin', 'round' );
		s.setAttribute( 'aria-hidden', 'true' );
		var path = document.createElementNS( ns, 'path' );
		path.setAttribute( 'd', 'M20.84 4.61a5.5 5.5 0 0 0-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 0 0-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 0 0 0-7.78z' );
		s.appendChild( path );
		return s;
	}

	/* ── Dribbble eye SVG (outline) ──────────────────────────────────── */

	function dribbbleEyeSvg() {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'xmlns', ns );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'fill', 'none' );
		s.setAttribute( 'stroke', 'currentColor' );
		s.setAttribute( 'stroke-width', '2' );
		s.setAttribute( 'stroke-linecap', 'round' );
		s.setAttribute( 'stroke-linejoin', 'round' );
		s.setAttribute( 'aria-hidden', 'true' );
		var path = document.createElementNS( ns, 'path' );
		path.setAttribute( 'd', 'M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z' );
		s.appendChild( path );
		var circle = document.createElementNS( ns, 'circle' );
		circle.setAttribute( 'cx', '12' );
		circle.setAttribute( 'cy', '12' );
		circle.setAttribute( 'r', '3' );
		s.appendChild( circle );
		return s;
	}

	/* ── Flickr eye SVG (filled) ─────────────────────────────────────── */

	function flickrEyeSvg() {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'xmlns', ns );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'aria-hidden', 'true' );
		s.setAttribute( 'focusable', 'false' );
		var path = document.createElementNS( ns, 'path' );
		path.setAttribute( 'd', 'M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5C21.27 7.61 17 4.5 12 4.5zm0 12.5c-2.76 0-5-2.24-5-5s2.24-5 5-5 5 2.24 5 5-2.24 5-5 5zm0-8c-1.66 0-3 1.34-3 3s1.34 3 3 3 3-1.34 3-3-1.34-3-3-3z' );
		s.appendChild( path );
		return s;
	}

	/* ── Flickr play SVG ─────────────────────────────────────────────── */

	function flickrPlaySvg() {
		var ns = 'http://www.w3.org/2000/svg';
		var s = document.createElementNS( ns, 'svg' );
		s.setAttribute( 'xmlns', ns );
		s.setAttribute( 'viewBox', '0 0 24 24' );
		s.setAttribute( 'aria-hidden', 'true' );
		s.setAttribute( 'focusable', 'false' );
		var path = document.createElementNS( ns, 'path' );
		path.setAttribute( 'd', 'M8 5v14l11-7z' );
		s.appendChild( path );
		return s;
	}

	/* ====================================================================
	 * 1. FREE GRID — matches TemplateHelpers::render_grid_item()
	 * ==================================================================== */

	/**
	 * Build a free grid card.
	 *
	 * Structure:
	 *   div.mvs-grid-item[data-media-id][data-media-type]
	 *     a.mvs-grid-item-link
	 *       img (thumbnail)
	 *       span.mvs-gallery-badge  (if gallery)
	 *       div.mvs-grid-item-overlay
	 *         div.mvs-grid-item-stats
	 *           span.mvs-grid-stat  (views / reactions / comments)
	 *     div.mvs-grid-item-info
	 *       img.mvs-grid-avatar
	 *       span.mvs-grid-item-author
	 *
	 * @param {Object} item  REST API media object.
	 * @return {HTMLElement}
	 */
	function grid( item, container ) {
		var mediaId   = getId( item );
		var title     = plain( item.title );
		var thumbUrl  = item.thumbnail_url || '';
		var link      = item.link || '#';
		var mediaType = item.media_type || 'image';
		var stats     = item.stats || {};
		var author    = item.author_data || {};
		var groupCnt  = item.group_count || 0;
		var isGallery = groupCnt > 1; // group_count is 0 for a member listed on its own.

		var rootClass = 'mvs-grid-item' + ( isGallery ? ' mvs-grid-item--gallery' : '' );
		var root = el( 'div', rootClass, {
			'data-media-id': mediaId,
			'data-media-type': mediaType,
		} );

		// Aspect ratio for `original` (justified-rows) mode — the JS twin of
		// TemplateHelpers::grid_item_ar_style(). Without it an appended card
		// falls back to 1.5 and a portrait photo takes a landscape share of the
		// row, so page 2 would not match page 1. Same clamp as PHP, and inert
		// in square/list mode, which never reads --mvs-ar.
		var arW = item.width || 0;
		var arH = item.height || 0;
		var ar  = ( arW > 0 && arH > 0 ) ? ( arW / arH ) : 1.5;
		ar = Math.max( 0.3, Math.min( 4, ar ) );
		root.style.setProperty( '--mvs-ar', ar.toFixed( 4 ) );

		// Owner-only per-item actions (delete). Gated by TWO conditions:
		//   1. Server says the viewer can edit this item (`can_edit`).
		//   2. The grid container opts in via `data-show-actions="1"`. Only
		//      BuddyPress profile and group tab grids set this — Explore,
		//      Albums, and Collections never do. The PHP render_grid_item()
		//      helper uses the matching `show_actions` option.
		var showActions = !! ( container && container.getAttribute && '1' === container.getAttribute( 'data-show-actions' ) );
		if ( item.can_edit && showActions ) {
			var actions = el( 'div', 'mvs-grid-item-actions' );
			var cbI18n = window.mvsCardBuildersI18n || {};
			var deleteMediaLabel = cbI18n.deleteMedia || 'Delete media';
			var delBtn = el( 'button', 'mvs-grid-item-action mvs-grid-item-action--danger mvs-media-delete-btn', {
				type: 'button',
				'data-media-id': mediaId,
				'aria-label': deleteMediaLabel,
				title: deleteMediaLabel,
			} );
			var delIcon = el( 'i', '', { 'data-lucide': 'trash-2' } );
			delIcon.setAttribute( 'aria-hidden', 'true' );
			delBtn.appendChild( delIcon );
			actions.appendChild( delBtn );
			root.appendChild( actions );
		}

		// Link wrapping image + overlay.
		// Named on the link: placeholder tiles (audio, video with no poster)
		// have no <img alt> to name it. Mirrors TemplateHelpers::render_grid_item().
		var anchor = el( 'a', 'mvs-grid-item-link', { href: link, 'aria-label': title || ( window.mvsCardBuildersI18n && window.mvsCardBuildersI18n.viewMedia ) || 'View media' } );

		// Thumbnail — delegated to buildMediaThumbnail so every JS surface
		// renders identical markup (img / <video> preview / placeholder).
		buildMediaThumbnail( item, { alt: item.alt || item.title } ).forEach( function ( node ) {
			anchor.appendChild( node );
		} );
		appendReviewBadge( anchor, item );

		// Gallery badge.
		appendGalleryBadge( anchor, item );

		// Stats overlay (grid layouts).
		var overlay = el( 'div', 'mvs-grid-item-overlay' );
		overlay.appendChild( statsBlock( stats ) );
		anchor.appendChild( overlay );

		root.appendChild( anchor );

		// Title, date and counts beside the thumbnail in the List layout: the
		// same block TemplateHelpers::render_grid_item() prints on page 1.
		var details = el( 'div', 'mvs-grid-item-details' );
		var name = el( 'span', 'mvs-grid-item-name' );
		name.textContent = title || ( ( window.mvsCardBuildersI18n || {} ).viewMedia || '' );
		details.appendChild( name );
		if ( item.date ) {
			var when = new Date( String( item.date ).replace( ' ', 'T' ) + ( /Z|[+-]\d\d:?\d\d$/.test( item.date ) ? '' : 'Z' ) );
			if ( ! isNaN( when.getTime() ) ) {
				var time = el( 'time', 'mvs-grid-item-date', { datetime: when.toISOString() } );
				var dateOpts = { year: 'numeric', month: 'long', day: 'numeric' };
				try {
					// Site timezone from PHP (Time Standard); an offset zone an older browser rejects keeps its own.
					time.textContent = when.toLocaleDateString( document.documentElement.lang || undefined, Object.assign( { timeZone: ( window.mvsCardBuildersI18n || {} ).timeZone || undefined }, dateOpts ) );
				} catch ( e ) {
					time.textContent = when.toLocaleDateString( document.documentElement.lang || undefined, dateOpts );
				}
				details.appendChild( time );
			}
		}
		details.appendChild( statsBlock( stats ) );
		root.appendChild( details );

		// Author info row.
		if ( author.name ) {
			var info = el( 'div', 'mvs-grid-item-info' );

			// Avatar + name link to the uploader's profile so Load More items
			// stay clickable, matching the server-rendered grid in
			// TemplateHelpers::render_grid_item. Falls back
			// to a plain row when the REST payload carries no profile_url.
			var authorTarget = info;
			if ( author.profile_url ) {
				authorTarget = el( 'a', 'mvs-grid-item-author-link', { href: author.profile_url } );
				info.appendChild( authorTarget );
			}

			if ( author.avatar ) {
				var avatar = el( 'img', 'mvs-grid-avatar', {
					src: author.avatar,
					alt: '',
					width: '24',
					height: '24',
				} );
				authorTarget.appendChild( avatar );
			}

			var authorSpan = el( 'span', 'mvs-grid-item-author' );
			authorSpan.textContent = author.name;
			authorTarget.appendChild( authorSpan );

			root.appendChild( info );
		}

		return root;
	}

	/* ====================================================================
	 * 2. PINTEREST — matches pinterest/feed.php card markup
	 * ==================================================================== */

	/**
	 * Build a Pinterest-layout card.
	 *
	 * Structure:
	 *   div.mvs-pinterest-card[data-media-id] > a.mvs-pinterest-card__image
	 *     div.mvs-pinterest-card__img-wrap
	 *       img
	 *     div.mvs-pinterest-card__body
	 *       p.mvs-pinterest-card__title
	 *       p.mvs-pinterest-card__desc
	 *       div.mvs-pinterest-card__footer
	 *         a.mvs-pinterest-card__author (stopPropagation click)
	 *           img.mvs-pinterest-card__author-avatar
	 *           span.mvs-pinterest-card__author-name
	 *         div.mvs-pinterest-card__stats
	 *           span.mvs-pinterest-card__stat  (heart svg + count)
	 *           span.mvs-pinterest-card__stat  (comment svg + count)
	 *
	 * @param {Object} item  REST API media object.
	 * @return {HTMLElement}
	 */
	function pinterest( item ) {
		var mediaId  = getId( item );
		var title    = plain( item.title );
		var desc     = plain( item.description );
		var stats    = item.stats || {};
		var author   = item.author_data || {};

		var root = el( 'div', 'mvs-pinterest-card', {
			'data-media-id': mediaId,
		} );

		// Image wrap \u2014 delegate to the canonical thumbnail builder so a video
		// renders a first-frame <video> preview (poster fallback) exactly like
		// the server-side pinterest/feed-body.php (media_thumbnail). This keeps
		// page 1 and load-more pages identical for poster-less videos.
		// A real link (keyboard + no-JS); load-more.js opens the lightbox from it.
		var imgWrap = el( 'a', 'mvs-pinterest-card__img-wrap mvs-pinterest-card__image', {
			href: item.link || item.permalink || '#',
			'aria-label': title || ( window.mvsCardBuildersI18n && window.mvsCardBuildersI18n.viewMedia ) || 'View media',
		} );
		buildMediaThumbnail( item, { alt: item.alt || item.title } ).forEach( function ( node ) {
			imgWrap.appendChild( node );
		} );
		appendReviewBadge( imgWrap, item );
		appendGalleryBadge( imgWrap, item );
		root.appendChild( imgWrap );

		// Body.
		var body = el( 'div', 'mvs-pinterest-card__body' );

		if ( title ) {
			var titleP = el( 'p', 'mvs-pinterest-card__title' );
			titleP.textContent = title;
			body.appendChild( titleP );
		}

		if ( desc ) {
			var descP = el( 'p', 'mvs-pinterest-card__desc' );
			// Truncate to ~120 chars like the PHP $desc_preview.
			descP.textContent = desc.length > 120 ? desc.substring( 0, 120 ) + '\u2026' : desc;
			body.appendChild( descP );
		}

		// Footer: author + stats.
		var footer = el( 'div', 'mvs-pinterest-card__footer' );

		// Author link — stopPropagation so clicking doesn't open lightbox.
		if ( author.name ) {
			var authorLink = el( 'a', 'mvs-pinterest-card__author', {
				href: author.profile_url || '#',
				'aria-label': author.name,
			} );
			authorLink.addEventListener( 'click', function ( e ) {
				e.stopPropagation();
			} );

			if ( author.avatar ) {
				var authorAvatar = el( 'img', 'mvs-pinterest-card__author-avatar', {
					src: author.avatar,
					alt: '',
					width: '24',
					height: '24',
				} );
				authorLink.appendChild( authorAvatar );
			}

			var authorName = el( 'span', 'mvs-pinterest-card__author-name' );
			authorName.textContent = author.name;
			authorLink.appendChild( authorName );
			footer.appendChild( authorLink );
		}

		// Stats.
		var statsDiv = el( 'div', 'mvs-pinterest-card__stats' );

		var likeStat = el( 'span', 'mvs-pinterest-card__stat' );
		likeStat.appendChild( heartSvg12() );
		likeStat.appendChild( document.createTextNode( '\n' + fmtNum( stats.reactions || 0 ) ) );
		statsDiv.appendChild( likeStat );

		var commentStatEl = el( 'span', 'mvs-pinterest-card__stat' );
		commentStatEl.appendChild( commentSvg12() );
		commentStatEl.appendChild( document.createTextNode( '\n' + fmtNum( stats.comments || 0 ) ) );
		statsDiv.appendChild( commentStatEl );

		footer.appendChild( statsDiv );
		body.appendChild( footer );
		root.appendChild( body );

		return root;
	}

	/* ====================================================================
	 * 3. FLICKR — matches flickr/feed.php card markup
	 * ==================================================================== */

	/**
	 * Build a Flickr-layout card.
	 *
	 * Structure:
	 *   div.mvs-flickr-item[data-media-id][style="flex-grow: ratio"]
	 *     <media thumbnail via buildMediaThumbnail — img or <video> preview>
	 *     span.mvs-flickr-item__video-badge  (if video)
	 *     div.mvs-flickr-item__overlay
	 *     div.mvs-flickr-item__info
	 *       span.mvs-flickr-item__title
	 *       div.mvs-flickr-item__meta
	 *         span.mvs-flickr-item__author
	 *         span.mvs-flickr-item__views (svg + count)
	 *     a.mvs-flickr-item__link
	 *
	 * @param {Object} item  REST API media object.
	 * @return {HTMLElement}
	 */
	function flickr( item ) {
		var mediaId   = getId( item );
		var title     = plain( item.title );
		var link      = item.link || '#';
		var mediaType = item.media_type || 'image';
		var stats     = item.stats || {};
		var author    = item.author_data || {};
		var w         = item.width || 4;
		var h         = item.height || 3;
		var ratio     = ( w / h ).toFixed( 2 );
		var isVideo   = mediaType === 'video';

		var rootClass = 'mvs-flickr-item' + ( isVideo ? ' mvs-flickr-item--video' : '' );
		var root = el( 'div', rootClass, {
			'data-media-id': mediaId,
		} );
		root.style.flexGrow = ratio;

		// Image — delegate to the canonical thumbnail builder (showPlay:false;
		// this layout has its own video badge below). A video renders a
		// first-frame <video> preview, matching flickr/feed-body.php
		// (media_thumbnail), so load-more pages match page 1 for poster-less
		// videos.
		buildMediaThumbnail( item, { alt: item.alt || item.title, showPlay: false } ).forEach( function ( node ) {
			root.appendChild( node );
		} );
		appendReviewBadge( root, item );
		appendGalleryBadge( root, item );

		// Video badge.
		if ( isVideo ) {
			var badge = el( 'span', 'mvs-flickr-item__video-badge', {
				'aria-label': ( window.mvsCardBuildersI18n && window.mvsCardBuildersI18n.video ) || 'Video',
			} );
			badge.appendChild( flickrPlaySvg() );
			root.appendChild( badge );
		}

		// Gradient overlay.
		root.appendChild( el( 'div', 'mvs-flickr-item__overlay', { 'aria-hidden': 'true' } ) );

		// Info section.
		var info = el( 'div', 'mvs-flickr-item__info', { 'aria-hidden': 'true' } );

		if ( title ) {
			var titleSpan = el( 'span', 'mvs-flickr-item__title' );
			titleSpan.textContent = title;
			info.appendChild( titleSpan );
		}

		var meta = el( 'div', 'mvs-flickr-item__meta' );

		if ( author.name ) {
			var authorSpan = el( 'span', 'mvs-flickr-item__author' );
			authorSpan.textContent = author.name;
			meta.appendChild( authorSpan );
		}

		if ( stats.views && stats.views > 0 ) {
			var viewsSpan = el( 'span', 'mvs-flickr-item__views' );
			viewsSpan.appendChild( flickrEyeSvg() );
			viewsSpan.appendChild( document.createTextNode( '\n' + fmtNum( stats.views ) ) );
			meta.appendChild( viewsSpan );
		}

		info.appendChild( meta );
		root.appendChild( info );

		// Clickable link.
		var anchor = el( 'a', 'mvs-flickr-item__link', {
			href: link,
			'aria-label': title || ( window.mvsCardBuildersI18n && window.mvsCardBuildersI18n.viewMedia ) || 'View media',
		} );
		root.appendChild( anchor );

		return root;
	}

	/* ====================================================================
	 * 4. DRIBBBLE — matches dribbble/feed.php card markup
	 * ==================================================================== */

	/**
	 * Build a Dribbble-layout card.
	 *
	 * Structure:
	 *   article.mvs-dribbble-card[data-media-id]
	 *     a.mvs-dribbble-card__image
	 *       <media thumbnail via buildMediaThumbnail — img or <video> preview>
	 *       div.mvs-dribbble-card__overlay
	 *         p.mvs-dribbble-card__overlay-title
	 *     footer.mvs-dribbble-card__footer
	 *       a.mvs-dribbble-card__author
	 *         img.mvs-dribbble-card__author-avatar
	 *         span.mvs-dribbble-card__author-name
	 *       div.mvs-dribbble-card__stats
	 *         span.mvs-dribbble-card__stat (heart svg + count)
	 *         span.mvs-dribbble-card__stat (eye svg + count)
	 *
	 * @param {Object} item  REST API media object.
	 * @return {HTMLElement}
	 */
	function dribbble( item ) {
		var mediaId   = getId( item );
		var title     = plain( item.title );
		var link      = item.link || '#';
		var stats     = item.stats || {};
		var author    = item.author_data || {};

		var root = el( 'article', 'mvs-dribbble-card', {
			'data-media-id': mediaId,
		} );

		// Image link.
		var imageLink = el( 'a', 'mvs-dribbble-card__image', {
			href: link,
			'aria-label': title,
		} );

		// Delegate to the canonical thumbnail builder so a video renders a
		// first-frame <video> preview (with the play icon the builder adds),
		// matching dribbble/feed-body.php (media_thumbnail). Load-more pages now
		// match page 1 for poster-less videos.
		buildMediaThumbnail( item, { alt: item.alt || item.title } ).forEach( function ( node ) {
			imageLink.appendChild( node );
		} );
		appendReviewBadge( imageLink, item );
		appendGalleryBadge( imageLink, item );

		// Overlay.
		var overlay = el( 'div', 'mvs-dribbble-card__overlay', { 'aria-hidden': 'true' } );
		if ( title ) {
			var overlayTitle = el( 'p', 'mvs-dribbble-card__overlay-title' );
			overlayTitle.textContent = title;
			overlay.appendChild( overlayTitle );
		}
		imageLink.appendChild( overlay );

		root.appendChild( imageLink );

		// Footer.
		var footer = el( 'footer', 'mvs-dribbble-card__footer' );

		if ( author.name ) {
			var authorLink = el( 'a', 'mvs-dribbble-card__author', {
				href: author.profile_url || '#',
			} );

			if ( author.avatar ) {
				var avatar = el( 'img', 'mvs-dribbble-card__author-avatar', {
					src: author.avatar,
					alt: author.name,
					width: '28',
					height: '28',
				} );
				authorLink.appendChild( avatar );
			}

			var nameSpan = el( 'span', 'mvs-dribbble-card__author-name' );
			nameSpan.textContent = author.name;
			authorLink.appendChild( nameSpan );
			footer.appendChild( authorLink );
		}

		// Stats.
		var dribbbleI18n = window.mvsCardBuildersI18n || {};
		var statsDiv = el( 'div', 'mvs-dribbble-card__stats', {
			'aria-label': dribbbleI18n.stats || 'Stats',
		} );

		var likeStat = el( 'span', 'mvs-dribbble-card__stat', {
			title: dribbbleI18n.likes || 'Likes',
		} );
		likeStat.appendChild( dribbbleHeartSvg() );
		likeStat.appendChild( document.createTextNode( '\n' + fmtNum( stats.reactions || 0 ) ) );
		statsDiv.appendChild( likeStat );

		var viewStat = el( 'span', 'mvs-dribbble-card__stat', {
			title: dribbbleI18n.views || 'Views',
		} );
		viewStat.appendChild( dribbbleEyeSvg() );
		viewStat.appendChild( document.createTextNode( '\n' + fmtNum( stats.views || 0 ) ) );
		statsDiv.appendChild( viewStat );

		footer.appendChild( statsDiv );
		root.appendChild( footer );

		return root;
	}

	/* ====================================================================
	 * 5. INSTAGRAM (simplified) — matches instagram/partials/feed-card.php
	 * ==================================================================== */

	/* ── Export ───────────────────────────────────────────────────────── */

	// Merge, and let an already-registered builder win: Pro registers its own
	// Instagram builder (the one that matches its server-rendered card), and the
	// two scripts load in no guaranteed order.
	window.mvsCardBuilders = Object.assign( {
		grid: grid,
		pinterest: pinterest,
		flickr: flickr,
		dribbble: dribbble,
		// Canonical thumbnail builder — available to Pro layout builders and
		// any future integration that needs to render a media thumb consistent
		// with the server-side TemplateHelpers::media_thumbnail() output.
		buildThumbnail: buildMediaThumbnail,
	}, window.mvsCardBuilders || {} );

} )();
