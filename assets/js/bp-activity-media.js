/**
 * WPMediaVerse — BuddyPress Activity Media Attachment
 *
 * Works with BP Nouveau (Backbone-rendered form) and Legacy.
 * Elements are rendered by Backbone AFTER textarea focus,
 * so we use event delegation on the document instead of direct binding.
 *
 * @package WPMediaVerse
 */
( function() {
	'use strict';

	// i18n bridge — guard in case wp.i18n is unavailable (graceful English fallback).
	var i18n = ( window.wp && window.wp.i18n ) ? window.wp.i18n : null;
	var __ = i18n ? i18n.__ : function( s ) { return s; };
	var _n = i18n ? i18n._n : function( single, plural, n ) { return 1 === n ? single : plural; };
	var sprintf = i18n ? i18n.sprintf : function( fmt ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( fmt ).replace( /%[sd]/g, function() { return args[ i++ ]; } );
	};

	var restUrl = ( typeof mvsActivityMedia !== 'undefined' ) ? mvsActivityMedia.restUrl : '';
	var bpRestUrl = ( typeof mvsActivityMedia !== 'undefined' ) ? mvsActivityMedia.bpRestUrl : '';
	var nonce = ( typeof mvsActivityMedia !== 'undefined' ) ? mvsActivityMedia.nonce : '';

	if ( ! restUrl || ! nonce ) {
		return;
	}

	var maxMedia = ( typeof mvsActivityMedia !== 'undefined' && mvsActivityMedia.maxMedia ) ? mvsActivityMedia.maxMedia : 6;
	var attachedMedia = []; // Array of { id, thumbUrl }
	// One gallery per post, as every other uploader sends a multi-file upload: MediaVerse then lists the
	// post's photos as one gallery tile instead of one tile each. Positions run on across attach batches.
	var postGroup = '';
	var groupBase = 0;

	// A video's preview frame is a blob URL; release it when the item leaves the composer.
	// A post in a group is a group post: while a group is the target (a group page, or the "Post in"
	// picker set to a group) the privacy dropdown gives way to a plain line, and the server enforces it.
	function inGroup() {
		var wrap = document.getElementById( 'mvs-activity-media-btn-wrap' );
		if ( wrap && '1' === wrap.getAttribute( 'data-mvs-group' ) ) { return true; }
		var postIn = document.getElementById( 'whats-new-post-in' );
		return !! ( postIn && postIn.value && '0' !== postIn.value && 'profile' !== postIn.value );
	}

	function syncGroupPrivacy() {
		var sel = document.getElementById( 'mvs-activity-privacy' );
		var note = document.getElementById( 'mvs-activity-group-note' );
		if ( ! sel || ! note ) { return; }
		var group = inGroup();
		sel.style.display = group ? 'none' : '';
		note.style.display = group ? '' : 'none';
	}

	document.addEventListener( 'change', function( e ) {
		if ( e.target && 'whats-new-post-in' === e.target.id ) { syncGroupPrivacy(); }
	} );
	// The audience shows from the first paint, text posts included; match it to the post's target now.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', syncGroupPrivacy );
	} else {
		syncGroupPrivacy();
	}

	function releaseThumb( item ) {
		if ( item && 'string' === typeof item.thumbUrl && 0 === item.thumbUrl.indexOf( 'blob:' ) ) {
			URL.revokeObjectURL( item.thumbUrl );
		}
	}

	function clearAttached() {
		attachedMedia.forEach( releaseThumb );
		attachedMedia = [];
		postGroup     = '';
	}
	var isSubmitting = false; // Flag to prevent orphan cleanup during form submit

	function syncHiddenInput() {
		var hidden = document.getElementById( 'mvs-activity-media-ids' );
		if ( hidden ) {
			hidden.value = attachedMedia.map( function( m ) { return m.id; } ).join( ',' );
		}
	}

	function ensurePreviewPosition( preview ) {
		// Move preview out of the toolbar row so it doesn't push "Post in: Profile" buttons.
		// Place it right before the options/toolbar container for a clean layout.
		if ( preview.dataset.repositioned ) { return; }
		var form = preview.closest( 'form' ) || preview.closest( '#whats-new-form' );
		if ( ! form ) { return; }
		var toolbar = preview.closest( '#whats-new-options' ) ||
						preview.closest( '.activity-form-options' ) ||
						preview.closest( '.whats-new-options' ) ||
						preview.parentElement.parentElement; // fallback: grandparent of btn-wrap
		if ( toolbar && toolbar !== form ) {
			toolbar.parentNode.insertBefore( preview, toolbar );
			preview.dataset.repositioned = '1';
		}
	}

	function renderPreview() {
		var preview = document.getElementById( 'mvs-activity-media-preview' );
		if ( ! preview ) { return; }

		preview.textContent = '';
		if ( ! attachedMedia.length ) {
			preview.style.display = 'none';
			syncHiddenInput();
			return;
		}

		ensurePreviewPosition( preview );
		preview.style.display = '';
		preview.className = 'mvs-activity-media-preview mvs-preview-grid-' + Math.min( attachedMedia.length, 6 );

		attachedMedia.forEach( function( item, idx ) {
			var wrap = document.createElement( 'div' );
			wrap.className = 'mvs-preview-item';

			var thumb;
			// Lucide-style inline SVGs (no Unicode play/music chars so WP can't
			// replace them with emoji images + they match the plugin's design).
			var SVG_NS = 'http://www.w3.org/2000/svg';
			function buildLucideIcon( paths, rootAttrs ) {
				var s = document.createElementNS( SVG_NS, 'svg' );
				s.setAttribute( 'width', '32' );
				s.setAttribute( 'height', '32' );
				s.setAttribute( 'viewBox', '0 0 24 24' );
				s.setAttribute( 'aria-hidden', 'true' );
				Object.keys( rootAttrs || {} ).forEach( function( k ) { s.setAttribute( k, rootAttrs[ k ] ); } );
				paths.forEach( function( p ) {
					var el = document.createElementNS( SVG_NS, p.tag );
					Object.keys( p.attrs ).forEach( function( k ) { el.setAttribute( k, p.attrs[ k ] ); } );
					s.appendChild( el );
				} );
				return s;
			}

			if ( 'audio' === item.mediaType ) {
				thumb = document.createElement( 'div' );
				thumb.className = 'mvs-activity-media-thumb mvs-preview-audio';
				thumb.appendChild( buildLucideIcon(
					[
						{ tag: 'path', attrs: { d: 'M9 18V5l12-2v13' } },
						{ tag: 'circle', attrs: { cx: '6', cy: '18', r: '3' } },
						{ tag: 'circle', attrs: { cx: '18', cy: '16', r: '3' } },
					],
					{ fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }
				) );
			} else if ( 'video' === item.mediaType && item.thumbUrl ) {
				thumb = document.createElement( 'img' );
				thumb.src = item.thumbUrl;
				thumb.alt = __( 'Media preview', 'wpmediaverse' );
				thumb.className = 'mvs-activity-media-thumb';
			} else if ( 'video' === item.mediaType ) {
				thumb = document.createElement( 'div' );
				thumb.className = 'mvs-activity-media-thumb mvs-preview-video';
				thumb.appendChild( buildLucideIcon(
					[ { tag: 'path', attrs: { d: 'M6 4l15 8-15 8V4z' } } ],
					{ fill: 'currentColor', stroke: 'none' }
				) );
			} else {
				thumb = document.createElement( 'img' );
				thumb.src = item.thumbUrl;
				thumb.alt = __( 'Media preview', 'wpmediaverse' );
				thumb.className = 'mvs-activity-media-thumb';
			}

			var removeBtn = document.createElement( 'button' );
			removeBtn.type = 'button';
			removeBtn.className = 'mvs-activity-media-remove';
			var removeIcon = document.createElement( 'span' );
			removeIcon.className = 'mvs-activity-media-remove__icon';
			removeIcon.setAttribute( 'aria-hidden', 'true' );
			removeIcon.textContent = '\u00D7';
			removeBtn.appendChild( removeIcon );
			removeBtn.setAttribute( 'aria-label', __( 'Remove media', 'wpmediaverse' ) );
			removeBtn.addEventListener( 'click', function() {
				attachedMedia.splice( idx, 1 ).forEach( releaseThumb );
				renderPreview();
			} );

			wrap.appendChild( thumb );
			wrap.appendChild( removeBtn );
			preview.appendChild( wrap );
		} );

		syncHiddenInput();
	}

	/**
	 * Upload one file and record it in `slots[ index ]`.
	 *
	 * Writes by index rather than pushing because uploads now run three at a
	 * time: push order would be completion order, which would silently reorder
	 * the member's photos in the activity grid. The caller compacts the array
	 * once everything has settled.
	 *
	 * @param {File}   file  File to upload.
	 * @param {Object} btn   Attach-media button (for the disabled state).
	 * @param {Array}  slots Result array, one entry per selected file.
	 * @param {number}   index      This file's position in the member's selection.
	 * @param {Function} onProgress Optional; called with ( index, shareSent 0-1 ).
	 * @return {Promise}
	 */
	function uploadFile( file, btn, slots, index, onProgress ) {
		// The caller already trimmed the selection to the remaining allowance,
		// so this does not re-check attachedMedia.length — and must
		// not, because with concurrent uploads that count is still 0 for every
		// in-flight file and the guard would either pass for all or none.

		var isVideo = file.type.indexOf( 'video/' ) === 0;
		var isAudio = file.type.indexOf( 'audio/' ) === 0;

		// One frame, captured once: it rides the upload as the poster and is the
		// preview tile while the post is composed.
		var framePromise = isVideo ? window.mvsRest.captureVideoFrame( file ) : Promise.resolve( null );

		return framePromise.then( function( frame ) {
			// The member's privacy choice, when the site lets members choose; the
			// server still enforces the owner's setting.
			var privacySel = document.getElementById( 'mvs-activity-privacy' );

			return window.mvsRest.uploadMedia(
				restUrl + 'media?context=activity',
				file,
				{
					privacy: ! inGroup() && privacySel && privacySel.value ? privacySel.value : '',
					poster: frame,
					mediaGroup: postGroup,
					groupPosition: groupBase + index,
					extra: { status: 'draft' }
				},
				onProgress ? function( loaded, total ) {
					onProgress( index, total ? loaded / total : 0 );
				} : undefined
			).then( function( r ) {
				var data = r.data || {};
				// restFetch does NOT throw on HTTP 4xx/5xx, so an unsupported
				// type (PDF/document) comes back as a 400 with a WP_Error body
				// that has no `id`, so checking data.id alone would fail the upload
				// SILENTLY with no notice. Throw the
				// server's message so the catch below shows it to the user
				if ( ! r.ok || ! data || ! data.id ) {
					throw new Error(
						( data && data.message )
							? data.message
							: __( 'Upload failed. Please try again.', 'wpmediaverse' )
					);
				}
				slots[ index ] = {
					id:        data.id,
					thumbUrl:  frame ? URL.createObjectURL( frame ) : ( data.thumbnail_url || '' ),
					mediaType: data.media_type || ( isVideo ? 'video' : isAudio ? 'audio' : 'image' )
				};
			} );
		} );
	}

	// Cleanup abandoned uploads when user navigates away without posting.
	function cleanupOrphans() {
		if ( isSubmitting || ! attachedMedia.length ) { return; }
		attachedMedia.forEach( function( item ) {
			// Use sendBeacon for reliable delivery on page unload.
			if ( navigator.sendBeacon ) {
				var fd = new FormData();
				fd.append( '_wpnonce', nonce );
				navigator.sendBeacon( restUrl + 'media/' + item.id + '?_method=DELETE', fd );
			}
		} );
		clearAttached();
	}

	window.addEventListener( 'beforeunload', cleanupOrphans );

	// Detect activity form submission (both AJAX and non-AJAX) to prevent orphan cleanup.
	document.addEventListener( 'submit', function( e ) {
		var form = e.target;
		if ( form.id === 'whats-new-form' || form.classList.contains( 'activity-form' ) || form.querySelector( '[name="whats-new"]' ) ) {
			if ( attachedMedia.length ) {
				isSubmitting = true;
			}
		}
	} );

	// jQuery required: BP Nouveau fires jQuery events with no vanilla JS equivalent.
	if ( typeof jQuery !== 'undefined' ) {
		jQuery( document ).on( 'click', '#aw-whats-new-submit', function() {
			if ( attachedMedia.length ) {
				isSubmitting = true;
			}
		} );
	}

	// Use event delegation since Nouveau renders the form dynamically.
	document.addEventListener( 'click', function( e ) {
		var btn = e.target.closest( '#mvs-activity-media-btn' );
		if ( ! btn ) { return; }
		e.preventDefault();
		e.stopPropagation();

		if ( attachedMedia.length >= maxMedia ) { return; }

		var fileInput = document.getElementById( 'mvs-activity-media-file' );
		if ( fileInput ) { fileInput.click(); }
	} );

	document.addEventListener( 'change', function( e ) {
		if ( e.target.id !== 'mvs-activity-media-file' ) { return; }

		var fileInput = e.target;
		var files = Array.prototype.slice.call( fileInput.files );
		if ( ! files.length ) { return; }

		var btn = document.getElementById( 'mvs-activity-media-btn' );
		var preview = document.getElementById( 'mvs-activity-media-preview' );
		if ( ! btn || ! preview ) { return; }

		// Limit total files.
		var remaining = maxMedia - attachedMedia.length;
		files = files.slice( 0, remaining );
		if ( ! files.length ) { return; }
		if ( ! postGroup ) {
			postGroup = 'grp_' + Date.now() + '_' + Math.random().toString( 36 ).slice( 2, 8 );
		}
		groupBase = attachedMedia.length;

		btn.disabled = true;
		btn.style.opacity = '0.5';

		// Reveal the tags field too — applied to the attached media at post
		// time.
		var tagsField = document.getElementById( 'mvs-activity-tags' );
		if ( tagsField ) {
			tagsField.style.display = '';
		}

		// Show uploading state.
		var uploadingText = document.createElement( 'span' );
		uploadingText.className = 'mvs-activity-media-uploading';
		/* translators: %d: number of files being uploaded. */
		uploadingText.textContent = sprintf( __( 'Uploading %d files...', 'wpmediaverse' ), files.length );
		ensurePreviewPosition( preview );
		preview.textContent = '';
		preview.appendChild( uploadingText );
		preview.style.display = 'block';
		preview.className = 'mvs-activity-media-preview';

		// Upload with BOUNDED CONCURRENCY, not one at a time.
		//
		// This was a strict sequential chain, so each file waited for the whole
		// of the previous one and the wall-clock cost was the sum of every
		// upload. Five photos meant five full round trips back to back, and a
		// single slow file stalled everything behind it. Three at a time keeps
		// the connection busy without opening an unbounded number of parallel
		// multipart POSTs, which is its own way to look broken on mobile data.
		//
		// ORDER IS PRESERVED DELIBERATELY. attachedMedia drives the hidden
		// input, the preview and therefore the order the photos appear in the
		// activity grid, so results are written back BY INDEX and compacted
		// afterwards. Pushing them as they land would reorder a member's photos
		// by whichever upload happened to finish first.
		var CONCURRENCY = 3;
		var slots       = new Array( files.length );
		var nextIndex   = 0;

		// Percent of all selected bytes sent, across the concurrent uploads, so a
		// large video visibly moves instead of a bare "Uploading..." line.
		var totalBytes = 0;
		var sentBytes  = [];
		for ( var b = 0; b < files.length; b++ ) {
			totalBytes  += files[ b ].size || 0;
			sentBytes[ b ] = 0;
		}
		function onProgress( index, share ) {
			sentBytes[ index ] = share * ( files[ index ].size || 0 );
			var sent = sentBytes.reduce( function( sum, n ) { return sum + n; }, 0 );
			var pct  = totalBytes ? Math.min( 100, Math.round( ( sent / totalBytes ) * 100 ) ) : 0;
			/* translators: %d: number of files being uploaded. */
			uploadingText.textContent = sprintf( __( 'Uploading %d files...', 'wpmediaverse' ), files.length ) + ' ' + pct + '%';
		}

		// One file failing (a duplicate, a refused type) must not cost the others: each upload settles on its own,
		// the files that made it are attached, and every refusal is named below the previews.
		var failures = [];
		function runNext() {
			if ( nextIndex >= files.length ) {
				return Promise.resolve();
			}
			var index = nextIndex++;
			return uploadFile( files[ index ], btn, slots, index, onProgress ).catch( function( err ) {
				failures.push( sprintf(
					/* translators: 1: a label, 2: its detail (a file name and why it was refused, or an item count and the kinds inside). */
					__( '%1$s: %2$s', 'wpmediaverse' ),
					files[ index ].name,
					( err && err.message ) ? err.message : __( 'Upload failed. Please try again.', 'wpmediaverse' )
				) );
			} ).then( runNext );
		}

		var workers = [];
		for ( var w = 0; w < Math.min( CONCURRENCY, files.length ); w++ ) {
			workers.push( runNext() );
		}

		var chain = Promise.all( workers ).then( function() {
			// Append in the member's original order, skipping any that failed.
			slots.forEach( function( item ) {
				if ( item ) {
					attachedMedia.push( item );
				}
			} );
		} );

		chain.then( function() {
			renderPreview();
			btn.disabled = false;
			btn.style.opacity = '1';
			// Update button label with count.
			if ( attachedMedia.length >= maxMedia ) {
				btn.style.opacity = '0.5';
				btn.disabled = true;
			}
			if ( ! failures.length ) {
				return;
			}
			// Under the previews, one line per refused file with the server's reason ("This file has already been
			// uploaded."). It stays until the member's next upload, removal or post, so it is never cleared unread.
			preview.style.display = '';
			var errText = document.createElement( 'span' );
			errText.setAttribute( 'role', 'alert' );
			errText.className = 'mvs-activity-media-error';
			failures.forEach( function( line, i ) {
				if ( i ) {
					errText.appendChild( document.createElement( 'br' ) );
				}
				errText.appendChild( document.createTextNode( line ) );
			} );
			preview.appendChild( errText );
		} );

		fileInput.value = '';
	} );

	// Reset attachments when activity is posted (BP fires this event).
	// Remove beforeunload handler since media is now attached to the activity.
	if ( typeof jQuery !== 'undefined' ) {
		jQuery( document ).on( 'bp_activity_ajax_post_update', function() {
			isSubmitting = false;
			window.removeEventListener( 'beforeunload', cleanupOrphans );
			clearAttached();
			renderPreview();
			var btn = document.getElementById( 'mvs-activity-media-btn' );
			if ( btn ) { btn.disabled = false; btn.style.opacity = '1'; }
			// Re-add handler for next upload cycle.
			window.addEventListener( 'beforeunload', cleanupOrphans );
		} );
	}

	// ── Wrap multi-image activity posts in a Facebook-style grid ──
	// Shows max 4 visible images. If more exist, last cell gets a "+N" overlay.
	// BP strips <div> via bp_activity_filter_kses(), so we rebuild from bare <a><img></a>.
	var MAX_VISIBLE = 4;

	function wrapActivityMediaGrids() {
		var activities = document.querySelectorAll( '.activity-content .activity-inner' );
		activities.forEach( function( inner ) {
			if ( inner.querySelector( '.mvs-activity-media-grid' ) ) { return; }

			var allLinks = inner.querySelectorAll( 'a[href*="/media/"]' );
			var imgLinks = [];
			allLinks.forEach( function( a ) {
				if ( a.querySelector( 'img:not(.emoji):not(.avatar)' ) ) {
					imgLinks.push( a );
				}
			} );

			if ( imgLinks.length < 2 ) { return; }

			var total = imgLinks.length;
			var visible = Math.min( total, MAX_VISIBLE );
			var grid = document.createElement( 'div' );
			grid.className = 'mvs-activity-media-grid mvs-activity-grid-' + visible;
			grid.dataset.totalImages = total;

			// Store ALL image data (including hidden ones) for lightbox gallery navigation.
			var allImagesData = [];
			imgLinks.forEach( function( a ) {
				var aImg = a.querySelector( 'img' );
				allImagesData.push( {
					href: a.href || '',
					src: aImg ? aImg.src : '',
					alt: aImg ? ( aImg.alt || '' ) : ''
				} );
			} );
			grid.dataset.allImages = JSON.stringify( allImagesData );

			for ( var i = 0; i < visible; i++ ) {
				var wrapper = document.createElement( 'div' );
				wrapper.className = 'mvs-activity-media';
				wrapper.appendChild( imgLinks[ i ].cloneNode( true ) );

				// "+N" overlay on last visible cell if there are hidden images.
				if ( i === visible - 1 && total > MAX_VISIBLE ) {
					var overlay = document.createElement( 'div' );
					overlay.className = 'mvs-activity-media-more';
					overlay.textContent = '+' + ( total - visible + 1 );
					wrapper.appendChild( overlay );
				}

				grid.appendChild( wrapper );
			}

			// Remove all original links.
			imgLinks.forEach( function( a ) { a.remove(); } );

			inner.appendChild( grid );
		} );
	}

	// Run on load and after BP AJAX loads.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', function() {
			setTimeout( wrapActivityMediaGrids, 500 );
		} );
	} else {
		setTimeout( wrapActivityMediaGrids, 500 );
	}

	if ( typeof jQuery !== 'undefined' ) {
		jQuery( document ).ajaxComplete( function() {
			setTimeout( wrapActivityMediaGrids, 300 );
		} );
	}

	// After BP posts an activity update, reset our media field —
	// BUT only when BP reports an actual success. BP Nouveau returns HTTP 200
	// for validation failures too (e.g. "Please enter some content") with
	// { success: false, data: ... }. Clearing on those would drop the user's
	// uploaded media and force a re-upload.
	if ( typeof jQuery !== 'undefined' ) {
		jQuery( document ).ajaxSuccess( function( event, xhr, settings ) {
			if ( ! settings.data || typeof settings.data !== 'string' ) {
				return;
			}
			if ( settings.data.indexOf( 'action=post_update' ) === -1 ) {
				return;
			}

			// Distinguish successful post from validation failure.
			var body = xhr.responseJSON;
			if ( ! body && xhr.responseText ) {
				try { body = JSON.parse( xhr.responseText ); } catch ( e ) { body = null; }
			}
			// BP's wp_send_json_success / wp_send_json_error wrap in {success:bool}.
			// Legacy responses may be bare HTML strings — treat as success (no envelope).
			if ( body && body.success === false ) {
				// Validation failed — keep the attached media so the user can
				// fix the error and resubmit. Also re-arm the submit flag so
				// the next submit proceeds normally.
				isSubmitting = false;
				return;
			}

			// Real success — reset closure state so the next upload starts fresh.
			clearAttached();
			isSubmitting = false;

			var hiddenInput = document.getElementById( 'mvs-activity-media-ids' );
			var preview = document.getElementById( 'mvs-activity-media-preview' );
			if ( hiddenInput ) {
				hiddenInput.value = '';
			}
			if ( preview ) {
				preview.style.display = 'none';
				preview.textContent = '';
			}
		} );
	}
	// ── Inline album creation on BP profile albums tab ──
	( function() {
		var createBtn = document.getElementById( 'mvs-bp-create-album-btn' );
		if ( ! createBtn ) { return; }

		var form      = document.getElementById( 'mvs-bp-album-form' );
		var titleIn   = document.getElementById( 'mvs-bp-album-title' );
		var descIn    = document.getElementById( 'mvs-bp-album-desc' );
		var saveBtn   = document.getElementById( 'mvs-bp-album-save' );
		var cancelBtn = document.getElementById( 'mvs-bp-album-cancel' );
		var msgEl     = document.getElementById( 'mvs-bp-album-msg' );

		createBtn.addEventListener( 'click', function() {
			form.style.display = 'block';
			createBtn.style.display = 'none';
			titleIn.focus();
		} );

		cancelBtn.addEventListener( 'click', function() {
			form.style.display = 'none';
			createBtn.style.display = '';
			titleIn.value = '';
			descIn.value = '';
			msgEl.textContent = '';
		} );

		saveBtn.addEventListener( 'click', function() {
			// Read the inputs at click-time, not the init-captured refs. BP
			// Nouveau can re-render the tab body via AJAX after this handler
			// binds, which would leave `titleIn` pointing at a detached node
			// that reads empty — the false "Please enter an album name." bug
			// getElementById always resolves the live
			// node in the current DOM.
			var titleEl = document.getElementById( 'mvs-bp-album-title' );
			var descEl  = document.getElementById( 'mvs-bp-album-desc' );
			var groupEl = document.getElementById( 'mvs-bp-group-id' );

			saveBtn.disabled = true;
			saveBtn.textContent = __( 'Creating...', 'wpmediaverse' );
			msgEl.textContent = '';

			// One shared validate-name + POST path (window.mvsRest.createAlbum)
			// so the message + create logic live in one place across both
			// album-create surfaces.
			window.mvsRest.createAlbum( titleEl ? titleEl.value : '', {
				description: descEl ? descEl.value : '',
				groupId: ( groupEl && groupEl.value ) ? groupEl.value : 0,
			} ).then( function( res ) {
				if ( res.ok ) {
					// Success — reload to show the new album.
					window.location.reload();
					return;
				}
				saveBtn.disabled = false;
				saveBtn.textContent = __( 'Create', 'wpmediaverse' );
				msgEl.textContent = res.message;
				msgEl.className = 'mvs-bp-album-msg mvs-bp-album-msg-error';
			} );
		} );

		// Submit on Enter in title field.
		titleIn.addEventListener( 'keydown', function( e ) {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				saveBtn.click();
			}
		} );
	} )();


	// ── REST API helper (slug lookup for old activity markup) ──
	function apiGet( path ) {
		return window.mvsRest.restFetch( restUrl + path )
			.then( function( r ) { return r.data; } );
	}

	// ── Lightbox for media in BuddyPress activity ────────────────────
	// A photo in an activity opens the SAME lightbox the rest of MediaVerse uses
	// (the mvs/shared-ui Interactivity store, through window.mvsOpenLightbox), so
	// comments, edit/delete/report, reactions, Save and Download behave and look
	// alike everywhere. This file used to clone that overlay and re-implement it
	// in vanilla JS; every fix to the real lightbox then missed the activity feed
	// (the comment header wrapped the name under the avatar, and your own comment
	// had no edit or delete).
	( function() {
		var BP_SELECTORS = '#buddypress, .bp-wrap, .activity-content, .activity-inner';

		// The media page, when the shared lightbox is not on this page.
		function mediaPage( mediaId ) {
			return restUrl.replace( /\/wp-json\/mvs\/v1\/$/, '/media/' + mediaId + '/' );
		}

		// Prev/next step through the photos of the clicked activity, the way a
		// grid click hands the lightbox its grid (frontend/load-more.js).
		function openWithMediaId( mediaId, target ) {
			var activityItem = target.closest( 'li.activity-item, li[id^="activity-"]' ) ||
				target.closest( '.mvs-activity-media-grid, .activity-content' );
			var ids = [];
			if ( activityItem ) {
				activityItem.querySelectorAll( '[data-mvs-media-id]' ).forEach( function( el ) {
					var id = parseInt( el.getAttribute( 'data-mvs-media-id' ), 10 );
					if ( id && ids.indexOf( id ) === -1 ) { ids.push( id ); }
				} );
			}
			window.mvsGridRegistry = ids.length ? ids : [ mediaId ];
			window.mvsOpenLightbox( mediaId );
		}

		document.addEventListener( 'click', function( e ) {
			// Strategy 1: element with data-mvs-media-id (current activity format).
			var target = e.target.closest( '[data-mvs-media-id]' );

			// Strategy 2: link to /media/{slug}/ containing an img (old activity format).
			if ( ! target ) {
				var link = e.target.closest( '.activity-content a[href*="/media/"], .activity-inner a[href*="/media/"], #buddypress a[href*="/media/"]' );
				if ( link && link.querySelector( 'img:not(.emoji):not(.avatar)' ) ) {
					target = link;
				}
			}

			// A media grid (profile and group Media tabs) opens through its own lightbox handler.
			if ( ! target || ! target.closest( BP_SELECTORS ) || target.closest( '[data-mvs-grid-container]' ) ) { return; }

			var mediaId = parseInt( target.getAttribute( 'data-mvs-media-id' ), 10 );

			// Without the shared lightbox a link does what it says; a bare tile
			// goes to its media page rather than doing nothing.
			if ( typeof window.mvsOpenLightbox !== 'function' ) {
				if ( mediaId && ! target.getAttribute( 'href' ) ) {
					window.location.href = mediaPage( mediaId );
				}
				return;
			}

			if ( e.target.closest( 'a[href]' ) && ( e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) ) {
				return; // A link opened in a new tab or window.
			}

			e.preventDefault();
			e.stopPropagation();

			if ( mediaId ) {
				openWithMediaId( mediaId, target );
				return;
			}

			// Old format: resolve the media id from the slug.
			var href = target.getAttribute( 'href' ) || '';
			var slugMatch = href.match( /\/media\/([^\/]+)\/?$/ );
			if ( ! slugMatch ) {
				window.location.href = href;
				return;
			}

			apiGet( 'media?slug=' + encodeURIComponent( slugMatch[1] ) ).then( function( data ) {
				var resolved = Array.isArray( data ) ? data[0] : data;
				if ( resolved && resolved.id ) {
					openWithMediaId( resolved.id, target );
					return;
				}
				// Resolved to nothing is a failure, not a no-op: an activity entry
				// can outlive the media it embeds. The click was already taken, so
				// let the link answer (the media page says "this is gone").
				window.location.href = href;
			} ).catch( function() {
				window.location.href = href;
			} );
		} );
	} )();

} )();
