/**
 * Profile actions — Follow toggle + Message button on profile pages.
 *
 * Extracted from the inline partials/profile-actions-js.php. The follow button
 * carries its own data-* attributes (user id, following state, rest url,
 * nonce); only the two toggle labels arrive via the localized
 * `window.mvsProfileActions.i18n` object so they stay translatable.
 *
 * Nav-safe by DOCUMENT-LEVEL DELEGATION: both handlers are bound once on
 * `document` at module eval time — immune to iAPI router DOM morphs, region
 * swaps, and timing races. In-flight state lives on the button element
 * (is-loading class) rather than a closure, so a freshly-swapped button
 * starts clean.
 *
 * @package WPMediaVerse
 */
( function () {
	'use strict';

	var cfg = window.mvsProfileActions || {};
	var i18n = cfg.i18n || {};

	/**
	 * Tell the member a request did not go through. The button keeps its old state, and the reason is not
	 * hidden: offline, a server error and an HTML 502 page all end here.
	 */
	// A header count and the word after it: the word carries both forms (data-one / data-many), so 1 reads "1 follower".
	function setCount( strongEl, n ) {
		strongEl.textContent = n;
		var word = strongEl.parentElement ? strongEl.parentElement.querySelector( '.mvs-count-word' ) : null;
		if ( word ) {
			word.textContent = 1 === Number( n ) ? word.dataset.one : word.dataset.many;
		}
	}

	function showFailure() {
		var message = i18n.actionFailed || 'That did not go through. Check your connection and try again.';
		if ( window.mvsSharedUI && typeof window.mvsSharedUI.showToast === 'function' ) {
			window.mvsSharedUI.showToast( message, 'error' );
		}
	}

	/**
	 * Settled response to data, or a rejection when the server did not accept the request.
	 *
	 * @param {{ok: boolean, data: *}} r Result of mvsRest.restFetch (it never throws).
	 * @return {*} The response data.
	 */
	function acceptedData( r ) {
		if ( ! r || ! r.ok ) {
			throw new Error( 'request failed' );
		}
		return r.data;
	}

	/**
	 * Paint one Follow button: Follow, Following or Requested.
	 *
	 * @param {HTMLElement} btn       The button.
	 * @param {boolean}     requested A follow request is waiting.
	 * @param {boolean}     following The viewer follows the member.
	 */
	function paintFollow( btn, requested, following ) {
		// A waiting request is "on" too: pressing it again withdraws the request.
		btn.setAttribute( 'aria-pressed', requested || following ? 'true' : 'false' );
		if ( requested ) {
			btn.setAttribute( 'data-following', '0' );
			btn.setAttribute( 'data-requested', '1' );
			btn.textContent = i18n.requested || '';
			btn.classList.remove( 'mvs-follow-toggle--following' );
			btn.classList.add( 'mvs-btn--primary' );
		} else if ( following ) {
			btn.removeAttribute( 'data-requested' );
			btn.setAttribute( 'data-following', '1' );
			btn.textContent = i18n.following || '';
			btn.classList.add( 'mvs-follow-toggle--following' );
			btn.classList.remove( 'mvs-btn--primary' );
		} else {
			btn.removeAttribute( 'data-requested' );
			btn.setAttribute( 'data-following', '0' );
			btn.textContent = i18n.follow || '';
			btn.classList.remove( 'mvs-follow-toggle--following' );
			btn.classList.add( 'mvs-btn--primary' );
		}
	}

	// Another control (an Instagram feed card) changed the follow state: keep every Follow button in step.
	document.addEventListener( 'mvs:follow-changed', function ( e ) {
		var d = e.detail || {};
		document.querySelectorAll( '.mvs-follow-toggle[data-user-id="' + d.userId + '"]' ).forEach( function ( b ) {
			paintFollow( b, !! d.requested, !! d.following );
		} );
	} );

	// --- Delegated Follow toggle: any .mvs-follow-toggle click. ---
	document.addEventListener( 'click', function ( e ) {
		var fbtn = e.target.closest( '.mvs-follow-toggle' );
		if ( ! fbtn ) {
			return;
		}
		// Prevent double-fire while the request is in flight.
		if ( fbtn.classList.contains( 'is-loading' ) ) {
			return;
		}

		var userId = fbtn.getAttribute( 'data-user-id' );
		// A pending request is cancelled by the same click that would follow-toggle: it is DELETEd.
		var isFollowing = fbtn.getAttribute( 'data-following' ) === '1' || fbtn.getAttribute( 'data-requested' ) === '1';
		var restUrl = fbtn.getAttribute( 'data-rest-url' );

		fbtn.classList.add( 'is-loading' );
		fbtn.disabled = true;

		window.mvsRest.restFetch( restUrl + 'users/' + userId + '/follow', {
			method: isFollowing ? 'DELETE' : 'POST',
		} )
			.then( acceptedData )
			.then( function ( data ) {
				fbtn.classList.remove( 'is-loading' );
				fbtn.disabled = false;
				paintFollow( fbtn, !! data.requested, !! data.following );
				// Tell every other Follow control for this member (another button, a feed card) the new state.
				window.mvsEmit( 'follow-changed', { userId: Number( userId ), requested: !! data.requested, following: !! data.following } );
				if ( data.counts ) {
					// Two header markups exist: the free explore profile wraps the
					// counts in .mvs-follows-open buttons (data-list names each
					// count); Pro layout profiles use plain spans in the order
					// media / followers / following. Handle both.
					var stats = document.querySelector( '.mvs-profile-header-stats' );
					var followersEl = document.querySelector( '.mvs-profile-header-stats .mvs-follows-open[data-list="followers"] strong' );
					var followingEl = document.querySelector( '.mvs-profile-header-stats .mvs-follows-open[data-list="following"] strong' );
					if ( ! followersEl && stats ) {
						var spans = stats.querySelectorAll( 'span' );
						followersEl = spans[ 1 ] ? spans[ 1 ].querySelector( 'strong' ) : null;
						followingEl = spans[ 2 ] ? spans[ 2 ].querySelector( 'strong' ) : null;
					}
					if ( followersEl && typeof data.counts.followers !== 'undefined' ) {
						setCount( followersEl, data.counts.followers );
					}
					if ( followingEl && typeof data.counts.following !== 'undefined' ) {
						setCount( followingEl, data.counts.following );
					}
				}
			} )
			.catch( function () {
				fbtn.classList.remove( 'is-loading' );
				fbtn.disabled = false;
				showFailure();
			} );
	} );

	// --- Delegated Block toggle: any .mvs-block-toggle click. ---
	// Block/unblock is reachable from the profile; unblocking is one click on
	// the same control, so an accidental block needs no separate undo path.
	document.addEventListener( 'click', function ( e ) {
		var bbtn = e.target.closest( '.mvs-block-toggle' );
		if ( ! bbtn ) {
			return;
		}
		if ( bbtn.classList.contains( 'is-loading' ) ) {
			return;
		}

		var userId = bbtn.getAttribute( 'data-user-id' );
		var isBlocked = bbtn.getAttribute( 'data-blocked' ) === '1';
		var restUrl = bbtn.getAttribute( 'data-rest-url' );

		bbtn.classList.add( 'is-loading' );
		bbtn.disabled = true;

		window.mvsRest.restFetch( restUrl + 'users/' + userId + '/block', {
			method: isBlocked ? 'DELETE' : 'POST',
		} )
			.then( acceptedData )
			.then( function ( data ) {
				bbtn.classList.remove( 'is-loading' );
				bbtn.disabled = false;
				if ( data && data.blocked ) {
					bbtn.setAttribute( 'data-blocked', '1' );
					bbtn.textContent = i18n.unblock || 'Unblock';
					bbtn.classList.add( 'mvs-block-toggle--blocked' );
					bbtn.setAttribute( 'aria-label', i18n.unblockAria || '' );
				} else {
					bbtn.setAttribute( 'data-blocked', '0' );
					bbtn.textContent = i18n.block || 'Block';
					bbtn.classList.remove( 'mvs-block-toggle--blocked' );
					bbtn.setAttribute( 'aria-label', i18n.blockAria || '' );
				}
			} )
			.catch( function () {
				bbtn.classList.remove( 'is-loading' );
				bbtn.disabled = false;
				showFailure();
			} );
	} );

	// --- Delegated Message button: any .mvs-message-btn click. ---
	document.addEventListener( 'click', function ( e ) {
		var mbtn = e.target.closest( '.mvs-message-btn' );
		if ( ! mbtn ) {
			return;
		}
		// The chat panel on this page, or a host (BuddyNext), opens it in place; otherwise the link opens the inbox.
		if ( ! document.querySelector( '.mvs-chat-panel' ) && '1' !== mbtn.getAttribute( 'data-host-opens' ) ) {
			return;
		}
		e.preventDefault();
		var userId = parseInt( mbtn.getAttribute( 'data-user-id' ), 10 );
		window.mvsEmit( 'open-conversation', { userId: userId } );
	} );

	// --- Overflow (⋯) menu: toggle on the trigger, close on outside click. ---
	function closeAllActionMenus() {
		document.querySelectorAll( '.mvs-actions-menu:not([hidden])' ).forEach( function ( m ) {
			m.setAttribute( 'hidden', '' );
			var t = m.parentElement && m.parentElement.querySelector( '.mvs-actions-more' );
			if ( t ) {
				t.setAttribute( 'aria-expanded', 'false' );
			}
		} );
	}
	document.addEventListener( 'click', function ( e ) {
		var more = e.target.closest( '.mvs-actions-more' );
		if ( more ) {
			var menu = more.parentElement.querySelector( '.mvs-actions-menu' );
			var willOpen = menu && menu.hasAttribute( 'hidden' );
			closeAllActionMenus();
			if ( willOpen ) {
				menu.removeAttribute( 'hidden' );
				more.setAttribute( 'aria-expanded', 'true' );
			}
			return;
		}
		// Click anywhere outside an open menu closes it.
		if ( ! e.target.closest( '.mvs-actions-menu' ) ) {
			closeAllActionMenus();
		}
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			closeAllActionMenus();
			var dlg = document.querySelector( '.mvs-report-modal:not([hidden])' );
			if ( dlg ) {
				dlg.setAttribute( 'hidden', '' );
			}
		}
	} );

	// --- Report: open dialog from the menu item. ---
	document.addEventListener( 'click', function ( e ) {
		var rtrig = e.target.closest( '.mvs-report-trigger' );
		if ( ! rtrig ) {
			return;
		}
		closeAllActionMenus();
		var dlg = document.querySelector( '.mvs-report-modal' );
		if ( dlg ) {
			dlg.removeAttribute( 'hidden' );
		}
	} );

	// --- Report: cancel / backdrop close. ---
	document.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '.mvs-report-cancel' ) || e.target.classList.contains( 'mvs-report-modal' ) ) {
			var dlg = document.querySelector( '.mvs-report-modal:not([hidden])' );
			if ( dlg ) {
				dlg.setAttribute( 'hidden', '' );
			}
		}
	} );

	// --- Report: submit → POST /users/{id}/report { reason, details }. ---
	document.addEventListener( 'click', function ( e ) {
		var sbtn = e.target.closest( '.mvs-report-submit' );
		if ( ! sbtn || sbtn.classList.contains( 'is-loading' ) ) {
			return;
		}
		var dlg = sbtn.closest( '.mvs-report-modal' );
		if ( ! dlg ) {
			return;
		}
		var userId = dlg.getAttribute( 'data-user-id' );
		var restUrl = dlg.getAttribute( 'data-rest-url' );
		var reason = ( dlg.querySelector( '.mvs-report-reason' ) || {} ).value || 'other';
		var details = ( dlg.querySelector( '.mvs-report-details' ) || {} ).value || '';

		sbtn.classList.add( 'is-loading' );
		sbtn.disabled = true;
		window.mvsRest.restFetch( restUrl + 'users/' + userId + '/report', {
			method: 'POST',
			body: { reason: reason, details: details },
		} )
			.then( function ( r ) {
				sbtn.classList.remove( 'is-loading' );
				sbtn.disabled = false;
				// A 200, or the 400 mvs_report_failed "already reported" dedup, means the member is reported
				// from the user's view. Offline, a 5xx or an HTML 502 is NOT done: say so and let them try again.
				if ( ! r || ( ! r.ok && ! ( r.data && 'mvs_report_failed' === r.data.code ) ) ) {
					showFailure();
					return;
				}
				if ( r ) {
					// Swap to the success state, then auto-close.
					var form = dlg.querySelector( '.mvs-report-form' );
					var done = dlg.querySelector( '.mvs-report-done' );
					if ( form ) {
						form.setAttribute( 'hidden', '' );
					}
					if ( done ) {
						done.removeAttribute( 'hidden' );
					}
					setTimeout( function () {
						dlg.setAttribute( 'hidden', '' );
						if ( form ) {
							form.removeAttribute( 'hidden' );
						}
						if ( done ) {
							done.setAttribute( 'hidden', '' );
						}
					}, 1600 );
				}
			} )
			.catch( function () {
				sbtn.classList.remove( 'is-loading' );
				sbtn.disabled = false;
				showFailure();
			} );
	} );
}() );
